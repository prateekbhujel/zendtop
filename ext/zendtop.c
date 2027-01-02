#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

#include "php.h"
#include "php_ini.h"
#include "SAPI.h"
#include "ext/standard/info.h"
#include "Zend/zend_closures.h"
#include "Zend/zend_weakrefs.h"
#ifdef __has_include
#if __has_include("ext/pdo/php_pdo_driver.h")
#include "ext/pdo/php_pdo_driver.h"
#define ZT_HAVE_PDO_HEADERS 1
#endif
#endif
#include "zend_observer.h"
#include "zend_exceptions.h"
#include "zend_fibers.h"
#include "zend_gc.h"
#include "zend_vm_opcodes.h"
#include "Zend/zend_atomic.h"
#include "php_zendtop.h"
#include "zendtop_tty.h"

#include <stdint.h>
#include <stdbool.h>
#include <stdlib.h>
#include <string.h>
#include <stdio.h>
#include <time.h>

#ifdef __APPLE__
#include <mach/mach_time.h>
#include <pthread.h>
#include <errno.h>
#include <strings.h>
#include <unistd.h>
#include <fcntl.h>
#include <dirent.h>
#include <sys/stat.h>
#include <sys/time.h>
#elif defined(PHP_WIN32)
#include <windows.h>
#include <process.h>
#ifndef strcasecmp
#define strcasecmp _stricmp
#endif
#ifndef strncasecmp
#define strncasecmp _strnicmp
#endif
#ifndef getpid
#define getpid _getpid
#endif
#else
#include <pthread.h>
#include <errno.h>
#include <strings.h>
#include <unistd.h>
#include <fcntl.h>
#include <dirent.h>
#include <sys/stat.h>
#include <sys/time.h>
#endif

/* ---- Timing helper (nanoseconds, monotonic) ---- */

#ifdef __APPLE__
static mach_timebase_info_data_t zt_timebase;
static uint8_t zt_timebase_mode = 0; /* 1: 1:1 (Intel), 2: 125/3 (Apple Silicon), 0: general */

static inline uint64_t zt_now_ns(void) {
    uint64_t t = mach_absolute_time();
    if (EXPECTED(zt_timebase_mode == 2)) {
        /* 125/3 = 41 + 2/3; avoids a 128-bit __udivti3 call on Apple Silicon. */
        return t * 41ULL + (t * 2ULL) / 3ULL;
    }
    if (EXPECTED(zt_timebase_mode == 1)) {
        return t;
    }
    return (uint64_t)((__uint128_t)t * zt_timebase.numer / zt_timebase.denom);
}
#elif defined(PHP_WIN32)
static LARGE_INTEGER zt_qpc_freq;
static double zt_qpc_scale = 0.0;
static bool zt_qpc_10mhz = false;

static inline uint64_t zt_now_ns(void) {
    LARGE_INTEGER now;
    QueryPerformanceCounter(&now);
    if (EXPECTED(zt_qpc_10mhz)) {
        return (uint64_t)now.QuadPart * 100ULL;
    }
    return (uint64_t)((double)now.QuadPart * zt_qpc_scale);
}
#else
static inline uint64_t zt_now_ns(void) {
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t)ts.tv_sec * 1000000000ULL + (uint64_t)ts.tv_nsec;
}
#endif

static inline uint64_t zt_thread_cpu_ns(void) {
#ifdef PHP_WIN32
    FILETIME ct, et, kt, ut;
    if (!GetThreadTimes(GetCurrentThread(), &ct, &et, &kt, &ut)) {
        return 0;
    }
    uint64_t k = ((uint64_t)kt.dwHighDateTime << 32) | (uint64_t)kt.dwLowDateTime;
    uint64_t u = ((uint64_t)ut.dwHighDateTime << 32) | (uint64_t)ut.dwLowDateTime;
    return (k + u) * 100ULL;
#elif defined(CLOCK_THREAD_CPUTIME_ID)
    struct timespec ts;
    if (clock_gettime(CLOCK_THREAD_CPUTIME_ID, &ts) != 0) {
        return 0;
    }
    return (uint64_t)ts.tv_sec * 1000000000ULL + (uint64_t)ts.tv_nsec;
#else
    return 0;
#endif
}

/* ---- Domain data types ---- */

typedef enum {
    ZT_SQL_NONE = 0,
    ZT_SQL_PDO_QUERY = 1,
    ZT_SQL_PDO_EXEC = 2,
    ZT_SQL_STMT_EXEC = 3,
    ZT_SQL_MYSQLI_METHOD = 4,
    ZT_SQL_MYSQLI_FUNC = 5,
    ZT_SQL_MYSQLI_PREPARE_METHOD = 6,
    ZT_SQL_MYSQLI_PREPARE_FUNC = 7,
    ZT_SQL_MYSQLI_STMT_PREP_METHOD = 8,
    ZT_SQL_MYSQLI_STMT_PREP_FUNC = 9,
    ZT_SQL_MYSQLI_STMT_EXEC_METHOD = 10,
    ZT_SQL_MYSQLI_STMT_EXEC_FUNC = 11,
    ZT_SQL_MYSQLI_STMT_CLOSE_METHOD = 12,
    ZT_SQL_MYSQLI_STMT_CLOSE_FUNC = 13,
    ZT_SQL_MYSQLI_STMT_CTOR = 14,
    ZT_SQL_PG_FUNC = 15,
    ZT_SQL_PG_PREPARE,
    ZT_SQL_PG_SEND_PREPARE,
    ZT_SQL_PG_EXECUTE,
    ZT_SQL_PG_SEND_QUERY,
    ZT_SQL_PG_SEND_EXECUTE,
    ZT_SQL_PG_RESET
} zt_sql_kind;

typedef enum {
    ZT_HTTP_NONE = 0,
    ZT_HTTP_CURL_INIT = 1,
    ZT_HTTP_CURL_SETOPT = 2,
    ZT_HTTP_CURL_SETOPT_ARRAY = 3,
    ZT_HTTP_CURL_RESET = 4,
    ZT_HTTP_CURL_COPY = 5,
    ZT_HTTP_CURL_EXEC = 6,
    ZT_HTTP_FGC = 7,
    ZT_HTTP_CURL_MULTI_ADD = 8,
    ZT_HTTP_CURL_MULTI_EXEC = 9,
    ZT_HTTP_CURL_MULTI_INFO_READ = 10,
    ZT_HTTP_CURL_MULTI_REMOVE = 11,
    ZT_HTTP_CURL_MULTI_CLOSE = 12,
    ZT_HTTP_CURL_MULTI_INIT = 13,
    ZT_HTTP_STREAM = 14
} zt_http_kind;

typedef enum {
    ZT_TX_NONE = 0,
    ZT_TX_PDO_BEGIN = 1,
    ZT_TX_PDO_COMMIT = 2,
    ZT_TX_PDO_ROLLBACK = 3,
    ZT_TX_MYSQLI_BEGIN_METHOD = 4,
    ZT_TX_MYSQLI_BEGIN_FUNC = 5,
    ZT_TX_MYSQLI_END_METHOD = 6,
    ZT_TX_MYSQLI_END_FUNC = 7,
    ZT_TX_MYSQLI_AUTOCOMMIT_METHOD = 8,
    ZT_TX_MYSQLI_AUTOCOMMIT_FUNC = 9
} zt_tx_kind;

#define ZT_TX_FLAG_PDO    1U
#define ZT_TX_FLAG_MYSQLI 2U
#define ZT_TX_FLAG_PGSQL  4U

typedef enum {
    ZT_REDIS_NONE = 0,
    ZT_REDIS_PIPELINE = 1,
    ZT_REDIS_MULTI = 2,
    ZT_REDIS_EXEC = 3,
    ZT_REDIS_DISCARD = 4,
    ZT_REDIS_RESET = 5,
    ZT_REDIS_CMD_SINGLE = 6,
    ZT_REDIS_CMD_MULTI_ARR = 7,
    ZT_REDIS_CMD_MULTI_VAR = 8,
    ZT_REDIS_CMD_EVAL = 9,
    ZT_REDIS_CMD_RAW = 10,
    ZT_REDIS_CMD_NOKEY = 11,
    ZT_REDIS_CMD_STREAM_READ = 12,
    ZT_REDIS_CMD_STREAM_READGROUP = 13,
    ZT_REDIS_CMD_STREAM_GROUP = 14
} zt_redis_kind;

typedef struct {
    char *raw;
    size_t raw_len;
    char *scope;
    size_t scope_len;
    char *name;
    size_t name_len;
    bool is_prefix;
} zt_internal_pat_t;

typedef struct {
    uint32_t id;
    char *name;
    size_t name_len;
    char *file;
    size_t file_len;
    char *raw_scope;
    size_t raw_scope_len;
    char *raw_func;
    size_t raw_func_len;
    uint32_t line;
    uint32_t line_end;
    uint32_t op_count;
    uintptr_t closure_opcodes;
    uint64_t id_hash;
    bool is_internal;
    bool is_session_start;
    zt_sql_kind sql_kind;
    zt_http_kind http_kind;
    zt_tx_kind tx_kind;
    zt_redis_kind redis_kind;
    uint64_t calls;
    uint64_t self_ns;
    uint64_t incl_ns;
    uint64_t self_alloc;
    uint64_t incl_alloc;
    int64_t self_net_alloc;
    int64_t incl_net_alloc;
} zt_func_t;

typedef struct {
    uint32_t id;
    int32_t parent_id;
    uint32_t func_id;
    bool recursive;
    uint64_t calls;
    uint64_t self_ns;
    uint64_t incl_ns;
    uint64_t self_alloc;
    uint64_t incl_alloc;
    int64_t self_net_alloc;
    int64_t incl_net_alloc;
} zt_node_t;

typedef struct {
    uint64_t key; /* ((uint64_t)(parent_id + 1) << 32) | func_id */
    uint32_t node_id;
    bool used;
} zt_edge_slot_t;

typedef struct {
    zend_execute_data *ex;
    uint32_t func_id;
    uint32_t node_id;
    uint32_t last_child_func_id;
    uint32_t last_child_node_id;
    uint64_t start_ns;
    uint64_t explain_ns_at_entry;
    uint64_t child_ns;
    uint64_t paused_at_entry;
    uint64_t child_alloc;
    uint64_t self_alloc_acc;
    int64_t child_net_alloc;
    int64_t self_net_acc;
    size_t last_mem;
    bool is_gen_resume;
    bool redis_pre_has_err;
    uint8_t tx_flags;
    uint64_t redis_pre_err_hash;
} zt_frame_t;

typedef struct {
    uint32_t frame_depth;
    uint32_t prev_call;
    zend_object *obj;
} zt_dtor_entry_t;

typedef struct {
    zend_long first_ctor;
    uint32_t node;
} zt_dtor_call_t;

typedef struct {
    uintptr_t ptr;
    uint32_t handle;
    uint32_t pad;
} zt_dtor_slot_t;

typedef struct {
    char *name;
    size_t name_len;
    uint64_t hash;
    uint32_t count;
} zt_obj_snap_t;

typedef struct {
    const char *name;
    size_t name_len;
    uint32_t delta;
    uint32_t live;
} zt_obj_growth_t;

typedef struct {
    char *file;
    size_t file_len;
    char *func;
    size_t func_len;
    uint32_t line;
    uint32_t samples;
    uint64_t ns;
    uint64_t hash;
} zt_line_sample_t;

typedef struct {
    zend_atomic_bool *vm_interrupt_ptr;
    zend_atomic_bool stop;
    zend_atomic_bool pending;
    zend_atomic_bool had_other_interrupt;
    uint32_t interval_us;
    long owner_pid;
#ifdef PHP_WIN32
    HANDLE thread;
    HANDLE stop_event;
    HANDLE timer;
#else
    pthread_t thread;
    pthread_mutex_t mu;
    pthread_cond_t cv;
    bool has_cond_monotonic;
#endif
} zt_sampler_ctx_t;

typedef struct {
    zend_fiber_context *fiber;
    uint64_t paused_ns;
    uint64_t pause_start_ns;
    zt_frame_t *frames;
    uint32_t depth;
    uint32_t capacity;
    uint32_t active_dtor_call;
    uint32_t dtor_depth;
    uint32_t dtor_cap;
    zt_dtor_entry_t *dtor_stack;
} zt_stack_t;

typedef struct {
    char *sql;
    size_t sql_len;
    const char *driver;
    bool async;
    uint64_t start_ns;
    uint64_t ns;
    uint64_t alloc;
    char *caller;
    size_t caller_len;
    char *file;
    size_t file_len;
    uint32_t line;
    int32_t node_id;
    uint32_t dtor_call;
    uint32_t conn_id;
    int32_t plan_id;
    uint64_t plan_hash;
} zt_sql_event_t;

typedef struct {
    int32_t id;
    int32_t parent;
    char *detail;
    size_t detail_len;
} zt_sql_plan_step_t;

typedef struct {
    uint64_t shape_hash;
    uint64_t template_hash;
    const char *driver;
    char *json;
    size_t json_len;
    zt_sql_plan_step_t *steps;
    uint32_t step_count;
} zt_sql_plan_t;

typedef struct {
    uint64_t exact_hash;
    uint64_t disc_hash;
    uint64_t template_hash;
    int32_t plan_id;
} zt_explain_cache_t;

typedef struct {
    bool is_named;
    int64_t index;
    char *name;
    size_t name_len;
    uint8_t val_type;
    int64_t lval;
    double dval;
    char *sval;
    size_t sval_len;
    int64_t pdo_type;
    bool is_bind_param;
} zt_explain_param_t;

typedef struct {
    uint32_t stmt_handle;
    zend_object *conn_obj;
    uint32_t conn_handle;
    uint32_t conn_id;
    uint8_t conn_kind;
} zt_stmt_conn_entry_t;

typedef struct {
    uint32_t stmt_handle;
    zt_explain_param_t *params;
    uint32_t param_count;
} zt_stmt_bind_entry_t;

typedef struct {
    uint64_t shape_hash;
    uint64_t disc_hash;
    uint64_t template_hash;
    zend_object *conn_obj;
    uint32_t conn_handle;
    uint32_t conn_id;
    uint8_t conn_kind;
    const char *driver;
    char *sql;
    size_t sql_len;
    zt_explain_param_t *params;
    uint32_t param_count;
    bool is_prepared;
    bool done;
} zt_pending_explain_t;

#define ZT_CONN_PDO     1U
#define ZT_CONN_SQLITE3 2U
#define ZT_CONN_MYSQLI  3U
#define ZT_CONN_PGSQL   4U

#define ZT_MAX_SQL_PLANS         32U
#define ZT_MAX_EXPLAIN_CACHE     256U
#define ZT_MAX_DISC_PER_TEMPLATE 8U
#define ZT_MAX_NUM_PER_DISC      4U
#define ZT_MAX_EXPLAIN_SQL_LEN   8192U
#define ZT_MAX_EXPLAIN_JSON_LEN  24576U
#define ZT_MAX_SQLITE_PLAN_STEPS 64U
#define ZT_MAX_STMT_CONNS        256U
#define ZT_MAX_BIND_STMTS        64U
#define ZT_MAX_BIND_PARAMS       16U
#define ZT_MAX_BIND_STR_LEN      128U
#define ZT_MAX_PENDING_EXPLAINS  32U

typedef struct {
    char *url;
    size_t url_len;
    uint8_t tx_flags;
    uint64_t start_ns;
    uint64_t ns;
    uint64_t alloc;
    char *caller;
    size_t caller_len;
    char *file;
    size_t file_len;
    uint32_t line;
    int32_t node_id;
    uint32_t dtor_call;
} zt_http_event_t;

typedef struct {
    char cmd[28];
    char ops[28];
    uint8_t mode; /* 0 = direct, 1 = multi, 2 = pipeline */
    bool discarded;
    bool failed;
    bool timed_out;
    uint8_t tx_flags;
    uint32_t cmds;
    uint32_t keys;
    uint64_t start_ns;
    uint64_t ns;
    uint64_t alloc;
    char *caller;
    size_t caller_len;
    char *file;
    size_t file_len;
    uint32_t line;
    int32_t node_id;
    uint32_t dtor_call;
} zt_redis_event_t;

#define ZT_MAX_REDIS_BATCH_SLOTS 65536U

typedef struct {
    uint8_t is_nested_multi;
    uint8_t can_false;
    uint32_t nested_start;
    uint32_t nested_count;
} zt_redis_slot_t;

typedef struct {
    uint8_t mode; /* 1 = multi, 2 = pipeline */
    bool started_active;
    bool pre_has_err;
    bool in_nested_multi;
    bool slots_overflow;
    uint8_t tx_flags;
    uint32_t dtor_call;
    uint32_t queued_cmds;
    uint32_t queued_keys;
    uint32_t slot_count;
    uint32_t slot_cap;
    zt_redis_slot_t *slots;
    uint32_t nested_count;
    uint32_t nested_cap;
    uint8_t *nested_can_false;
    uint32_t cur_nested_start;
    uint32_t cur_nested_cmds;
    uint64_t pre_err_hash;
    uint64_t start_ns;
    uint64_t queued_ns;
    uint64_t queued_alloc;
    char primary_cmd[28];
    char *caller;
    size_t caller_len;
    char *file;
    size_t file_len;
    uint32_t line;
    int32_t node_id;
} zt_redis_batch_t;

typedef struct {
    uint32_t mh_handle;
    uint32_t ch_handle;
    zend_object *ch_obj;
    bool started_exec;
    bool has_done_ns;
    bool has_curl_time;
    bool url_unknown;
    uint8_t tx_flags;
    uint64_t start_offset_ns;
    uint64_t done_offset_ns;
    char *url;
    size_t url_len;
    char *caller;
    size_t caller_len;
    char *file;
    size_t file_len;
    uint32_t line;
    int32_t node_id;
} zt_multi_http_t;

typedef struct {
    uintptr_t func_ptr;
    uint32_t func_id;
    bool used;
    bool is_stable_ptr;
    const zend_string *cached_file;
    const zend_string *cached_scope;
    const zend_string *cached_func;
} zt_func_slot_t;

typedef struct {
    uint64_t hash;
    uint32_t func_id;
    bool used;
} zt_id_slot_t;

typedef struct {
    uint32_t handle;
    uint8_t state; /* 0 = empty, 1 = occupied, 2 = tombstone */
    char *val;
    size_t val_len;
} zt_handle_slot_t;

typedef struct {
    zt_handle_slot_t *slots;
    uint32_t cap;
    uint32_t used;
} zt_handle_map_t;

#define ZT_MAX_SQL_EVENTS  50000
#define ZT_MAX_SQL_LEN     16384
#define ZT_MAX_HTTP_EVENTS 10000
#define ZT_MAX_REDIS_EVENTS 20000
#define ZT_MAX_MULTI_HTTP  4096
#define ZT_MAX_URL_LEN     256
#define ZT_MAX_LABEL_LEN   512

static int (*orig_gc_collect_cycles)(void) = NULL;
static zend_op_array *(*orig_zend_compile_file)(zend_file_handle *file_handle, int type) = NULL;

/* Worker-mode destructor attribution bounds (per PHP worker process / capture). */
#define ZT_DTOR_MAX_LIVE 512U
#define ZT_DTOR_MAX_CALLS 128U
#define ZT_DTOR_CUR_CAP 1024U
#define ZT_DTOR_CUR_MASK (ZT_DTOR_CUR_CAP - 1U)
#define ZT_DTOR_TOMBSTONE ((uintptr_t)1)

ZEND_BEGIN_MODULE_GLOBALS(zendtop)
    char *ini_output;
    char *ini_output_dir;
    char *ini_trigger;
    bool ini_all_internals;
    char *ini_internals;
    char *ini_app;
    double ini_sample_rate;
    zend_long ini_min_wall_ms;
    zend_long ini_max_nodes;
    zend_long ini_max_files;
    bool ini_worker;
    bool ini_redact_sql;

    bool active;
    bool worker_armed;
    bool programmatic;
    bool redact_sql;
    bool observe_all_internals;
    zt_internal_pat_t *extra_internals;
    uint32_t extra_internal_count;
    char *output_path;
    char *output_final_path;
    char *output_dir_path;
    char *inherited_output;
    char *app_name;
    char *profile_label;
    char *req_script;
    char *req_uri;
    uint64_t request_seq;
    uint64_t rng_state;
    uint64_t min_wall_ns;
    uint32_t max_nodes;
    uint32_t max_files;
    uint64_t nodes_dropped;
    size_t session_peak_mem;

    uint64_t request_start_ns;
    uint64_t request_start_cpu_ns;
    uint64_t total_calls;
    uint64_t total_sql_ns;
    uint64_t sql_dropped;
    uint64_t total_http_ns;
    uint64_t http_dropped;
    uint64_t session_calls;
    uint64_t session_ns;
    uint64_t session_max_ns;
    uint32_t session_node;
    char *session_caller;
    size_t session_caller_len;
    char *session_file;
    size_t session_file_len;
    uint32_t session_line;
    bool collecting;
    uint64_t gc_runs;
    uint64_t gc_collected;
    uint64_t gc_ns;
    uint64_t gc_freed_bytes;
    uint64_t compile_count;
    uint64_t compile_ns;
    uint32_t gc_func_id;
    uint32_t compile_func_id;
    zend_long curlopt_url;
    bool reading_curl_info;

    zt_func_t *funcs;
    uint32_t func_count;
    uint32_t func_cap;

    zt_func_slot_t *func_map;
    uint32_t func_map_cap;
    uint32_t func_map_used;
    const zend_function *last_stable_func;
    uint32_t last_stable_func_id;

    zt_id_slot_t *id_map;
    uint32_t id_map_cap;
    uint32_t id_map_used;

    zt_handle_map_t stmt_map;
    HashTable *pg_statements;
    HashTable *pdo_tx_conns;
    zt_handle_map_t curl_map;

    zt_node_t *nodes;
    uint32_t node_count;
    uint32_t node_cap;

    zt_edge_slot_t *edge_map;
    uint32_t edge_map_cap;

    zt_stack_t *stacks;
    uint32_t stack_count;
    uint32_t stack_cap;
    zt_stack_t *current_stack;

    zt_sql_event_t *sql_events;
    uint32_t sql_count;
    uint32_t sql_cap;

    zt_http_event_t *http_events;
    uint32_t http_count;
    uint32_t http_cap;

    zt_multi_http_t *multi_http;
    uint32_t multi_http_count;
    uint32_t multi_http_cap;

    /* Worker destructor attribution state kept at tail so hot globals stay cache-aligned. */
    HashTable *dtor_first;       /* Tier 2: persistent HashTable of cross-capture weak survivors */
    zend_object *dtor_last_obj;  /* Tier 0: 1-slot LIFO cache for zero-probe short-lived churn */
    uint32_t dtor_last_handle;   /* Immutable object handle for safe live-store verification */
    zt_dtor_slot_t *dtor_cur;    /* Tier 1: C-heap open-addressed table for concurrent in-capture ctors */
    zt_dtor_call_t *dtor_calls;  /* Lazy C-heap array of observed __destruct() calls in this capture */
    uint32_t dtor_cur_count;
    uint32_t dtor_cur_used;
    zend_long dtor_capture_seq;
    uint32_t dtor_skipped;
    uint32_t dtor_count;

    HashTable *mysqli_tx_conns;
    HashTable *pg_tx_conns;
    HashTable *sqlite3_auth_conns;
    HashTable *redis_batches;
    zt_redis_event_t *redis_events;
    uint32_t redis_count;
    uint32_t redis_cap;
    uint64_t total_redis_ns;
    uint64_t redis_dropped;

    /* Worker heap & live object retention snapshot (C heap only, +0 B PHP heap). */
    size_t worker_start_mem;
    uint32_t worker_start_gc_roots;
    uint32_t worker_start_gc_runs;
    zt_obj_snap_t *worker_start_objs;
    uint32_t worker_start_obj_count;
    uint32_t worker_start_obj_live;
    bool worker_start_obj_truncated;

    /* Production low-overhead vm_interrupt line-level sampler (off when interval == 0). */
    zend_long ini_sample_interval_ms;
    bool ini_sample_only;
    bool sample_only;
    uint32_t sample_interval_ms;
    bool in_sampler;
    bool sampler_stale_interrupt;
    bool pcntl_async_enabled;
    zt_sampler_ctx_t *sampler;

    /* Automatic SQL EXPLAIN plan capture (safe, read-only, deduplicated). */
    bool ini_explain;
    bool ini_redis_streams;
    bool redis_streams_enabled;
    bool explain_enabled;
    bool in_explain;
    uint64_t explain_ns;
    uint64_t explain_cpu_ns;
    zt_sql_plan_t *sql_plans;
    uint32_t sql_plan_count;
    uint32_t sql_plan_cap;
    zt_explain_cache_t *explain_cache;
    uint32_t explain_cache_count;
    uint32_t explain_cache_cap;
    zt_pending_explain_t *pending_explains;
    uint32_t pending_explain_count;
    uint32_t pending_explain_cap;
    zt_stmt_conn_entry_t *stmt_conns;
    uint32_t stmt_conn_count;
    uint32_t stmt_conn_cap;
    uint32_t stmt_conn_cursor;
    zt_stmt_bind_entry_t *stmt_binds;
    uint32_t stmt_bind_count;
    uint32_t stmt_bind_cap;
    uint32_t stmt_bind_cursor;
    HashTable *explain_conn_ids;
    uint32_t explain_conn_seq;
    uint64_t sampler_last_ns;
    uint64_t sampler_total_samples;
    uint64_t sampler_dropped;
    zt_line_sample_t *line_samples;
    uint32_t line_sample_count;
    uint32_t *line_sample_ht;
ZEND_END_MODULE_GLOBALS(zendtop)

ZEND_DECLARE_MODULE_GLOBALS(zendtop)

#define ZTG(v) ZEND_MODULE_GLOBALS_ACCESSOR(zendtop, v)

/* ---- Fast hash & string helpers ---- */

static inline uint64_t zt_mix64(uint64_t k) {
    k ^= k >> 33;
    k *= 0xff51afd7ed558ccdULL;
    k ^= k >> 33;
    k *= 0xc4ceb9fe1a85ec53ULL;
    k ^= k >> 33;
    return k;
}

static inline uint64_t zt_fnv1a_bytes(uint64_t h, const char *data, size_t len) {
    for (size_t i = 0; i < len; i++) {
        h ^= (unsigned char)data[i];
        h *= 1099511628211ULL;
    }
    h ^= 0xffULL;
    h *= 1099511628211ULL;
    return h;
}

static inline bool zt_is_ident_char(unsigned char c) {
    return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '_';
}

static inline bool zt_is_hex_digit(unsigned char c) {
    return (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F');
}

/* Strip SQL comments and replace string/hex/numeric literals with ? at capture time. */
static char *zt_redact_sql_ex(const char *src, size_t len, const char *driver, bool preserve_double_quotes, size_t *out_len) {
    bool pgsql = strcmp(driver, "pgsql") == 0;
    bool sqlite = strcmp(driver, "sqlite") == 0;
    char *dst = (char *)malloc(len + 1);
    if (!dst) {
        *out_len = 0;
        return NULL;
    }
    size_t i = 0;
    size_t o = 0;
    while (i < len) {
        unsigned char c = (unsigned char)src[i];
        /* MySQL and SQLite can interpret double quotes as strings; callers can
         * preserve them for internal query-shape hashing without changing redaction. */
        if ((preserve_double_quotes && c == '"') || c == '`' || (sqlite && c == '[')) {
            char q = c == '[' ? ']' : (char)c;
            dst[o++] = src[i++];
            while (i < len) {
                dst[o++] = src[i];
                if (src[i] == q) {
                    i++;
                    if (i < len && src[i] == q) {
                        dst[o++] = src[i++];
                        continue;
                    }
                    break;
                }
                i++;
            }
            continue;
        }
        /* PostgreSQL nests block comments. Strip executable comments too. */
        if (c == '/' && i + 1 < len && src[i + 1] == '*') {
            i += 2;
            size_t depth = 1;
            while (depth && i < len) {
                if (i + 1 < len && src[i] == '*' && src[i + 1] == '/') {
                    depth--;
                    i += 2;
                } else if (pgsql && i + 1 < len && src[i] == '/' && src[i + 1] == '*') {
                    depth++;
                    i += 2;
                } else {
                    i++;
                }
            }
            dst[o++] = ' ';
            continue;
        }
        if ((c == '-' && i + 1 < len && src[i + 1] == '-')
            || (c == '#' && !pgsql && !sqlite)) {
            i++;
            while (i < len && src[i] != '\n' && src[i] != '\r') {
                i++;
            }
            dst[o++] = ' ';
            continue;
        }
        /* Typed string literal prefix: E'...', N'...', X'...', B'...'. */
        bool escape_string = false;
        if ((c == 'e' || c == 'E' || c == 'n' || c == 'N' || c == 'x' || c == 'X' || c == 'b' || c == 'B')
            && i + 1 < len && src[i + 1] == '\''
            && (i == 0 || !zt_is_ident_char((unsigned char)src[i - 1]))
        ) {
            escape_string = pgsql && (c == 'e' || c == 'E');
            i++;
            c = '\'';
        }
        if (c == '\'' || c == '"') {
            i++;
            while (i < len) {
                if (!sqlite && src[i] == '\\' && i + 1 < len) {
                    /* Without the connection's escape mode the quote could
                     * end the literal. Avoid exposing the following value. */
                    if (!escape_string && src[i + 1] == (char)c) {
                        i = len;
                        break;
                    }
                    i += 2;
                    continue;
                }
                if (src[i] == (char)c) {
                    i++;
                    if (i < len && src[i] == (char)c) {
                        i++;
                        continue;
                    }
                    break;
                }
                i++;
            }
            dst[o++] = '?';
            continue;
        }
        /* PostgreSQL dollar-quoted string literal: $$...$$ or $tag$...$tag$. */
        if (c == '$' && (i == 0 || !zt_is_ident_char((unsigned char)src[i - 1]))) {
            size_t j = i + 1;
            if (j < len && (src[j] == '$' || ((unsigned char)src[j] >= 'a' && (unsigned char)src[j] <= 'z')
                || ((unsigned char)src[j] >= 'A' && (unsigned char)src[j] <= 'Z') || src[j] == '_')) {
                while (j < len && zt_is_ident_char((unsigned char)src[j])) {
                    j++;
                }
                if (j < len && src[j] == '$') {
                    size_t tag_len = j - i + 1;
                    size_t k = j + 1;
                    bool closed = false;
                    while (k + tag_len <= len) {
                        if (memcmp(src + k, src + i, tag_len) == 0) {
                            i = k + tag_len;
                            closed = true;
                            break;
                        }
                        k++;
                    }
                    if (!closed) {
                        i = len;
                    }
                    dst[o++] = '?';
                    continue;
                }
            }
        }
        /* Hex, binary and octal literals can include digit separators. */
        if (c == '0' && i + 2 < len && strchr("xXbBoO", src[i + 1])
            && (zt_is_hex_digit((unsigned char)src[i + 2]) || src[i + 2] == '_')
            && (i == 0 || !zt_is_ident_char((unsigned char)src[i - 1]))
        ) {
            i += 2;
            while (i < len && (zt_is_hex_digit((unsigned char)src[i]) || src[i] == '_')) {
                i++;
            }
            dst[o++] = '?';
            continue;
        }
        /* Standalone numeric literal (skip $1 / ?1 / :1 / identifiers). */
        if (c >= '0' && c <= '9'
            && (i == 0 || (!zt_is_ident_char((unsigned char)src[i - 1])
                && src[i - 1] != '$' && src[i - 1] != '?' && src[i - 1] != ':' && src[i - 1] != '@'))
        ) {
            i++;
            while (i < len && ((src[i] >= '0' && src[i] <= '9') || src[i] == '_')) {
                i++;
            }
            if (i + 1 < len && src[i] == '.' && src[i + 1] >= '0' && src[i + 1] <= '9') {
                i += 2;
                while (i < len && ((src[i] >= '0' && src[i] <= '9') || src[i] == '_')) {
                    i++;
                }
            }
            if (i < len && (src[i] == 'e' || src[i] == 'E')) {
                size_t e = i + 1;
                if (e < len && (src[e] == '+' || src[e] == '-')) {
                    e++;
                }
                if (e < len && src[e] >= '0' && src[e] <= '9') {
                    i = e + 1;
                    while (i < len && ((src[i] >= '0' && src[i] <= '9') || src[i] == '_')) {
                        i++;
                    }
                }
            }
            dst[o++] = '?';
            continue;
        }
        dst[o++] = src[i++];
    }
    dst[o] = '\0';
    *out_len = o;
    return dst;
}

static char *zt_redact_sql(const char *src, size_t len, const char *driver, size_t *out_len) {
    return zt_redact_sql_ex(src, len, driver, strcmp(driver, "pgsql") == 0, out_len);
}

static char *zt_memdup_z(const char *src, size_t len) {
    char *dst = (char *)malloc(len + 1);
    if (!dst) return NULL;
    if (len > 0 && src) {
        memcpy(dst, src, len);
    }
    dst[len] = '\0';
    return dst;
}

static inline bool zt_has_stable_ptr(const zend_function *func) {
    /* Persistent internals and named user functions/methods stay alive until RSHUTDOWN;
     * closures, trampolines, eval(), and include/require op_arrays can be freed and reused. */
    if (func->type == ZEND_INTERNAL_FUNCTION) {
        return !(func->common.fn_flags & (ZEND_ACC_CALL_VIA_TRAMPOLINE | ZEND_ACC_CLOSURE));
    }
    return func->type == ZEND_USER_FUNCTION
        && func->common.function_name != NULL
        && !(func->common.fn_flags & (ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE));
}

static inline uintptr_t zt_closure_disc(const zend_function *func) {
    if (ZEND_USER_CODE(func->type)
        && (func->common.fn_flags & ZEND_ACC_CLOSURE)
        && !(func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE)
    ) {
        return (uintptr_t)func->op_array.opcodes;
    }
    return 0;
}

static inline const zend_string *zt_func_filename_zs(const zend_function *func) {
    return ZEND_USER_CODE(func->type) ? func->op_array.filename : NULL;
}

static inline const zend_string *zt_func_scope_zs(const zend_function *func) {
    return (func->common.scope && func->common.scope->name) ? func->common.scope->name : NULL;
}

static inline bool zt_zs_equals_buf(
    const zend_string *zs,
    const zend_string *cached_interned,
    const char *buf,
    size_t buf_len,
    bool has_buf
) {
    if (!zs) {
        return !has_buf;
    }
    if (!has_buf) {
        return false;
    }
    if (cached_interned && zs == cached_interned) {
        return true;
    }
    return ZSTR_LEN(zs) == buf_len && (buf_len == 0 || memcmp(ZSTR_VAL(zs), buf, buf_len) == 0);
}

static inline bool zt_func_matches(
    const zend_function *func,
    const zt_func_t *f,
    const zt_func_slot_t *slot
) {
    bool is_int = (func->type == ZEND_INTERNAL_FUNCTION);
    if (f->is_internal != is_int) {
        return false;
    }
    if (!is_int) {
        if (f->line != func->op_array.line_start
            || f->line_end != func->op_array.line_end
            || f->op_count != func->op_array.last
            || f->closure_opcodes != zt_closure_disc(func)
        ) {
            return false;
        }
        const zend_string *file_zs = func->op_array.filename;
        if (file_zs) {
            if (!zt_zs_equals_buf(file_zs, slot ? slot->cached_file : NULL, f->file, f->file_len, true)) {
                return false;
            }
        } else if (f->file_len != 0) {
            return false;
        }
    }

    const zend_string *fn_zs = func->common.function_name;
    if (!zt_zs_equals_buf(fn_zs, slot ? slot->cached_func : NULL, f->raw_func, f->raw_func_len, f->raw_func != NULL)) {
        return false;
    }

    const zend_string *sc_zs = zt_func_scope_zs(func);
    if (!zt_zs_equals_buf(sc_zs, slot ? slot->cached_scope : NULL, f->raw_scope, f->raw_scope_len, f->raw_scope != NULL)) {
        return false;
    }

    return true;
}

static uint64_t zt_compute_func_hash(const zend_function *func) {
    uint64_t h = 14695981039346656037ULL;
    bool is_int = (func->type == ZEND_INTERNAL_FUNCTION);
    h ^= is_int ? 1ULL : 2ULL;
    h *= 1099511628211ULL;

    if (!is_int) {
        h ^= ((uint64_t)func->op_array.line_start << 32) | (uint64_t)func->op_array.line_end;
        h *= 1099511628211ULL;
        h ^= (uint64_t)func->op_array.last;
        h *= 1099511628211ULL;
        uintptr_t cdisc = zt_closure_disc(func);
        if (cdisc) {
            h ^= (uint64_t)cdisc;
            h *= 1099511628211ULL;
        }
        if (func->op_array.filename) {
            h = zt_fnv1a_bytes(h, ZSTR_VAL(func->op_array.filename), ZSTR_LEN(func->op_array.filename));
        } else {
            h = zt_fnv1a_bytes(h, "", 0);
        }
    }

    if (func->common.function_name) {
        h ^= 0x55ULL;
        h *= 1099511628211ULL;
        h = zt_fnv1a_bytes(h, ZSTR_VAL(func->common.function_name), ZSTR_LEN(func->common.function_name));
    } else {
        h ^= 0xaaULL;
        h *= 1099511628211ULL;
    }

    const zend_string *sc_zs = zt_func_scope_zs(func);
    if (sc_zs) {
        h ^= 0x33ULL;
        h *= 1099511628211ULL;
        h = zt_fnv1a_bytes(h, ZSTR_VAL(sc_zs), ZSTR_LEN(sc_zs));
    } else {
        h ^= 0xccULL;
        h *= 1099511628211ULL;
    }

    return zt_mix64(h);
}

static void zt_func_slot_fill(zt_func_slot_t *slot, const zend_function *func, uint32_t func_id) {
    slot->used = true;
    slot->func_ptr = (uintptr_t)func;
    slot->func_id = func_id;
    slot->is_stable_ptr = zt_has_stable_ptr(func);

    if (slot->is_stable_ptr) {
        slot->cached_file = NULL;
        slot->cached_scope = NULL;
        slot->cached_func = NULL;
        return;
    }

    const zend_string *file_zs = zt_func_filename_zs(func);
    const zend_string *sc_zs = zt_func_scope_zs(func);
    const zend_string *fn_zs = func->common.function_name;

    slot->cached_file = (file_zs && ZSTR_IS_INTERNED(file_zs)) ? file_zs : NULL;
    slot->cached_scope = (sc_zs && ZSTR_IS_INTERNED(sc_zs)) ? sc_zs : NULL;
    slot->cached_func = (fn_zs && ZSTR_IS_INTERNED(fn_zs)) ? fn_zs : NULL;
}

static void zt_func_map_grow(void) {
    uint32_t new_cap = ZTG(func_map_cap) ? ZTG(func_map_cap) * 2 : 1024;
    zt_func_slot_t *new_map = (zt_func_slot_t *)calloc(new_cap, sizeof(zt_func_slot_t));
    if (!new_map) return;

    uint32_t mask = new_cap - 1;
    for (uint32_t i = 0; i < ZTG(func_map_cap); i++) {
        if (ZTG(func_map)[i].used) {
            uint32_t idx = (uint32_t)(zt_mix64((uint64_t)ZTG(func_map)[i].func_ptr) & mask);
            while (new_map[idx].used) {
                idx = (idx + 1) & mask;
            }
            new_map[idx] = ZTG(func_map)[i];
        }
    }
    free(ZTG(func_map));
    ZTG(func_map) = new_map;
    ZTG(func_map_cap) = new_cap;
}

static inline bool zt_func_map_lookup(const zend_function *func, uint32_t *out_id) {
    if (EXPECTED(ZTG(last_stable_func) == func)) {
        *out_id = ZTG(last_stable_func_id);
        return true;
    }
    if (UNEXPECTED(!ZTG(func_map_cap))) return false;
    uintptr_t ptr = (uintptr_t)func;
    uint32_t mask = ZTG(func_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)ptr) & mask);
    zt_func_slot_t *map = ZTG(func_map);
    while (map[idx].used) {
        if (map[idx].func_ptr == ptr) {
            zt_func_slot_t *slot = &map[idx];
            if (EXPECTED(slot->is_stable_ptr && zt_has_stable_ptr(func))) {
                ZTG(last_stable_func) = func;
                ZTG(last_stable_func_id) = slot->func_id;
                *out_id = slot->func_id;
                return true;
            }
            if (zt_func_matches(func, &ZTG(funcs)[slot->func_id], slot)) {
                *out_id = slot->func_id;
                return true;
            }
            return false;
        }
        idx = (idx + 1) & mask;
    }
    return false;
}

static void zt_func_map_put(const zend_function *func, uint32_t func_id) {
    if ((ZTG(func_map_used) + 1) * 2 >= ZTG(func_map_cap)) {
        zt_func_map_grow();
    }
    if (!ZTG(func_map_cap)) return;
    uintptr_t ptr = (uintptr_t)func;
    uint32_t mask = ZTG(func_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)ptr) & mask);
    while (ZTG(func_map)[idx].used) {
        if (ZTG(func_map)[idx].func_ptr == ptr) {
            zt_func_slot_fill(&ZTG(func_map)[idx], func, func_id);
            return;
        }
        idx = (idx + 1) & mask;
    }
    zt_func_slot_fill(&ZTG(func_map)[idx], func, func_id);
    ZTG(func_map_used)++;
}

static void zt_id_map_grow(void) {
    uint32_t new_cap = ZTG(id_map_cap) ? ZTG(id_map_cap) * 2 : 1024;
    zt_id_slot_t *new_map = (zt_id_slot_t *)calloc(new_cap, sizeof(zt_id_slot_t));
    if (!new_map) return;

    uint32_t mask = new_cap - 1;
    for (uint32_t i = 0; i < ZTG(id_map_cap); i++) {
        if (ZTG(id_map)[i].used) {
            uint32_t idx = (uint32_t)(ZTG(id_map)[i].hash & mask);
            while (new_map[idx].used) {
                idx = (idx + 1) & mask;
            }
            new_map[idx] = ZTG(id_map)[i];
        }
    }
    free(ZTG(id_map));
    ZTG(id_map) = new_map;
    ZTG(id_map_cap) = new_cap;
}

static bool zt_id_map_get(const zend_function *func, uint64_t hash, uint32_t *out_id) {
    if (!ZTG(id_map_cap)) return false;
    uint32_t mask = ZTG(id_map_cap) - 1;
    uint32_t idx = (uint32_t)(hash & mask);
    while (ZTG(id_map)[idx].used) {
        if (ZTG(id_map)[idx].hash == hash) {
            uint32_t fid = ZTG(id_map)[idx].func_id;
            if (zt_func_matches(func, &ZTG(funcs)[fid], NULL)) {
                *out_id = fid;
                return true;
            }
        }
        idx = (idx + 1) & mask;
    }
    return false;
}

static void zt_id_map_put(uint64_t hash, uint32_t func_id) {
    if ((ZTG(id_map_used) + 1) * 2 >= ZTG(id_map_cap)) {
        zt_id_map_grow();
    }
    if (!ZTG(id_map_cap)) return;
    uint32_t mask = ZTG(id_map_cap) - 1;
    uint32_t idx = (uint32_t)(hash & mask);
    while (ZTG(id_map)[idx].used) {
        idx = (idx + 1) & mask;
    }
    ZTG(id_map)[idx].used = true;
    ZTG(id_map)[idx].hash = hash;
    ZTG(id_map)[idx].func_id = func_id;
    ZTG(id_map_used)++;
}

/* ---- Generic handle -> string map (prepared SQL statements & cURL URLs) ---- */

static void zt_handle_map_rehash(zt_handle_map_t *map, uint32_t new_cap) {
    zt_handle_slot_t *new_slots = (zt_handle_slot_t *)calloc(new_cap, sizeof(zt_handle_slot_t));
    if (!new_slots) return;

    uint32_t mask = new_cap - 1;
    uint32_t live = 0;
    for (uint32_t i = 0; i < map->cap; i++) {
        if (map->slots[i].state == 1) {
            uint32_t idx = (uint32_t)(zt_mix64((uint64_t)map->slots[i].handle) & mask);
            while (new_slots[idx].state == 1) {
                idx = (idx + 1) & mask;
            }
            new_slots[idx] = map->slots[i];
            live++;
        }
    }
    free(map->slots);
    map->slots = new_slots;
    map->cap = new_cap;
    map->used = live;
}

static void zt_handle_map_put(zt_handle_map_t *map, uint32_t handle, const char *val, size_t val_len, size_t max_len) {
    if (val_len > max_len) {
        val_len = max_len;
    }
    if ((map->used + 1) * 2 >= map->cap) {
        uint32_t next_cap = map->cap ? map->cap * 2 : 64;
        zt_handle_map_rehash(map, next_cap);
    }
    if (!map->cap) return;

    char *copy = zt_memdup_z(val, val_len);
    if (!copy) return;

    uint32_t mask = map->cap - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)handle) & mask);
    int32_t first_tomb = -1;
    while (map->slots[idx].state != 0) {
        if (map->slots[idx].state == 1 && map->slots[idx].handle == handle) {
            free(map->slots[idx].val);
            map->slots[idx].val = copy;
            map->slots[idx].val_len = val_len;
            return;
        }
        if (map->slots[idx].state == 2 && first_tomb < 0) {
            first_tomb = (int32_t)idx;
        }
        idx = (idx + 1) & mask;
    }
    uint32_t dst = (first_tomb >= 0) ? (uint32_t)first_tomb : idx;
    if (map->slots[dst].state == 0) {
        map->used++;
    }
    map->slots[dst].state = 1;
    map->slots[dst].handle = handle;
    map->slots[dst].val = copy;
    map->slots[dst].val_len = val_len;
}

static bool zt_handle_map_get(const zt_handle_map_t *map, uint32_t handle, const char **out_val, size_t *out_len) {
    if (!map->cap) return false;
    uint32_t mask = map->cap - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)handle) & mask);
    while (map->slots[idx].state != 0) {
        if (map->slots[idx].state == 1 && map->slots[idx].handle == handle) {
            *out_val = map->slots[idx].val;
            *out_len = map->slots[idx].val_len;
            return true;
        }
        idx = (idx + 1) & mask;
    }
    return false;
}

static void zt_handle_map_del(zt_handle_map_t *map, uint32_t handle) {
    if (!map->cap) return;
    uint32_t mask = map->cap - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)handle) & mask);
    while (map->slots[idx].state != 0) {
        if (map->slots[idx].state == 1 && map->slots[idx].handle == handle) {
            free(map->slots[idx].val);
            map->slots[idx].val = NULL;
            map->slots[idx].val_len = 0;
            map->slots[idx].state = 2;
            return;
        }
        idx = (idx + 1) & mask;
    }
}

static void zt_handle_map_free(zt_handle_map_t *map) {
    for (uint32_t i = 0; i < map->cap; i++) {
        if (map->slots[i].state == 1) {
            free(map->slots[i].val);
        }
    }
    free(map->slots);
    map->slots = NULL;
    map->cap = 0;
    map->used = 0;
}

/* Drop metadata for handles released by the job without an explicit close. */
static void zt_handle_map_prune(zt_handle_map_t *map) {
    uint32_t live = 0;
    for (uint32_t i = 0; i < map->cap; i++) {
        zt_handle_slot_t *slot = &map->slots[i];
        if (slot->state != 1) continue;
        if (slot->handle >= EG(objects_store).top || !IS_OBJ_VALID(EG(objects_store).object_buckets[slot->handle])) {
            zt_handle_map_del(map, slot->handle);
        } else {
            live++;
        }
    }
    if (!live) {
        zt_handle_map_free(map);
    }
}

static void zt_edge_map_grow(void) {
    uint32_t new_cap = ZTG(edge_map_cap) ? ZTG(edge_map_cap) * 2 : 2048;
    zt_edge_slot_t *new_map = (zt_edge_slot_t *)calloc(new_cap, sizeof(zt_edge_slot_t));
    if (!new_map) return;

    uint32_t mask = new_cap - 1;
    for (uint32_t i = 0; i < ZTG(edge_map_cap); i++) {
        if (ZTG(edge_map)[i].used) {
            uint32_t idx = (uint32_t)(zt_mix64(ZTG(edge_map)[i].key) & mask);
            while (new_map[idx].used) {
                idx = (idx + 1) & mask;
            }
            new_map[idx] = ZTG(edge_map)[i];
        }
    }
    free(ZTG(edge_map));
    ZTG(edge_map) = new_map;
    ZTG(edge_map_cap) = new_cap;
}

static uint32_t zt_trie_get_or_create(int32_t parent_id, uint32_t func_id) {
    uint64_t key = ((uint64_t)(uint32_t)(parent_id + 1) << 32) | (uint64_t)func_id;

    if (ZTG(edge_map_cap)) {
        uint32_t mask = ZTG(edge_map_cap) - 1;
        uint32_t idx = (uint32_t)(zt_mix64(key) & mask);
        while (ZTG(edge_map)[idx].used) {
            if (ZTG(edge_map)[idx].key == key) {
                return ZTG(edge_map)[idx].node_id;
            }
            idx = (idx + 1) & mask;
        }
    }

    if (ZTG(max_nodes) > 0 && ZTG(node_count) >= ZTG(max_nodes)) {
        ZTG(nodes_dropped)++;
        return UINT32_MAX;
    }

    if (ZTG(node_count) >= ZTG(node_cap)) {
        uint32_t new_cap = ZTG(node_cap) ? ZTG(node_cap) * 2 : 1024;
        zt_node_t *next = (zt_node_t *)realloc(ZTG(nodes), new_cap * sizeof(zt_node_t));
        if (!next) return UINT32_MAX;
        ZTG(nodes) = next;
        ZTG(node_cap) = new_cap;
    }

    uint32_t nid = ZTG(node_count)++;
    zt_node_t *node = &ZTG(nodes)[nid];
    memset(node, 0, sizeof(zt_node_t));
    node->id = nid;
    node->parent_id = parent_id;
    node->func_id = func_id;
    /* Recursion belongs to this call path. Another fiber can be in the same function. */
    for (int32_t i = parent_id; i >= 0; i = ZTG(nodes)[i].parent_id) {
        if (ZTG(nodes)[i].func_id == func_id) {
            node->recursive = true;
            break;
        }
    }

    if (ZTG(node_count) * 2 >= ZTG(edge_map_cap)) {
        zt_edge_map_grow();
    }
    if (ZTG(edge_map_cap)) {
        uint32_t mask = ZTG(edge_map_cap) - 1;
        uint32_t idx = (uint32_t)(zt_mix64(key) & mask);
        while (ZTG(edge_map)[idx].used) {
            idx = (idx + 1) & mask;
        }
        ZTG(edge_map)[idx].used = true;
        ZTG(edge_map)[idx].key = key;
        ZTG(edge_map)[idx].node_id = nid;
    }

    return nid;
}

/* ---- Stack management per fiber ---- */

static zt_stack_t *zt_find_or_create_stack(zend_fiber_context *fiber) {
    int32_t reuse_idx = -1;
    for (uint32_t i = 0; i < ZTG(stack_count); i++) {
        if (ZTG(stacks)[i].fiber == fiber) {
            return &ZTG(stacks)[i];
        }
        if (reuse_idx < 0 && ZTG(stacks)[i].fiber == (zend_fiber_context *)(uintptr_t)1) {
            reuse_idx = (int32_t)i;
        }
    }
    zt_frame_t *frames = (zt_frame_t *)malloc(64 * sizeof(zt_frame_t));
    if (!frames) {
        return NULL;
    }
    zt_stack_t *st;
    if (reuse_idx >= 0) {
        st = &ZTG(stacks)[reuse_idx];
    } else {
        if (ZTG(stack_count) >= ZTG(stack_cap)) {
            uint32_t new_cap = ZTG(stack_cap) ? ZTG(stack_cap) * 2 : 8;
            zt_stack_t *next = (zt_stack_t *)realloc(ZTG(stacks), new_cap * sizeof(zt_stack_t));
            if (!next) {
                free(frames);
                return NULL;
            }
            ZTG(stacks) = next;
            ZTG(stack_cap) = new_cap;
        }
        st = &ZTG(stacks)[ZTG(stack_count)++];
    }
    st->fiber = fiber;
    st->paused_ns = 0;
    st->pause_start_ns = 0;
    st->capacity = 64;
    st->depth = 0;
    st->active_dtor_call = 0;
    st->dtor_depth = 0;
    st->dtor_cap = 0;
    st->dtor_stack = NULL;
    st->frames = frames;
    return st;
}

static inline zt_frame_t *zt_stack_push(zt_stack_t *st) {
    if (UNEXPECTED(st->depth >= st->capacity)) {
        uint32_t new_cap = st->capacity ? st->capacity * 2 : 64;
        zt_frame_t *next = (zt_frame_t *)realloc(st->frames, new_cap * sizeof(zt_frame_t));
        if (!next) return NULL;
        st->frames = next;
        st->capacity = new_cap;
    }
    return &st->frames[st->depth++];
}

/* ---- Function metadata helpers ---- */

static void zt_free_extra_internals(void) {
    for (uint32_t i = 0; i < ZTG(extra_internal_count); i++) {
        free(ZTG(extra_internals)[i].raw);
        free(ZTG(extra_internals)[i].scope);
        free(ZTG(extra_internals)[i].name);
    }
    free(ZTG(extra_internals));
    ZTG(extra_internals) = NULL;
    ZTG(extra_internal_count) = 0;
}

static void zt_parse_extra_internals(const char *spec) {
    zt_free_extra_internals();
    if (!spec || spec[0] == '\0') {
        return;
    }

    uint32_t cap = 8;
    zt_internal_pat_t *list = (zt_internal_pat_t *)calloc(cap, sizeof(zt_internal_pat_t));
    if (!list) {
        return;
    }
    uint32_t count = 0;

    const char *p = spec;
    while (*p != '\0') {
        while (*p == ',' || *p == ' ' || *p == '\t' || *p == '\r' || *p == '\n') {
            p++;
        }
        if (*p == '\0') {
            break;
        }
        const char *start = p;
        while (*p != '\0' && *p != ',') {
            p++;
        }
        const char *end = p;
        while (end > start && (end[-1] == ' ' || end[-1] == '\t' || end[-1] == '\r' || end[-1] == '\n')) {
            end--;
        }
        size_t len = (size_t)(end - start);
        if (len == 0) {
            continue;
        }
        if (start[0] == '\\' && len > 1) {
            start++;
            len--;
        }

        if (count >= cap) {
            uint32_t next_cap = cap * 2;
            zt_internal_pat_t *next = (zt_internal_pat_t *)realloc(list, next_cap * sizeof(zt_internal_pat_t));
            if (!next) {
                break;
            }
            list = next;
            cap = next_cap;
        }

        zt_internal_pat_t *pat = &list[count];
        memset(pat, 0, sizeof(zt_internal_pat_t));
        pat->raw = zt_memdup_z(start, len);
        pat->raw_len = len;
        if (!pat->raw) {
            break;
        }

        const char *sep = NULL;
        for (size_t i = 0; i + 1 < len; i++) {
            if (start[i] == ':' && start[i + 1] == ':') {
                sep = start + i;
                break;
            }
        }
        const char *name_start = start;
        size_t name_len = len;
        if (sep) {
            size_t sc_len = (size_t)(sep - start);
            pat->scope = zt_memdup_z(start, sc_len);
            pat->scope_len = sc_len;
            name_start = sep + 2;
            name_len = len - sc_len - 2;
        }
        if (name_len > 0 && name_start[name_len - 1] == '*') {
            pat->is_prefix = true;
            name_len--;
        }
        pat->name = zt_memdup_z(name_start, name_len);
        pat->name_len = name_len;
        if (!pat->name || (sep && !pat->scope)) {
            free(pat->raw);
            free(pat->scope);
            free(pat->name);
            break;
        }
        count++;
    }

    if (count == 0) {
        free(list);
        return;
    }
    ZTG(extra_internals) = list;
    ZTG(extra_internal_count) = count;
}

static bool zt_matches_extra_internal(const zend_function *func) {
    if (ZTG(extra_internal_count) == 0 || !func->common.function_name) {
        return false;
    }
    const char *fn = ZSTR_VAL(func->common.function_name);
    size_t fn_len = ZSTR_LEN(func->common.function_name);
    const zend_string *sc_zs = zt_func_scope_zs(func);
    const char *sc = sc_zs ? ZSTR_VAL(sc_zs) : NULL;
    size_t sc_len = sc_zs ? ZSTR_LEN(sc_zs) : 0;

    for (uint32_t i = 0; i < ZTG(extra_internal_count); i++) {
        const zt_internal_pat_t *pat = &ZTG(extra_internals)[i];
        if (pat->scope) {
            if (!sc || sc_len != pat->scope_len || strncasecmp(sc, pat->scope, sc_len) != 0) {
                continue;
            }
        } else if (sc) {
            continue;
        }
        if (pat->is_prefix) {
            if (pat->name_len == 0 || (fn_len >= pat->name_len && strncasecmp(fn, pat->name, pat->name_len) == 0)) {
                return true;
            }
        } else if (fn_len == pat->name_len && strncasecmp(fn, pat->name, fn_len) == 0) {
            return true;
        }
    }
    return false;
}

static zt_sql_kind zt_classify_sql_func(zend_function *func) {
    if (func->type != ZEND_INTERNAL_FUNCTION || !func->common.function_name) {
        return ZT_SQL_NONE;
    }
    const char *fn = ZSTR_VAL(func->common.function_name);

    if (!func->common.scope) {
        if (strcasecmp(fn, "mysqli_query") == 0
            || strcasecmp(fn, "mysqli_real_query") == 0
            || strcasecmp(fn, "mysqli_execute_query") == 0
            || strcasecmp(fn, "mysqli_multi_query") == 0
        ) {
            return ZT_SQL_MYSQLI_FUNC;
        }
        if (strcasecmp(fn, "mysqli_prepare") == 0) {
            return ZT_SQL_MYSQLI_PREPARE_FUNC;
        }
        if (strcasecmp(fn, "mysqli_stmt_prepare") == 0) {
            return ZT_SQL_MYSQLI_STMT_PREP_FUNC;
        }
        if (strcasecmp(fn, "mysqli_stmt_execute") == 0) {
            return ZT_SQL_MYSQLI_STMT_EXEC_FUNC;
        }
        if (strcasecmp(fn, "mysqli_stmt_close") == 0) {
            return ZT_SQL_MYSQLI_STMT_CLOSE_FUNC;
        }
        if (strcasecmp(fn, "pg_query") == 0
            || strcasecmp(fn, "pg_query_params") == 0
        ) {
            return ZT_SQL_PG_FUNC;
        }
        if (strcasecmp(fn, "pg_prepare") == 0) return ZT_SQL_PG_PREPARE;
        if (strcasecmp(fn, "pg_send_prepare") == 0) return ZT_SQL_PG_SEND_PREPARE;
        if (strcasecmp(fn, "pg_execute") == 0) return ZT_SQL_PG_EXECUTE;
        if (strcasecmp(fn, "pg_send_query") == 0
            || strcasecmp(fn, "pg_send_query_params") == 0) return ZT_SQL_PG_SEND_QUERY;
        if (strcasecmp(fn, "pg_send_execute") == 0) return ZT_SQL_PG_SEND_EXECUTE;
        if (strcasecmp(fn, "pg_close") == 0
            || strcasecmp(fn, "pg_connection_reset") == 0) return ZT_SQL_PG_RESET;
        return ZT_SQL_NONE;
    }

    const char *cls = ZSTR_VAL(func->common.scope->name);
    if (strcasecmp(cls, "PDO") == 0) {
        if (strcasecmp(fn, "query") == 0) return ZT_SQL_PDO_QUERY;
        if (strcasecmp(fn, "exec") == 0) return ZT_SQL_PDO_EXEC;
    } else if (strcasecmp(cls, "PDOStatement") == 0) {
        if (strcasecmp(fn, "execute") == 0) return ZT_SQL_STMT_EXEC;
    } else if (strcasecmp(cls, "mysqli") == 0) {
        if (strcasecmp(fn, "query") == 0
            || strcasecmp(fn, "real_query") == 0
            || strcasecmp(fn, "execute_query") == 0
            || strcasecmp(fn, "multi_query") == 0
        ) {
            return ZT_SQL_MYSQLI_METHOD;
        }
        if (strcasecmp(fn, "prepare") == 0) {
            return ZT_SQL_MYSQLI_PREPARE_METHOD;
        }
    } else if (strcasecmp(cls, "mysqli_stmt") == 0) {
        if (strcasecmp(fn, "__construct") == 0) return ZT_SQL_MYSQLI_STMT_CTOR;
        if (strcasecmp(fn, "prepare") == 0) return ZT_SQL_MYSQLI_STMT_PREP_METHOD;
        if (strcasecmp(fn, "execute") == 0) return ZT_SQL_MYSQLI_STMT_EXEC_METHOD;
        if (strcasecmp(fn, "close") == 0) return ZT_SQL_MYSQLI_STMT_CLOSE_METHOD;
    } else if (strcasecmp(cls, "SQLite3") == 0) {
        if (strcasecmp(fn, "query") == 0
            || strcasecmp(fn, "exec") == 0
            || strcasecmp(fn, "querySingle") == 0
        ) {
            return ZT_SQL_MYSQLI_METHOD;
        }
        if (strcasecmp(fn, "prepare") == 0) {
            return ZT_SQL_MYSQLI_PREPARE_METHOD;
        }
    } else if (strcasecmp(cls, "SQLite3Stmt") == 0) {
        if (strcasecmp(fn, "execute") == 0) return ZT_SQL_MYSQLI_STMT_EXEC_METHOD;
        if (strcasecmp(fn, "close") == 0) return ZT_SQL_MYSQLI_STMT_CLOSE_METHOD;
    }
    return ZT_SQL_NONE;
}

static zt_http_kind zt_classify_http_func(zend_function *func) {
    if (func->type != ZEND_INTERNAL_FUNCTION || func->common.scope || !func->common.function_name) {
        return ZT_HTTP_NONE;
    }
    const char *fn = ZSTR_VAL(func->common.function_name);
    if (strcmp(fn, "curl_exec") == 0) return ZT_HTTP_CURL_EXEC;
    if (strcmp(fn, "curl_init") == 0) return ZT_HTTP_CURL_INIT;
    if (strcmp(fn, "curl_setopt") == 0) return ZT_HTTP_CURL_SETOPT;
    if (strcmp(fn, "curl_setopt_array") == 0) return ZT_HTTP_CURL_SETOPT_ARRAY;
    if (strcmp(fn, "curl_reset") == 0) return ZT_HTTP_CURL_RESET;
    if (strcmp(fn, "curl_copy_handle") == 0) return ZT_HTTP_CURL_COPY;
    if (strcmp(fn, "curl_multi_init") == 0) return ZT_HTTP_CURL_MULTI_INIT;
    if (strcmp(fn, "curl_multi_add_handle") == 0) return ZT_HTTP_CURL_MULTI_ADD;
    if (strcmp(fn, "curl_multi_exec") == 0) return ZT_HTTP_CURL_MULTI_EXEC;
    if (strcmp(fn, "curl_multi_info_read") == 0) return ZT_HTTP_CURL_MULTI_INFO_READ;
    if (strcmp(fn, "curl_multi_remove_handle") == 0) return ZT_HTTP_CURL_MULTI_REMOVE;
    if (strcmp(fn, "curl_multi_close") == 0) return ZT_HTTP_CURL_MULTI_CLOSE;
    if (strcmp(fn, "file_get_contents") == 0) return ZT_HTTP_FGC;
    if (strcmp(fn, "fopen") == 0
        || strcmp(fn, "readfile") == 0
        || strcmp(fn, "file") == 0
        || strcmp(fn, "copy") == 0
        || strcmp(fn, "get_headers") == 0
    ) {
        return ZT_HTTP_STREAM;
    }
    return ZT_HTTP_NONE;
}

static zt_tx_kind zt_classify_tx_func(zend_function *func) {
    if (func->type != ZEND_INTERNAL_FUNCTION || !func->common.function_name) {
        return ZT_TX_NONE;
    }
    const char *fn = ZSTR_VAL(func->common.function_name);
    if (!func->common.scope) {
        if (strcasecmp(fn, "mysqli_begin_transaction") == 0) return ZT_TX_MYSQLI_BEGIN_FUNC;
        if (strcasecmp(fn, "mysqli_commit") == 0
            || strcasecmp(fn, "mysqli_rollback") == 0
            || strcasecmp(fn, "mysqli_close") == 0) {
            return ZT_TX_MYSQLI_END_FUNC;
        }
        if (strcasecmp(fn, "mysqli_autocommit") == 0) return ZT_TX_MYSQLI_AUTOCOMMIT_FUNC;
        return ZT_TX_NONE;
    }
    const char *cls = ZSTR_VAL(func->common.scope->name);
    if (strcasecmp(cls, "PDO") == 0) {
        if (strcasecmp(fn, "beginTransaction") == 0) return ZT_TX_PDO_BEGIN;
        if (strcasecmp(fn, "commit") == 0) return ZT_TX_PDO_COMMIT;
        if (strcasecmp(fn, "rollBack") == 0) return ZT_TX_PDO_ROLLBACK;
        return ZT_TX_NONE;
    }
    if (strcasecmp(cls, "mysqli") == 0) {
        if (strcasecmp(fn, "begin_transaction") == 0) return ZT_TX_MYSQLI_BEGIN_METHOD;
        if (strcasecmp(fn, "commit") == 0
            || strcasecmp(fn, "rollback") == 0
            || strcasecmp(fn, "close") == 0) {
            return ZT_TX_MYSQLI_END_METHOD;
        }
        if (strcasecmp(fn, "autocommit") == 0) return ZT_TX_MYSQLI_AUTOCOMMIT_METHOD;
    }
    return ZT_TX_NONE;
}

static zt_redis_kind zt_classify_redis_func(zend_function *func) {
    if (func->type != ZEND_INTERNAL_FUNCTION || !func->common.scope || !func->common.function_name) {
        return ZT_REDIS_NONE;
    }
    const char *cls = ZSTR_VAL(func->common.scope->name);
    if (strcasecmp(cls, "Redis") != 0 && strcasecmp(cls, "RedisCluster") != 0) {
        return ZT_REDIS_NONE;
    }
    const char *fn = ZSTR_VAL(func->common.function_name);
    if (strcasecmp(fn, "pipeline") == 0) return ZT_REDIS_PIPELINE;
    if (strcasecmp(fn, "multi") == 0) return ZT_REDIS_MULTI;
    if (strcasecmp(fn, "exec") == 0) return ZT_REDIS_EXEC;
    if (strcasecmp(fn, "discard") == 0) return ZT_REDIS_DISCARD;
    if (strcasecmp(fn, "close") == 0
        || strcasecmp(fn, "connect") == 0
        || strcasecmp(fn, "pconnect") == 0
        || strcasecmp(fn, "open") == 0
        || strcasecmp(fn, "popen") == 0
        || strcasecmp(fn, "reset") == 0) {
        return ZT_REDIS_RESET;
    }
    if (strcasecmp(fn, "mget") == 0
        || strcasecmp(fn, "getMultiple") == 0
        || strcasecmp(fn, "mset") == 0
        || strcasecmp(fn, "msetnx") == 0
        || strcasecmp(fn, "zDiff") == 0
        || strcasecmp(fn, "zInter") == 0
        || strcasecmp(fn, "zUnion") == 0
        || strcasecmp(fn, "zInterCard") == 0
        || strcasecmp(fn, "sInterCard") == 0
        || strcasecmp(fn, "lMPop") == 0
        || strcasecmp(fn, "zMPop") == 0) {
        return ZT_REDIS_CMD_MULTI_ARR;
    }
    if (strcasecmp(fn, "del") == 0
        || strcasecmp(fn, "delete") == 0
        || strcasecmp(fn, "unlink") == 0
        || strcasecmp(fn, "exists") == 0
        || strcasecmp(fn, "touch") == 0
        || strcasecmp(fn, "watch") == 0
        || strcasecmp(fn, "sDiff") == 0
        || strcasecmp(fn, "sInter") == 0
        || strcasecmp(fn, "sUnion") == 0) {
        return ZT_REDIS_CMD_MULTI_VAR;
    }
    if (strcasecmp(fn, "eval") == 0
        || strcasecmp(fn, "evalSha") == 0
        || strcasecmp(fn, "eval_ro") == 0
        || strcasecmp(fn, "evalSha_ro") == 0) {
        return ZT_REDIS_CMD_EVAL;
    }
    if (strcasecmp(fn, "rawCommand") == 0) {
        return ZT_REDIS_CMD_RAW;
    }
    if (strcasecmp(fn, "ping") == 0
        || strcasecmp(fn, "flushDB") == 0
        || strcasecmp(fn, "flushAll") == 0
        || strcasecmp(fn, "info") == 0
        || strcasecmp(fn, "dbSize") == 0
        || strcasecmp(fn, "scan") == 0
        || strcasecmp(fn, "keys") == 0
        || strcasecmp(fn, "getKeys") == 0
        || strcasecmp(fn, "publish") == 0
        || strcasecmp(fn, "select") == 0
        || strcasecmp(fn, "time") == 0
        || strcasecmp(fn, "unwatch") == 0
        || strcasecmp(fn, "acl") == 0
        || strcasecmp(fn, "auth") == 0
        || strcasecmp(fn, "bgSave") == 0
        || strcasecmp(fn, "bgrewriteaof") == 0
        || strcasecmp(fn, "client") == 0
        || strcasecmp(fn, "command") == 0
        || strcasecmp(fn, "config") == 0
        || strcasecmp(fn, "debug") == 0
        || strcasecmp(fn, "echo") == 0
        || strcasecmp(fn, "failover") == 0
        || strcasecmp(fn, "fCall") == 0
        || strcasecmp(fn, "fCall_ro") == 0
        || strcasecmp(fn, "function") == 0
        || strcasecmp(fn, "lastSave") == 0
        || strcasecmp(fn, "pubsub") == 0
        || strcasecmp(fn, "randomKey") == 0
        || strcasecmp(fn, "replicaOf") == 0
        || strcasecmp(fn, "role") == 0
        || strcasecmp(fn, "save") == 0
        || strcasecmp(fn, "script") == 0
        || strcasecmp(fn, "slaveOf") == 0
        || strcasecmp(fn, "slowLog") == 0
        || strcasecmp(fn, "swapdb") == 0
        || strcasecmp(fn, "wait") == 0
        || strcasecmp(fn, "waitAof") == 0) {
        return ZT_REDIS_CMD_NOKEY;
    }
    if (ZTG(redis_streams_enabled)) {
        if (strcasecmp(fn, "xRead") == 0) {
            return ZT_REDIS_CMD_STREAM_READ;
        }
        if (strcasecmp(fn, "xReadGroup") == 0) {
            return ZT_REDIS_CMD_STREAM_READGROUP;
        }
        if (strcasecmp(fn, "xPending") == 0
            || strcasecmp(fn, "xAck") == 0
            || strcasecmp(fn, "xGroup") == 0
            || strcasecmp(fn, "xClaim") == 0
            || strcasecmp(fn, "xAutoClaim") == 0) {
            return ZT_REDIS_CMD_STREAM_GROUP;
        }
    }
    if (strcasecmp(fn, "get") == 0
        || strcasecmp(fn, "set") == 0
        || strcasecmp(fn, "setex") == 0
        || strcasecmp(fn, "psetex") == 0
        || strcasecmp(fn, "setnx") == 0
        || strcasecmp(fn, "getSet") == 0
        || strcasecmp(fn, "getDel") == 0
        || strcasecmp(fn, "getEx") == 0
        || strcasecmp(fn, "getRange") == 0
        || strcasecmp(fn, "setRange") == 0
        || strcasecmp(fn, "getBit") == 0
        || strcasecmp(fn, "setBit") == 0
        || strcasecmp(fn, "bitCount") == 0
        || strcasecmp(fn, "bitOp") == 0
        || strcasecmp(fn, "bitPos") == 0
        || strcasecmp(fn, "lcs") == 0
        || strcasecmp(fn, "getWithMeta") == 0
        || strcasecmp(fn, "delIfEq") == 0
        || strcasecmp(fn, "append") == 0
        || strcasecmp(fn, "strLen") == 0
        || strcasecmp(fn, "incr") == 0
        || strcasecmp(fn, "incrBy") == 0
        || strcasecmp(fn, "incrByFloat") == 0
        || strcasecmp(fn, "decr") == 0
        || strcasecmp(fn, "decrBy") == 0
        || strcasecmp(fn, "expire") == 0
        || strcasecmp(fn, "pexpire") == 0
        || strcasecmp(fn, "expireAt") == 0
        || strcasecmp(fn, "pexpireAt") == 0
        || strcasecmp(fn, "expireTime") == 0
        || strcasecmp(fn, "pExpireTime") == 0
        || strcasecmp(fn, "expireMember") == 0
        || strcasecmp(fn, "expireMemberAt") == 0
        || strcasecmp(fn, "ttl") == 0
        || strcasecmp(fn, "pttl") == 0
        || strcasecmp(fn, "persist") == 0
        || strcasecmp(fn, "type") == 0
        || strcasecmp(fn, "dump") == 0
        || strcasecmp(fn, "restore") == 0
        || strcasecmp(fn, "rename") == 0
        || strcasecmp(fn, "renameNx") == 0
        || strcasecmp(fn, "copy") == 0
        || strcasecmp(fn, "move") == 0
        || strcasecmp(fn, "migrate") == 0
        || strcasecmp(fn, "object") == 0
        || strcasecmp(fn, "sort") == 0
        || strcasecmp(fn, "sort_ro") == 0
        || strcasecmp(fn, "sortAsc") == 0
        || strcasecmp(fn, "sortAscAlpha") == 0
        || strcasecmp(fn, "sortDesc") == 0
        || strcasecmp(fn, "sortDescAlpha") == 0
        || strcasecmp(fn, "hGet") == 0
        || strcasecmp(fn, "hSet") == 0
        || strcasecmp(fn, "hSetNx") == 0
        || strcasecmp(fn, "hGetAll") == 0
        || strcasecmp(fn, "hMGet") == 0
        || strcasecmp(fn, "hMSet") == 0
        || strcasecmp(fn, "hDel") == 0
        || strcasecmp(fn, "hExists") == 0
        || strcasecmp(fn, "hIncrBy") == 0
        || strcasecmp(fn, "hIncrByFloat") == 0
        || strcasecmp(fn, "hLen") == 0
        || strcasecmp(fn, "hStrLen") == 0
        || strcasecmp(fn, "hKeys") == 0
        || strcasecmp(fn, "hVals") == 0
        || strcasecmp(fn, "hRandField") == 0
        || strcasecmp(fn, "hExpire") == 0
        || strcasecmp(fn, "hExpireAt") == 0
        || strcasecmp(fn, "hExpireTime") == 0
        || strcasecmp(fn, "hPExpire") == 0
        || strcasecmp(fn, "hPExpireAt") == 0
        || strcasecmp(fn, "hPExpireTime") == 0
        || strcasecmp(fn, "hTtl") == 0
        || strcasecmp(fn, "hPTtl") == 0
        || strcasecmp(fn, "hPersist") == 0
        || strcasecmp(fn, "hGetDel") == 0
        || strcasecmp(fn, "hGetEx") == 0
        || strcasecmp(fn, "hSetEx") == 0
        || strcasecmp(fn, "hGetWithMeta") == 0
        || strcasecmp(fn, "hScan") == 0
        || strcasecmp(fn, "lPush") == 0
        || strcasecmp(fn, "lPushx") == 0
        || strcasecmp(fn, "rPush") == 0
        || strcasecmp(fn, "rPushx") == 0
        || strcasecmp(fn, "lPop") == 0
        || strcasecmp(fn, "rPop") == 0
        || strcasecmp(fn, "lRange") == 0
        || strcasecmp(fn, "lLen") == 0
        || strcasecmp(fn, "lIndex") == 0
        || strcasecmp(fn, "lSet") == 0
        || strcasecmp(fn, "lRem") == 0
        || strcasecmp(fn, "lTrim") == 0
        || strcasecmp(fn, "lInsert") == 0
        || strcasecmp(fn, "lPos") == 0
        || strcasecmp(fn, "lMove") == 0
        || strcasecmp(fn, "blMove") == 0
        || strcasecmp(fn, "blMPop") == 0
        || strcasecmp(fn, "rPopLPush") == 0
        || strcasecmp(fn, "bRPopLPush") == 0
        || strcasecmp(fn, "bLPop") == 0
        || strcasecmp(fn, "bRPop") == 0
        || strcasecmp(fn, "sAdd") == 0
        || strcasecmp(fn, "sAddArray") == 0
        || strcasecmp(fn, "sMembers") == 0
        || strcasecmp(fn, "sRem") == 0
        || strcasecmp(fn, "sIsMember") == 0
        || strcasecmp(fn, "sMisMember") == 0
        || strcasecmp(fn, "sMove") == 0
        || strcasecmp(fn, "sDiffStore") == 0
        || strcasecmp(fn, "sInterStore") == 0
        || strcasecmp(fn, "sUnionStore") == 0
        || strcasecmp(fn, "sCard") == 0
        || strcasecmp(fn, "sPop") == 0
        || strcasecmp(fn, "sRandMember") == 0
        || strcasecmp(fn, "sScan") == 0
        || strcasecmp(fn, "zAdd") == 0
        || strcasecmp(fn, "zRange") == 0
        || strcasecmp(fn, "zRevRange") == 0
        || strcasecmp(fn, "zRangeByScore") == 0
        || strcasecmp(fn, "zRevRangeByScore") == 0
        || strcasecmp(fn, "zRangeByLex") == 0
        || strcasecmp(fn, "zRevRangeByLex") == 0
        || strcasecmp(fn, "zRangeStore") == 0
        || strcasecmp(fn, "zRem") == 0
        || strcasecmp(fn, "zRemRangeByScore") == 0
        || strcasecmp(fn, "zRemRangeByRank") == 0
        || strcasecmp(fn, "zRemRangeByLex") == 0
        || strcasecmp(fn, "zPopMin") == 0
        || strcasecmp(fn, "zPopMax") == 0
        || strcasecmp(fn, "bzPopMin") == 0
        || strcasecmp(fn, "bzPopMax") == 0
        || strcasecmp(fn, "bzMPop") == 0
        || strcasecmp(fn, "zRandMember") == 0
        || strcasecmp(fn, "zMScore") == 0
        || strcasecmp(fn, "zLexCount") == 0
        || strcasecmp(fn, "zDiffStore") == 0
        || strcasecmp(fn, "zInterStore") == 0
        || strcasecmp(fn, "zUnionStore") == 0
        || strcasecmp(fn, "zScore") == 0
        || strcasecmp(fn, "zRank") == 0
        || strcasecmp(fn, "zRevRank") == 0
        || strcasecmp(fn, "zCard") == 0
        || strcasecmp(fn, "zCount") == 0
        || strcasecmp(fn, "zIncrBy") == 0
        || strcasecmp(fn, "zScan") == 0
        || strcasecmp(fn, "pfAdd") == 0
        || strcasecmp(fn, "pfCount") == 0
        || strcasecmp(fn, "pfMerge") == 0
        || strcasecmp(fn, "geoAdd") == 0
        || strcasecmp(fn, "geoDist") == 0
        || strcasecmp(fn, "geoHash") == 0
        || strcasecmp(fn, "geoPos") == 0
        || strcasecmp(fn, "geoRadius") == 0
        || strcasecmp(fn, "geoRadius_ro") == 0
        || strcasecmp(fn, "geoRadiusByMember") == 0
        || strcasecmp(fn, "geoRadiusByMember_ro") == 0
        || strcasecmp(fn, "geoSearch") == 0
        || strcasecmp(fn, "geoSearchStore") == 0
        || strcasecmp(fn, "vAdd") == 0
        || strcasecmp(fn, "vCard") == 0
        || strcasecmp(fn, "vDim") == 0
        || strcasecmp(fn, "vEmb") == 0
        || strcasecmp(fn, "vGetAttr") == 0
        || strcasecmp(fn, "vInfo") == 0
        || strcasecmp(fn, "vIsMember") == 0
        || strcasecmp(fn, "vLinks") == 0
        || strcasecmp(fn, "vRandMember") == 0
        || strcasecmp(fn, "vRange") == 0
        || strcasecmp(fn, "vRem") == 0
        || strcasecmp(fn, "vSetAttr") == 0
        || strcasecmp(fn, "vSim") == 0
        || strcasecmp(fn, "xAdd") == 0
        || strcasecmp(fn, "xRange") == 0
        || strcasecmp(fn, "xRevRange") == 0
        || strcasecmp(fn, "xDel") == 0
        || strcasecmp(fn, "xTrim") == 0
        || strcasecmp(fn, "xInfo") == 0
        || strcasecmp(fn, "xRead") == 0
        || strcasecmp(fn, "xLen") == 0) {
        return ZT_REDIS_CMD_SINGLE;
    }
    return ZT_REDIS_NONE;
}

static bool zt_is_tracked_internal(zend_function *func) {
    if (!func->common.scope && func->common.function_name) {
        const char *fn = ZSTR_VAL(func->common.function_name);
        if (strncmp(fn, "zendtop_", 8) == 0) {
            return false;
        }
    }
    if (ZTG(observe_all_internals)) {
        return true;
    }
    if (zt_classify_sql_func(func) != ZT_SQL_NONE) {
        return true;
    }
    if (zt_classify_http_func(func) != ZT_HTTP_NONE) {
        return true;
    }
    if (zt_classify_tx_func(func) != ZT_TX_NONE) {
        return true;
    }
    if (zt_classify_redis_func(func) != ZT_REDIS_NONE) {
        return true;
    }
    if (zt_matches_extra_internal(func)) {
        return true;
    }
    if (!func->common.scope && func->common.function_name) {
        const char *fn = ZSTR_VAL(func->common.function_name);
        if (strcmp(fn, "json_encode") == 0
            || strcmp(fn, "json_decode") == 0
            || strcmp(fn, "serialize") == 0
            || strcmp(fn, "unserialize") == 0
            || strcmp(fn, "file_put_contents") == 0
            || strcmp(fn, "curl_multi_select") == 0
            || strcmp(fn, "session_start") == 0
            || strcmp(fn, "session_write_close") == 0
            || strcmp(fn, "usleep") == 0
            || strcmp(fn, "sleep") == 0
        ) {
            return true;
        }
    }
    return false;
}

static bool zt_shorten_closure_path(
    const char *fn,
    size_t fn_len,
    size_t *out_prefix_len,
    const char **out_tail,
    size_t *out_tail_len
) {
    if (fn_len <= 10 || strncmp(fn, "{closure:", 9) != 0) {
        return false;
    }
    const char *inner = fn;
    while ((size_t)(inner - fn) + 9 < fn_len && strncmp(inner, "{closure:", 9) == 0) {
        inner += 9;
    }
    size_t rem = fn_len - (size_t)(inner - fn);
    bool is_abs_path = (rem > 1 && (inner[0] == '/' || inner[0] == '\\'))
        || (rem > 3
            && ((inner[0] >= 'A' && inner[0] <= 'Z') || (inner[0] >= 'a' && inner[0] <= 'z'))
            && inner[1] == ':'
            && (inner[2] == '/' || inner[2] == '\\'));
    if (!is_abs_path) {
        return false;
    }
    const char *last_sep = NULL;
    for (const char *q = inner; q < fn + fn_len; q++) {
        if (*q == '/' || *q == '\\') {
            last_sep = q;
        }
    }
    if (!last_sep || last_sep + 1 >= fn + fn_len) {
        return false;
    }
    *out_prefix_len = (size_t)(inner - fn);
    *out_tail = last_sep + 1;
    *out_tail_len = (size_t)((fn + fn_len) - (last_sep + 1));
    return true;
}

static char *zt_format_func_name(zend_function *func, size_t *out_len) {
    if (!func) {
        if (out_len) *out_len = 9;
        return strdup("{unknown}");
    }
    if (ZEND_USER_CODE(func->type) && !func->common.function_name) {
        if (func->op_array.filename) {
            const char *path = ZSTR_VAL(func->op_array.filename);
            const char *slash = strrchr(path, '/');
            const char *bslash = strrchr(path, '\\');
            const char *sep = (bslash && (!slash || bslash > slash)) ? bslash : slash;
            const char *base = sep ? sep + 1 : path;
            size_t len = strlen(base) + 16;
            char *buf = (char *)malloc(len);
            if (!buf) {
                if (out_len) *out_len = 0;
                return NULL;
            }
            int n = snprintf(buf, len, "{main:%s}", base);
            if (out_len) *out_len = (n > 0) ? (size_t)n : 0;
            return buf;
        }
        if (out_len) *out_len = 6;
        return strdup("{main}");
    }

    const char *fn = func->common.function_name ? ZSTR_VAL(func->common.function_name) : "{unknown}";
    size_t fn_len = func->common.function_name ? ZSTR_LEN(func->common.function_name) : 9;

    char *short_fn_alloc = NULL;
    size_t cl_prefix = 0, cl_tail_len = 0;
    const char *cl_tail = NULL;
    if (zt_shorten_closure_path(fn, fn_len, &cl_prefix, &cl_tail, &cl_tail_len)) {
        size_t s_len = cl_prefix + cl_tail_len;
        short_fn_alloc = (char *)malloc(s_len + 1);
        if (short_fn_alloc) {
            memcpy(short_fn_alloc, fn, cl_prefix);
            memcpy(short_fn_alloc + cl_prefix, cl_tail, cl_tail_len);
            short_fn_alloc[s_len] = '\0';
            fn = short_fn_alloc;
            fn_len = s_len;
        }
    }

    if (func->common.scope && func->common.scope->name) {
        const zend_string *sc = func->common.scope->name;
        const char *cls = ZSTR_VAL(sc);
        size_t cls_len = ZSTR_LEN(sc);
        /* Anonymous classes contain an embedded NUL: class@anonymous\0/path/file.php:10$0 */
        const char *nul = (const char *)memchr(cls, '\0', cls_len);
        if (nul && (size_t)(nul - cls) + 1 < cls_len) {
            const char *loc = nul + 1;
            const char *slash = strrchr(loc, '/');
            const char *bslash = strrchr(loc, '\\');
            const char *sep = (bslash && (!slash || bslash > slash)) ? bslash : slash;
            const char *short_loc = sep ? sep + 1 : loc;
            size_t prefix_len = (size_t)(nul - cls);
            size_t loc_len = strlen(short_loc);
            size_t total = prefix_len + 1 + loc_len + 3 + fn_len + 1;
            char *buf = (char *)malloc(total);
            if (!buf) {
                free(short_fn_alloc);
                if (out_len) *out_len = 0;
                return NULL;
            }
            int n = snprintf(buf, total, "%.*s(%s)::%.*s", (int)prefix_len, cls, short_loc, (int)fn_len, fn);
            free(short_fn_alloc);
            if (out_len) *out_len = (n > 0) ? (size_t)n : 0;
            return buf;
        }

        size_t total = cls_len + 2 + fn_len + 1;
        char *buf = (char *)malloc(total);
        if (!buf) {
            free(short_fn_alloc);
            if (out_len) *out_len = 0;
            return NULL;
        }
        memcpy(buf, cls, cls_len);
        buf[cls_len] = ':';
        buf[cls_len + 1] = ':';
        memcpy(buf + cls_len + 2, fn, fn_len);
        buf[cls_len + 2 + fn_len] = '\0';
        free(short_fn_alloc);
        if (out_len) *out_len = cls_len + 2 + fn_len;
        return buf;
    }

    if (out_len) *out_len = fn_len;
    if (short_fn_alloc) {
        return short_fn_alloc;
    }
    return zt_memdup_z(fn, fn_len);
}

static uint32_t zt_register_func(zend_function *func) {
    uint32_t existing;
    if (zt_func_map_lookup(func, &existing)) {
        return existing;
    }

    uint64_t hash = zt_compute_func_hash(func);
    if (zt_id_map_get(func, hash, &existing)) {
        zt_func_map_put(func, existing);
        return existing;
    }

    if (ZTG(func_count) >= ZTG(func_cap)) {
        uint32_t new_cap = ZTG(func_cap) ? ZTG(func_cap) * 2 : 512;
        zt_func_t *next = (zt_func_t *)realloc(ZTG(funcs), new_cap * sizeof(zt_func_t));
        if (!next) return UINT32_MAX;
        ZTG(funcs) = next;
        ZTG(func_cap) = new_cap;
    }

    uint32_t fid = ZTG(func_count)++;
    zt_func_t *f = &ZTG(funcs)[fid];
    memset(f, 0, sizeof(zt_func_t));
    f->id = fid;
    f->name = zt_format_func_name(func, &f->name_len);
    f->is_internal = (func->type == ZEND_INTERNAL_FUNCTION);
    f->is_session_start = (f->is_internal && !func->common.scope && func->common.function_name
        && strcmp(ZSTR_VAL(func->common.function_name), "session_start") == 0);
    f->sql_kind = zt_classify_sql_func(func);
    f->http_kind = zt_classify_http_func(func);
    f->tx_kind = zt_classify_tx_func(func);
    f->redis_kind = zt_classify_redis_func(func);
    f->id_hash = hash;

    if (ZEND_USER_CODE(func->type)) {
        if (func->op_array.filename) {
            f->file_len = ZSTR_LEN(func->op_array.filename);
            f->file = zt_memdup_z(ZSTR_VAL(func->op_array.filename), f->file_len);
        } else {
            f->file = strdup("");
            f->file_len = 0;
        }
        f->line = func->op_array.line_start;
        f->line_end = func->op_array.line_end;
        f->op_count = func->op_array.last;
        f->closure_opcodes = zt_closure_disc(func);
    } else {
        f->file = strdup("[internal]");
        f->file_len = 10;
        f->line = 0;
        f->line_end = 0;
        f->op_count = 0;
        f->closure_opcodes = 0;
    }

    if (func->common.function_name) {
        f->raw_func_len = ZSTR_LEN(func->common.function_name);
        f->raw_func = zt_memdup_z(ZSTR_VAL(func->common.function_name), f->raw_func_len);
    }
    const zend_string *sc_zs = zt_func_scope_zs(func);
    if (sc_zs) {
        f->raw_scope_len = ZSTR_LEN(sc_zs);
        f->raw_scope = zt_memdup_z(ZSTR_VAL(sc_zs), f->raw_scope_len);
    }

    zt_id_map_put(hash, fid);
    zt_func_map_put(func, fid);
    return fid;
}

static uint32_t zt_register_synthetic_func(const char *name, size_t name_len) {
    if (ZTG(func_count) >= ZTG(func_cap)) {
        uint32_t new_cap = ZTG(func_cap) ? ZTG(func_cap) * 2 : 512;
        zt_func_t *next = (zt_func_t *)realloc(ZTG(funcs), new_cap * sizeof(zt_func_t));
        if (!next) return UINT32_MAX;
        ZTG(funcs) = next;
        ZTG(func_cap) = new_cap;
    }
    uint32_t fid = ZTG(func_count)++;
    zt_func_t *f = &ZTG(funcs)[fid];
    memset(f, 0, sizeof(zt_func_t));
    f->id = fid;
    f->name = zt_memdup_z(name, name_len);
    f->name_len = f->name ? name_len : 0;
    f->file = strdup("[zend]");
    f->file_len = f->file ? 6 : 0;
    f->is_internal = true;
    return fid;
}

static inline void zt_account_memory(zt_frame_t *frame, size_t mem) {
    int64_t delta = (int64_t)mem - (int64_t)frame->last_mem;
    if (delta > 0) {
        frame->self_alloc_acc += (uint64_t)delta;
    }
    frame->self_net_acc += delta;
    frame->last_mem = mem;
}

static uint8_t zt_open_tx_flags(void);

static bool zt_push_frame(uint32_t func_id, void *marker, bool is_gen_resume) {
    if (func_id == UINT32_MAX) {
        return false;
    }
    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st)) {
        st = zt_find_or_create_stack(EG(current_fiber_context));
        ZTG(current_stack) = st;
        if (!st) return false;
    }

    size_t mem = zend_memory_usage(0);
    if (mem > ZTG(session_peak_mem)) {
        ZTG(session_peak_mem) = mem;
    }
    int32_t parent_node_id = -1;
    bool parent_dropped = false;
    zt_frame_t *parent = NULL;
    uint32_t node_id = UINT32_MAX;
    bool hit_child_cache = false;
    if (st->depth > 0) {
        parent = &st->frames[st->depth - 1];
        zt_account_memory(parent, mem);
        if (parent->node_id == UINT32_MAX) {
            parent_dropped = true;
        } else if (parent->last_child_func_id == func_id) {
            node_id = parent->last_child_node_id;
            hit_child_cache = true;
        } else {
            parent_node_id = (int32_t)parent->node_id;
        }
    }

    if (!hit_child_cache) {
        if (UNEXPECTED(parent_dropped)) {
            ZTG(nodes_dropped)++;
            node_id = UINT32_MAX;
        } else {
            node_id = zt_trie_get_or_create(parent_node_id, func_id);
            if (parent && EXPECTED(node_id != UINT32_MAX)) {
                parent->last_child_func_id = func_id;
                parent->last_child_node_id = node_id;
            }
        }
    }
    if (UNEXPECTED(node_id == UINT32_MAX)) {
        zt_func_t *f = &ZTG(funcs)[func_id];
        bool needs_hook = f->sql_kind != ZT_SQL_NONE
            || f->http_kind != ZT_HTTP_NONE
            || f->is_session_start
            || f->tx_kind != ZT_TX_NONE
            || f->redis_kind != ZT_REDIS_NONE;
        if (!needs_hook) {
            return false;
        }
    }
    zt_frame_t *frame = zt_stack_push(st);
    if (UNEXPECTED(!frame)) {
        return false;
    }

    frame->ex = (zend_execute_data *)marker;
    frame->func_id = func_id;
    frame->node_id = node_id;
    frame->last_child_func_id = UINT32_MAX;
    frame->last_child_node_id = UINT32_MAX;
    frame->start_ns = zt_now_ns();
    frame->explain_ns_at_entry = ZTG(explain_ns);
    frame->child_ns = 0;
    frame->paused_at_entry = st->paused_ns;
    frame->child_alloc = 0;
    frame->self_alloc_acc = 0;
    frame->child_net_alloc = 0;
    frame->self_net_acc = 0;
    frame->last_mem = mem;
    frame->is_gen_resume = is_gen_resume;
    frame->redis_pre_has_err = false;
    frame->redis_pre_err_hash = 0;
    /* A response callback may commit or start a transaction before return. */
    zt_http_kind http = ZTG(funcs)[func_id].http_kind;
    zt_redis_kind rk = ZTG(funcs)[func_id].redis_kind;
    frame->tx_flags = (http == ZT_HTTP_CURL_EXEC || http == ZT_HTTP_CURL_MULTI_EXEC
        || http == ZT_HTTP_FGC || http == ZT_HTTP_STREAM || rk != ZT_REDIS_NONE)
        ? zt_open_tx_flags() : 0;

    if (!is_gen_resume) {
        ZTG(total_calls)++;
    }
    return true;
}

/* Use the same accounting for observer calls, engine frames and shutdown. */
static uint64_t zt_pop_frame(zt_stack_t *st, uint64_t end_ns, size_t end_mem) {
    zt_frame_t *frame = &st->frames[--st->depth];
    if (UNEXPECTED(st->dtor_depth > 0 && st->dtor_stack[st->dtor_depth - 1].frame_depth == st->depth)) {
        st->active_dtor_call = st->dtor_stack[--st->dtor_depth].prev_call;
    }
    uint64_t paused = st->paused_ns - frame->paused_at_entry;
    uint64_t start = frame->start_ns + paused;
    uint64_t elapsed = end_ns >= start ? end_ns - start : 0;
    uint64_t self_ns = elapsed >= frame->child_ns ? elapsed - frame->child_ns : 0;
    zt_account_memory(frame, end_mem);
    uint64_t incl_alloc = frame->self_alloc_acc + frame->child_alloc;
    int64_t incl_net = frame->self_net_acc + frame->child_net_alloc;

    if (EXPECTED(frame->node_id != UINT32_MAX)) {
        zt_node_t *node = &ZTG(nodes)[frame->node_id];
        if (!frame->is_gen_resume || node->calls == 0) {
            node->calls++;
        }
        node->self_ns += self_ns;
        node->incl_ns += elapsed;
        node->self_alloc += frame->self_alloc_acc;
        node->incl_alloc += incl_alloc;
        node->self_net_alloc += frame->self_net_acc;
        node->incl_net_alloc += incl_net;

        zt_func_t *f = &ZTG(funcs)[frame->func_id];
        if (!frame->is_gen_resume) {
            f->calls++;
        }
        f->self_ns += self_ns;
        f->self_alloc += frame->self_alloc_acc;
        f->self_net_alloc += frame->self_net_acc;
        if (!node->recursive) {
            f->incl_ns += elapsed;
            f->incl_alloc += incl_alloc;
            f->incl_net_alloc += incl_net;
        }

        if (st->depth > 0) {
            zt_frame_t *parent = &st->frames[st->depth - 1];
            parent->child_ns += elapsed;
            parent->child_alloc += incl_alloc;
            parent->child_net_alloc += incl_net;
            parent->last_mem = end_mem;
        }
    }
    return elapsed;
}

/* Close any unfinished children first, e.g. when an exception interrupts a call. */
static zt_frame_t *zt_finish_frame(void *marker, uint64_t *elapsed) {
    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st || st->depth == 0)) {
        return NULL;
    }
    uint32_t depth = st->depth;
    while (depth > 0 && st->frames[depth - 1].ex != (zend_execute_data *)marker) {
        depth--;
    }
    if (UNEXPECTED(depth == 0)) {
        return NULL;
    }
    uint64_t end_ns = zt_now_ns();
    size_t end_mem = zend_memory_usage(0);
    if (end_mem > ZTG(session_peak_mem)) {
        ZTG(session_peak_mem) = end_mem;
    }
    while (st->depth > depth) {
        zt_pop_frame(st, end_ns, end_mem);
    }
    *elapsed = zt_pop_frame(st, end_ns, end_mem);
    return &st->frames[st->depth];
}

static int zt_gc_collect_cycles(void) {
    /* Zend ignores collection attempts from destructors during a collection. */
    if (UNEXPECTED(!ZTG(active) || ZTG(collecting) || ZTG(in_explain))) {
        return orig_gc_collect_cycles();
    }

    zend_gc_status before;
    zend_gc_get_status(&before);
    if (before.num_roots == 0) {
        return orig_gc_collect_cycles();
    }
    if (ZTG(gc_func_id) == UINT32_MAX) {
        ZTG(gc_func_id) = zt_register_synthetic_func("{gc}", 4);
    }

    int gc_marker = 0;
    bool pushed = zt_push_frame(ZTG(gc_func_id), &gc_marker, false);
    ZTG(collecting) = true;
    int collected = orig_gc_collect_cycles();
    ZTG(collecting) = false;

    if (ZTG(active)) {
        uint64_t elapsed;
        zt_frame_t *frame = pushed ? zt_finish_frame(&gc_marker, &elapsed) : NULL;
        if (frame) {
            ZTG(gc_ns) += elapsed - frame->child_ns;
            int64_t net = frame->self_net_acc + frame->child_net_alloc;
            if (net < 0) {
                ZTG(gc_freed_bytes) += (uint64_t)-net;
            }
        }
        /* Destructors can trigger a second pass inside a single hook call. */
        zend_gc_status after;
        zend_gc_get_status(&after);
        ZTG(gc_runs) += after.runs - before.runs;
        if (collected > 0) {
            ZTG(gc_collected) += (uint64_t)collected;
        }
    }
    return collected;
}

static zend_op_array *zt_compile_file(zend_file_handle *file_handle, int type) {
    if (UNEXPECTED(!ZTG(active))) {
        return orig_zend_compile_file(file_handle, type);
    }

    if (ZTG(compile_func_id) == UINT32_MAX) {
        ZTG(compile_func_id) = zt_register_synthetic_func("{compile}", 9);
    }

    int cmp_marker = 0;
    bool pushed = zt_push_frame(ZTG(compile_func_id), &cmp_marker, false);
    zend_op_array *op_array = orig_zend_compile_file(file_handle, type);

    if (ZTG(active)) {
        uint64_t elapsed;
        zt_frame_t *frame = pushed ? zt_finish_frame(&cmp_marker, &elapsed) : NULL;
        if (frame) {
            ZTG(compile_ns) += elapsed - frame->child_ns;
        }
        ZTG(compile_count)++;
    }
    return op_array;
}

/* ---- SQL capture & application caller attribution ---- */

static bool zt_is_library_path(const char *path) {
    if (!path || path[0] == '\0') {
        return false;
    }
    return strstr(path, "/vendor/") != NULL
        || strstr(path, "\\vendor\\") != NULL
        || strstr(path, "/wp-includes/") != NULL
        || strstr(path, "\\wp-includes\\") != NULL
        || strstr(path, "/doctrine/orm/Proxies/") != NULL
        || strstr(path, "\\doctrine\\orm\\Proxies\\") != NULL;
}

static void zt_find_app_caller(
    zend_execute_data *ex,
    char **out_name,
    size_t *out_name_len,
    const char **out_file,
    size_t *out_file_len,
    uint32_t *out_line,
    int32_t *out_node_id
) {
    zend_execute_data *first_user = NULL;
    zend_execute_data *app_user = NULL;
    zend_execute_data *prev = ex->prev_execute_data;
    while (prev) {
        if (prev->func && ZEND_USER_CODE(prev->func->type)) {
            if (!first_user) {
                first_user = prev;
            }
            const char *pfile = prev->func->op_array.filename ? ZSTR_VAL(prev->func->op_array.filename) : "";
            if (!zt_is_library_path(pfile)) {
                app_user = prev;
                break;
            }
        }
        prev = prev->prev_execute_data;
    }

    zend_execute_data *chosen = app_user ? app_user : first_user;
    *out_name = NULL;
    *out_name_len = 0;
    *out_file = "";
    *out_file_len = 0;
    *out_line = 0;
    if (out_node_id) {
        *out_node_id = -1;
    }

    if (chosen) {
        *out_name = zt_format_func_name(chosen->func, out_name_len);
        if (chosen->func->op_array.filename) {
            *out_file = ZSTR_VAL(chosen->func->op_array.filename);
            *out_file_len = ZSTR_LEN(chosen->func->op_array.filename);
        }
        if (chosen->opline) {
            *out_line = chosen->opline->lineno;
        }
        if (out_node_id && ZTG(current_stack)) {
            zt_stack_t *st = ZTG(current_stack);
            for (uint32_t i = st->depth; i > 0; i--) {
                if (st->frames[i - 1].ex == chosen) {
                    if (st->frames[i - 1].node_id != UINT32_MAX) {
                        *out_node_id = (int32_t)st->frames[i - 1].node_id;
                    }
                    break;
                }
            }
        }
    }
}

static size_t zt_sanitize_http_url(const char *raw, size_t raw_len, char *out, size_t out_cap) {
    if (!raw || raw_len < 8 || out_cap < 16) {
        return 0;
    }
    size_t scheme_len = 0;
    const char *scheme = NULL;
    if (raw_len > 7 && strncasecmp(raw, "http://", 7) == 0) {
        scheme = "http://";
        scheme_len = 7;
    } else if (raw_len > 8 && strncasecmp(raw, "https://", 8) == 0) {
        scheme = "https://";
        scheme_len = 8;
    } else {
        return 0;
    }

    const char *p = raw + scheme_len;
    const char *end = raw + raw_len;
    const char *auth_end = p;
    while (auth_end < end && *auth_end != '/' && *auth_end != '?' && *auth_end != '#' && (unsigned char)*auth_end > 0x20 && (unsigned char)*auth_end != 0x7f) {
        auth_end++;
    }
    const char *host_start = p;
    for (const char *q = p; q < auth_end; q++) {
        if (*q == '@') {
            host_start = q + 1;
        }
    }
    if (host_start >= auth_end) {
        return 0;
    }

    const char *path_end = auth_end;
    while (path_end < end && *path_end != '?' && *path_end != '#' && (unsigned char)*path_end > 0x20 && (unsigned char)*path_end != 0x7f) {
        path_end++;
    }

    size_t pos = 0;
    memcpy(out, scheme, scheme_len);
    pos += scheme_len;

    size_t host_len = (size_t)(auth_end - host_start);
    if (pos + host_len >= out_cap) {
        host_len = out_cap - 1 - pos;
    }
    memcpy(out + pos, host_start, host_len);
    pos += host_len;

    size_t path_len = (size_t)(path_end - auth_end);
    if (path_len > 0 && pos + 1 < out_cap) {
        if (pos + path_len >= out_cap) {
            path_len = out_cap - 1 - pos;
        }
        memcpy(out + pos, auth_end, path_len);
        pos += path_len;
    }
    out[pos] = '\0';
    return pos;
}

static zend_long zt_get_curlopt_url(void) {
    if (ZTG(curlopt_url) != 0) {
        return ZTG(curlopt_url);
    }
    zval *c = zend_get_constant_str("CURLOPT_URL", sizeof("CURLOPT_URL") - 1);
    if (c && Z_TYPE_P(c) == IS_LONG) {
        ZTG(curlopt_url) = Z_LVAL_P(c);
    } else {
        ZTG(curlopt_url) = -1;
    }
    return ZTG(curlopt_url);
}

/* On return from an internal first-class callable, This can hold the closure. */
static zend_object *zt_sql_receiver(zend_execute_data *ex) {
    zval *obj = &ex->This;
    if (Z_TYPE_P(obj) != IS_OBJECT) {
        return NULL;
    }
    zend_object *zobj = Z_OBJ_P(obj);
    if (zobj->ce == zend_ce_closure && zobj->handlers->get_closure) {
        zend_class_entry *ce = NULL;
        zend_function *fptr = NULL;
        zend_object *bound = NULL;
        if (zobj->handlers->get_closure(zobj, &ce, &fptr, &bound, true) == SUCCESS) {
            return bound;
        }
        return NULL;
    }
    return zobj;
}

static void zt_weak_set_add(HashTable **htp, zend_object *obj) {
    if (!obj) {
        return;
    }
    if (!*htp) {
        HashTable *ht = (HashTable *)pemalloc(sizeof(HashTable), 1);
        zend_hash_init(ht, 4, NULL, NULL, 1);
        *htp = ht;
    }
    if (!zend_hash_index_exists(*htp, zend_object_to_weakref_key(obj))) {
        zval flag;
        ZVAL_TRUE(&flag);
        zend_weakrefs_hash_add(*htp, obj, &flag);
    }
}

static void zt_weak_set_del(HashTable *ht, zend_object *obj) {
    if (ht && obj) {
        zend_weakrefs_hash_del(ht, obj);
    }
}

static void zt_weak_set_destroy(HashTable **htp) {
    if (!*htp) {
        return;
    }
    zend_ulong key;
    ZEND_HASH_FOREACH_NUM_KEY(*htp, key) {
        zend_weakrefs_hash_del(*htp, zend_weakref_key_to_object(key));
    } ZEND_HASH_FOREACH_END();
    zend_hash_destroy(*htp);
    pefree(*htp, 1);
    *htp = NULL;
}

static uint8_t zt_open_tx_flags(void) {
    uint8_t flags = 0;
    if (ZTG(pdo_tx_conns) && zend_hash_num_elements(ZTG(pdo_tx_conns)) > 0) {
#ifdef ZT_HAVE_PDO_HEADERS
        zend_ulong key;
        zval *zv;
        ZEND_HASH_FOREACH_NUM_KEY_VAL(ZTG(pdo_tx_conns), key, zv) {
            zend_object *obj = zend_weakref_key_to_object(key);
            pdo_dbh_t *dbh = php_pdo_dbh_fetch_inner(obj);
            bool sql_tx = (zv && Z_TYPE_P(zv) == IS_LONG && Z_LVAL_P(zv) >= 2);
            /* Match PDO::inTransaction() after an implicit rollback or commit; for
             * SQL-initiated transactions on drivers without in_transaction(), keep tracked. */
            bool in_tx = false;
            if (dbh) {
                if (dbh->methods && dbh->methods->in_transaction) {
                    in_tx = dbh->methods->in_transaction(dbh);
                } else {
                    in_tx = dbh->in_txn || sql_tx;
                }
            }
            if (in_tx) {
                flags |= ZT_TX_FLAG_PDO;
                break;
            }
            zend_weakrefs_hash_del(ZTG(pdo_tx_conns), obj);
        } ZEND_HASH_FOREACH_END();
#else
        flags |= ZT_TX_FLAG_PDO;
#endif
    }
    if (ZTG(mysqli_tx_conns) && zend_hash_num_elements(ZTG(mysqli_tx_conns)) > 0) {
        flags |= ZT_TX_FLAG_MYSQLI;
    }
    if (ZTG(pg_tx_conns) && zend_hash_num_elements(ZTG(pg_tx_conns)) > 0) {
        flags |= ZT_TX_FLAG_PGSQL;
    }
    return flags;
}

static const char *zt_skip_sql_ws(const char *p, const char *end) {
    while (p < end) {
        unsigned char c = (unsigned char)*p;
        if (c == ' ' || c == '\t' || c == '\r' || c == '\n') {
            p++;
        } else if (c == '-' && p + 1 < end && p[1] == '-') {
            p += 2;
            while (p < end && *p != '\n') p++;
        } else if (c == '/' && p + 1 < end && p[1] == '*') {
            p += 2;
            while (p + 1 < end && !(p[0] == '*' && p[1] == '/')) p++;
            if (p + 1 < end) p += 2;
            else p = end;
        } else {
            break;
        }
    }
    return p;
}

static size_t zt_read_sql_word(const char **pp, const char *end, char *buf, size_t cap) {
    const char *p = zt_skip_sql_ws(*pp, end);
    size_t n = 0;
    while (p < end) {
        unsigned char c = (unsigned char)*p;
        if ((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || c == '_') {
            if (n + 1 < cap) {
                buf[n++] = (c >= 'a' && c <= 'z') ? (char)(c - 32) : (char)c;
            }
            p++;
        } else {
            break;
        }
    }
    buf[n] = '\0';
    *pp = p;
    return n;
}

/* Returns +1 for BEGIN/START TRANSACTION, +2 for SAVEPOINT, -1 for COMMIT/ROLLBACK/END, -2 for RELEASE, 0 otherwise. */
static int zt_sql_tx_action(const char *sql, size_t len) {
    if (!sql || len < 3) {
        return 0;
    }
    if (len >= 3
        && (unsigned char)sql[0] == 0xEF
        && (unsigned char)sql[1] == 0xBB
        && (unsigned char)sql[2] == 0xBF) {
        sql += 3;
        len -= 3;
    }
    if (len < 3) {
        return 0;
    }
    const char *p = sql;
    const char *end = sql + len;
    char w1[20], w2[20], w3[20];
    if (zt_read_sql_word(&p, end, w1, sizeof(w1)) == 0) {
        return 0;
    }
    /* Ignore multi-statement strings like "BEGIN; INSERT ...; COMMIT;". */
    for (const char *q = p; q < end; q++) {
        if (*q == ';') {
            const char *after = zt_skip_sql_ws(q + 1, end);
            if (after < end) {
                return 0;
            }
            break;
        }
    }
    if (strcmp(w1, "BEGIN") == 0) {
        size_t n2 = zt_read_sql_word(&p, end, w2, sizeof(w2));
        if (n2 > 0 && strcmp(w2, "ATOMIC") == 0) {
            return 0;
        }
        return 1;
    }
    if (strcmp(w1, "START") == 0) {
        return (zt_read_sql_word(&p, end, w2, sizeof(w2)) > 0 && strcmp(w2, "TRANSACTION") == 0) ? 1 : 0;
    }
    if (strcmp(w1, "SAVEPOINT") == 0) {
        return 2;
    }
    if (strcmp(w1, "RELEASE") == 0) {
        return -2;
    }
    if (strcmp(w1, "COMMIT") == 0) {
        return -1;
    }
    if (strcmp(w1, "END") == 0) {
        size_t n2 = zt_read_sql_word(&p, end, w2, sizeof(w2));
        return (n2 == 0 || strcmp(w2, "TRANSACTION") == 0 || strcmp(w2, "WORK") == 0) ? -1 : 0;
    }
    if (strcmp(w1, "ROLLBACK") == 0) {
        size_t n2 = zt_read_sql_word(&p, end, w2, sizeof(w2));
        if (n2 > 0 && strcmp(w2, "TO") == 0) {
            return 0;
        }
        if (n2 > 0 && (strcmp(w2, "TRANSACTION") == 0 || strcmp(w2, "WORK") == 0)) {
            if (zt_read_sql_word(&p, end, w3, sizeof(w3)) > 0 && strcmp(w3, "TO") == 0) {
                return 0;
            }
        }
        return -1;
    }
    return 0;
}

static void zt_explain_drain_conn(zend_object *filter_conn);

static void zt_update_tx(zend_execute_data *ex, zval *retval, zt_tx_kind kind) {
    if (!retval || Z_TYPE_P(retval) != IS_TRUE) {
        return;
    }
    if (kind == ZT_TX_PDO_BEGIN || kind == ZT_TX_PDO_COMMIT || kind == ZT_TX_PDO_ROLLBACK) {
        zend_object *obj = zt_sql_receiver(ex);
        if (!obj) return;
        if (kind == ZT_TX_PDO_BEGIN) {
            if (!ZTG(pdo_tx_conns)) {
                ZTG(pdo_tx_conns) = zend_new_array(4);
            }
            if (!zend_hash_index_exists(ZTG(pdo_tx_conns), zend_object_to_weakref_key(obj))) {
                zval flag;
                ZVAL_TRUE(&flag);
                zend_weakrefs_hash_add(ZTG(pdo_tx_conns), obj, &flag);
            }
        } else {
            if (ZTG(pdo_tx_conns)) {
                zend_weakrefs_hash_del(ZTG(pdo_tx_conns), obj);
            }
            zt_explain_drain_conn(obj);
        }
        return;
    }
    zend_object *conn = NULL;
    if (kind == ZT_TX_MYSQLI_BEGIN_METHOD || kind == ZT_TX_MYSQLI_END_METHOD || kind == ZT_TX_MYSQLI_AUTOCOMMIT_METHOD) {
        conn = zt_sql_receiver(ex);
    } else if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
        zval *arg = ZEND_CALL_ARG(ex, 1);
        ZVAL_DEREF(arg);
        if (Z_TYPE_P(arg) == IS_OBJECT) {
            conn = Z_OBJ_P(arg);
        }
    }
    if (!conn) {
        return;
    }
    if (kind == ZT_TX_MYSQLI_BEGIN_METHOD || kind == ZT_TX_MYSQLI_BEGIN_FUNC) {
        zt_weak_set_add(&ZTG(mysqli_tx_conns), conn);
    } else if (kind == ZT_TX_MYSQLI_END_METHOD || kind == ZT_TX_MYSQLI_END_FUNC) {
        zt_weak_set_del(ZTG(mysqli_tx_conns), conn);
    } else if (kind == ZT_TX_MYSQLI_AUTOCOMMIT_METHOD) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(arg);
            if (zend_is_true(arg)) {
                zt_weak_set_del(ZTG(mysqli_tx_conns), conn);
            }
        }
    } else if (kind == ZT_TX_MYSQLI_AUTOCOMMIT_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            ZVAL_DEREF(arg);
            if (zend_is_true(arg)) {
                zt_weak_set_del(ZTG(mysqli_tx_conns), conn);
            }
        }
    }
}

static void zt_append_http_event(
    const char *url,
    size_t url_len,
    uint64_t start_offset_ns,
    uint64_t dur_ns,
    uint64_t alloc_bytes,
    char *caller_name,
    size_t caller_name_len,
    const char *caller_file,
    size_t caller_file_len,
    uint32_t caller_line,
    int32_t node_id,
    uint8_t tx_flags
) {
    if (!url || url_len == 0) {
        free(caller_name);
        return;
    }
    if (ZTG(http_count) >= ZT_MAX_HTTP_EVENTS) {
        ZTG(http_dropped)++;
        free(caller_name);
        return;
    }

    if (ZTG(http_count) >= ZTG(http_cap)) {
        uint32_t new_cap = ZTG(http_cap) ? ZTG(http_cap) * 2 : 32;
        zt_http_event_t *next = (zt_http_event_t *)realloc(ZTG(http_events), new_cap * sizeof(zt_http_event_t));
        if (!next) {
            free(caller_name);
            return;
        }
        ZTG(http_events) = next;
        ZTG(http_cap) = new_cap;
    }

    char *url_copy = zt_memdup_z(url, url_len);
    if (!url_copy) {
        free(caller_name);
        return;
    }

    zt_http_event_t *ev = &ZTG(http_events)[ZTG(http_count)++];
    zt_stack_t *stack = ZTG(current_stack);
    ev->dtor_call = stack ? stack->active_dtor_call : 0;
    ev->url = url_copy;
    ev->url_len = url_len;
    ev->tx_flags = tx_flags;
    ev->start_ns = start_offset_ns;
    ev->ns = dur_ns;
    ev->alloc = alloc_bytes;
    if (caller_name) {
        ev->caller = caller_name;
        ev->caller_len = caller_name_len;
    } else {
        ev->caller = strdup("{main}");
        ev->caller_len = ev->caller ? 6 : 0;
    }
    ev->file = zt_memdup_z(caller_file ? caller_file : "", caller_file_len);
    ev->file_len = ev->file ? caller_file_len : 0;
    ev->line = caller_line;
    ev->node_id = node_id;
    ZTG(total_http_ns) += dur_ns;
}

static void zt_record_http_event(
    zend_execute_data *ex,
    const char *url,
    size_t url_len,
    uint64_t start_offset_ns,
    uint64_t dur_ns,
    uint64_t alloc_bytes,
    uint8_t tx_flags
) {
    if (!url || url_len == 0) {
        return;
    }
    if (ZTG(http_count) >= ZT_MAX_HTTP_EVENTS) {
        ZTG(http_dropped)++;
        return;
    }

    char *caller_name = NULL;
    size_t caller_name_len = 0;
    const char *caller_file = "";
    size_t caller_file_len = 0;
    uint32_t caller_line = 0;
    int32_t node_id = -1;
    zt_find_app_caller(ex, &caller_name, &caller_name_len, &caller_file, &caller_file_len, &caller_line, &node_id);

    zt_append_http_event(
        url, url_len, start_offset_ns, dur_ns, alloc_bytes,
        caller_name, caller_name_len, caller_file, caller_file_len, caller_line, node_id, tx_flags
    );
}

static inline bool zt_obj_is_live(zend_object *obj, uint32_t handle) {
    if (!obj || handle == 0 || handle >= EG(objects_store).top) {
        return false;
    }
    zend_object *slot = EG(objects_store).object_buckets[handle];
    return IS_OBJ_VALID(slot) && slot == obj;
}

static size_t zt_curl_read_effective_url(zval *ch, char *out, size_t out_cap) {
    if (!ch || Z_TYPE_P(ch) != IS_OBJECT) {
        return 0;
    }
    zend_function *info = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("curl_getinfo"));
    zval *option = zend_get_constant_str(ZEND_STRL("CURLINFO_EFFECTIVE_URL"));
    if (!info || info->type != ZEND_INTERNAL_FUNCTION || !info->internal_function.module
        || strcmp(info->internal_function.module->name, "curl") != 0 || !option || Z_TYPE_P(option) != IS_LONG) {
        return 0;
    }
    zval args[2], result;
    ZVAL_UNDEF(&result);
    ZVAL_COPY_VALUE(&args[0], ch);
    ZVAL_COPY_VALUE(&args[1], option);
    bool prev_guard = ZTG(reading_curl_info);
    ZTG(reading_curl_info) = true;
    zend_object *saved_ex = EG(exception);
    EG(exception) = NULL;
    zend_call_known_function(info, NULL, NULL, &result, 2, args, NULL);
    if (EG(exception)) {
        zend_clear_exception();
    }
    EG(exception) = saved_ex;
    ZTG(reading_curl_info) = prev_guard;
    size_t len = 0;
    if (Z_TYPE(result) == IS_STRING && Z_STRLEN(result) > 0) {
        len = zt_sanitize_http_url(Z_STRVAL(result), Z_STRLEN(result), out, out_cap);
    }
    zval_ptr_dtor(&result);
    return len;
}

static void zt_multi_http_try_resolve_url(zt_multi_http_t *e, zval *ch) {
    if (!e->url_unknown && (!e->url || e->url_len == 0) && ch && Z_TYPE_P(ch) == IS_OBJECT) {
        char eff[ZT_MAX_URL_LEN + 1];
        size_t elen = zt_curl_read_effective_url(ch, eff, sizeof(eff));
        if (elen > 0) {
            free(e->url);
            e->url = zt_memdup_z(eff, elen);
            e->url_len = e->url ? elen : 0;
        }
    }
}

static void zt_multi_http_free_entry(zt_multi_http_t *e) {
    free(e->url);
    free(e->caller);
    free(e->file);
    memset(e, 0, sizeof(*e));
}

/* Completions can be read late and in a different order from the transfers.
 * Use libcurl's own clock if the native extension exposes it. */
static uint64_t zt_multi_http_end_ns(const zt_multi_http_t *e, zval *ch, uint64_t fallback_ns) {
    zend_function *info = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("curl_getinfo"));
    zval *option = zend_get_constant_str(ZEND_STRL("CURLINFO_TOTAL_TIME_T"));
    if (!info || info->type != ZEND_INTERNAL_FUNCTION || !info->internal_function.module
        || strcmp(info->internal_function.module->name, "curl") != 0 || !option || Z_TYPE_P(option) != IS_LONG) {
        return fallback_ns;
    }
    zval args[2], result;
    ZVAL_UNDEF(&result);
    ZVAL_COPY_VALUE(&args[0], ch);
    ZVAL_COPY_VALUE(&args[1], option);
    bool prev_guard = ZTG(reading_curl_info);
    ZTG(reading_curl_info) = true;
    zend_object *saved_ex = EG(exception);
    EG(exception) = NULL;
    zend_call_known_function(info, NULL, NULL, &result, 2, args, NULL);
    if (EG(exception)) {
        zend_clear_exception();
    }
    EG(exception) = saved_ex;
    ZTG(reading_curl_info) = prev_guard;
    uint64_t end_ns = fallback_ns;
    if (Z_TYPE(result) == IS_LONG && Z_LVAL(result) >= 0
        && fallback_ns >= e->start_offset_ns
        && (uint64_t)Z_LVAL(result) <= (fallback_ns - e->start_offset_ns) / 1000
    ) {
        end_ns = e->start_offset_ns + (uint64_t)Z_LVAL(result) * 1000;
    }
    zval_ptr_dtor(&result);
    return end_ns;
}

static void zt_multi_http_finish_at(uint32_t idx, uint64_t fallback_end_ns) {
    zt_multi_http_t e = ZTG(multi_http)[idx];
    uint32_t last = ZTG(multi_http_count) - 1;
    if (idx != last) {
        ZTG(multi_http)[idx] = ZTG(multi_http)[last];
    }
    ZTG(multi_http_count) = last;

    if (e.started_exec) {
        if (zt_obj_is_live(e.ch_obj, e.ch_handle)) {
            zval ch_zv;
            ZVAL_OBJ(&ch_zv, e.ch_obj);
            zt_multi_http_try_resolve_url(&e, &ch_zv);
            if (!e.has_curl_time && e.has_done_ns) {
                uint64_t ref_ns = e.done_offset_ns < fallback_end_ns ? e.done_offset_ns : fallback_end_ns;
                e.done_offset_ns = zt_multi_http_end_ns(&e, &ch_zv, ref_ns);
                e.has_curl_time = true;
            }
        }
        if (e.url_unknown) {
            ZTG(http_dropped)++;
        } else if (e.url && e.url_len > 0) {
            uint64_t end_ns = e.has_done_ns && e.done_offset_ns < fallback_end_ns ? e.done_offset_ns : fallback_end_ns;
            uint64_t dur_ns = end_ns >= e.start_offset_ns ? (end_ns - e.start_offset_ns) : 0;
            /* Pass ownership of e.caller into zt_append_http_event. */
            char *caller = e.caller;
            e.caller = NULL;
            zt_append_http_event(
                e.url, e.url_len, e.start_offset_ns, dur_ns, 0,
                caller, e.caller_len, e.file, e.file_len, e.line, e.node_id, e.tx_flags
            );
        }
    }
    zt_multi_http_free_entry(&e);
}

static void zt_multi_http_finish_handle(zval *mh, zval *ch, uint64_t end_ns, bool completed) {
    ZVAL_DEREF(mh);
    ZVAL_DEREF(ch);
    if (Z_TYPE_P(mh) != IS_OBJECT || Z_TYPE_P(ch) != IS_OBJECT) {
        return;
    }
    for (uint32_t i = 0; i < ZTG(multi_http_count); i++) {
        zt_multi_http_t *e = &ZTG(multi_http)[i];
        if (e->mh_handle == Z_OBJ_HANDLE_P(mh) && e->ch_handle == Z_OBJ_HANDLE_P(ch)) {
            zt_multi_http_try_resolve_url(e, ch);
            /* Removing a still-running transfer cancels it. Keep that elapsed time. */
            if (e->has_curl_time && e->has_done_ns) {
                end_ns = e->done_offset_ns;
            } else if (completed || e->has_done_ns) {
                end_ns = zt_multi_http_end_ns(e, ch, end_ns);
                e->done_offset_ns = end_ns;
                e->has_done_ns = true;
                e->has_curl_time = true;
            }
            zt_multi_http_finish_at(i, end_ns);
            break;
        }
    }
}

static void zt_multi_http_remove_at(uint32_t idx) {
    zt_multi_http_t e = ZTG(multi_http)[idx];
    uint32_t last = ZTG(multi_http_count) - 1;
    if (idx != last) {
        ZTG(multi_http)[idx] = ZTG(multi_http)[last];
    }
    ZTG(multi_http_count) = last;
    zt_multi_http_free_entry(&e);
}

static void zt_multi_http_flush_all(uint64_t wall_ns) {
    uint32_t i = 0;
    while (i < ZTG(multi_http_count)) {
        if (ZTG(multi_http)[i].started_exec || !ZTG(worker_armed)) {
            zt_multi_http_finish_at(i, wall_ns);
        } else {
            i++;
        }
    }
}

static void zt_multi_http_prune_idle(void) {
    uint32_t i = 0;
    while (i < ZTG(multi_http_count)) {
        zt_multi_http_t *e = &ZTG(multi_http)[i];
        bool dead = e->started_exec
            || e->mh_handle >= EG(objects_store).top || !IS_OBJ_VALID(EG(objects_store).object_buckets[e->mh_handle])
            || !zt_obj_is_live(e->ch_obj, e->ch_handle);
        if (dead) {
            zt_multi_http_remove_at(i);
            continue;
        }
        /* Clear per-session caller/node references while keeping the pool membership. */
        free(e->url);
        e->url = NULL;
        e->url_len = 0;
        free(e->caller);
        e->caller = NULL;
        e->caller_len = 0;
        free(e->file);
        e->file = NULL;
        e->file_len = 0;
        e->line = 0;
        e->node_id = -1;
        e->has_done_ns = false;
        e->has_curl_time = false;
        e->url_unknown = false;
        e->tx_flags = 0;
        i++;
    }
}

static void zt_multi_http_free_all(void) {
    for (uint32_t i = 0; i < ZTG(multi_http_count); i++) {
        zt_multi_http_free_entry(&ZTG(multi_http)[i]);
    }
    free(ZTG(multi_http));
    ZTG(multi_http) = NULL;
    ZTG(multi_http_count) = 0;
    ZTG(multi_http_cap) = 0;
}

static void zt_update_multi_pool(zend_execute_data *ex, zval *retval, zt_http_kind kind) {
    if (kind == ZT_HTTP_CURL_MULTI_ADD) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2 && retval && Z_TYPE_P(retval) == IS_LONG && Z_LVAL_P(retval) == 0) {
            zval *mh = ZEND_CALL_ARG(ex, 1);
            zval *ch = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(mh) == IS_OBJECT && Z_TYPE_P(ch) == IS_OBJECT) {
                uint32_t mh_h = Z_OBJ_HANDLE_P(mh);
                uint32_t ch_h = Z_OBJ_HANDLE_P(ch);
                for (uint32_t i = 0; i < ZTG(multi_http_count); i++) {
                    if (ZTG(multi_http)[i].ch_handle == ch_h) {
                        zt_multi_http_remove_at(i);
                        break;
                    }
                }
                if (ZTG(multi_http_count) >= ZT_MAX_MULTI_HTTP) {
                    return;
                }
                if (ZTG(multi_http_count) >= ZTG(multi_http_cap)) {
                    uint32_t new_cap = ZTG(multi_http_cap) ? ZTG(multi_http_cap) * 2 : 16;
                    zt_multi_http_t *next = (zt_multi_http_t *)realloc(ZTG(multi_http), new_cap * sizeof(zt_multi_http_t));
                    if (!next) {
                        return;
                    }
                    ZTG(multi_http) = next;
                    ZTG(multi_http_cap) = new_cap;
                }
                zt_multi_http_t *e = &ZTG(multi_http)[ZTG(multi_http_count)++];
                memset(e, 0, sizeof(*e));
                e->mh_handle = mh_h;
                e->ch_handle = ch_h;
                e->ch_obj = Z_OBJ_P(ch);
                e->node_id = -1;
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_MULTI_REMOVE) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2 && retval && Z_TYPE_P(retval) == IS_LONG && Z_LVAL_P(retval) == 0) {
            zval *mh = ZEND_CALL_ARG(ex, 1);
            zval *ch = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(mh) == IS_OBJECT && Z_TYPE_P(ch) == IS_OBJECT) {
                uint32_t mh_h = Z_OBJ_HANDLE_P(mh);
                uint32_t ch_h = Z_OBJ_HANDLE_P(ch);
                for (uint32_t i = 0; i < ZTG(multi_http_count); i++) {
                    if (ZTG(multi_http)[i].mh_handle == mh_h && ZTG(multi_http)[i].ch_handle == ch_h) {
                        zt_multi_http_remove_at(i);
                        break;
                    }
                }
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_MULTI_CLOSE || kind == ZT_HTTP_CURL_MULTI_INIT) {
        zval *mh = kind == ZT_HTTP_CURL_MULTI_INIT ? retval : (ZEND_CALL_NUM_ARGS(ex) ? ZEND_CALL_ARG(ex, 1) : NULL);
        if (mh && Z_TYPE_P(mh) == IS_OBJECT) {
            uint32_t mh_h = Z_OBJ_HANDLE_P(mh);
            uint32_t i = 0;
            while (i < ZTG(multi_http_count)) {
                if (ZTG(multi_http)[i].mh_handle == mh_h) {
                    zt_multi_http_remove_at(i);
                } else {
                    i++;
                }
            }
        }
    }
}

static void zt_handle_session_start(zend_execute_data *ex, uint64_t dur_ns, uint32_t node_id) {
    ZTG(session_calls)++;
    ZTG(session_ns) += dur_ns;
    if (ZTG(session_calls) == 1 || dur_ns >= ZTG(session_max_ns)) {
        ZTG(session_max_ns) = dur_ns;
        ZTG(session_node) = node_id;
        char *caller_name = NULL;
        size_t caller_name_len = 0;
        const char *caller_file = "";
        size_t caller_file_len = 0;
        uint32_t caller_line = 0;
        zt_find_app_caller(ex, &caller_name, &caller_name_len, &caller_file, &caller_file_len, &caller_line, NULL);

        free(ZTG(session_caller));
        free(ZTG(session_file));
        if (caller_name) {
            ZTG(session_caller) = caller_name;
            ZTG(session_caller_len) = caller_name_len;
        } else {
            ZTG(session_caller) = strdup("{main}");
            ZTG(session_caller_len) = ZTG(session_caller) ? 6 : 0;
        }
        ZTG(session_file) = zt_memdup_z(caller_file, caller_file_len);
        ZTG(session_file_len) = ZTG(session_file) ? caller_file_len : 0;
        ZTG(session_line) = caller_line;
    }
}

/* PHP reuses object IDs after unset(). Every new handle must replace its previous URL. */
static void zt_set_curl_url(zval *ch, zval *value) {
    char clean[ZT_MAX_URL_LEN + 1];
    size_t len = value && Z_TYPE_P(value) == IS_STRING
        ? zt_sanitize_http_url(Z_STRVAL_P(value), Z_STRLEN_P(value), clean, sizeof(clean)) : 0;
    if (len) {
        zt_handle_map_put(&ZTG(curl_map), Z_OBJ_HANDLE_P(ch), clean, len, ZT_MAX_URL_LEN);
    } else {
        zt_handle_map_del(&ZTG(curl_map), Z_OBJ_HANDLE_P(ch));
    }
}

static void zt_update_curl_handle(zend_execute_data *ex, zval *retval, zt_http_kind kind) {
    if (kind == ZT_HTTP_CURL_INIT) {
        if (retval && Z_TYPE_P(retval) == IS_OBJECT) {
            zt_set_curl_url(retval, ZEND_CALL_NUM_ARGS(ex) ? ZEND_CALL_ARG(ex, 1) : NULL);
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_SETOPT) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 3 && retval && Z_TYPE_P(retval) == IS_TRUE) {
            zval *ch = ZEND_CALL_ARG(ex, 1);
            zval *opt = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(ch) == IS_OBJECT && Z_TYPE_P(opt) == IS_LONG && Z_LVAL_P(opt) == zt_get_curlopt_url()) {
                zt_set_curl_url(ch, ZEND_CALL_ARG(ex, 3));
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_SETOPT_ARRAY) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *ch = ZEND_CALL_ARG(ex, 1);
            zval *opts = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(ch) == IS_OBJECT && Z_TYPE_P(opts) == IS_ARRAY) {
                zval *val = zend_hash_index_find(Z_ARRVAL_P(opts), (zend_ulong)zt_get_curlopt_url());
                if (val) {
                    /* A failed batch may have stopped before or after CURLOPT_URL.
                     * Keep an unknown URL until reset or the next successful update. */
                    if (!retval || Z_TYPE_P(retval) != IS_TRUE) {
                        zt_handle_map_put(&ZTG(curl_map), Z_OBJ_HANDLE_P(ch), "", 0, ZT_MAX_URL_LEN);
                        return;
                    }
                    ZVAL_DEREF(val);
                    zt_set_curl_url(ch, val);
                }
            }
        }
        return;
    }
    /* curl_close() is a no-op on PHP 8. Only curl_reset() clears the URL. */
    if (kind == ZT_HTTP_CURL_RESET) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *ch = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(ch) == IS_OBJECT) {
                zt_handle_map_del(&ZTG(curl_map), Z_OBJ_HANDLE_P(ch));
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_COPY) {
        if (retval && Z_TYPE_P(retval) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *ch = ZEND_CALL_ARG(ex, 1);
            const char *url = NULL;
            size_t url_len = 0;
            if (Z_TYPE_P(ch) == IS_OBJECT && zt_handle_map_get(&ZTG(curl_map), Z_OBJ_HANDLE_P(ch), &url, &url_len)) {
                zt_handle_map_put(&ZTG(curl_map), Z_OBJ_HANDLE_P(retval), url, url_len, ZT_MAX_URL_LEN);
            } else {
                zt_handle_map_del(&ZTG(curl_map), Z_OBJ_HANDLE_P(retval));
            }
        }
        return;
    }
}

static void zt_handle_http(
    zend_execute_data *ex,
    zval *retval,
    zt_http_kind kind,
    uint64_t start_offset_ns,
    uint64_t dur_ns,
    uint64_t alloc_bytes,
    uint8_t tx_flags
) {
    if (kind >= ZT_HTTP_CURL_INIT && kind <= ZT_HTTP_CURL_COPY) {
        zt_update_curl_handle(ex, retval, kind);
        return;
    }
    if (kind == ZT_HTTP_CURL_EXEC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *ch = ZEND_CALL_ARG(ex, 1);
            const char *url = NULL;
            size_t url_len = 0;
            if (Z_TYPE_P(ch) == IS_OBJECT) {
                if (zt_handle_map_get(&ZTG(curl_map), Z_OBJ_HANDLE_P(ch), &url, &url_len)) {
                    if (url_len == 0) {
                        ZTG(http_dropped)++;
                        return;
                    }
                    zt_record_http_event(ex, url, url_len, start_offset_ns, dur_ns, alloc_bytes, tx_flags);
                } else {
                    char eff[ZT_MAX_URL_LEN + 1];
                    size_t elen = zt_curl_read_effective_url(ch, eff, sizeof(eff));
                    if (elen > 0) {
                        zt_record_http_event(ex, eff, elen, start_offset_ns, dur_ns, alloc_bytes, tx_flags);
                    }
                }
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_MULTI_ADD) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2 && retval && Z_TYPE_P(retval) == IS_LONG && Z_LVAL_P(retval) == 0) {
            zval *mh = ZEND_CALL_ARG(ex, 1);
            zval *ch = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(mh) == IS_OBJECT && Z_TYPE_P(ch) == IS_OBJECT) {
                uint32_t mh_h = Z_OBJ_HANDLE_P(mh);
                uint32_t ch_h = Z_OBJ_HANDLE_P(ch);
                for (uint32_t i = 0; i < ZTG(multi_http_count); i++) {
                    if (ZTG(multi_http)[i].ch_handle == ch_h) {
                        /* A previous pool can be destroyed without an explicit remove. */
                        zt_multi_http_finish_at(i, start_offset_ns);
                        break;
                    }
                }
                if (ZTG(multi_http_count) >= ZT_MAX_MULTI_HTTP) {
                    ZTG(http_dropped)++;
                    return;
                }
                if (ZTG(multi_http_count) >= ZTG(multi_http_cap)) {
                    uint32_t new_cap = ZTG(multi_http_cap) ? ZTG(multi_http_cap) * 2 : 16;
                    zt_multi_http_t *next = (zt_multi_http_t *)realloc(ZTG(multi_http), new_cap * sizeof(zt_multi_http_t));
                    if (!next) {
                        return;
                    }
                    ZTG(multi_http) = next;
                    ZTG(multi_http_cap) = new_cap;
                }
                char *caller_name = NULL;
                size_t caller_name_len = 0;
                const char *caller_file = "";
                size_t caller_file_len = 0;
                uint32_t caller_line = 0;
                int32_t node_id = -1;
                zt_find_app_caller(ex, &caller_name, &caller_name_len, &caller_file, &caller_file_len, &caller_line, &node_id);

                zt_multi_http_t *e = &ZTG(multi_http)[ZTG(multi_http_count)++];
                memset(e, 0, sizeof(*e));
                e->mh_handle = mh_h;
                e->ch_handle = ch_h;
                e->ch_obj = Z_OBJ_P(ch);
                e->caller = caller_name;
                e->caller_len = caller_name_len;
                e->file = zt_memdup_z(caller_file, caller_file_len);
                e->file_len = e->file ? caller_file_len : 0;
                e->line = caller_line;
                e->node_id = node_id;
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_MULTI_EXEC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *mh = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(mh) == IS_OBJECT) {
                uint32_t mh_h = Z_OBJ_HANDLE_P(mh);
                uint64_t end_offset_ns = start_offset_ns + dur_ns;
                bool all_done = false;
                if (ZEND_CALL_NUM_ARGS(ex) >= 2) {
                    zval *running = ZEND_CALL_ARG(ex, 2);
                    ZVAL_DEREF(running);
                    all_done = Z_TYPE_P(running) == IS_LONG && Z_LVAL_P(running) == 0
                        && retval && Z_TYPE_P(retval) == IS_LONG && Z_LVAL_P(retval) == 0;
                }
                for (uint32_t i = 0; i < ZTG(multi_http_count); i++) {
                    zt_multi_http_t *e = &ZTG(multi_http)[i];
                    if (e->mh_handle != mh_h || e->has_done_ns) {
                        continue;
                    }
                    if (!e->started_exec) {
                        e->started_exec = true;
                        e->tx_flags = tx_flags;
                        e->start_offset_ns = start_offset_ns;
                        if (!e->caller) {
                            const char *caller_file = "";
                            size_t caller_file_len = 0;
                            zt_find_app_caller(ex, &e->caller, &e->caller_len, &caller_file, &caller_file_len, &e->line, &e->node_id);
                            free(e->file);
                            e->file = zt_memdup_z(caller_file, caller_file_len);
                            e->file_len = e->file ? caller_file_len : 0;
                        }
                        const char *url = NULL;
                        size_t url_len = 0;
                        if (zt_handle_map_get(&ZTG(curl_map), e->ch_handle, &url, &url_len)) {
                            if (url_len == 0) {
                                e->url_unknown = true;
                            } else {
                                e->url = zt_memdup_z(url, url_len);
                                e->url_len = e->url ? url_len : 0;
                            }
                        }
                    }
                    if (all_done && !e->has_done_ns) {
                        e->done_offset_ns = end_offset_ns;
                        e->has_done_ns = true;
                        if (zt_obj_is_live(e->ch_obj, e->ch_handle)) {
                            zval ch_zv;
                            ZVAL_OBJ(&ch_zv, e->ch_obj);
                            e->done_offset_ns = zt_multi_http_end_ns(e, &ch_zv, end_offset_ns);
                            e->has_curl_time = true;
                            zt_multi_http_try_resolve_url(e, &ch_zv);
                        }
                    }
                }
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_MULTI_INFO_READ) {
        if (retval && Z_TYPE_P(retval) == IS_ARRAY) {
            zval *ch = zend_hash_str_find(Z_ARRVAL_P(retval), ZEND_STRL("handle"));
            if (ch) {
                zt_multi_http_finish_handle(ZEND_CALL_ARG(ex, 1), ch, start_offset_ns, true);
            }
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_MULTI_REMOVE) {
        if (retval && Z_TYPE_P(retval) == IS_LONG && Z_LVAL_P(retval) == 0) {
            zt_multi_http_finish_handle(ZEND_CALL_ARG(ex, 1), ZEND_CALL_ARG(ex, 2), start_offset_ns, false);
        }
        return;
    }
    if (kind == ZT_HTTP_CURL_MULTI_CLOSE || kind == ZT_HTTP_CURL_MULTI_INIT) {
        /* A newly allocated CurlMultiHandle may reuse an abandoned pool's object ID. */
        zval *mh = kind == ZT_HTTP_CURL_MULTI_INIT ? retval : (ZEND_CALL_NUM_ARGS(ex) ? ZEND_CALL_ARG(ex, 1) : NULL);
        if (mh && Z_TYPE_P(mh) == IS_OBJECT) {
            uint32_t mh_h = Z_OBJ_HANDLE_P(mh);
            uint32_t i = 0;
            while (i < ZTG(multi_http_count)) {
                if (ZTG(multi_http)[i].mh_handle == mh_h) {
                    zt_multi_http_finish_at(i, start_offset_ns);
                } else {
                    i++;
                }
            }
        }
        return;
    }
    if (kind == ZT_HTTP_FGC || kind == ZT_HTTP_STREAM) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(arg);
            if (Z_TYPE_P(arg) == IS_STRING) {
                char clean[ZT_MAX_URL_LEN + 1];
                size_t clen = zt_sanitize_http_url(Z_STRVAL_P(arg), Z_STRLEN_P(arg), clean, sizeof(clean));
                if (clen > 0) {
                    zt_record_http_event(ex, clean, clen, start_offset_ns, dur_ns, alloc_bytes, tx_flags);
                }
            }
        }
    }
}

/* ---- Native phpredis capture (privacy-preserving: commands, modes, counts only) ---- */

static void zt_append_redis_event(
    const char *cmd,
    const char *ops,
    uint8_t mode,
    bool discarded,
    bool failed,
    bool timed_out,
    uint32_t cmds,
    uint32_t keys,
    uint64_t start_offset_ns,
    uint64_t dur_ns,
    uint64_t alloc_bytes,
    char *caller_name,
    size_t caller_name_len,
    const char *caller_file,
    size_t caller_file_len,
    uint32_t caller_line,
    int32_t node_id,
    uint8_t tx_flags,
    uint32_t dtor_call
);

static void zt_redis_batch_free(zt_redis_batch_t *b) {
    if (!b) return;
    free(b->slots);
    free(b->nested_can_false);
    free(b->caller);
    free(b->file);
    free(b);
}

static void zt_redis_batch_push_slot(
    zt_redis_batch_t *b,
    bool is_nested_multi,
    bool can_false,
    uint32_t nested_start,
    uint32_t nested_count
) {
    if (b->slots_overflow || b->slot_count >= ZT_MAX_REDIS_BATCH_SLOTS) {
        b->slots_overflow = true;
        return;
    }
    if (b->slot_count >= b->slot_cap) {
        uint32_t new_cap = b->slot_cap ? b->slot_cap * 2U : 16U;
        if (new_cap > ZT_MAX_REDIS_BATCH_SLOTS) {
            new_cap = ZT_MAX_REDIS_BATCH_SLOTS;
        }
        zt_redis_slot_t *next = (zt_redis_slot_t *)realloc(b->slots, new_cap * sizeof(zt_redis_slot_t));
        if (!next) {
            b->slots_overflow = true;
            return;
        }
        b->slots = next;
        b->slot_cap = new_cap;
    }
    zt_redis_slot_t *s = &b->slots[b->slot_count++];
    s->is_nested_multi = is_nested_multi ? 1U : 0U;
    s->can_false = can_false ? 1U : 0U;
    s->nested_start = nested_start;
    s->nested_count = nested_count;
}

static void zt_redis_batch_push_nested_cmd(zt_redis_batch_t *b, bool can_false) {
    b->cur_nested_cmds++;
    if (b->slots_overflow || b->nested_count >= ZT_MAX_REDIS_BATCH_SLOTS) {
        b->slots_overflow = true;
        return;
    }
    if (b->nested_count >= b->nested_cap) {
        uint32_t new_cap = b->nested_cap ? b->nested_cap * 2U : 16U;
        if (new_cap > ZT_MAX_REDIS_BATCH_SLOTS) {
            new_cap = ZT_MAX_REDIS_BATCH_SLOTS;
        }
        uint8_t *next = (uint8_t *)realloc(b->nested_can_false, new_cap * sizeof(uint8_t));
        if (!next) {
            b->slots_overflow = true;
            return;
        }
        b->nested_can_false = next;
        b->nested_cap = new_cap;
    }
    b->nested_can_false[b->nested_count++] = can_false ? 1U : 0U;
}

static void zt_redis_batch_zval_dtor(zval *zv) {
    if (Z_TYPE_P(zv) == IS_PTR) {
        zt_redis_batch_t *b = (zt_redis_batch_t *)Z_PTR_P(zv);
        if (ZTG(active) && b->started_active && b->queued_cmds > 0) {
            char *caller = b->caller;
            size_t caller_len = b->caller_len;
            b->caller = NULL;
            b->caller_len = 0;
            zt_append_redis_event(
                b->mode == 2 ? "PIPELINE" : "MULTI",
                b->primary_cmd,
                b->mode,
                true,
                false,
                false,
                b->queued_cmds,
                b->queued_keys,
                b->start_ns,
                b->queued_ns,
                b->queued_alloc,
                caller,
                caller_len,
                b->file,
                b->file_len,
                b->line,
                b->node_id,
                b->tx_flags,
                b->dtor_call
            );
            b->started_active = false;
            b->queued_cmds = 0;
        }
        zt_redis_batch_free(b);
    }
}

static zt_redis_batch_t *zt_redis_batch_find(zend_object *obj) {
    if (!obj || !ZTG(redis_batches)) {
        return NULL;
    }
    zval *zv = zend_hash_index_find(ZTG(redis_batches), zend_object_to_weakref_key(obj));
    return (zv && Z_TYPE_P(zv) == IS_PTR) ? (zt_redis_batch_t *)Z_PTR_P(zv) : NULL;
}

static void zt_redis_batch_delete(zend_object *obj) {
    if (obj && ZTG(redis_batches)) {
        zend_weakrefs_hash_del(ZTG(redis_batches), obj);
    }
}

static zt_redis_batch_t *zt_redis_batch_get_or_create(zend_object *obj, uint8_t mode) {
    zt_redis_batch_t *existing = zt_redis_batch_find(obj);
    if (existing) {
        /* Calling multi() inside an open pipeline queues an atomic block inside the pipeline. */
        if (existing->mode == 2U && mode == 1U) {
            if (!existing->in_nested_multi) {
                existing->in_nested_multi = true;
                existing->cur_nested_start = existing->nested_count;
                existing->cur_nested_cmds = 0;
            }
        } else {
            existing->mode = mode;
        }
        return existing;
    }
    if (!ZTG(redis_batches)) {
        HashTable *ht = (HashTable *)pemalloc(sizeof(HashTable), 1);
        zend_hash_init(ht, 8, NULL, zt_redis_batch_zval_dtor, 1);
        ZTG(redis_batches) = ht;
    }
    zt_redis_batch_t *b = (zt_redis_batch_t *)calloc(1, sizeof(zt_redis_batch_t));
    if (!b) {
        return NULL;
    }
    b->mode = mode;
    b->node_id = -1;
    zval zv;
    ZVAL_PTR(&zv, b);
    if (!zend_weakrefs_hash_add(ZTG(redis_batches), obj, &zv)) {
        free(b);
        return NULL;
    }
    return b;
}

static bool zt_redis_cmd_can_return_false(const char *cmd) {
    /* Commands that legitimately return false on cache miss, empty queue, or conditional no-op. */
    return strcmp(cmd, "GET") == 0
        || strcmp(cmd, "GETSET") == 0
        || strcmp(cmd, "GETDEL") == 0
        || strcmp(cmd, "GETEX") == 0
        || strcmp(cmd, "GETWITHMETA") == 0
        || strcmp(cmd, "DELIFEQ") == 0
        || strcmp(cmd, "SET") == 0
        || strcmp(cmd, "SETNX") == 0
        || strcmp(cmd, "MSETNX") == 0
        || strcmp(cmd, "HGET") == 0
        || strcmp(cmd, "HGETDEL") == 0
        || strcmp(cmd, "HGETEX") == 0
        || strcmp(cmd, "HSETEX") == 0
        || strcmp(cmd, "HGETWITHMETA") == 0
        || strcmp(cmd, "HSETNX") == 0
        || strcmp(cmd, "HEXISTS") == 0
        || strcmp(cmd, "HRANDFIELD") == 0
        || strcmp(cmd, "LPOP") == 0
        || strcmp(cmd, "RPOP") == 0
        || strcmp(cmd, "LINDEX") == 0
        || strcmp(cmd, "LPOS") == 0
        || strcmp(cmd, "LMOVE") == 0
        || strcmp(cmd, "BLMOVE") == 0
        || strcmp(cmd, "LMPOP") == 0
        || strcmp(cmd, "BLMPOP") == 0
        || strcmp(cmd, "RPOPLPUSH") == 0
        || strcmp(cmd, "BRPOPLPUSH") == 0
        || strcmp(cmd, "BLPOP") == 0
        || strcmp(cmd, "BRPOP") == 0
        || strcmp(cmd, "SPOP") == 0
        || strcmp(cmd, "SRANDMEMBER") == 0
        || strcmp(cmd, "SISMEMBER") == 0
        || strcmp(cmd, "SMOVE") == 0
        || strcmp(cmd, "ZSCORE") == 0
        || strcmp(cmd, "ZRANK") == 0
        || strcmp(cmd, "ZREVRANK") == 0
        || strcmp(cmd, "ZRANDMEMBER") == 0
        || strcmp(cmd, "ZMPOP") == 0
        || strcmp(cmd, "BZMPOP") == 0
        || strcmp(cmd, "GEODIST") == 0
        || strcmp(cmd, "VEMB") == 0
        || strcmp(cmd, "VGETATTR") == 0
        || strcmp(cmd, "VINFO") == 0
        || strcmp(cmd, "VISMEMBER") == 0
        || strcmp(cmd, "VLINKS") == 0
        || strcmp(cmd, "VRANDMEMBER") == 0
        || strcmp(cmd, "VRANGE") == 0
        || strcmp(cmd, "VSIM") == 0
        || strcmp(cmd, "EXISTS") == 0
        || strcmp(cmd, "EXPIRE") == 0
        || strcmp(cmd, "PEXPIRE") == 0
        || strcmp(cmd, "EXPIREAT") == 0
        || strcmp(cmd, "PEXPIREAT") == 0
        || strcmp(cmd, "EXPIREMEMBER") == 0
        || strcmp(cmd, "EXPIREMEMBERAT") == 0
        || strcmp(cmd, "PERSIST") == 0
        || strcmp(cmd, "RENAMENX") == 0
        || strcmp(cmd, "COPY") == 0
        || strcmp(cmd, "MOVE") == 0
        || strcmp(cmd, "RANDOMKEY") == 0
        || strcmp(cmd, "DUMP") == 0
        || strcmp(cmd, "SCAN") == 0
        || strcmp(cmd, "HSCAN") == 0
        || strcmp(cmd, "SSCAN") == 0
        || strcmp(cmd, "ZSCAN") == 0
        || strcmp(cmd, "EVAL") == 0
        || strcmp(cmd, "EVALSHA") == 0
        || strcmp(cmd, "EVAL_RO") == 0
        || strcmp(cmd, "EVALSHA_RO") == 0
        || strcmp(cmd, "FCALL") == 0
        || strcmp(cmd, "FCALL_RO") == 0
        || strcmp(cmd, "RAW") == 0;
}

static bool zt_redis_read_last_error_hash(zend_object *obj, bool *out_has_err, uint64_t *out_hash) {
    *out_has_err = false;
    *out_hash = 0;
    if (!obj || !obj->ce) {
        return false;
    }
    zend_class_entry *ce = obj->ce;
    while (ce && ce->name
        && strcasecmp(ZSTR_VAL(ce->name), "Redis") != 0
        && strcasecmp(ZSTR_VAL(ce->name), "RedisCluster") != 0) {
        ce = ce->parent;
    }
    if (!ce) {
        return false;
    }
    zend_function *fn = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("getlasterror"));
    if (!fn || fn->type != ZEND_INTERNAL_FUNCTION) {
        return false;
    }
    bool prev_guard = ZTG(reading_curl_info);
    ZTG(reading_curl_info) = true;
    zend_object *saved_ex = EG(exception);
    EG(exception) = NULL;
    zval rv;
    ZVAL_UNDEF(&rv);
    zend_call_known_function(fn, obj, obj->ce, &rv, 0, NULL, NULL);
    if (EG(exception)) {
        zend_clear_exception();
    }
    EG(exception) = saved_ex;
    ZTG(reading_curl_info) = prev_guard;
    if (Z_TYPE(rv) == IS_STRING && Z_STRLEN(rv) > 0) {
        *out_has_err = true;
        *out_hash = zt_fnv1a_bytes(14695981039346656037ULL, Z_STRVAL(rv), Z_STRLEN(rv));
    }
    zval_ptr_dtor(&rv);
    return true;
}

static void zt_redis_scan_exec_results(
    HashTable *ht,
    const zt_redis_batch_t *b,
    bool *out_any_false,
    bool *out_strict_false,
    bool *out_nested_aborted
) {
    uint32_t reply_count = zend_hash_num_elements(ht);
    bool slots_aligned = !b->slots_overflow && (reply_count == b->slot_count);
    uint32_t slot = 0;
    zval *val;
    ZEND_HASH_FOREACH_VAL(ht, val) {
        ZVAL_DEREF(val);
        uint32_t cur_slot = slot++;
        if (slots_aligned && cur_slot < b->slot_count && b->slots[cur_slot].is_nested_multi) {
            const zt_redis_slot_t *s = &b->slots[cur_slot];
            /* Aborted WATCH/MULTI inside pipeline() returns false, null, or an empty/short array
             * (phpredis returns [[]] without setting getLastError()). */
            if (Z_TYPE_P(val) == IS_FALSE || Z_TYPE_P(val) == IS_NULL) {
                *out_nested_aborted = true;
                *out_any_false = true;
                *out_strict_false = true;
            } else if (Z_TYPE_P(val) == IS_ARRAY) {
                uint32_t inner_count = zend_hash_num_elements(Z_ARRVAL_P(val));
                if (s->nested_count > 0 && inner_count < s->nested_count) {
                    *out_nested_aborted = true;
                }
                bool inner_aligned = (inner_count == s->nested_count)
                    && (s->nested_start + s->nested_count <= b->nested_count);
                uint32_t local_idx = 0;
                zval *inner;
                ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(val), inner) {
                    ZVAL_DEREF(inner);
                    uint32_t nidx = local_idx++;
                    if (Z_TYPE_P(inner) == IS_FALSE) {
                        *out_any_false = true;
                        if (inner_aligned && !b->nested_can_false[s->nested_start + nidx]) {
                            *out_strict_false = true;
                        }
                    }
                } ZEND_HASH_FOREACH_END();
            }
        } else if (Z_TYPE_P(val) == IS_FALSE) {
            *out_any_false = true;
            if (slots_aligned && cur_slot < b->slot_count && !b->slots[cur_slot].can_false) {
                *out_strict_false = true;
            }
        } else if (!slots_aligned && Z_TYPE_P(val) == IS_ARRAY) {
            zval *inner;
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(val), inner) {
                ZVAL_DEREF(inner);
                if (Z_TYPE_P(inner) == IS_FALSE) {
                    *out_any_false = true;
                }
            } ZEND_HASH_FOREACH_END();
        }
    } ZEND_HASH_FOREACH_END();
}

static void zt_redis_format_cmd(zend_execute_data *ex, zt_redis_kind kind, char out[28]) {
    const char *src = NULL;
    size_t len = 0;
    if (kind == ZT_REDIS_CMD_RAW) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(arg);
            if (Z_TYPE_P(arg) == IS_STRING) {
                src = Z_STRVAL_P(arg);
                len = Z_STRLEN_P(arg);
            } else {
                memcpy(out, "RAW", 4);
                return;
            }
        } else {
            memcpy(out, "RAW", 4);
            return;
        }
    } else if (ex->func && ex->func->common.function_name) {
        src = ZSTR_VAL(ex->func->common.function_name);
        len = ZSTR_LEN(ex->func->common.function_name);
        if (strcasecmp(src, "delete") == 0) {
            memcpy(out, "DEL", 4);
            return;
        }
        if (strcasecmp(src, "getMultiple") == 0) {
            memcpy(out, "MGET", 5);
            return;
        }
        if (strcasecmp(src, "sAddArray") == 0) {
            memcpy(out, "SADD", 5);
            return;
        }
        if (strcasecmp(src, "getKeys") == 0) {
            memcpy(out, "KEYS", 5);
            return;
        }
    }
    size_t pos = 0;
    bool valid = src && len > 0;
    for (size_t i = 0; valid && i < len && pos < 27; i++) {
        unsigned char c = (unsigned char)src[i];
        if (c >= 'a' && c <= 'z') {
            out[pos++] = (char)(c - 32);
        } else if ((c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '_' || c == '-') {
            out[pos++] = (char)c;
        } else if (kind == ZT_REDIS_CMD_RAW) {
            valid = false;
        }
    }
    if (!valid || pos == 0) {
        memcpy(out, "RAW", 4);
        return;
    }
    out[pos] = '\0';
}

static bool zt_zval_nonneg_number(zval *arg, zend_long *out_lval) {
    if (!arg) {
        return false;
    }
    if (Z_TYPE_P(arg) == IS_LONG) {
        if (Z_LVAL_P(arg) < 0) return false;
        if (out_lval) *out_lval = Z_LVAL_P(arg);
        return true;
    }
    if (Z_TYPE_P(arg) == IS_DOUBLE) {
        if (!zend_finite(Z_DVAL_P(arg)) || Z_DVAL_P(arg) < 0.0) return false;
        if (out_lval) *out_lval = (zend_long)Z_DVAL_P(arg);
        return true;
    }
    if (Z_TYPE_P(arg) == IS_STRING) {
        zend_long lval = 0;
        double dval = 0.0;
        uint8_t type = is_numeric_string(Z_STRVAL_P(arg), Z_STRLEN_P(arg), &lval, &dval, 0);
        if (type == IS_LONG) {
            if (lval < 0) return false;
            if (out_lval) *out_lval = lval;
            return true;
        }
        if (type == IS_DOUBLE) {
            if (!zend_finite(dval) || dval < 0.0) return false;
            if (out_lval) *out_lval = (zend_long)dval;
            return true;
        }
    }
    return false;
}

static uint32_t zt_redis_key_count(zend_execute_data *ex, zt_redis_kind kind) {
    uint32_t nargs = ZEND_CALL_NUM_ARGS(ex);
    if (kind == ZT_REDIS_CMD_SINGLE || kind == ZT_REDIS_CMD_STREAM_GROUP) {
        return nargs >= 1 ? 1U : 0U;
    }
    if (kind == ZT_REDIS_CMD_MULTI_ARR || kind == ZT_REDIS_CMD_STREAM_READ) {
        if (nargs >= 1) {
            zval *a = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(a);
            if (Z_TYPE_P(a) == IS_ARRAY) {
                return zend_hash_num_elements(Z_ARRVAL_P(a));
            }
        }
        return 0U;
    }
    if (kind == ZT_REDIS_CMD_STREAM_READGROUP) {
        if (nargs >= 3) {
            zval *a = ZEND_CALL_ARG(ex, 3);
            ZVAL_DEREF(a);
            if (Z_TYPE_P(a) == IS_ARRAY) {
                return zend_hash_num_elements(Z_ARRVAL_P(a));
            }
        }
        return 0U;
    }
    if (kind == ZT_REDIS_CMD_MULTI_VAR) {
        if (nargs == 1) {
            zval *a = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(a);
            if (Z_TYPE_P(a) == IS_ARRAY) {
                return zend_hash_num_elements(Z_ARRVAL_P(a));
            }
        }
        return nargs;
    }
    if (kind == ZT_REDIS_CMD_EVAL) {
        if (nargs >= 3) {
            zval *nk = ZEND_CALL_ARG(ex, 3);
            ZVAL_DEREF(nk);
            zend_long lval = 0;
            if (zt_zval_nonneg_number(nk, &lval) && lval > 0) {
                return (uint32_t)lval;
            }
        }
        return 0U;
    }
    return 0U;
}

static bool zt_redis_is_blocking_stream_read(zend_execute_data *ex, zt_redis_kind kind) {
    uint32_t block_arg_idx = (kind == ZT_REDIS_CMD_STREAM_READ)
        ? 3U
        : ((kind == ZT_REDIS_CMD_STREAM_READGROUP) ? 5U : 0U);
    if (block_arg_idx == 0U || ZEND_CALL_NUM_ARGS(ex) < block_arg_idx) {
        return false;
    }
    zval *arg = ZEND_CALL_ARG(ex, block_arg_idx);
    ZVAL_DEREF(arg);
    return zt_zval_nonneg_number(arg, NULL);
}

static void zt_append_redis_event(
    const char *cmd,
    const char *ops,
    uint8_t mode,
    bool discarded,
    bool failed,
    bool timed_out,
    uint32_t cmds,
    uint32_t keys,
    uint64_t start_offset_ns,
    uint64_t dur_ns,
    uint64_t alloc_bytes,
    char *caller_name,
    size_t caller_name_len,
    const char *caller_file,
    size_t caller_file_len,
    uint32_t caller_line,
    int32_t node_id,
    uint8_t tx_flags,
    uint32_t dtor_call
) {
    if (ZTG(redis_count) >= ZT_MAX_REDIS_EVENTS) {
        ZTG(redis_dropped)++;
        free(caller_name);
        return;
    }
    if (ZTG(redis_count) >= ZTG(redis_cap)) {
        uint32_t new_cap = ZTG(redis_cap) ? ZTG(redis_cap) * 2 : 32;
        zt_redis_event_t *next = (zt_redis_event_t *)realloc(ZTG(redis_events), new_cap * sizeof(zt_redis_event_t));
        if (!next) {
            free(caller_name);
            return;
        }
        ZTG(redis_events) = next;
        ZTG(redis_cap) = new_cap;
    }
    zt_redis_event_t *ev = &ZTG(redis_events)[ZTG(redis_count)++];
    memset(ev, 0, sizeof(*ev));
    snprintf(ev->cmd, sizeof(ev->cmd), "%s", cmd ? cmd : "RAW");
    if (ops && ops[0] != '\0' && ops[0] != '*') {
        snprintf(ev->ops, sizeof(ev->ops), "%s", ops);
    }
    ev->mode = mode;
    ev->discarded = discarded;
    ev->failed = failed;
    ev->timed_out = timed_out;
    ev->tx_flags = tx_flags;
    ev->cmds = cmds;
    ev->keys = keys;
    ev->start_ns = start_offset_ns;
    ev->ns = dur_ns;
    ev->alloc = alloc_bytes;
    if (caller_name) {
        ev->caller = caller_name;
        ev->caller_len = caller_name_len;
    } else {
        ev->caller = strdup("{main}");
        ev->caller_len = ev->caller ? 6 : 0;
    }
    ev->file = zt_memdup_z(caller_file ? caller_file : "", caller_file_len);
    ev->file_len = ev->file ? caller_file_len : 0;
    ev->line = caller_line;
    ev->node_id = node_id;
    ev->dtor_call = dtor_call;
    ZTG(total_redis_ns) += dur_ns;
}

static void zt_redis_flush_abandoned(void) {
    if (ZTG(programmatic) || !ZTG(redis_batches) || zend_hash_num_elements(ZTG(redis_batches)) == 0) {
        return;
    }
    zval *zv;
    ZEND_HASH_FOREACH_VAL(ZTG(redis_batches), zv) {
        if (Z_TYPE_P(zv) != IS_PTR) continue;
        zt_redis_batch_t *b = (zt_redis_batch_t *)Z_PTR_P(zv);
        if (b->started_active && b->queued_cmds > 0) {
            char *caller = b->caller;
            size_t caller_len = b->caller_len;
            b->caller = NULL;
            b->caller_len = 0;
            zt_append_redis_event(
                b->mode == 2 ? "PIPELINE" : "MULTI",
                b->primary_cmd,
                b->mode,
                true,
                false,
                false,
                b->queued_cmds,
                b->queued_keys,
                b->start_ns,
                b->queued_ns,
                b->queued_alloc,
                caller,
                caller_len,
                b->file,
                b->file_len,
                b->line,
                b->node_id,
                b->tx_flags,
                b->dtor_call
            );
            b->started_active = false;
            b->queued_cmds = 0;
            b->queued_keys = 0;
            b->queued_ns = 0;
            b->queued_alloc = 0;
            b->primary_cmd[0] = '\0';
        }
    } ZEND_HASH_FOREACH_END();
}

static void zt_redis_batches_prune_idle(void) {
    if (!ZTG(redis_batches)) {
        return;
    }
    zval *zv;
    ZEND_HASH_FOREACH_VAL(ZTG(redis_batches), zv) {
        if (Z_TYPE_P(zv) != IS_PTR) continue;
        zt_redis_batch_t *b = (zt_redis_batch_t *)Z_PTR_P(zv);
        free(b->caller);
        b->caller = NULL;
        b->caller_len = 0;
        free(b->file);
        b->file = NULL;
        b->file_len = 0;
        b->line = 0;
        b->node_id = -1;
        b->started_active = false;
        b->dtor_call = 0;
        b->tx_flags = 0;
    } ZEND_HASH_FOREACH_END();
}

static void zt_update_redis_idle(zend_execute_data *ex, zval *retval, zt_redis_kind kind) {
    zend_object *obj = zt_sql_receiver(ex);
    if (!obj) {
        return;
    }
    if (kind == ZT_REDIS_RESET || kind == ZT_REDIS_EXEC || kind == ZT_REDIS_DISCARD) {
        if ((kind == ZT_REDIS_EXEC || kind == ZT_REDIS_DISCARD)
            && retval && Z_TYPE_P(retval) == IS_OBJECT && Z_OBJ_P(retval) == obj) {
            /* Queued inner EXEC/DISCARD inside an open pipeline: keep the outer batch alive. */
            zt_redis_batch_t *b = zt_redis_batch_find(obj);
            if (b && b->in_nested_multi) {
                b->in_nested_multi = false;
                if (kind == ZT_REDIS_EXEC) {
                    zt_redis_batch_push_slot(b, true, false, b->cur_nested_start, b->cur_nested_cmds);
                } else {
                    zt_redis_batch_push_slot(b, false, false, 0, 0);
                }
                b->cur_nested_cmds = 0;
            }
            return;
        }
        zt_redis_batch_delete(obj);
        return;
    }
    if (kind == ZT_REDIS_PIPELINE || kind == ZT_REDIS_MULTI) {
        if (!retval || Z_TYPE_P(retval) != IS_OBJECT) {
            return;
        }
        uint8_t mode = (kind == ZT_REDIS_PIPELINE) ? 2U : 1U;
        if (kind == ZT_REDIS_MULTI && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(arg);
            if (Z_TYPE_P(arg) == IS_LONG) {
                if (Z_LVAL_P(arg) == 0) {
                    zt_redis_batch_delete(obj);
                    return;
                }
                if (Z_LVAL_P(arg) == 2) {
                    mode = 2U;
                }
            }
        }
        zt_redis_batch_get_or_create(obj, mode);
        return;
    }
    zt_redis_batch_t *b = zt_redis_batch_find(obj);
    if (!b) {
        return;
    }
    char cmd[28];
    zt_redis_format_cmd(ex, kind, cmd);
    if (b->in_nested_multi) {
        zt_redis_batch_push_nested_cmd(b, zt_redis_cmd_can_return_false(cmd));
    } else {
        zt_redis_batch_push_slot(b, false, zt_redis_cmd_can_return_false(cmd), 0, 0);
    }
    b->queued_cmds++;
    b->queued_keys += zt_redis_key_count(ex, kind);
    if (b->primary_cmd[0] == '\0') {
        snprintf(b->primary_cmd, sizeof(b->primary_cmd), "%s", cmd);
    } else if (b->primary_cmd[0] != '*' && strcmp(b->primary_cmd, cmd) != 0) {
        b->primary_cmd[0] = '*';
        b->primary_cmd[1] = '\0';
    }
}

static void zt_handle_redis(
    zend_execute_data *ex,
    zval *retval,
    zt_redis_kind kind,
    uint64_t start_offset_ns,
    uint64_t dur_ns,
    uint64_t alloc_bytes,
    uint8_t tx_flags,
    bool pre_has_err,
    uint64_t pre_err_hash
) {
    zend_object *obj = zt_sql_receiver(ex);
    if (!obj) {
        return;
    }
    if (kind == ZT_REDIS_RESET) {
        zt_redis_batch_delete(obj);
        return;
    }
    zt_stack_t *stack = ZTG(current_stack);
    uint32_t cur_dtor = stack ? stack->active_dtor_call : 0;

    if (kind == ZT_REDIS_PIPELINE || kind == ZT_REDIS_MULTI) {
        if (!retval || Z_TYPE_P(retval) != IS_OBJECT) {
            return;
        }
        uint8_t mode = (kind == ZT_REDIS_PIPELINE) ? 2U : 1U;
        if (kind == ZT_REDIS_MULTI && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(arg);
            if (Z_TYPE_P(arg) == IS_LONG) {
                if (Z_LVAL_P(arg) == 0) {
                    zt_redis_batch_delete(obj);
                    return;
                }
                if (Z_LVAL_P(arg) == 2) {
                    mode = 2U;
                }
            }
        }
        zt_redis_batch_t *b = zt_redis_batch_get_or_create(obj, mode);
        if (!b) {
            return;
        }
        if (!b->started_active) {
            b->started_active = true;
            b->start_ns = start_offset_ns;
            b->tx_flags = tx_flags;
            b->dtor_call = cur_dtor;
            const char *caller_file = "";
            size_t caller_file_len = 0;
            zt_find_app_caller(ex, &b->caller, &b->caller_len, &caller_file, &caller_file_len, &b->line, &b->node_id);
            free(b->file);
            b->file = zt_memdup_z(caller_file, caller_file_len);
            b->file_len = b->file ? caller_file_len : 0;
        }
        b->queued_ns += dur_ns;
        b->queued_alloc += alloc_bytes;
        return;
    }

    if (kind == ZT_REDIS_EXEC || kind == ZT_REDIS_DISCARD) {
        zt_redis_batch_t *b = zt_redis_batch_find(obj);
        if (!b) {
            return;
        }
        if (retval && Z_TYPE_P(retval) == IS_OBJECT && Z_OBJ_P(retval) == obj) {
            /* Queued inner EXEC/DISCARD inside an open pipeline: keep accumulating into outer batch. */
            if (b->in_nested_multi) {
                b->in_nested_multi = false;
                if (kind == ZT_REDIS_EXEC) {
                    zt_redis_batch_push_slot(b, true, false, b->cur_nested_start, b->cur_nested_cmds);
                } else {
                    zt_redis_batch_push_slot(b, false, false, 0, 0);
                }
                b->cur_nested_cmds = 0;
            }
            b->queued_ns += dur_ns;
            b->queued_alloc += alloc_bytes;
            b->tx_flags |= tx_flags;
            return;
        }
        bool discarded = (kind == ZT_REDIS_DISCARD);
        bool failed = (!retval || Z_TYPE_P(retval) == IS_FALSE || EG(exception) != NULL);
        if (!discarded && !failed && retval && Z_TYPE_P(retval) == IS_ARRAY) {
            bool any_false = false;
            bool strict_false = false;
            bool nested_aborted = false;
            zt_redis_scan_exec_results(Z_ARRVAL_P(retval), b, &any_false, &strict_false, &nested_aborted);
            if (nested_aborted) {
                failed = true;
            } else if (any_false) {
                bool after_has_err = false;
                uint64_t after_err_hash = 0;
                if (zt_redis_read_last_error_hash(obj, &after_has_err, &after_err_hash) && after_has_err) {
                    if (!b->pre_has_err || after_err_hash != b->pre_err_hash || strict_false) {
                        failed = true;
                    }
                }
            }
        }
        char *caller_name = NULL;
        size_t caller_name_len = 0;
        const char *caller_file = "";
        size_t caller_file_len = 0;
        uint32_t caller_line = 0;
        int32_t node_id = -1;
        uint64_t ev_start_ns = start_offset_ns;
        uint64_t ev_dur_ns = dur_ns;
        uint64_t ev_alloc = alloc_bytes;
        uint8_t ev_tx = tx_flags;
        uint32_t ev_dtor = cur_dtor;
        char ops[28];
        memcpy(ops, b->primary_cmd, sizeof(ops));
        uint8_t mode = b->mode;
        uint32_t cmds = b->queued_cmds;
        uint32_t keys = b->queued_keys;

        if (b->started_active) {
            ev_start_ns = b->start_ns;
            ev_dur_ns = b->queued_ns + dur_ns;
            ev_alloc = b->queued_alloc + alloc_bytes;
            ev_tx |= b->tx_flags;
            if (b->dtor_call) ev_dtor = b->dtor_call;
            caller_name = b->caller;
            caller_name_len = b->caller_len;
            b->caller = NULL;
            b->caller_len = 0;
            caller_file = b->file ? b->file : "";
            caller_file_len = b->file_len;
            caller_line = b->line;
            node_id = b->node_id;
        } else {
            zt_find_app_caller(ex, &caller_name, &caller_name_len, &caller_file, &caller_file_len, &caller_line, &node_id);
        }

        zt_append_redis_event(
            mode == 2 ? "PIPELINE" : "MULTI",
            ops,
            mode,
            discarded,
            failed,
            false,
            cmds,
            keys,
            ev_start_ns,
            ev_dur_ns,
            ev_alloc,
            caller_name,
            caller_name_len,
            caller_file,
            caller_file_len,
            caller_line,
            node_id,
            ev_tx,
            ev_dtor
        );
        b->started_active = false;
        b->queued_cmds = 0;
        zt_redis_batch_delete(obj);
        return;
    }

    char cmd[28];
    zt_redis_format_cmd(ex, kind, cmd);
    uint32_t key_count = zt_redis_key_count(ex, kind);

    zt_redis_batch_t *b = zt_redis_batch_find(obj);
    if (b) {
        if (b->in_nested_multi) {
            zt_redis_batch_push_nested_cmd(b, zt_redis_cmd_can_return_false(cmd));
        } else {
            zt_redis_batch_push_slot(b, false, zt_redis_cmd_can_return_false(cmd), 0, 0);
        }
        b->queued_cmds++;
        b->queued_keys += key_count;
        b->queued_ns += dur_ns;
        b->queued_alloc += alloc_bytes;
        b->tx_flags |= tx_flags;
        if (b->primary_cmd[0] == '\0') {
            snprintf(b->primary_cmd, sizeof(b->primary_cmd), "%s", cmd);
        } else if (b->primary_cmd[0] != '*' && strcmp(b->primary_cmd, cmd) != 0) {
            b->primary_cmd[0] = '*';
            b->primary_cmd[1] = '\0';
        }
        return;
    }

    bool is_failed = (EG(exception) != NULL);
    bool is_timed_out = false;
    if (kind == ZT_REDIS_CMD_STREAM_READ || kind == ZT_REDIS_CMD_STREAM_READGROUP) {
        zval *rv = retval;
        if (rv) {
            ZVAL_DEREF(rv);
        }
        if (!rv || Z_TYPE_P(rv) == IS_FALSE) {
            is_failed = true;
        } else if (!is_failed && zt_redis_is_blocking_stream_read(ex, kind)) {
            if (Z_TYPE_P(rv) == IS_NULL
                || (Z_TYPE_P(rv) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(rv)) == 0)) {
                is_timed_out = true;
            }
        }
    } else if (kind == ZT_REDIS_CMD_STREAM_GROUP) {
        zval *rv = retval;
        if (rv) {
            ZVAL_DEREF(rv);
        }
        if (!rv || Z_TYPE_P(rv) == IS_FALSE) {
            is_failed = true;
        }
    } else if (!is_failed) {
        zval *rv = retval;
        if (rv) {
            ZVAL_DEREF(rv);
        }
        if (rv && Z_TYPE_P(rv) == IS_FALSE) {
            bool after_has_err = false;
            uint64_t after_err_hash = 0;
            if (zt_redis_read_last_error_hash(obj, &after_has_err, &after_err_hash) && after_has_err) {
                if (!pre_has_err || after_err_hash != pre_err_hash || !zt_redis_cmd_can_return_false(cmd)) {
                    is_failed = true;
                }
            }
        }
    }

    char *caller_name = NULL;
    size_t caller_name_len = 0;
    const char *caller_file = "";
    size_t caller_file_len = 0;
    uint32_t caller_line = 0;
    int32_t node_id = -1;
    zt_find_app_caller(ex, &caller_name, &caller_name_len, &caller_file, &caller_file_len, &caller_line, &node_id);
    zt_append_redis_event(
        cmd,
        "",
        0,
        false,
        is_failed,
        is_timed_out,
        1U,
        key_count,
        start_offset_ns,
        dur_ns,
        alloc_bytes,
        caller_name,
        caller_name_len,
        caller_file,
        caller_file_len,
        caller_line,
        node_id,
        tx_flags,
        cur_dtor
    );
}

static const char *zt_sql_driver(zend_execute_data *ex, zt_sql_kind kind) {
    if (kind == ZT_SQL_PDO_QUERY || kind == ZT_SQL_PDO_EXEC || kind == ZT_SQL_STMT_EXEC) {
#ifdef ZT_HAVE_PDO_HEADERS
        /* Inline PDO accessors only. Do not load PDO or call back into PHP. */
        zend_object *obj = zt_sql_receiver(ex);
        if (obj) {
            pdo_dbh_t *dbh = kind == ZT_SQL_STMT_EXEC
                ? php_pdo_stmt_fetch_object(obj)->dbh
                : php_pdo_dbh_fetch_inner(obj);
            if (dbh && dbh->driver) {
                const char *name = dbh->driver->driver_name;
                if (strcmp(name, "sqlite") == 0) return "sqlite";
                if (strcmp(name, "mysql") == 0) return "mysql";
                if (strcmp(name, "pgsql") == 0) return "pgsql";
            }
        }
#endif
        return "pdo";
    }
    if (kind >= ZT_SQL_PG_FUNC && kind <= ZT_SQL_PG_RESET) return "pgsql";
    zend_class_entry *scope = ex->func->common.scope;
    return scope && strncasecmp(ZSTR_VAL(scope->name), "SQLite3", 7) == 0 ? "sqlite" : "mysql";
}

/* PostgreSQL names are local to the connection, which can outlive a job. */
static zval *zt_pg_statement(zend_execute_data *ex, bool prepare) {
    if (ZEND_CALL_NUM_ARGS(ex) < 3) return NULL;
    zval *conn = ZEND_CALL_ARG(ex, 1);
    zval *name = ZEND_CALL_ARG(ex, 2);
    if (Z_TYPE_P(conn) != IS_OBJECT || Z_TYPE_P(name) != IS_STRING) return NULL;
    if (!ZTG(pg_statements)) {
        if (!prepare) return NULL;
        ZTG(pg_statements) = zend_new_array(4);
    }
    zend_object *obj = Z_OBJ_P(conn);
    zval *map = zend_hash_index_find(ZTG(pg_statements), zend_object_to_weakref_key(obj));
    if (!map) {
        if (!prepare) return NULL;
        zval names;
        array_init(&names);
        map = zend_weakrefs_hash_add(ZTG(pg_statements), obj, &names);
    }
    if (!prepare) return zend_hash_find(Z_ARRVAL_P(map), Z_STR_P(name));

    zval *query = ZEND_CALL_ARG(ex, 3);
    if (Z_TYPE_P(query) != IS_STRING) return NULL;
    zval sql;
    ZVAL_STRINGL(&sql, Z_STRVAL_P(query), MIN(Z_STRLEN_P(query), ZT_MAX_SQL_LEN + 1));
    return zend_hash_update(Z_ARRVAL_P(map), Z_STR_P(name), &sql);
}

#include "zt_explain.h"

/* A prepared statement may outlive a single worker job. */
static void zt_update_statement(zend_execute_data *ex, zval *retval, zt_sql_kind kind) {
    if (kind == ZT_SQL_PG_PREPARE) {
        if (retval && Z_TYPE_P(retval) == IS_OBJECT) zt_pg_statement(ex, true);
        return;
    }
    if (kind == ZT_SQL_PG_SEND_PREPARE) {
        if (retval && (Z_TYPE_P(retval) == IS_TRUE || (Z_TYPE_P(retval) == IS_LONG && Z_LVAL_P(retval) > 0))) {
            zt_pg_statement(ex, true);
        }
        return;
    }
    if (kind == ZT_SQL_PG_RESET) {
        if (retval && Z_TYPE_P(retval) == IS_TRUE && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *conn = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(conn) == IS_OBJECT) {
                if (ZTG(pg_statements)) {
                    zend_weakrefs_hash_del(ZTG(pg_statements), Z_OBJ_P(conn));
                }
                zt_weak_set_del(ZTG(pg_tx_conns), Z_OBJ_P(conn));
            }
        }
        return;
    }
    /* Prepared statement lifecycle (mysqli::prepare / mysqli_stmt::prepare / close) */
    if (kind == ZT_SQL_MYSQLI_PREPARE_METHOD) {
        if (retval && Z_TYPE_P(retval) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_handle_map_put(&ZTG(stmt_map), Z_OBJ_HANDLE_P(retval), Z_STRVAL_P(arg), Z_STRLEN_P(arg), ZT_MAX_SQL_LEN);
            }
            zend_object *conn_obj = zt_sql_receiver(ex);
            if (conn_obj) {
                zend_class_entry *sc = ex->func->common.scope;
                uint8_t ckind = (sc && strncasecmp(ZSTR_VAL(sc->name), "SQLite3", 7) == 0) ? ZT_CONN_SQLITE3 : ZT_CONN_MYSQLI;
                zt_stmt_conn_put(Z_OBJ_HANDLE_P(retval), conn_obj, conn_obj->handle, ckind);
                zt_stmt_bind_del(Z_OBJ_HANDLE_P(retval));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_PREPARE_FUNC) {
        if (retval && Z_TYPE_P(retval) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_handle_map_put(&ZTG(stmt_map), Z_OBJ_HANDLE_P(retval), Z_STRVAL_P(arg), Z_STRLEN_P(arg), ZT_MAX_SQL_LEN);
            }
            zval *conn = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(conn);
            if (Z_TYPE_P(conn) == IS_OBJECT) {
                zt_stmt_conn_put(Z_OBJ_HANDLE_P(retval), Z_OBJ_P(conn), Z_OBJ_HANDLE_P(conn), ZT_CONN_MYSQLI);
                zt_stmt_bind_del(Z_OBJ_HANDLE_P(retval));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_PREP_METHOD) {
        zend_object *stmt = zt_sql_receiver(ex);
        if (stmt && retval && Z_TYPE_P(retval) == IS_TRUE && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_handle_map_put(&ZTG(stmt_map), stmt->handle, Z_STRVAL_P(arg), Z_STRLEN_P(arg), ZT_MAX_SQL_LEN);
            }
            zt_stmt_bind_del(stmt->handle);
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_CTOR) {
        if (Z_TYPE(ex->This) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_handle_map_put(&ZTG(stmt_map), Z_OBJ_HANDLE(ex->This), Z_STRVAL_P(arg), Z_STRLEN_P(arg), ZT_MAX_SQL_LEN);
            }
            zval *conn = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(conn);
            if (Z_TYPE_P(conn) == IS_OBJECT) {
                zt_stmt_conn_put(Z_OBJ_HANDLE(ex->This), Z_OBJ_P(conn), Z_OBJ_HANDLE_P(conn), ZT_CONN_MYSQLI);
                zt_stmt_bind_del(Z_OBJ_HANDLE(ex->This));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_PREP_FUNC) {
        if (retval && Z_TYPE_P(retval) == IS_TRUE && ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *stmt = ZEND_CALL_ARG(ex, 1);
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(stmt) == IS_OBJECT && Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_handle_map_put(&ZTG(stmt_map), Z_OBJ_HANDLE_P(stmt), Z_STRVAL_P(arg), Z_STRLEN_P(arg), ZT_MAX_SQL_LEN);
                zt_stmt_bind_del(Z_OBJ_HANDLE_P(stmt));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_CLOSE_METHOD) {
        zend_object *stmt = zt_sql_receiver(ex);
        if (stmt) {
            zt_handle_map_del(&ZTG(stmt_map), stmt->handle);
            zt_stmt_conn_del(stmt->handle);
            zt_stmt_bind_del(stmt->handle);
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_CLOSE_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *stmt = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(stmt) == IS_OBJECT) {
                zt_handle_map_del(&ZTG(stmt_map), Z_OBJ_HANDLE_P(stmt));
                zt_stmt_conn_del(Z_OBJ_HANDLE_P(stmt));
                zt_stmt_bind_del(Z_OBJ_HANDLE_P(stmt));
            }
        }
        return;
    }
}

static bool zt_is_statement_update(zt_sql_kind kind) {
    return (kind >= ZT_SQL_MYSQLI_PREPARE_METHOD && kind <= ZT_SQL_MYSQLI_STMT_PREP_FUNC)
        || (kind >= ZT_SQL_MYSQLI_STMT_CLOSE_METHOD && kind <= ZT_SQL_MYSQLI_STMT_CTOR)
        || kind == ZT_SQL_PG_PREPARE || kind == ZT_SQL_PG_SEND_PREPARE || kind == ZT_SQL_PG_RESET;
}

static zend_object *zt_sql_resolve_conn_obj(zend_execute_data *ex, zt_sql_kind kind) {
    if (kind == ZT_SQL_PDO_QUERY || kind == ZT_SQL_PDO_EXEC || kind == ZT_SQL_MYSQLI_METHOD) {
        return zt_sql_receiver(ex);
    }
    if (kind == ZT_SQL_STMT_EXEC || kind == ZT_SQL_MYSQLI_STMT_EXEC_METHOD) {
        zend_object *stmt_obj = zt_sql_receiver(ex);
        if (stmt_obj) {
            zend_object *cobj = NULL;
            uint32_t chandle = 0;
            uint8_t ckind = 0;
            if (zt_stmt_conn_get(stmt_obj->handle, &cobj, &chandle, &ckind)) {
                return cobj;
            }
        }
        return NULL;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_EXEC_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *s = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(s);
            if (Z_TYPE_P(s) == IS_OBJECT) {
                zend_object *cobj = NULL;
                uint32_t chandle = 0;
                uint8_t ckind = 0;
                if (zt_stmt_conn_get(Z_OBJ_HANDLE_P(s), &cobj, &chandle, &ckind)) {
                    return cobj;
                }
            }
        }
        return NULL;
    }
    if (kind == ZT_SQL_MYSQLI_FUNC || kind == ZT_SQL_PG_FUNC || kind == ZT_SQL_PG_EXECUTE
        || kind == ZT_SQL_PG_SEND_QUERY || kind == ZT_SQL_PG_SEND_EXECUTE) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *c = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(c);
            if (Z_TYPE_P(c) == IS_OBJECT) {
                return Z_OBJ_P(c);
            }
        }
    }
    return NULL;
}

static void zt_track_sql_tx(zend_execute_data *ex, zval *retval, zt_sql_kind kind, const char *sql_str, size_t sql_len) {
    if (!sql_str || sql_len < 3 || !retval || Z_TYPE_P(retval) == IS_FALSE || EG(exception) != NULL) {
        return;
    }
    int action = zt_sql_tx_action(sql_str, sql_len);
    if (action == 0) {
        return;
    }
    if (kind == ZT_SQL_PDO_EXEC || kind == ZT_SQL_PDO_QUERY || kind == ZT_SQL_STMT_EXEC) {
        zend_object *conn = zt_sql_resolve_conn_obj(ex, kind);
        if (conn) {
            if (action > 0) {
                bool should_track = true;
                bool driver_checked = false;
#ifdef ZT_HAVE_PDO_HEADERS
                if (action == 2) {
                    pdo_dbh_t *dbh = php_pdo_dbh_fetch_inner(conn);
                    if (dbh && dbh->methods && dbh->methods->in_transaction) {
                        should_track = dbh->methods->in_transaction(dbh);
                        driver_checked = true;
                    }
                }
#endif
                if (action == 2 && !driver_checked) {
                    should_track = (strcmp(zt_sql_driver(ex, kind), "sqlite") == 0);
                }
                if (should_track) {
                    if (!ZTG(pdo_tx_conns)) {
                        ZTG(pdo_tx_conns) = zend_new_array(4);
                    }
                    zend_ulong wkey = zend_object_to_weakref_key(conn);
                    zval *cur = zend_hash_index_find(ZTG(pdo_tx_conns), wkey);
                    if (!cur) {
                        zval flag;
                        /* 2 = SQL BEGIN, 101+ = SQL SAVEPOINT nesting depth (when driver lacks in_transaction). */
                        ZVAL_LONG(&flag, (action == 2 && !driver_checked) ? 101 : 2);
                        zend_weakrefs_hash_add(ZTG(pdo_tx_conns), conn, &flag);
                    } else if (action == 2 && !driver_checked && Z_TYPE_P(cur) == IS_LONG && Z_LVAL_P(cur) >= 101) {
                        Z_LVAL_P(cur)++;
                    }
                }
            } else {
                bool still_in_tx = false;
                bool driver_checked = false;
#ifdef ZT_HAVE_PDO_HEADERS
                if (action == -2) {
                    pdo_dbh_t *dbh = php_pdo_dbh_fetch_inner(conn);
                    if (dbh && dbh->methods && dbh->methods->in_transaction) {
                        still_in_tx = dbh->methods->in_transaction(dbh);
                        driver_checked = true;
                    }
                }
#endif
                if (action == -2 && !driver_checked) {
                    zval *cur = ZTG(pdo_tx_conns)
                        ? zend_hash_index_find(ZTG(pdo_tx_conns), zend_object_to_weakref_key(conn))
                        : NULL;
                    if (!cur) {
                        return;
                    }
                    if (Z_TYPE_P(cur) == IS_LONG && Z_LVAL_P(cur) >= 101) {
                        Z_LVAL_P(cur)--;
                        still_in_tx = (Z_LVAL_P(cur) >= 101);
                    } else {
                        /* Opened by PDO::beginTransaction() or SQL BEGIN: RELEASE never closes the outer tx. */
                        still_in_tx = true;
                    }
                }
                if (!still_in_tx) {
                    if (ZTG(pdo_tx_conns)) {
                        zend_weakrefs_hash_del(ZTG(pdo_tx_conns), conn);
                    }
                    zt_explain_drain_conn(conn);
                }
            }
        }
    } else if (kind == ZT_SQL_PG_FUNC) {
        if ((action == 1 || action == -1) && ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(arg);
            if (Z_TYPE_P(arg) == IS_OBJECT) {
                zend_object *conn = Z_OBJ_P(arg);
                if (action > 0) zt_weak_set_add(&ZTG(pg_tx_conns), conn);
                else {
                    zt_weak_set_del(ZTG(pg_tx_conns), conn);
                    zt_explain_drain_conn(conn);
                }
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_METHOD || kind == ZT_SQL_MYSQLI_FUNC) {
        if (action != 1 && action != -1) {
            return;
        }
        if (kind == ZT_SQL_MYSQLI_METHOD) {
            zend_class_entry *scope = ex->func->common.scope;
            if (scope && strncasecmp(ZSTR_VAL(scope->name), "SQLite3", 7) == 0) {
                return;
            }
        }
        zend_object *conn = NULL;
        if (kind == ZT_SQL_MYSQLI_METHOD) {
            conn = zt_sql_receiver(ex);
        } else if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(arg);
            if (Z_TYPE_P(arg) == IS_OBJECT) {
                conn = Z_OBJ_P(arg);
            }
        }
        if (conn) {
            if (action > 0) zt_weak_set_add(&ZTG(mysqli_tx_conns), conn);
            else zt_weak_set_del(ZTG(mysqli_tx_conns), conn);
        }
    }
}

static void zt_handle_sql(
    zend_execute_data *ex,
    zval *retval,
    zt_sql_kind kind,
    uint64_t start_offset_ns,
    uint64_t dur_ns,
    uint64_t alloc_bytes
) {
    if (zt_is_statement_update(kind)) {
        zt_update_statement(ex, retval, kind);
        return;
    }

    /* PDOStatement::execute($params) replaces bound params before running the query, even if execution fails or throws. */
    if (kind == ZT_SQL_STMT_EXEC && ZTG(explain_enabled) && !ZTG(in_explain) && ZEND_CALL_NUM_ARGS(ex) >= 1) {
        zend_object *stmt_obj = zt_sql_receiver(ex);
        zval *p = ZEND_CALL_ARG(ex, 1);
        ZVAL_DEREF(p);
        if (stmt_obj && Z_TYPE_P(p) == IS_ARRAY) {
            zt_stmt_bind_replace_pdo_array(stmt_obj->handle, Z_ARRVAL_P(p));
        }
    }

    if (ZTG(sql_count) >= ZT_MAX_SQL_EVENTS) {
        ZTG(sql_dropped)++;
        return;
    }

    const char *sql_str = NULL;
    size_t sql_len = 0;
    zval rv;
    ZVAL_UNDEF(&rv);

    if (kind == ZT_SQL_PDO_QUERY || kind == ZT_SQL_PDO_EXEC || kind == ZT_SQL_MYSQLI_METHOD) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(arg) == IS_STRING) {
                sql_str = Z_STRVAL_P(arg);
                sql_len = Z_STRLEN_P(arg);
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(arg) == IS_STRING) {
                sql_str = Z_STRVAL_P(arg);
                sql_len = Z_STRLEN_P(arg);
            }
        }
    } else if (kind == ZT_SQL_PG_FUNC || kind == ZT_SQL_PG_SEND_QUERY) {
        uint32_t nargs = ZEND_CALL_NUM_ARGS(ex);
        if (nargs >= 2 && Z_TYPE_P(ZEND_CALL_ARG(ex, 2)) == IS_STRING) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            sql_str = Z_STRVAL_P(arg);
            sql_len = Z_STRLEN_P(arg);
        } else if (nargs >= 1 && Z_TYPE_P(ZEND_CALL_ARG(ex, 1)) == IS_STRING) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            sql_str = Z_STRVAL_P(arg);
            sql_len = Z_STRLEN_P(arg);
        }
    } else if (kind == ZT_SQL_PG_EXECUTE || kind == ZT_SQL_PG_SEND_EXECUTE) {
        zval *query = zt_pg_statement(ex, false);
        if (!query) {
            ZTG(sql_dropped)++;
            return;
        }
        sql_str = Z_STRVAL_P(query);
        sql_len = Z_STRLEN_P(query);
    } else if (kind == ZT_SQL_STMT_EXEC) {
        zend_object *obj = zt_sql_receiver(ex);
        if (obj) {
            zval *prop = zend_read_property(obj->ce, obj, "queryString", sizeof("queryString") - 1, 1, &rv);
            if (prop && Z_TYPE_P(prop) == IS_STRING) {
                sql_str = Z_STRVAL_P(prop);
                sql_len = Z_STRLEN_P(prop);
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_STMT_EXEC_METHOD) {
        zend_object *stmt = zt_sql_receiver(ex);
        if (stmt) {
            zt_handle_map_get(&ZTG(stmt_map), stmt->handle, &sql_str, &sql_len);
        }
    } else if (kind == ZT_SQL_MYSQLI_STMT_EXEC_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *stmt = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(stmt) == IS_OBJECT) {
                zt_handle_map_get(&ZTG(stmt_map), Z_OBJ_HANDLE_P(stmt), &sql_str, &sql_len);
            }
        }
    }

    if (!sql_str || sql_len == 0) {
        if (Z_TYPE(rv) != IS_UNDEF) {
            zval_ptr_dtor(&rv);
        }
        return;
    }

    if (kind == ZT_SQL_PG_FUNC || kind == ZT_SQL_MYSQLI_METHOD || kind == ZT_SQL_MYSQLI_FUNC
        || kind == ZT_SQL_PDO_EXEC || kind == ZT_SQL_PDO_QUERY || kind == ZT_SQL_STMT_EXEC) {
        zt_track_sql_tx(ex, retval, kind, sql_str, sql_len);
    }

    const char *caller_file = "";
    size_t caller_file_len = 0;
    uint32_t caller_line = 0;
    char *caller_name = NULL;
    size_t caller_name_len = 0;
    int32_t node_id = -1;
    zt_find_app_caller(ex, &caller_name, &caller_name_len, &caller_file, &caller_file_len, &caller_line, &node_id);

    if (ZTG(sql_count) >= ZTG(sql_cap)) {
        uint32_t new_cap = ZTG(sql_cap) ? ZTG(sql_cap) * 2 : 128;
        zt_sql_event_t *next = (zt_sql_event_t *)realloc(ZTG(sql_events), new_cap * sizeof(zt_sql_event_t));
        if (!next) {
            free(caller_name);
            if (Z_TYPE(rv) != IS_UNDEF) zval_ptr_dtor(&rv);
            return;
        }
        ZTG(sql_events) = next;
        ZTG(sql_cap) = new_cap;
    }

    char *sql_copy = NULL;
    size_t copy_len = sql_len;
    const char *driver = zt_sql_driver(ex, kind);
    if (ZTG(redact_sql)) {
        size_t redacted_len = 0;
        char *redacted = zt_redact_sql(sql_str, sql_len, driver, &redacted_len);
        if (!redacted) {
            free(caller_name);
            if (Z_TYPE(rv) != IS_UNDEF) zval_ptr_dtor(&rv);
            return;
        }
        if (redacted_len > ZT_MAX_SQL_LEN) {
            static const char suffix[] = " ... [truncated]";
            size_t slen = sizeof(suffix) - 1;
            copy_len = ZT_MAX_SQL_LEN + slen;
            sql_copy = (char *)malloc(copy_len + 1);
            if (sql_copy) {
                memcpy(sql_copy, redacted, ZT_MAX_SQL_LEN);
                memcpy(sql_copy + ZT_MAX_SQL_LEN, suffix, slen);
                sql_copy[copy_len] = '\0';
            }
            free(redacted);
        } else {
            sql_copy = redacted;
            copy_len = redacted_len;
        }
    } else if (sql_len > ZT_MAX_SQL_LEN) {
        static const char suffix[] = " ... [truncated]";
        size_t slen = sizeof(suffix) - 1;
        copy_len = ZT_MAX_SQL_LEN + slen;
        sql_copy = (char *)malloc(copy_len + 1);
        if (sql_copy) {
            memcpy(sql_copy, sql_str, ZT_MAX_SQL_LEN);
            memcpy(sql_copy + ZT_MAX_SQL_LEN, suffix, slen);
            sql_copy[copy_len] = '\0';
        }
    } else {
        sql_copy = zt_memdup_z(sql_str, sql_len);
    }

    if (!sql_copy) {
        free(caller_name);
        if (Z_TYPE(rv) != IS_UNDEF) zval_ptr_dtor(&rv);
        return;
    }

    zt_sql_event_t *ev = &ZTG(sql_events)[ZTG(sql_count)++];
    zt_stack_t *stack = ZTG(current_stack);
    ev->dtor_call = stack ? stack->active_dtor_call : 0;
    ev->sql = sql_copy;
    ev->sql_len = copy_len;
    ev->driver = driver;
    ev->async = kind == ZT_SQL_PG_SEND_QUERY || kind == ZT_SQL_PG_SEND_EXECUTE;
    ev->start_ns = start_offset_ns;
    ev->ns = dur_ns;
    ev->alloc = alloc_bytes;
    if (caller_name) {
        ev->caller = caller_name;
        ev->caller_len = caller_name_len;
    } else {
        ev->caller = strdup("{main}");
        ev->caller_len = 6;
    }
    ev->file = zt_memdup_z(caller_file, caller_file_len);
    ev->file_len = caller_file_len;
    ev->line = caller_line;
    ev->node_id = node_id;
    zend_object *conn_obj = zt_sql_resolve_conn_obj(ex, kind);
    ev->conn_id = conn_obj ? zt_explain_conn_id(conn_obj) : 0;
    ev->plan_id = -1;
    ev->plan_hash = 0;
    ZTG(total_sql_ns) += dur_ns;

    zt_explain_maybe_capture(ex, retval, kind, sql_str, sql_len, driver, ev);

    if (Z_TYPE(rv) != IS_UNDEF) {
        zval_ptr_dtor(&rv);
    }
}

/* ---- Observer callbacks ---- */

static zend_never_inline void zendtop_user_fcall_begin(zend_execute_data *execute_data) {
    if (UNEXPECTED(!ZTG(active) || ZTG(reading_curl_info))) {
        return;
    }

    zend_function *func = execute_data->func;
    uint32_t func_id;
    if (EXPECTED(ZTG(last_stable_func) == func)) {
        func_id = ZTG(last_stable_func_id);
    } else if (UNEXPECTED(!zt_func_map_lookup(func, &func_id))) {
        func_id = zt_register_func(func);
        if (UNEXPECTED(func_id == UINT32_MAX)) {
            return;
        }
    }

    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st)) {
        st = zt_find_or_create_stack(EG(current_fiber_context));
        ZTG(current_stack) = st;
        if (UNEXPECTED(!st)) {
            return;
        }
    }

    size_t mem = zend_memory_usage(0);
    if (mem > ZTG(session_peak_mem)) {
        ZTG(session_peak_mem) = mem;
    }

    uint32_t node_id;
    if (EXPECTED(st->depth > 0)) {
        zt_frame_t *parent = &st->frames[st->depth - 1];
        zt_account_memory(parent, mem);
        if (UNEXPECTED(parent->node_id == UINT32_MAX)) {
            ZTG(nodes_dropped)++;
            return;
        }
        if (EXPECTED(parent->last_child_func_id == func_id)) {
            node_id = parent->last_child_node_id;
        } else {
            node_id = zt_trie_get_or_create((int32_t)parent->node_id, func_id);
            if (UNEXPECTED(node_id == UINT32_MAX)) {
                return;
            }
            parent->last_child_func_id = func_id;
            parent->last_child_node_id = node_id;
        }
    } else {
        node_id = zt_trie_get_or_create(-1, func_id);
        if (UNEXPECTED(node_id == UINT32_MAX)) {
            return;
        }
    }

    zt_frame_t *frame = zt_stack_push(st);
    if (UNEXPECTED(!frame)) {
        return;
    }

    frame->ex = execute_data;
    frame->func_id = func_id;
    frame->node_id = node_id;
    frame->last_child_func_id = UINT32_MAX;
    frame->last_child_node_id = UINT32_MAX;
    frame->start_ns = zt_now_ns();
    frame->explain_ns_at_entry = ZTG(explain_ns);
    frame->child_ns = 0;
    frame->paused_at_entry = st->paused_ns;
    frame->child_alloc = 0;
    frame->self_alloc_acc = 0;
    frame->child_net_alloc = 0;
    frame->self_net_acc = 0;
    frame->last_mem = mem;
    frame->is_gen_resume = false;
    frame->redis_pre_has_err = false;
    frame->redis_pre_err_hash = 0;
    frame->tx_flags = 0;
    ZTG(total_calls)++;
}

static zend_never_inline void zendtop_user_fcall_end(zend_execute_data *execute_data, zval *retval) {
    (void)retval;
    if (UNEXPECTED(!ZTG(active) || ZTG(reading_curl_info))) {
        return;
    }

    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st || st->depth == 0)) {
        return;
    }

    uint32_t top = st->depth - 1;
    if (EXPECTED(st->frames[top].ex == execute_data)) {
        uint64_t end_ns = zt_now_ns();
        size_t end_mem = zend_memory_usage(0);
        if (end_mem > ZTG(session_peak_mem)) {
            ZTG(session_peak_mem) = end_mem;
        }

        st->depth = top;
        zt_frame_t *frame = &st->frames[top];
        uint64_t paused = st->paused_ns - frame->paused_at_entry;
        uint64_t start = frame->start_ns + paused;
        uint64_t elapsed = end_ns >= start ? end_ns - start : 0;
        uint64_t self_ns = elapsed >= frame->child_ns ? elapsed - frame->child_ns : 0;
        zt_account_memory(frame, end_mem);
        uint64_t incl_alloc = frame->self_alloc_acc + frame->child_alloc;
        int64_t incl_net = frame->self_net_acc + frame->child_net_alloc;

        zt_node_t *node = &ZTG(nodes)[frame->node_id];
        node->calls++;
        node->self_ns += self_ns;
        node->incl_ns += elapsed;
        node->self_alloc += frame->self_alloc_acc;
        node->incl_alloc += incl_alloc;
        node->self_net_alloc += frame->self_net_acc;
        node->incl_net_alloc += incl_net;

        zt_func_t *f = &ZTG(funcs)[frame->func_id];
        f->calls++;
        f->self_ns += self_ns;
        f->self_alloc += frame->self_alloc_acc;
        f->self_net_alloc += frame->self_net_acc;
        if (!node->recursive) {
            f->incl_ns += elapsed;
            f->incl_alloc += incl_alloc;
            f->incl_net_alloc += incl_net;
        }

        if (top > 0) {
            zt_frame_t *parent = &st->frames[top - 1];
            parent->child_ns += elapsed;
            parent->child_alloc += incl_alloc;
            parent->child_net_alloc += incl_net;
            parent->last_mem = end_mem;
        } else if (UNEXPECTED(!ZTG(programmatic) && ZTG(pending_explain_count) > 0 && ZTG(explain_enabled)
            && ZTG(stacks) && st == &ZTG(stacks)[0] && execute_data->prev_execute_data == NULL)) {
            /* Drain deferred EXPLAINs as {main} returns while DB connections are still alive before RSHUTDOWN destructors. */
            zt_explain_drain_conn(NULL);
        }
        return;
    }

    uint64_t elapsed;
    zt_finish_frame(execute_data, &elapsed);
}

static void zendtop_fcall_begin(zend_execute_data *execute_data) {
    if (UNEXPECTED(!ZTG(active) || ZTG(reading_curl_info))) {
        return;
    }
    if (UNEXPECTED(ZTG(pending_explain_count) > 0 && ZTG(explain_enabled))) {
        zt_explain_maybe_pre_close(execute_data);
    }

    uint32_t func_id;
    if (UNEXPECTED(!zt_func_map_lookup(execute_data->func, &func_id))) {
        func_id = zt_register_func(execute_data->func);
        if (UNEXPECTED(func_id == UINT32_MAX)) {
            return;
        }
    }

    zt_redis_kind rk = ZTG(funcs)[func_id].redis_kind;
    bool redis_pre_has_err = false;
    uint64_t redis_pre_err_hash = 0;
    if (UNEXPECTED(rk != ZT_REDIS_NONE)) {
        zend_object *robj = zt_sql_receiver(execute_data);
        if (rk == ZT_REDIS_EXEC) {
            zt_redis_batch_t *rb = robj ? zt_redis_batch_find(robj) : NULL;
            if (rb) {
                zt_redis_read_last_error_hash(robj, &rb->pre_has_err, &rb->pre_err_hash);
            }
        } else if (robj && rk >= ZT_REDIS_CMD_SINGLE && !zt_redis_batch_find(robj)) {
            zt_redis_read_last_error_hash(robj, &redis_pre_has_err, &redis_pre_err_hash);
        }
    }

    bool is_gen_resume = false;
    if (UNEXPECTED((execute_data->func->common.fn_flags & ZEND_ACC_GENERATOR) && ZEND_USER_CODE(execute_data->func->type))) {
        const zend_op *opcodes = execute_data->func->op_array.opcodes;
        const zend_op *cur_op = execute_data->opline;
        if (!opcodes || !cur_op || cur_op <= opcodes || (cur_op - 1)->opcode != ZEND_GENERATOR_CREATE) {
            is_gen_resume = true;
        }
    }

    if (zt_push_frame(func_id, execute_data, is_gen_resume) && UNEXPECTED(redis_pre_has_err)) {
        zt_stack_t *st = ZTG(current_stack);
        if (st && st->depth > 0) {
            zt_frame_t *pushed = &st->frames[st->depth - 1];
            pushed->redis_pre_has_err = true;
            pushed->redis_pre_err_hash = redis_pre_err_hash;
        }
    }
}

static void zendtop_fcall_end(zend_execute_data *execute_data, zval *retval) {
    if (UNEXPECTED(ZTG(reading_curl_info))) {
        return;
    }
    if (UNEXPECTED(!ZTG(active))) {
        return;
    }
    uint64_t elapsed;
    zt_frame_t *frame = zt_finish_frame(execute_data, &elapsed);
    if (UNEXPECTED(!frame)) {
        return;
    }

    zt_func_t *f = &ZTG(funcs)[frame->func_id];
    uint64_t raw_start_offset = frame->start_ns >= ZTG(request_start_ns)
        ? (frame->start_ns - ZTG(request_start_ns)) : 0;
    uint64_t start_offset_ns = raw_start_offset >= frame->explain_ns_at_entry
        ? (raw_start_offset - frame->explain_ns_at_entry) : 0;
    uint64_t incl_alloc = frame->self_alloc_acc + frame->child_alloc;
    if (UNEXPECTED(f->sql_kind != ZT_SQL_NONE)) {
        zt_handle_sql(execute_data, retval, f->sql_kind, start_offset_ns, elapsed, incl_alloc);
    } else if (UNEXPECTED(f->http_kind != ZT_HTTP_NONE)) {
        zt_handle_http(execute_data, retval, f->http_kind, start_offset_ns, elapsed, incl_alloc, frame->tx_flags);
    } else if (UNEXPECTED(f->tx_kind != ZT_TX_NONE)) {
        zt_update_tx(execute_data, retval, f->tx_kind);
    } else if (UNEXPECTED(f->redis_kind != ZT_REDIS_NONE)) {
        zt_handle_redis(
            execute_data,
            retval,
            f->redis_kind,
            start_offset_ns,
            elapsed,
            incl_alloc,
            frame->tx_flags,
            frame->redis_pre_has_err,
            frame->redis_pre_err_hash
        );
    } else if (UNEXPECTED(f->is_session_start)) {
        zt_handle_session_start(execute_data, elapsed, frame->node_id);
    }
    if (UNEXPECTED(zt_is_explain_meta_func(execute_data->func))) {
        zendtop_explain_meta_end(execute_data, retval);
    }
}

/* Idle workers only need changes to reusable handles, never the events. */
static void zendtop_handle_end(zend_execute_data *ex, zval *retval) {
    if (ZTG(active)) {
        zendtop_fcall_end(ex, retval);
    } else if (ZTG(worker_armed)) {
        zt_http_kind http = zt_classify_http_func(ex->func);
        if (http >= ZT_HTTP_CURL_INIT && http <= ZT_HTTP_CURL_COPY) {
            zt_update_curl_handle(ex, retval, http);
        } else if (http == ZT_HTTP_CURL_MULTI_INIT
            || http == ZT_HTTP_CURL_MULTI_ADD
            || http == ZT_HTTP_CURL_MULTI_REMOVE
            || http == ZT_HTTP_CURL_MULTI_CLOSE) {
            zt_update_multi_pool(ex, retval, http);
        } else {
            zt_tx_kind tx = zt_classify_tx_func(ex->func);
            if (tx != ZT_TX_NONE) {
                zt_update_tx(ex, retval, tx);
            } else {
                zt_redis_kind rk = zt_classify_redis_func(ex->func);
                if (rk != ZT_REDIS_NONE) {
                    zt_update_redis_idle(ex, retval, rk);
                } else {
                    zt_sql_kind sql = zt_classify_sql_func(ex->func);
                    if (zt_is_statement_update(sql)) {
                        zt_update_statement(ex, retval, sql);
                    } else if (sql == ZT_SQL_PG_FUNC || sql == ZT_SQL_MYSQLI_METHOD || sql == ZT_SQL_MYSQLI_FUNC
                        || sql == ZT_SQL_PDO_EXEC || sql == ZT_SQL_PDO_QUERY) {
                        const char *s = NULL;
                        size_t slen = 0;
                        uint32_t nargs = ZEND_CALL_NUM_ARGS(ex);
                        if ((sql == ZT_SQL_MYSQLI_METHOD || sql == ZT_SQL_PDO_EXEC || sql == ZT_SQL_PDO_QUERY) && nargs >= 1) {
                            zval *arg = ZEND_CALL_ARG(ex, 1);
                            ZVAL_DEREF(arg);
                            if (Z_TYPE_P(arg) == IS_STRING) {
                                s = Z_STRVAL_P(arg);
                                slen = Z_STRLEN_P(arg);
                            }
                        } else if ((sql == ZT_SQL_MYSQLI_FUNC || sql == ZT_SQL_PG_FUNC) && nargs >= 2) {
                            zval *arg = ZEND_CALL_ARG(ex, 2);
                            ZVAL_DEREF(arg);
                            if (Z_TYPE_P(arg) == IS_STRING) {
                                s = Z_STRVAL_P(arg);
                                slen = Z_STRLEN_P(arg);
                            }
                        }
                        if (s && slen >= 3) {
                            zt_track_sql_tx(ex, retval, sql, s, slen);
                        }
                    } else if (sql == ZT_SQL_STMT_EXEC) {
                        zend_object *stmt_obj = zt_sql_receiver(ex);
                        if (stmt_obj) {
                            zval qrv;
                            ZVAL_UNDEF(&qrv);
                            zval *prop = zend_read_property(stmt_obj->ce, stmt_obj, "queryString", sizeof("queryString") - 1, 1, &qrv);
                            if (prop && Z_TYPE_P(prop) == IS_STRING && Z_STRLEN_P(prop) >= 3) {
                                zt_track_sql_tx(ex, retval, sql, Z_STRVAL_P(prop), Z_STRLEN_P(prop));
                            }
                            if (Z_TYPE(qrv) != IS_UNDEF) {
                                zval_ptr_dtor(&qrv);
                            }
                            if (ZTG(explain_enabled) && ZEND_CALL_NUM_ARGS(ex) >= 1) {
                                zval *p = ZEND_CALL_ARG(ex, 1);
                                ZVAL_DEREF(p);
                                if (Z_TYPE_P(p) == IS_ARRAY) {
                                    zt_stmt_bind_replace_pdo_array(stmt_obj->handle, Z_ARRVAL_P(p));
                                }
                            }
                        }
                    }
                }
            }
        }
        if (UNEXPECTED(zt_is_explain_meta_func(ex->func))) {
            zendtop_explain_meta_end(ex, retval);
        }
    }
}

/* ---- Worker destructor attribution (3-tier: LIFO cache -> C-heap set -> deferred persistent weakrefs) ---- */

static inline uint32_t zt_dtor_cur_hash(uintptr_t ptr) {
    return (uint32_t)((((uint64_t)(ptr >> 4)) * 11400714819323198485ULL) >> 54);
}

static void zt_dtor_cur_compact(void) {
    zt_dtor_slot_t tmp[ZT_DTOR_CUR_CAP];
    memset(tmp, 0, sizeof(tmp));
    zt_dtor_slot_t *cur = ZTG(dtor_cur);
    uint32_t count = 0;
    for (uint32_t i = 0; i < ZT_DTOR_CUR_CAP; i++) {
        uintptr_t k = cur[i].ptr;
        if (k > ZT_DTOR_TOMBSTONE) {
            uint32_t idx = zt_dtor_cur_hash(k);
            while (tmp[idx].ptr != 0) idx = (idx + 1U) & ZT_DTOR_CUR_MASK;
            tmp[idx] = cur[i];
            count++;
        }
    }
    memcpy(cur, tmp, sizeof(tmp));
    ZTG(dtor_cur_count) = count;
    ZTG(dtor_cur_used) = count;
}

static inline bool zt_dtor_cur_find(const zend_object *obj) {
    zt_dtor_slot_t *cur = ZTG(dtor_cur);
    if (!cur || ZTG(dtor_cur_count) == 0) return false;
    uintptr_t k = (uintptr_t)obj;
    uint32_t idx = zt_dtor_cur_hash(k);
    for (;;) {
        uintptr_t slot = cur[idx].ptr;
        if (slot == k) return true;
        if (slot == 0) return false;
        idx = (idx + 1U) & ZT_DTOR_CUR_MASK;
    }
}

static inline int zt_dtor_cur_insert(zend_object *obj, uint32_t handle) {
    zt_dtor_slot_t *cur = ZTG(dtor_cur);
    if (UNEXPECTED(!cur)) {
        cur = (zt_dtor_slot_t *)calloc(ZT_DTOR_CUR_CAP, sizeof(zt_dtor_slot_t));
        if (!cur) return -1;
        ZTG(dtor_cur) = cur;
        ZTG(dtor_cur_count) = 0;
        ZTG(dtor_cur_used) = 0;
    }
    if (UNEXPECTED(ZTG(dtor_cur_used) >= 768U)) {
        zt_dtor_cur_compact();
    }
    uintptr_t k = (uintptr_t)obj;
    uint32_t idx = zt_dtor_cur_hash(k);
    uint32_t first_tomb = ZT_DTOR_CUR_CAP;
    for (;;) {
        uintptr_t slot = cur[idx].ptr;
        if (slot == k) {
            cur[idx].handle = handle;
            return 0;
        }
        if (slot == 0) {
            uint32_t dst = (first_tomb < ZT_DTOR_CUR_CAP) ? first_tomb : idx;
            cur[dst].ptr = k;
            cur[dst].handle = handle;
            cur[dst].pad = 0;
            ZTG(dtor_cur_count)++;
            if (dst == idx) ZTG(dtor_cur_used)++;
            return 1;
        }
        if (slot == ZT_DTOR_TOMBSTONE && first_tomb == ZT_DTOR_CUR_CAP) {
            first_tomb = idx;
        }
        idx = (idx + 1U) & ZT_DTOR_CUR_MASK;
    }
}

static inline bool zt_dtor_cur_del(const zend_object *obj) {
    zt_dtor_slot_t *cur = ZTG(dtor_cur);
    if (!cur || ZTG(dtor_cur_count) == 0) return false;
    uintptr_t k = (uintptr_t)obj;
    uint32_t idx = zt_dtor_cur_hash(k);
    for (;;) {
        uintptr_t slot = cur[idx].ptr;
        if (slot == k) {
            cur[idx].ptr = ZT_DTOR_TOMBSTONE;
            cur[idx].handle = 0;
            ZTG(dtor_cur_count)--;
            if (ZTG(dtor_cur_count) == 0 && ZTG(dtor_cur_used) >= 256U) {
                memset(cur, 0, ZT_DTOR_CUR_CAP * sizeof(zt_dtor_slot_t));
                ZTG(dtor_cur_used) = 0;
            }
            return true;
        }
        if (slot == 0) return false;
        idx = (idx + 1U) & ZT_DTOR_CUR_MASK;
    }
}

static bool zt_dtor_add_weak(zend_object *obj, zend_long seq_val) {
    if (!ZTG(dtor_first)) {
        HashTable *ht = (HashTable *)pemalloc(sizeof(HashTable), 1);
        zend_hash_init(ht, 16, NULL, NULL, 1);
        ZTG(dtor_first) = ht;
    }
    if (zend_hash_index_exists(ZTG(dtor_first), zend_object_to_weakref_key(obj))) {
        return true;
    }
    zval seq;
    ZVAL_LONG(&seq, seq_val);
    return zend_weakrefs_hash_add(ZTG(dtor_first), obj, &seq) != NULL;
}

static inline void zt_dtor_promote_one(zend_object *obj, uint32_t h, zend_long seq_val) {
    /* Verify live identity through the object store before touching obj memory. */
    if (EG(objects_store).object_buckets
        && h < EG(objects_store).top
        && EG(objects_store).object_buckets[h] == obj
        && obj->ce
        && obj->ce->destructor
        && ZEND_USER_CODE(obj->ce->destructor->type)) {
        if (!zt_dtor_add_weak(obj, seq_val)) {
            ZTG(dtor_skipped)++;
        }
    }
}

static void zt_dtor_promote_survivors(void) {
    zend_long seq_val = ZTG(dtor_capture_seq);
    if (ZTG(dtor_last_obj)) {
        zt_dtor_promote_one(ZTG(dtor_last_obj), ZTG(dtor_last_handle), seq_val);
        ZTG(dtor_last_obj) = NULL;
        ZTG(dtor_last_handle) = 0;
    }
    zt_dtor_slot_t *cur = ZTG(dtor_cur);
    if (!cur || ZTG(dtor_cur_count) == 0) {
        return;
    }
    for (uint32_t i = 0; i < ZT_DTOR_CUR_CAP; i++) {
        uintptr_t k = cur[i].ptr;
        if (k > ZT_DTOR_TOMBSTONE) {
            zt_dtor_promote_one((zend_object *)k, cur[i].handle, seq_val);
        }
    }
    memset(cur, 0, ZT_DTOR_CUR_CAP * sizeof(zt_dtor_slot_t));
    ZTG(dtor_cur_count) = 0;
    ZTG(dtor_cur_used) = 0;
}

static ZEND_COLD void zt_dtor_ctor_slow(zend_object *obj) {
    uint32_t persisted = ZTG(dtor_first) ? zend_hash_num_elements(ZTG(dtor_first)) : 0;
    if (persisted > 0 && zend_hash_index_exists(ZTG(dtor_first), zend_object_to_weakref_key(obj))) {
        return;
    }
    if (ZTG(dtor_last_obj) == NULL) {
        if (zt_dtor_cur_find(obj)) return;
        if (ZTG(dtor_cur_count) + persisted >= ZT_DTOR_MAX_LIVE) {
            ZTG(dtor_skipped)++;
            return;
        }
        ZTG(dtor_last_obj) = obj;
        ZTG(dtor_last_handle) = obj->handle;
        return;
    }
    if (zt_dtor_cur_find(obj)) return;
    if (1U + ZTG(dtor_cur_count) + persisted >= ZT_DTOR_MAX_LIVE) {
        ZTG(dtor_skipped)++;
        return;
    }
    if (zt_dtor_cur_insert(ZTG(dtor_last_obj), ZTG(dtor_last_handle)) < 0) {
        ZTG(dtor_skipped)++;
        return;
    }
    ZTG(dtor_last_obj) = obj;
    ZTG(dtor_last_handle) = obj->handle;
}

static void zendtop_ctor_fcall_begin(zend_execute_data *ex) {
    zendtop_user_fcall_begin(ex);
    if (UNEXPECTED(!ZTG(active) || !ZTG(programmatic) || Z_TYPE(ex->This) != IS_OBJECT)) {
        return;
    }
    zend_object *obj = Z_OBJ(ex->This);
    if (!obj->ce->destructor
        || !ZEND_USER_CODE(obj->ce->destructor->type)
        || (obj->ce->destructor->common.fn_flags & ZEND_ACC_GENERATOR)
        || UNEXPECTED(ZTG(dtor_last_obj) == obj)) {
        return;
    }
    if (EXPECTED(ZTG(dtor_last_obj) == NULL && ZTG(dtor_cur_count) == 0 && ZTG(dtor_first) == NULL)) {
        ZTG(dtor_last_obj) = obj;
        ZTG(dtor_last_handle) = obj->handle;
        return;
    }
    zt_dtor_ctor_slow(obj);
}

static void zendtop_ctor_fcall_end(zend_execute_data *ex, zval *retval) {
    if (UNEXPECTED(EG(exception) != NULL && ZTG(active) && ZTG(programmatic) && Z_TYPE(ex->This) == IS_OBJECT)) {
        zend_object *obj = Z_OBJ(ex->This);
        bool removed = false;
        if (ZTG(dtor_last_obj) == obj) {
            ZTG(dtor_last_obj) = NULL;
            ZTG(dtor_last_handle) = 0;
            removed = true;
        } else if (zt_dtor_cur_del(obj)) {
            removed = true;
        }
        if (removed) {
            /* Failed construction skips __destruct(): hand off to weakref so unwind clears it. */
            zt_dtor_add_weak(obj, ZTG(dtor_capture_seq));
        }
    }
    zendtop_user_fcall_end(ex, retval);
}

static void zendtop_dtor_fcall_begin(zend_execute_data *ex) {
    zendtop_user_fcall_begin(ex);
    if (UNEXPECTED(!ZTG(active) || !ZTG(programmatic) || Z_TYPE(ex->This) != IS_OBJECT)) {
        return;
    }
    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st || st->depth == 0 || st->frames[st->depth - 1].ex != ex)) {
        return;
    }
    uint32_t fdepth = st->depth - 1;
    zend_object *obj = Z_OBJ(ex->This);

    if (UNEXPECTED(st->dtor_depth >= st->dtor_cap)) {
        uint32_t ncap = st->dtor_cap ? st->dtor_cap * 2 : 8;
        zt_dtor_entry_t *next = (zt_dtor_entry_t *)realloc(st->dtor_stack, ncap * sizeof(zt_dtor_entry_t));
        if (!next) {
            ZTG(dtor_skipped)++;
            return;
        }
        st->dtor_stack = next;
        st->dtor_cap = ncap;
    }
    zt_dtor_entry_t *de = &st->dtor_stack[st->dtor_depth++];
    de->frame_depth = fdepth;
    de->prev_call = st->active_dtor_call;
    de->obj = obj;

    if (UNEXPECTED(ZTG(dtor_count) >= ZT_DTOR_MAX_CALLS)) {
        st->active_dtor_call = 0;
        ZTG(dtor_skipped)++;
        return;
    }
    if (UNEXPECTED(!ZTG(dtor_calls))) {
        ZTG(dtor_calls) = (zt_dtor_call_t *)malloc(ZT_DTOR_MAX_CALLS * sizeof(zt_dtor_call_t));
        if (!ZTG(dtor_calls)) {
            st->active_dtor_call = 0;
            ZTG(dtor_skipped)++;
            return;
        }
    }
    zend_long first_ctor = 0;
    if (EXPECTED(ZTG(dtor_last_obj) == obj)) {
        first_ctor = ZTG(dtor_capture_seq);
    } else if (ZTG(dtor_cur_count) > 0 && zt_dtor_cur_find(obj)) {
        first_ctor = ZTG(dtor_capture_seq);
    } else if (ZTG(dtor_first) && zend_hash_num_elements(ZTG(dtor_first)) > 0) {
        zval *seq = zend_hash_index_find(ZTG(dtor_first), zend_object_to_weakref_key(obj));
        if (seq) first_ctor = Z_LVAL_P(seq);
    }
    ZTG(dtor_calls)[ZTG(dtor_count)].node = st->frames[fdepth].node_id;
    ZTG(dtor_calls)[ZTG(dtor_count)].first_ctor = first_ctor;
    st->active_dtor_call = ++ZTG(dtor_count);
}

static void zendtop_dtor_fcall_end(zend_execute_data *ex, zval *retval) {
    if (EXPECTED(ZTG(active) && ZTG(programmatic))) {
        zt_stack_t *st = ZTG(current_stack);
        zend_object *obj = NULL;
        if (EXPECTED(st && st->dtor_depth > 0 && st->depth > 0)) {
            zt_dtor_entry_t *de = &st->dtor_stack[st->dtor_depth - 1];
            if (EXPECTED(de->frame_depth == st->depth - 1 && st->frames[de->frame_depth].ex == ex)) {
                obj = de->obj;
                st->active_dtor_call = de->prev_call;
                st->dtor_depth--;
            }
        }
        if (UNEXPECTED(!obj && Z_TYPE(ex->This) == IS_OBJECT)) {
            obj = Z_OBJ(ex->This);
        }
        if (EXPECTED(obj && (OBJ_FLAGS(obj) & IS_OBJ_DESTRUCTOR_CALLED))) {
            bool nested_same = false;
            if (UNEXPECTED(st && st->dtor_depth > 0)) {
                for (uint32_t i = st->dtor_depth; i > 0; i--) {
                    if (st->dtor_stack[i - 1].obj == obj) {
                        nested_same = true;
                        break;
                    }
                }
            }
            if (EXPECTED(!nested_same)) {
                bool removed = false;
                if (EXPECTED(ZTG(dtor_last_obj) == obj)) {
                    ZTG(dtor_last_obj) = NULL;
                    ZTG(dtor_last_handle) = 0;
                    removed = true;
                } else if (ZTG(dtor_cur_count) > 0 && zt_dtor_cur_del(obj)) {
                    removed = true;
                }
                if (UNEXPECTED(removed && GC_REFCOUNT(obj) > 2)) {
                    /* Resurrected in __destruct() or inside gc_collect_cycles(): track via weakref. */
                    zt_dtor_add_weak(obj, ZTG(dtor_capture_seq));
                }
            }
        }
    }
    zendtop_user_fcall_end(ex, retval);
}

static zend_observer_fcall_handlers zendtop_fcall_init(zend_execute_data *execute_data) {
    zend_observer_fcall_handlers handlers = {NULL, NULL};

    if ((!ZTG(active) && !ZTG(worker_armed)) || ZTG(sample_only) || !execute_data || !execute_data->func) {
        return handlers;
    }

    zend_function *func = execute_data->func;
    if (func->type == ZEND_INTERNAL_FUNCTION && !zt_is_tracked_internal(func)) {
        if (zt_is_explain_meta_func(func)) {
            handlers.end = zendtop_explain_meta_end;
        }
        return handlers;
    }

    if (ZTG(active) && !ZTG(reading_curl_info) && UNEXPECTED(zt_register_func(func) == UINT32_MAX)) {
        return handlers;
    }
    if (ZEND_USER_CODE(func->type) && !(func->common.fn_flags & ZEND_ACC_GENERATOR)) {
        if (ZTG(worker_armed) && func->common.scope) {
            if (func == func->common.scope->constructor) {
                handlers.begin = zendtop_ctor_fcall_begin;
                handlers.end = zendtop_ctor_fcall_end;
                return handlers;
            }
            if (func == func->common.scope->destructor) {
                handlers.begin = zendtop_dtor_fcall_begin;
                handlers.end = zendtop_dtor_fcall_end;
                return handlers;
            }
        }
        handlers.begin = zendtop_user_fcall_begin;
        handlers.end = zendtop_user_fcall_end;
        return handlers;
    }
    handlers.begin = zendtop_fcall_begin;
    handlers.end = zendtop_fcall_end;
    if (ZTG(worker_armed) && func->type == ZEND_INTERNAL_FUNCTION) {
        zt_http_kind http = zt_classify_http_func(func);
        zt_sql_kind sql = zt_classify_sql_func(func);
        zt_tx_kind tx = zt_classify_tx_func(func);
        zt_redis_kind rk = zt_classify_redis_func(func);
        if ((http >= ZT_HTTP_CURL_INIT && http <= ZT_HTTP_CURL_COPY)
            || http == ZT_HTTP_CURL_MULTI_INIT
            || http == ZT_HTTP_CURL_MULTI_ADD
            || http == ZT_HTTP_CURL_MULTI_REMOVE
            || http == ZT_HTTP_CURL_MULTI_CLOSE
            || zt_is_statement_update(sql)
            || sql == ZT_SQL_PG_FUNC
            || sql == ZT_SQL_MYSQLI_METHOD
            || sql == ZT_SQL_MYSQLI_FUNC
            || sql == ZT_SQL_PDO_EXEC
            || sql == ZT_SQL_PDO_QUERY
            || sql == ZT_SQL_STMT_EXEC
            || tx != ZT_TX_NONE
            || rk != ZT_REDIS_NONE
            || zt_is_explain_meta_func(func)) {
            handlers.end = zendtop_handle_end;
        }
    }
    return handlers;
}

static void zendtop_fiber_switch(zend_fiber_context *from, zend_fiber_context *to) {
    if (!ZTG(active)) {
        return;
    }

    uint64_t now = zt_now_ns();
    size_t mem = zend_memory_usage(0);
    if (mem > ZTG(session_peak_mem)) {
        ZTG(session_peak_mem) = mem;
    }
    if (ZTG(stack_count) > 0 && ZTG(stacks)[0].fiber == NULL && from != NULL) {
        ZTG(stacks)[0].fiber = from;
    }

    zt_stack_t *from_st = zt_find_or_create_stack(from);
    if (from_st && from_st->depth > 0) {
        zt_account_memory(&from_st->frames[from_st->depth - 1], mem);
        from_st->pause_start_ns = now;
    }

    zt_stack_t *to_st = zt_find_or_create_stack(to);
    if (to_st && to_st->depth > 0) {
        /* All open frames were paused. Keep their original waterfall timestamps. */
        if (to_st->pause_start_ns > 0 && now >= to_st->pause_start_ns) {
            to_st->paused_ns += now - to_st->pause_start_ns;
        }
        to_st->pause_start_ns = 0;
        to_st->frames[to_st->depth - 1].last_mem = mem;
    }
    ZTG(current_stack) = to_st;
}

static void zendtop_fiber_destroy(zend_fiber_context *destroying) {
    if (!ZTG(active)) {
        return;
    }
    for (uint32_t i = 0; i < ZTG(stack_count); i++) {
        if (ZTG(stacks)[i].fiber == destroying) {
            if (ZTG(current_stack) == &ZTG(stacks)[i]) {
                ZTG(current_stack) = NULL;
            }
            free(ZTG(stacks)[i].frames);
            free(ZTG(stacks)[i].dtor_stack);
            ZTG(stacks)[i].frames = NULL;
            ZTG(stacks)[i].dtor_stack = NULL;
            ZTG(stacks)[i].depth = 0;
            ZTG(stacks)[i].capacity = 0;
            ZTG(stacks)[i].active_dtor_call = 0;
            ZTG(stacks)[i].dtor_depth = 0;
            ZTG(stacks)[i].dtor_cap = 0;
            ZTG(stacks)[i].fiber = (zend_fiber_context *)(uintptr_t)1;
            break;
        }
    }
}

/* ---- Strict UTF-8 & binary-safe JSON serializer ---- */

static void zt_json_write_escaped_len(FILE *fp, const char *s, size_t len) {
    fputc('"', fp);
    if (s && len > 0) {
        const unsigned char *p = (const unsigned char *)s;
        size_t i = 0;
        while (i < len) {
            size_t run_start = i;
            while (i < len) {
                unsigned char c = p[i];
                if (c < 0x20 || c >= 0x7f || c == '"' || c == '\\') {
                    break;
                }
                i++;
            }
            if (i > run_start) {
                fwrite(p + run_start, 1, i - run_start, fp);
                if (i >= len) {
                    break;
                }
            }

            unsigned char c = p[i];
            if (c < 0x80) {
                switch (c) {
                    case '"':  fputs("\\\"", fp); break;
                    case '\\': fputs("\\\\", fp); break;
                    case '\b': fputs("\\b", fp); break;
                    case '\f': fputs("\\f", fp); break;
                    case '\n': fputs("\\n", fp); break;
                    case '\r': fputs("\\r", fp); break;
                    case '\t': fputs("\\t", fp); break;
                    default:
                        fprintf(fp, "\\u%04x", c);
                        break;
                }
                i++;
                continue;
            }

            /* Validate RFC 3629 UTF-8 multi-byte sequences */
            if (c >= 0xC2 && c <= 0xDF && i + 1 < len) {
                unsigned char c1 = p[i + 1];
                if ((c1 & 0xC0) == 0x80) {
                    fputc(c, fp);
                    fputc(c1, fp);
                    i += 2;
                    continue;
                }
            } else if (c >= 0xE0 && c <= 0xEF && i + 2 < len) {
                unsigned char c1 = p[i + 1];
                unsigned char c2 = p[i + 2];
                bool ok = ((c2 & 0xC0) == 0x80)
                    && ((c == 0xE0 && c1 >= 0xA0 && c1 <= 0xBF)
                        || (c == 0xED && c1 >= 0x80 && c1 <= 0x9F)
                        || (c != 0xE0 && c != 0xED && (c1 & 0xC0) == 0x80));
                if (ok) {
                    fputc(c, fp);
                    fputc(c1, fp);
                    fputc(c2, fp);
                    i += 3;
                    continue;
                }
            } else if (c >= 0xF0 && c <= 0xF4 && i + 3 < len) {
                unsigned char c1 = p[i + 1];
                unsigned char c2 = p[i + 2];
                unsigned char c3 = p[i + 3];
                bool ok = ((c2 & 0xC0) == 0x80) && ((c3 & 0xC0) == 0x80)
                    && ((c == 0xF0 && c1 >= 0x90 && c1 <= 0xBF)
                        || (c == 0xF4 && c1 >= 0x80 && c1 <= 0x8F)
                        || (c >= 0xF1 && c <= 0xF3 && (c1 & 0xC0) == 0x80));
                if (ok) {
                    fputc(c, fp);
                    fputc(c1, fp);
                    fputc(c2, fp);
                    fputc(c3, fp);
                    i += 4;
                    continue;
                }
            }

            /* Invalid UTF-8 byte: escape cleanly as ASCII \xHH so JSON stays valid */
            fprintf(fp, "\\\\x%02x", c);
            i++;
        }
    }
    fputc('"', fp);
}

static void zt_json_write_escaped(FILE *fp, const char *s) {
    zt_json_write_escaped_len(fp, s, s ? strlen(s) : 0);
}

static FILE *zt_open_output_file(const char *path, bool exclusive_tmp) {
#ifdef PHP_WIN32
    (void)exclusive_tmp;
    return fopen(path, "wb");
#else
    int flags = O_WRONLY | O_CREAT | (exclusive_tmp ? O_EXCL : O_TRUNC);
#ifdef O_NOFOLLOW
    flags |= O_NOFOLLOW;
#endif
    int fd = open(path, flags, 0640);
    if (fd < 0) {
        return NULL;
    }
    FILE *fp = fdopen(fd, "wb");
    if (!fp) {
        close(fd);
    }
    return fp;
#endif
}

static char *zt_sapi_getenv_dup(const char *name, size_t len) {
    if (!sapi_module.getenv) {
        return NULL;
    }
    char *val = sapi_getenv(name, len);
    if (!val) {
        return NULL;
    }
    char *copy = strdup(val);
    efree(val);
    return copy;
}

typedef struct {
    char *name;
    uint64_t mtime_ns;
    bool keep;
} zt_prune_entry_t;

static int zt_cmp_prune_entry(const void *a, const void *b) {
    const zt_prune_entry_t *ea = (const zt_prune_entry_t *)a;
    const zt_prune_entry_t *eb = (const zt_prune_entry_t *)b;
    if (ea->keep != eb->keep) {
        return ea->keep ? 1 : -1;
    }
    if (ea->mtime_ns != eb->mtime_ns) {
        return ea->mtime_ns < eb->mtime_ns ? -1 : 1;
    }
    return strcmp(ea->name, eb->name);
}

static void zt_prune_output_dir(const char *dir, uint32_t max_files, const char *keep_name) {
    if (!dir || dir[0] == '\0' || max_files == 0) {
        return;
    }

    size_t cap = 64;
    size_t count = 0;
    zt_prune_entry_t *entries = (zt_prune_entry_t *)malloc(cap * sizeof(zt_prune_entry_t));
    if (!entries) {
        return;
    }
    size_t dlen = strlen(dir);

#ifdef PHP_WIN32
    char *pattern = (char *)malloc(dlen + 8);
    if (!pattern) {
        free(entries);
        return;
    }
    snprintf(pattern, dlen + 8, "%s\\*.ztp", dir);
    WIN32_FIND_DATAA ffd;
    HANDLE hFind = FindFirstFileA(pattern, &ffd);
    free(pattern);
    if (hFind != INVALID_HANDLE_VALUE) {
        do {
            if (ffd.dwFileAttributes & FILE_ATTRIBUTE_DIRECTORY) {
                continue;
            }
            const char *name = ffd.cFileName;
            size_t nlen = strlen(name);
            if (nlen < 5 || name[0] == '.' || strcmp(name + nlen - 4, ".ztp") != 0) {
                continue;
            }
            if (count >= cap) {
                size_t next_cap = cap * 2;
                zt_prune_entry_t *next = (zt_prune_entry_t *)realloc(entries, next_cap * sizeof(zt_prune_entry_t));
                if (!next) break;
                entries = next;
                cap = next_cap;
            }
            char *dup = strdup(name);
            if (dup) {
                uint64_t mtime = (((uint64_t)ffd.ftLastWriteTime.dwHighDateTime) << 32)
                    | (uint64_t)ffd.ftLastWriteTime.dwLowDateTime;
                entries[count].name = dup;
                entries[count].mtime_ns = mtime;
                entries[count].keep = (keep_name != NULL && strcmp(name, keep_name) == 0);
                count++;
            }
        } while (FindNextFileA(hFind, &ffd) != 0);
        FindClose(hFind);
    }
#else
    DIR *dp = opendir(dir);
    if (dp) {
        struct dirent *de;
        while ((de = readdir(dp)) != NULL) {
            const char *name = de->d_name;
            size_t nlen = strlen(name);
            if (nlen < 5 || name[0] == '.' || strcmp(name + nlen - 4, ".ztp") != 0) {
                continue;
            }
            size_t plen = dlen + nlen + 2;
            char *full = (char *)malloc(plen);
            if (!full) {
                continue;
            }
            snprintf(full, plen, "%s/%s", dir, name);
            struct stat st;
            bool ok = (stat(full, &st) == 0);
            free(full);
            if (!ok) {
                continue;
            }
            if (count >= cap) {
                size_t next_cap = cap * 2;
                zt_prune_entry_t *next = (zt_prune_entry_t *)realloc(entries, next_cap * sizeof(zt_prune_entry_t));
                if (!next) break;
                entries = next;
                cap = next_cap;
            }
            char *dup = strdup(name);
            if (dup) {
#ifdef __APPLE__
                uint64_t mtime_ns = (uint64_t)st.st_mtimespec.tv_sec * 1000000000ULL + (uint64_t)st.st_mtimespec.tv_nsec;
#else
                uint64_t mtime_ns = (uint64_t)st.st_mtim.tv_sec * 1000000000ULL + (uint64_t)st.st_mtim.tv_nsec;
#endif
                entries[count].name = dup;
                entries[count].mtime_ns = mtime_ns;
                entries[count].keep = (keep_name != NULL && strcmp(name, keep_name) == 0);
                count++;
            }
        }
        closedir(dp);
    }
#endif

    if (count > (size_t)max_files) {
        qsort(entries, count, sizeof(zt_prune_entry_t), zt_cmp_prune_entry);
        size_t to_remove = count - (size_t)max_files;
        for (size_t i = 0; i < to_remove; i++) {
            size_t plen = dlen + strlen(entries[i].name) + 2;
            char *full = (char *)malloc(plen);
            if (full) {
                snprintf(full, plen, "%s/%s", dir, entries[i].name);
                remove(full);
                free(full);
            }
        }
    }

    for (size_t i = 0; i < count; i++) {
        free(entries[i].name);
    }
    free(entries);
}

#define ZT_OBJ_SNAP_MAX_SCAN 262144U
#define ZT_OBJ_SNAP_MAX_CLASSES 4096U
#define ZT_OBJ_SNAP_MAP_CAP 8192U
#define ZT_OBJ_GROWTH_TOP 16U

static void zt_free_obj_snap(zt_obj_snap_t **arr, uint32_t *count) {
    if (*arr) {
        for (uint32_t i = 0; i < *count; i++) {
            free((*arr)[i].name);
        }
        free(*arr);
        *arr = NULL;
    }
    *count = 0;
}

static void zt_snapshot_live_objects(
    zt_obj_snap_t **out_arr,
    uint32_t *out_count,
    uint32_t *out_live,
    bool *out_truncated
) {
    *out_arr = NULL;
    *out_count = 0;
    *out_live = 0;
    *out_truncated = false;

    if (!EG(objects_store).object_buckets || EG(objects_store).top <= 1) {
        return;
    }

    uint32_t top = EG(objects_store).top;
    uint32_t limit = top;
    if (limit > ZT_OBJ_SNAP_MAX_SCAN) {
        limit = ZT_OBJ_SNAP_MAX_SCAN;
        *out_truncated = true;
    }

    const zend_class_entry **keys = (const zend_class_entry **)calloc(ZT_OBJ_SNAP_MAP_CAP, sizeof(const zend_class_entry *));
    uint32_t *counts = (uint32_t *)calloc(ZT_OBJ_SNAP_MAP_CAP, sizeof(uint32_t));
    if (!keys || !counts) {
        free(keys);
        free(counts);
        *out_truncated = true;
        return;
    }
    uint32_t used = 0;
    uint32_t live = 0;

    for (uint32_t i = 1; i < limit; i++) {
        zend_object *obj = EG(objects_store).object_buckets[i];
        if (!obj || !IS_OBJ_VALID(obj)) {
            continue;
        }
        live++;
        const zend_class_entry *ce = obj->ce;
        if (!ce || !ce->name) {
            continue;
        }
        uint32_t idx = (uint32_t)(zt_mix64((uint64_t)(uintptr_t)ce) & (ZT_OBJ_SNAP_MAP_CAP - 1U));
        for (uint32_t step = 0; step < ZT_OBJ_SNAP_MAP_CAP; step++) {
            const zend_class_entry *slot = keys[idx];
            if (slot == ce) {
                counts[idx]++;
                break;
            }
            if (!slot) {
                if (used < ZT_OBJ_SNAP_MAX_CLASSES) {
                    keys[idx] = ce;
                    counts[idx] = 1;
                    used++;
                } else {
                    *out_truncated = true;
                }
                break;
            }
            idx = (idx + 1U) & (ZT_OBJ_SNAP_MAP_CAP - 1U);
        }
    }

    *out_live = live;
    if (used == 0) {
        free(keys);
        free(counts);
        return;
    }

    zt_obj_snap_t *arr = (zt_obj_snap_t *)calloc(used, sizeof(zt_obj_snap_t));
    if (!arr) {
        free(keys);
        free(counts);
        *out_truncated = true;
        return;
    }
    uint32_t n = 0;
    for (uint32_t i = 0; i < ZT_OBJ_SNAP_MAP_CAP; i++) {
        if (!keys[i]) {
            continue;
        }
        size_t len = ZSTR_LEN(keys[i]->name);
        char *copy = zt_memdup_z(ZSTR_VAL(keys[i]->name), len);
        if (!copy) {
            *out_truncated = true;
            continue;
        }
        arr[n].name = copy;
        arr[n].name_len = len;
        arr[n].hash = zt_fnv1a_bytes(14695981039346656037ULL, copy, len);
        arr[n].count = counts[i];
        n++;
    }
    free(keys);
    free(counts);
    *out_arr = arr;
    *out_count = n;
}

static int zt_obj_growth_cmp(const void *a, const void *b) {
    const zt_obj_growth_t *ga = (const zt_obj_growth_t *)a;
    const zt_obj_growth_t *gb = (const zt_obj_growth_t *)b;
    if (ga->delta != gb->delta) {
        return ga->delta < gb->delta ? 1 : -1;
    }
    if (ga->live != gb->live) {
        return ga->live < gb->live ? 1 : -1;
    }
    size_t min_len = ga->name_len < gb->name_len ? ga->name_len : gb->name_len;
    int cmp = memcmp(ga->name, gb->name, min_len);
    if (cmp != 0) {
        return cmp;
    }
    return ga->name_len < gb->name_len ? -1 : (ga->name_len > gb->name_len ? 1 : 0);
}

static int zt_obj_live_cmp(const void *a, const void *b) {
    const zt_obj_snap_t *sa = (const zt_obj_snap_t *)a;
    const zt_obj_snap_t *sb = (const zt_obj_snap_t *)b;
    if (sa->count != sb->count) {
        return sa->count < sb->count ? 1 : -1;
    }
    size_t min_len = sa->name_len < sb->name_len ? sa->name_len : sb->name_len;
    int cmp = memcmp(sa->name, sb->name, min_len);
    if (cmp != 0) {
        return cmp;
    }
    return sa->name_len < sb->name_len ? -1 : (sa->name_len > sb->name_len ? 1 : 0);
}

static void zt_emit_worker_memory(FILE *fp, size_t end_mem) {
    int64_t retained_bytes = (int64_t)end_mem - (int64_t)ZTG(worker_start_mem);
    zend_gc_status end_gcs;
    zend_gc_get_status(&end_gcs);
    int64_t gc_roots_delta = (int64_t)end_gcs.num_roots - (int64_t)ZTG(worker_start_gc_roots);

    zt_obj_snap_t *end_objs = NULL;
    uint32_t end_obj_count = 0;
    uint32_t end_obj_live = 0;
    bool end_truncated = false;
    zt_snapshot_live_objects(&end_objs, &end_obj_count, &end_obj_live, &end_truncated);

    bool truncated = ZTG(worker_start_obj_truncated) || end_truncated;
    int64_t live_delta = (int64_t)end_obj_live - (int64_t)ZTG(worker_start_obj_live);

    /* O(1) hash index over worker_start_objs so diffing up to 4,096 classes stays linear. */
    uint32_t start_count = ZTG(worker_start_obj_count);
    uint32_t start_cap = 0;
    uint32_t *start_ht = NULL;
    if (start_count > 0 && end_obj_count > 0) {
        start_cap = 16U;
        while (start_cap < start_count * 2U && start_cap < (ZT_OBJ_SNAP_MAP_CAP * 2U)) {
            start_cap <<= 1U;
        }
        start_ht = (uint32_t *)calloc(start_cap, sizeof(uint32_t));
        if (start_ht) {
            uint32_t mask = start_cap - 1U;
            for (uint32_t j = 0; j < start_count; j++) {
                uint32_t idx = (uint32_t)(ZTG(worker_start_objs)[j].hash & mask);
                while (start_ht[idx] != 0U) {
                    idx = (idx + 1U) & mask;
                }
                start_ht[idx] = j + 1U;
            }
        }
    }

    zt_obj_growth_t *grown = end_obj_count > 0
        ? (zt_obj_growth_t *)calloc(end_obj_count, sizeof(zt_obj_growth_t))
        : NULL;
    uint32_t grown_count = 0;
    if (grown) {
        uint32_t mask = start_cap > 0 ? (start_cap - 1U) : 0U;
        for (uint32_t i = 0; i < end_obj_count; i++) {
            uint32_t start_c = 0;
            if (start_ht) {
                uint32_t idx = (uint32_t)(end_objs[i].hash & mask);
                while (start_ht[idx] != 0U) {
                    const zt_obj_snap_t *st = &ZTG(worker_start_objs)[start_ht[idx] - 1U];
                    if (st->hash == end_objs[i].hash
                        && st->name_len == end_objs[i].name_len
                        && memcmp(st->name, end_objs[i].name, end_objs[i].name_len) == 0
                    ) {
                        start_c = st->count;
                        break;
                    }
                    idx = (idx + 1U) & mask;
                }
            } else {
                for (uint32_t j = 0; j < start_count; j++) {
                    if (ZTG(worker_start_objs)[j].hash == end_objs[i].hash
                        && ZTG(worker_start_objs)[j].name_len == end_objs[i].name_len
                        && memcmp(ZTG(worker_start_objs)[j].name, end_objs[i].name, end_objs[i].name_len) == 0
                    ) {
                        start_c = ZTG(worker_start_objs)[j].count;
                        break;
                    }
                }
            }
            if (end_objs[i].count > start_c) {
                grown[grown_count].name = end_objs[i].name;
                grown[grown_count].name_len = end_objs[i].name_len;
                grown[grown_count].delta = end_objs[i].count - start_c;
                grown[grown_count].live = end_objs[i].count;
                grown_count++;
            }
        }
        if (grown_count > 1) {
            qsort(grown, grown_count, sizeof(zt_obj_growth_t), zt_obj_growth_cmp);
        }
    } else if (end_obj_count > 0) {
        truncated = true;
    }

    fprintf(fp, ",\"worker_memory\":{\"pid\":%ld,\"start_bytes\":%zu,\"end_bytes\":%zu,\"retained_bytes\":%lld",
        (long)getpid(), ZTG(worker_start_mem), end_mem, (long long)retained_bytes);
    fprintf(fp, ",\"start_gc_roots\":%u,\"end_gc_roots\":%u,\"gc_roots_delta\":%lld,\"gc_runs_start\":%u,\"gc_runs_end\":%u",
        ZTG(worker_start_gc_roots), end_gcs.num_roots, (long long)gc_roots_delta,
        ZTG(worker_start_gc_runs), end_gcs.runs);
    fprintf(fp, ",\"live_objects_start\":%u,\"live_objects_end\":%u,\"live_objects_delta\":%lld",
        ZTG(worker_start_obj_live), end_obj_live, (long long)live_delta);
    fprintf(fp, ",\"objects_truncated\":%s,\"grown_classes\":[", truncated ? "true" : "false");

    uint32_t emit_n = grown_count > ZT_OBJ_GROWTH_TOP ? ZT_OBJ_GROWTH_TOP : grown_count;
    for (uint32_t i = 0; i < emit_n; i++) {
        if (i > 0) fputc(',', fp);
        fputs("{\"class\":", fp);
        zt_json_write_escaped_len(fp, grown[i].name, grown[i].name_len);
        fprintf(fp, ",\"delta\":%u,\"live\":%u}", grown[i].delta, grown[i].live);
    }
    fputs("],\"top_classes\":[", fp);
    if (end_obj_count > 1) {
        qsort(end_objs, end_obj_count, sizeof(zt_obj_snap_t), zt_obj_live_cmp);
    }
    uint32_t top_n = end_obj_count > ZT_OBJ_GROWTH_TOP ? ZT_OBJ_GROWTH_TOP : end_obj_count;
    for (uint32_t i = 0; i < top_n; i++) {
        if (i > 0) fputc(',', fp);
        fputs("{\"class\":", fp);
        zt_json_write_escaped_len(fp, end_objs[i].name, end_objs[i].name_len);
        fprintf(fp, ",\"live\":%u}", end_objs[i].count);
    }
    fputs("]}", fp);

    free(start_ht);
    free(grown);
    zt_free_obj_snap(&end_objs, &end_obj_count);
}

#define ZT_LINE_SAMPLE_MAX 4096U
#define ZT_LINE_SAMPLE_CAP 8192U
#define ZT_LINE_SAMPLE_EMIT_TOP 128U
#define ZT_SAMPLE_MAX_DEPTH 256U

static void (*orig_zend_interrupt_function)(zend_execute_data *execute_data) = NULL;
#ifndef PHP_WIN32
static bool zt_has_pcntl = false;
#endif

static void zt_free_line_samples(void) {
    if (ZTG(line_samples)) {
        for (uint32_t i = 0; i < ZTG(line_sample_count); i++) {
            free(ZTG(line_samples)[i].file);
            free(ZTG(line_samples)[i].func);
        }
        free(ZTG(line_samples));
        ZTG(line_samples) = NULL;
    }
    free(ZTG(line_sample_ht));
    ZTG(line_sample_ht) = NULL;
    ZTG(line_sample_count) = 0;
    ZTG(sampler_total_samples) = 0;
    ZTG(sampler_dropped) = 0;
}

static void zt_record_line_sample(
    const char *file,
    size_t file_len,
    uint32_t line,
    const char *func,
    size_t func_len,
    uint64_t dt_ns
) {
    if (!file || file_len == 0) {
        return;
    }
    if (!ZTG(line_samples)) {
        ZTG(line_samples) = (zt_line_sample_t *)calloc(ZT_LINE_SAMPLE_MAX, sizeof(zt_line_sample_t));
        ZTG(line_sample_ht) = (uint32_t *)calloc(ZT_LINE_SAMPLE_CAP, sizeof(uint32_t));
        if (!ZTG(line_samples) || !ZTG(line_sample_ht)) {
            free(ZTG(line_samples));
            free(ZTG(line_sample_ht));
            ZTG(line_samples) = NULL;
            ZTG(line_sample_ht) = NULL;
            ZTG(sampler_dropped)++;
            return;
        }
    }

    uint64_t h = zt_fnv1a_bytes(14695981039346656037ULL, file, file_len);
    h = zt_fnv1a_bytes(h, func ? func : "", func_len);
    h ^= (uint64_t)line * 0x9e3779b97f4a7c15ULL;
    h = zt_mix64(h);

    uint32_t mask = ZT_LINE_SAMPLE_CAP - 1U;
    uint32_t idx = (uint32_t)(h & mask);
    for (uint32_t step = 0; step < ZT_LINE_SAMPLE_CAP; step++) {
        uint32_t slot = ZTG(line_sample_ht)[idx];
        if (slot == 0U) {
            if (ZTG(line_sample_count) >= ZT_LINE_SAMPLE_MAX) {
                ZTG(sampler_dropped)++;
                return;
            }
            uint32_t pos = ZTG(line_sample_count);
            char *fcopy = zt_memdup_z(file, file_len);
            char *ncopy = zt_memdup_z(func ? func : "{main}", func ? func_len : 6);
            if (!fcopy || !ncopy) {
                free(fcopy);
                free(ncopy);
                ZTG(sampler_dropped)++;
                return;
            }
            zt_line_sample_t *ls = &ZTG(line_samples)[pos];
            ls->file = fcopy;
            ls->file_len = file_len;
            ls->func = ncopy;
            ls->func_len = func ? func_len : 6;
            ls->line = line;
            ls->samples = 1;
            ls->ns = dt_ns;
            ls->hash = h;
            ZTG(line_sample_count) = pos + 1U;
            ZTG(line_sample_ht)[idx] = pos + 1U;
            return;
        }
        zt_line_sample_t *ls = &ZTG(line_samples)[slot - 1U];
        if (ls->hash == h && ls->line == line && ls->file_len == file_len && ls->func_len == func_len
            && memcmp(ls->file, file, file_len) == 0
            && (func_len == 0 || memcmp(ls->func, func, func_len) == 0)
        ) {
            ls->samples++;
            ls->ns += dt_ns;
            return;
        }
        idx = (idx + 1U) & mask;
    }
    ZTG(sampler_dropped)++;
}

static void zt_record_vm_sample(zend_execute_data *execute_data) {
    uint64_t now = zt_now_ns();
    uint64_t default_dt = (uint64_t)(ZTG(sample_interval_ms) > 0 ? ZTG(sample_interval_ms) : 2U) * 1000000ULL;
    uint64_t dt = (now > ZTG(sampler_last_ns)) ? (now - ZTG(sampler_last_ns)) : default_dt;
    ZTG(sampler_last_ns) = now;
    ZTG(sampler_total_samples)++;

    size_t mem = zend_memory_usage(0);
    if (mem > ZTG(session_peak_mem)) {
        ZTG(session_peak_mem) = mem;
    }

    zend_function *frames[ZT_SAMPLE_MAX_DEPTH];
    uint32_t depth = 0;
    const zend_execute_data *user_top = NULL;

    for (const zend_execute_data *cur = execute_data; cur && depth < ZT_SAMPLE_MAX_DEPTH; cur = cur->prev_execute_data) {
        if (!cur->func) {
            continue;
        }
        if (!user_top && ZEND_USER_CODE(cur->func->type) && cur->func->op_array.filename) {
            user_top = cur;
        }
        if (ZTG(sample_only)) {
            frames[depth++] = cur->func;
        } else if (user_top) {
            break;
        }
    }

    if (user_top) {
        zend_function *uf = user_top->func;
        uint32_t lineno = (user_top->opline && user_top->opline->lineno > 0)
            ? user_top->opline->lineno
            : uf->op_array.line_start;
        size_t flen = 0;
        char *fname = zt_format_func_name(uf, &flen);
        zt_record_line_sample(
            ZSTR_VAL(uf->op_array.filename),
            ZSTR_LEN(uf->op_array.filename),
            lineno,
            fname ? fname : "{main}",
            fname ? flen : 6,
            dt
        );
        free(fname);
    }

    if (ZTG(sample_only) && depth > 0) {
        int32_t parent_id = -1;
        uint32_t seen_fids[ZT_SAMPLE_MAX_DEPTH];
        uint32_t seen_n = 0;
        for (uint32_t k = depth; k > 0; k--) {
            zend_function *f = frames[k - 1];
            uint32_t fid = zt_register_func(f);
            if (fid == UINT32_MAX) {
                break;
            }
            uint32_t nid = zt_trie_get_or_create(parent_id, fid);
            if (nid == UINT32_MAX) {
                break;
            }
            ZTG(nodes)[nid].incl_ns += dt;
            bool dup_fid = false;
            for (uint32_t j = 0; j < seen_n; j++) {
                if (seen_fids[j] == fid) {
                    dup_fid = true;
                    break;
                }
            }
            if (!dup_fid) {
                seen_fids[seen_n++] = fid;
                ZTG(funcs)[fid].incl_ns += dt;
            }
            if (k == 1) {
                ZTG(nodes)[nid].self_ns += dt;
                ZTG(nodes)[nid].calls++;
                ZTG(funcs)[fid].self_ns += dt;
                ZTG(funcs)[fid].calls++;
                ZTG(total_calls)++;
            }
            parent_id = (int32_t)nid;
        }
    }
}

static void zt_interrupt_function(zend_execute_data *execute_data) {
    bool sample_triggered = false;
    bool other_interrupt = false;
    if (ZTG(sampler)) {
        other_interrupt = zend_atomic_bool_exchange_ex(&ZTG(sampler)->had_other_interrupt, false);
        if (zend_atomic_bool_exchange_ex(&ZTG(sampler)->pending, false)) {
            sample_triggered = true;
            if (ZTG(active) && !ZTG(in_sampler) && !ZTG(in_explain)) {
                ZTG(in_sampler) = true;
                zt_record_vm_sample(execute_data);
                ZTG(in_sampler) = false;
            }
        }
    } else if (ZTG(sampler_stale_interrupt)) {
        ZTG(sampler_stale_interrupt) = false;
        sample_triggered = true;
    }
#ifndef PHP_WIN32
    if (orig_zend_interrupt_function
        && (!sample_triggered || other_interrupt || !zt_has_pcntl || ZTG(pcntl_async_enabled))
    ) {
        orig_zend_interrupt_function(execute_data);
    }
#else
    (void)sample_triggered;
    (void)other_interrupt;
    if (orig_zend_interrupt_function) {
        orig_zend_interrupt_function(execute_data);
    }
#endif
}

#ifdef PHP_WIN32
static DWORD WINAPI zt_sampler_thread_main(LPVOID arg) {
    zt_sampler_ctx_t *ctx = (zt_sampler_ctx_t *)arg;
    DWORD wait_ms = ctx->interval_us >= 1000U ? (DWORD)(ctx->interval_us / 1000U) : 1U;
    LARGE_INTEGER due;
    due.QuadPart = -(LONGLONG)ctx->interval_us * 10LL;
    HANDLE handles[2] = {ctx->stop_event, ctx->timer};
    while (!zend_atomic_bool_load_ex(&ctx->stop)) {
        DWORD res;
        if (ctx->timer && SetWaitableTimer(ctx->timer, &due, 0, NULL, NULL, FALSE)) {
            res = WaitForMultipleObjects(2, handles, FALSE, INFINITE);
        } else {
            res = WaitForSingleObject(ctx->stop_event, wait_ms);
        }
        if (res == WAIT_OBJECT_0 || zend_atomic_bool_load_ex(&ctx->stop)) {
            break;
        }
        if (!zend_atomic_bool_exchange_ex(&ctx->pending, true)) {
            if (zend_atomic_bool_exchange_ex(ctx->vm_interrupt_ptr, true)) {
                zend_atomic_bool_store_ex(&ctx->had_other_interrupt, true);
            }
        }
    }
    return 0;
}
#else
static void *zt_sampler_thread_main(void *arg) {
    zt_sampler_ctx_t *ctx = (zt_sampler_ctx_t *)arg;
    pthread_mutex_lock(&ctx->mu);
    while (!zend_atomic_bool_load_ex(&ctx->stop)) {
#ifdef __APPLE__
        struct timespec rel;
        rel.tv_sec = (time_t)(ctx->interval_us / 1000000U);
        rel.tv_nsec = (long)((ctx->interval_us % 1000000U) * 1000U);
        pthread_cond_timedwait_relative_np(&ctx->cv, &ctx->mu, &rel);
#else
        struct timespec ts;
        clock_gettime(ctx->has_cond_monotonic ? CLOCK_MONOTONIC : CLOCK_REALTIME, &ts);
        uint64_t nsec = (uint64_t)ts.tv_nsec + (uint64_t)ctx->interval_us * 1000ULL;
        ts.tv_sec += (time_t)(nsec / 1000000000ULL);
        ts.tv_nsec = (long)(nsec % 1000000000ULL);
        pthread_cond_timedwait(&ctx->cv, &ctx->mu, &ts);
#endif
        if (zend_atomic_bool_load_ex(&ctx->stop)) {
            break;
        }
        if (!zend_atomic_bool_exchange_ex(&ctx->pending, true)) {
            if (zend_atomic_bool_exchange_ex(ctx->vm_interrupt_ptr, true)) {
                zend_atomic_bool_store_ex(&ctx->had_other_interrupt, true);
            }
        }
    }
    pthread_mutex_unlock(&ctx->mu);
    return NULL;
}
#endif

static void zt_sampler_start(uint32_t interval_ms) {
    if (interval_ms == 0 || ZTG(sampler) != NULL) {
        return;
    }
    if (interval_ms > 1000U) {
        interval_ms = 1000U;
    }
    zt_sampler_ctx_t *ctx = (zt_sampler_ctx_t *)calloc(1, sizeof(zt_sampler_ctx_t));
    if (!ctx) {
        return;
    }
    ctx->vm_interrupt_ptr = &EG(vm_interrupt);
    zend_atomic_bool_store_ex(&ctx->stop, false);
    zend_atomic_bool_store_ex(&ctx->pending, false);
    zend_atomic_bool_store_ex(&ctx->had_other_interrupt, false);
    ZTG(sampler_stale_interrupt) = false;
    ctx->interval_us = interval_ms * 1000U;
    ctx->owner_pid = (long)getpid();
    ZTG(sampler_last_ns) = ZTG(request_start_ns);
    ZTG(sampler) = ctx;

#ifdef PHP_WIN32
    ctx->stop_event = CreateEvent(NULL, TRUE, FALSE, NULL);
    if (!ctx->stop_event) {
        ZTG(sampler) = NULL;
        free(ctx);
        return;
    }
#ifdef CREATE_WAITABLE_TIMER_HIGH_RESOLUTION
    ctx->timer = CreateWaitableTimerExW(NULL, NULL, CREATE_WAITABLE_TIMER_HIGH_RESOLUTION, TIMER_ALL_ACCESS);
#endif
    ctx->thread = CreateThread(NULL, 0, zt_sampler_thread_main, ctx, 0, NULL);
    if (!ctx->thread) {
        if (ctx->timer) {
            CloseHandle(ctx->timer);
        }
        CloseHandle(ctx->stop_event);
        ZTG(sampler) = NULL;
        free(ctx);
        return;
    }
#else
    if (pthread_mutex_init(&ctx->mu, NULL) != 0) {
        ZTG(sampler) = NULL;
        free(ctx);
        return;
    }
    pthread_condattr_t attr;
    pthread_condattr_init(&attr);
#if !defined(__APPLE__) && defined(CLOCK_MONOTONIC)
    if (pthread_condattr_setclock(&attr, CLOCK_MONOTONIC) == 0) {
        ctx->has_cond_monotonic = true;
    }
#endif
    if (pthread_cond_init(&ctx->cv, &attr) != 0) {
        pthread_condattr_destroy(&attr);
        pthread_mutex_destroy(&ctx->mu);
        ZTG(sampler) = NULL;
        free(ctx);
        return;
    }
    pthread_condattr_destroy(&attr);
    if (pthread_create(&ctx->thread, NULL, zt_sampler_thread_main, ctx) != 0) {
        pthread_cond_destroy(&ctx->cv);
        pthread_mutex_destroy(&ctx->mu);
        ZTG(sampler) = NULL;
        free(ctx);
        return;
    }
#endif
}

static void zt_sampler_stop(void) {
    zt_sampler_ctx_t *ctx = ZTG(sampler);
    if (!ctx) {
        return;
    }
    ZTG(sampler) = NULL;
    zend_atomic_bool_store_ex(&ctx->stop, true);

    /* Never join a parent thread inside a pcntl_fork() child process. */
    if ((long)getpid() != ctx->owner_pid) {
        if (zend_atomic_bool_exchange_ex(&ctx->pending, false)
            && !zend_atomic_bool_load_ex(&ctx->had_other_interrupt)
        ) {
            ZTG(sampler_stale_interrupt) = true;
        }
        free(ctx);
        return;
    }

#ifdef PHP_WIN32
    SetEvent(ctx->stop_event);
    WaitForSingleObject(ctx->thread, INFINITE);
    CloseHandle(ctx->thread);
    if (ctx->timer) {
        CloseHandle(ctx->timer);
    }
    CloseHandle(ctx->stop_event);
#else
    pthread_mutex_lock(&ctx->mu);
    pthread_cond_signal(&ctx->cv);
    pthread_mutex_unlock(&ctx->mu);
    pthread_join(ctx->thread, NULL);
    pthread_cond_destroy(&ctx->cv);
    pthread_mutex_destroy(&ctx->mu);
#endif
    if (zend_atomic_bool_exchange_ex(&ctx->pending, false)
        && !zend_atomic_bool_load_ex(&ctx->had_other_interrupt)
    ) {
        ZTG(sampler_stale_interrupt) = true;
    }
    free(ctx);
}

static int zt_line_sample_cmp(const void *a, const void *b) {
    const zt_line_sample_t *la = (const zt_line_sample_t *)a;
    const zt_line_sample_t *lb = (const zt_line_sample_t *)b;
    if (la->ns != lb->ns) {
        return la->ns < lb->ns ? 1 : -1;
    }
    if (la->samples != lb->samples) {
        return la->samples < lb->samples ? 1 : -1;
    }
    return la->line < lb->line ? -1 : (la->line > lb->line ? 1 : 0);
}

static bool zt_flush_profile(void) {
    zt_sampler_stop();
    if (!ZTG(output_path) || ZTG(output_path)[0] == '\0') {
        return false;
    }

    zt_explain_drain_conn(NULL);

    uint64_t end_ns = zt_now_ns();
    uint64_t end_cpu_ns = zt_thread_cpu_ns();
    uint64_t raw_wall_ns = (end_ns >= ZTG(request_start_ns)) ? (end_ns - ZTG(request_start_ns)) : 0;
    uint64_t wall_ns = raw_wall_ns >= ZTG(explain_ns) ? (raw_wall_ns - ZTG(explain_ns)) : 0;
    uint64_t raw_cpu_ns = (end_cpu_ns >= ZTG(request_start_cpu_ns)) ? (end_cpu_ns - ZTG(request_start_cpu_ns)) : 0;
    uint64_t cpu_ns = raw_cpu_ns >= ZTG(explain_cpu_ns) ? (raw_cpu_ns - ZTG(explain_cpu_ns)) : 0;

    if (ZTG(min_wall_ns) > 0 && wall_ns < ZTG(min_wall_ns)) {
        return false;
    }

    /* Unwind any remaining open frames (e.g. exit() / top-level {main} / zendtop_stop()) */
    for (uint32_t s = 0; s < ZTG(stack_count); s++) {
        zt_stack_t *st = &ZTG(stacks)[s];
        if (!st->depth) continue;
        uint64_t stop = st->pause_start_ns ? st->pause_start_ns : end_ns;
        size_t mem = st->pause_start_ns ? st->frames[st->depth - 1].last_mem : zend_memory_usage(0);
        while (st->depth > 0) {
            zt_pop_frame(st, stop, mem);
        }
    }

    zt_multi_http_flush_all(wall_ns);
    zt_redis_flush_abandoned();

    bool is_tmp = (ZTG(output_final_path) && ZTG(output_final_path)[0] != '\0');
    FILE *fp = zt_open_output_file(ZTG(output_path), is_tmp);
    if (!fp) {
        php_log_err("zendtop: cannot open profile output. Check the directory and permissions.");
        return false;
    }
    char *io_buf = (char *)malloc(65536);
    if (io_buf) {
        setvbuf(fp, io_buf, _IOFBF, 65536);
    }

    size_t peak_mem;
    size_t end_mem = 0;
    if (ZTG(programmatic)) {
        end_mem = zend_memory_usage(0);
        peak_mem = end_mem > ZTG(session_peak_mem) ? end_mem : ZTG(session_peak_mem);
    } else {
        peak_mem = zend_memory_peak_usage(0);
    }
    char *env_script = NULL;
    char *env_uri = NULL;

    const char *script_name = SG(request_info).path_translated;
    if (!script_name || script_name[0] == '\0') {
        script_name = ZTG(req_script);
    }
    if (!script_name || script_name[0] == '\0') {
        env_script = zt_sapi_getenv_dup("SCRIPT_FILENAME", sizeof("SCRIPT_FILENAME") - 1);
        script_name = env_script ? env_script : "";
    }

    const char *http_method = SG(request_info).request_method ? SG(request_info).request_method : "";

    /* Prefer REQUEST_URI from SAPI env so PHP-FPM/Nginx reports /orders instead of SCRIPT_NAME (/index.php) */
    const char *http_uri = "";
    if (http_method[0] != '\0') {
        env_uri = zt_sapi_getenv_dup("REQUEST_URI", sizeof("REQUEST_URI") - 1);
        if (env_uri && env_uri[0] != '\0') {
            http_uri = env_uri;
        } else if (ZTG(req_uri) && ZTG(req_uri)[0] != '\0') {
            http_uri = ZTG(req_uri);
        } else if (SG(request_info).request_uri && SG(request_info).request_uri[0] != '\0') {
            http_uri = SG(request_info).request_uri;
        }
    }

    int http_status = SG(sapi_headers).http_response_code;
    if (http_status == 0 && http_method[0] != '\0') {
        http_status = 200;
    }

    const char *runtime_php_ver = PHP_VERSION;
    zval *php_ver_const = zend_get_constant_str("PHP_VERSION", sizeof("PHP_VERSION") - 1);
    if (php_ver_const && Z_TYPE_P(php_ver_const) == IS_STRING) {
        runtime_php_ver = Z_STRVAL_P(php_ver_const);
    }

    fprintf(fp, "{\"version\":1,\"meta\":{");
    fprintf(fp, "\"php_version\":");
    zt_json_write_escaped(fp, runtime_php_ver);
    fprintf(fp, ",\"sapi\":");
    zt_json_write_escaped(fp, sapi_module.name ? sapi_module.name : "unknown");
    fprintf(fp, ",\"script\":");
    zt_json_write_escaped(fp, script_name);
    if (ZTG(app_name) && ZTG(app_name)[0] != '\0') {
        fprintf(fp, ",\"app\":");
        zt_json_write_escaped(fp, ZTG(app_name));
    }
    if (ZTG(profile_label) && ZTG(profile_label)[0] != '\0') {
        fprintf(fp, ",\"label\":");
        zt_json_write_escaped(fp, ZTG(profile_label));
    }
    if (http_method[0] != '\0') {
        size_t uri_len = strlen(http_uri);
        for (size_t i = 0; i < uri_len; i++) {
            if (http_uri[i] == '?' || http_uri[i] == '#') {
                uri_len = i;
                break;
            }
        }
        fprintf(fp, ",\"http_method\":");
        zt_json_write_escaped(fp, http_method);
        fprintf(fp, ",\"http_uri\":");
        zt_json_write_escaped_len(fp, http_uri, uri_len);
        fprintf(fp, ",\"http_status\":%d", http_status);
    }
    fprintf(fp, ",\"started_at\":%lld", (long long)time(NULL));
    fprintf(fp, ",\"request_start_ns\":%llu", (unsigned long long)ZTG(request_start_ns));
    fprintf(fp, ",\"wall_ns\":%llu", (unsigned long long)wall_ns);
    fprintf(fp, ",\"cpu_ns\":%llu", (unsigned long long)cpu_ns);
    fprintf(fp, ",\"peak_mem_bytes\":%zu", peak_mem);
    if (ZTG(programmatic)) {
        fputs(",\"peak_mem_mode\":\"sampled\"", fp);
    }
    if (ZTG(redact_sql)) {
        fputs(",\"sql_redacted\":true", fp);
    }
    if (!ZTG(sample_only)) {
        fputs(",\"pdo_transactions\":true,\"db_transactions\":true", fp);
    }
    bool dtor_partial = ZTG(sample_only) || ZTG(nodes_dropped) || ZTG(sql_dropped) || ZTG(http_dropped) || ZTG(redis_dropped) || ZTG(dtor_skipped);
    if (ZTG(programmatic)) {
        uint32_t live_total = (ZTG(dtor_last_obj) ? 1U : 0U) + ZTG(dtor_cur_count)
            + (ZTG(dtor_first) ? zend_hash_num_elements(ZTG(dtor_first)) : 0);
        fprintf(fp, ",\"worker_dtors\":{\"capture\":%lld,\"live\":%u,\"skipped\":%u,\"partial\":%s,\"calls\":[",
            (long long)ZTG(dtor_capture_seq), live_total, ZTG(dtor_skipped), dtor_partial ? "true" : "false");
        for (uint32_t i = 0; i < ZTG(dtor_count); i++) {
            if (i > 0) fputc(',', fp);
            fprintf(fp, "{\"id\":%u,\"node\":%u,\"first_ctor\":", i + 1, ZTG(dtor_calls)[i].node);
            if (ZTG(dtor_calls)[i].first_ctor) {
                fprintf(fp, "%lld", (long long)ZTG(dtor_calls)[i].first_ctor);
            } else {
                fputs("null", fp);
            }
            fputc('}', fp);
        }
        fputs("]}", fp);
        zt_emit_worker_memory(fp, end_mem);
    }
    if (ZTG(sample_interval_ms) > 0) {
        fprintf(fp, ",\"sampling\":{\"interval_ms\":%u,\"sample_only\":%s,\"samples\":%llu,\"dropped\":%llu}",
            ZTG(sample_interval_ms),
            ZTG(sample_only) ? "true" : "false",
            (unsigned long long)ZTG(sampler_total_samples),
            (unsigned long long)ZTG(sampler_dropped)
        );
    }
    fprintf(fp, ",\"total_calls\":%llu", (unsigned long long)ZTG(total_calls));
    fprintf(fp, ",\"total_sql\":%u", ZTG(sql_count));
    fprintf(fp, ",\"sql_dropped\":%llu", (unsigned long long)ZTG(sql_dropped));
    fprintf(fp, ",\"total_sql_ns\":%llu", (unsigned long long)ZTG(total_sql_ns));
    fprintf(fp, ",\"total_http\":%u", ZTG(http_count));
    fprintf(fp, ",\"http_dropped\":%llu", (unsigned long long)ZTG(http_dropped));
    fprintf(fp, ",\"total_http_ns\":%llu", (unsigned long long)ZTG(total_http_ns));
    fprintf(fp, ",\"total_redis\":%u", ZTG(redis_count));
    fprintf(fp, ",\"redis_dropped\":%llu", (unsigned long long)ZTG(redis_dropped));
    fprintf(fp, ",\"total_redis_ns\":%llu", (unsigned long long)ZTG(total_redis_ns));
    fprintf(fp, ",\"gc_runs\":%llu", (unsigned long long)ZTG(gc_runs));
    fprintf(fp, ",\"gc_collected\":%llu", (unsigned long long)ZTG(gc_collected));
    fprintf(fp, ",\"gc_ns\":%llu", (unsigned long long)ZTG(gc_ns));
    fprintf(fp, ",\"gc_freed_bytes\":%llu", (unsigned long long)ZTG(gc_freed_bytes));
    fprintf(fp, ",\"compile_count\":%llu", (unsigned long long)ZTG(compile_count));
    fprintf(fp, ",\"compile_ns\":%llu", (unsigned long long)ZTG(compile_ns));
    if (ZTG(session_calls) > 0) {
        fprintf(fp, ",\"session_calls\":%llu,\"session_ns\":%llu,\"session_max_ns\":%llu,\"session_node\":%d,\"session_caller\":",
            (unsigned long long)ZTG(session_calls),
            (unsigned long long)ZTG(session_ns),
            (unsigned long long)ZTG(session_max_ns),
            ZTG(session_node) == UINT32_MAX ? -1 : (int)ZTG(session_node)
        );
        zt_json_write_escaped_len(fp, ZTG(session_caller) ? ZTG(session_caller) : "", ZTG(session_caller_len));
        fprintf(fp, ",\"session_file\":");
        zt_json_write_escaped_len(fp, ZTG(session_file) ? ZTG(session_file) : "", ZTG(session_file_len));
        fprintf(fp, ",\"session_line\":%u", ZTG(session_line));
    }
    if (ZTG(nodes_dropped) > 0) {
        fprintf(fp, ",\"nodes_dropped\":%llu", (unsigned long long)ZTG(nodes_dropped));
    }
    const char *int_mode = ZTG(observe_all_internals)
        ? "all"
        : (ZTG(extra_internal_count) > 0 ? "custom" : "default");
    fprintf(fp, ",\"internals_mode\":\"%s\"", int_mode);
    if (!ZTG(observe_all_internals)) {
        fprintf(fp, ",\"unobserved_internals_attribution\":\"caller_self\"");
    }
    if (!ZTG(observe_all_internals) && ZTG(extra_internal_count) > 0) {
        fprintf(fp, ",\"extra_internals\":[");
        for (uint32_t i = 0; i < ZTG(extra_internal_count); i++) {
            if (i > 0) fputc(',', fp);
            zt_json_write_escaped_len(fp, ZTG(extra_internals)[i].raw, ZTG(extra_internals)[i].raw_len);
        }
        fputc(']', fp);
    }
    fprintf(fp, "},\"funcs\":[");

    for (uint32_t i = 0; i < ZTG(func_count); i++) {
        zt_func_t *f = &ZTG(funcs)[i];
        if (i > 0) fputc(',', fp);
        fprintf(fp, "{\"id\":%u,\"name\":", f->id);
        zt_json_write_escaped_len(fp, f->name, f->name_len);
        fprintf(fp, ",\"file\":");
        zt_json_write_escaped_len(fp, f->file, f->file_len);
        fprintf(fp, ",\"line\":%u,\"internal\":%s,\"calls\":%llu,\"self_ns\":%llu,\"incl_ns\":%llu,\"self_alloc\":%llu,\"incl_alloc\":%llu,\"self_net_alloc\":%lld,\"incl_net_alloc\":%lld}",
            f->line,
            f->is_internal ? "true" : "false",
            (unsigned long long)f->calls,
            (unsigned long long)f->self_ns,
            (unsigned long long)f->incl_ns,
            (unsigned long long)f->self_alloc,
            (unsigned long long)f->incl_alloc,
            (long long)f->self_net_alloc,
            (long long)f->incl_net_alloc
        );
    }

    fprintf(fp, "],\"nodes\":[");
    for (uint32_t i = 0; i < ZTG(node_count); i++) {
        zt_node_t *n = &ZTG(nodes)[i];
        if (i > 0) fputc(',', fp);
        fprintf(fp, "{\"id\":%u,\"parent\":%d,\"func\":%u,\"calls\":%llu,\"self_ns\":%llu,\"incl_ns\":%llu,\"self_alloc\":%llu,\"incl_alloc\":%llu,\"self_net_alloc\":%lld,\"incl_net_alloc\":%lld}",
            n->id,
            n->parent_id,
            n->func_id,
            (unsigned long long)n->calls,
            (unsigned long long)n->self_ns,
            (unsigned long long)n->incl_ns,
            (unsigned long long)n->self_alloc,
            (unsigned long long)n->incl_alloc,
            (long long)n->self_net_alloc,
            (long long)n->incl_net_alloc
        );
    }

    fprintf(fp, "],\"sql\":[");
    for (uint32_t i = 0; i < ZTG(sql_count); i++) {
        zt_sql_event_t *ev = &ZTG(sql_events)[i];
        if (i > 0) fputc(',', fp);
        fprintf(fp, "{\"sql\":");
        zt_json_write_escaped_len(fp, ev->sql, ev->sql_len);
        fprintf(fp, ",\"driver\":\"%s\"", ev->driver);
        if (ev->async) fputs(",\"async\":true", fp);
        fprintf(fp, ",\"start_ns\":%llu,\"ns\":%llu,\"alloc\":%llu,\"caller\":",
            (unsigned long long)ev->start_ns,
            (unsigned long long)ev->ns,
            (unsigned long long)ev->alloc
        );
        zt_json_write_escaped_len(fp, ev->caller, ev->caller_len);
        fprintf(fp, ",\"file\":");
        zt_json_write_escaped_len(fp, ev->file, ev->file_len);
        fprintf(fp, ",\"line\":%u", ev->line);
        if (ev->node_id >= 0) {
            fprintf(fp, ",\"node\":%d", ev->node_id);
        }
        if (ev->conn_id > 0) {
            fprintf(fp, ",\"conn\":%u", ev->conn_id);
        }
        if (!dtor_partial && ev->dtor_call) {
            fprintf(fp, ",\"dtor_call\":%u", ev->dtor_call);
        }
        if (ev->plan_id >= 0) {
            fprintf(fp, ",\"plan\":%d", ev->plan_id);
        }
        fputc('}', fp);
    }

    fprintf(fp, "],\"http\":[");
    for (uint32_t i = 0; i < ZTG(http_count); i++) {
        zt_http_event_t *ev = &ZTG(http_events)[i];
        if (i > 0) fputc(',', fp);
        fprintf(fp, "{\"url\":");
        zt_json_write_escaped_len(fp, ev->url, ev->url_len);
        if (ev->tx_flags & ZT_TX_FLAG_PDO) {
            fputs(",\"in_pdo_tx\":true", fp);
        }
        if (ev->tx_flags & ~ZT_TX_FLAG_PDO) {
            const char *tx_drv = (ev->tx_flags == ZT_TX_FLAG_MYSQLI)
                ? "mysqli"
                : ((ev->tx_flags == ZT_TX_FLAG_PGSQL) ? "pgsql" : "db");
            fprintf(fp, ",\"tx_driver\":\"%s\"", tx_drv);
        }
        fprintf(fp, ",\"start_ns\":%llu,\"ns\":%llu,\"alloc\":%llu,\"caller\":",
            (unsigned long long)ev->start_ns,
            (unsigned long long)ev->ns,
            (unsigned long long)ev->alloc
        );
        zt_json_write_escaped_len(fp, ev->caller, ev->caller_len);
        fprintf(fp, ",\"file\":");
        zt_json_write_escaped_len(fp, ev->file, ev->file_len);
        fprintf(fp, ",\"line\":%u", ev->line);
        if (ev->node_id >= 0) {
            fprintf(fp, ",\"node\":%d", ev->node_id);
        }
        if (!dtor_partial && ev->dtor_call) {
            fprintf(fp, ",\"dtor_call\":%u", ev->dtor_call);
        }
        fputc('}', fp);
    }

    fprintf(fp, "],\"redis\":[");
    for (uint32_t i = 0; i < ZTG(redis_count); i++) {
        zt_redis_event_t *ev = &ZTG(redis_events)[i];
        if (i > 0) fputc(',', fp);
        const char *mode_str = ev->mode == 2 ? "pipeline" : (ev->mode == 1 ? "multi" : "direct");
        fprintf(fp, "{\"cmd\":");
        zt_json_write_escaped(fp, ev->cmd);
        fprintf(fp, ",\"mode\":\"%s\",\"cmds\":%u,\"keys\":%u", mode_str, ev->cmds, ev->keys);
        if (ev->ops[0] != '\0') {
            fprintf(fp, ",\"ops\":");
            zt_json_write_escaped(fp, ev->ops);
        }
        if (ev->discarded) {
            fputs(",\"discarded\":true", fp);
        }
        if (ev->failed) {
            fputs(",\"failed\":true", fp);
        }
        if (ev->timed_out) {
            fputs(",\"timed_out\":true", fp);
        }
        if (ev->tx_flags) {
            const char *tx_drv = (ev->tx_flags == ZT_TX_FLAG_PDO)
                ? "pdo"
                : ((ev->tx_flags == ZT_TX_FLAG_MYSQLI)
                    ? "mysqli"
                    : ((ev->tx_flags == ZT_TX_FLAG_PGSQL) ? "pgsql" : "db"));
            fprintf(fp, ",\"tx_driver\":\"%s\"", tx_drv);
        }
        fprintf(fp, ",\"start_ns\":%llu,\"ns\":%llu,\"alloc\":%llu,\"caller\":",
            (unsigned long long)ev->start_ns,
            (unsigned long long)ev->ns,
            (unsigned long long)ev->alloc
        );
        zt_json_write_escaped_len(fp, ev->caller, ev->caller_len);
        fprintf(fp, ",\"file\":");
        zt_json_write_escaped_len(fp, ev->file, ev->file_len);
        fprintf(fp, ",\"line\":%u", ev->line);
        if (ev->node_id >= 0) {
            fprintf(fp, ",\"node\":%d", ev->node_id);
        }
        if (!dtor_partial && ev->dtor_call) {
            fprintf(fp, ",\"dtor_call\":%u", ev->dtor_call);
        }
        fputc('}', fp);
    }

    if (ZTG(sql_plan_count) > 0) {
        fprintf(fp, "],\"sql_plans\":[");
        for (uint32_t i = 0; i < ZTG(sql_plan_count); i++) {
            zt_sql_plan_t *pl = &ZTG(sql_plans)[i];
            if (i > 0) fputc(',', fp);
            fprintf(fp, "{\"driver\":\"%s\"", pl->driver);
            if (pl->json && pl->json_len > 0) {
                fputs(",\"json\":", fp);
                zt_json_write_escaped_len(fp, pl->json, pl->json_len);
            }
            if (pl->steps && pl->step_count > 0) {
                fputs(",\"steps\":[", fp);
                for (uint32_t j = 0; j < pl->step_count; j++) {
                    if (j > 0) fputc(',', fp);
                    fprintf(fp, "{\"id\":%d,\"parent\":%d,\"detail\":", pl->steps[j].id, pl->steps[j].parent);
                    zt_json_write_escaped_len(fp, pl->steps[j].detail, pl->steps[j].detail_len);
                    fputc('}', fp);
                }
                fputc(']', fp);
            }
            fputc('}', fp);
        }
    }

    if (ZTG(line_sample_count) > 0 && ZTG(line_samples)) {
        fprintf(fp, "],\"line_samples\":[");
        if (ZTG(line_sample_count) > 1) {
            qsort(ZTG(line_samples), ZTG(line_sample_count), sizeof(zt_line_sample_t), zt_line_sample_cmp);
        }
        uint32_t emit_lines = ZTG(line_sample_count) > ZT_LINE_SAMPLE_EMIT_TOP
            ? ZT_LINE_SAMPLE_EMIT_TOP
            : ZTG(line_sample_count);
        for (uint32_t i = 0; i < emit_lines; i++) {
            const zt_line_sample_t *ls = &ZTG(line_samples)[i];
            if (i > 0) fputc(',', fp);
            fputs("{\"file\":", fp);
            zt_json_write_escaped_len(fp, ls->file, ls->file_len);
            fprintf(fp, ",\"line\":%u,\"func\":", ls->line);
            zt_json_write_escaped_len(fp, ls->func, ls->func_len);
            fprintf(fp, ",\"samples\":%u,\"ns\":%llu}", ls->samples, (unsigned long long)ls->ns);
        }
    }

    fprintf(fp, "]}\n");
    bool write_ok = !ferror(fp);
    if (fclose(fp) != 0) {
        write_ok = false;
    }
    free(io_buf);
    free(env_script);
    free(env_uri);

    if (is_tmp && (!write_ok || rename(ZTG(output_path), ZTG(output_final_path)) != 0)) {
        remove(ZTG(output_path));
        write_ok = false;
    }
    if (is_tmp && write_ok && ZTG(max_files) > 0 && ZTG(output_dir_path)) {
        const char *keep_name = NULL;
        if (ZTG(output_final_path)) {
            const char *slash = strrchr(ZTG(output_final_path), '/');
            const char *bslash = strrchr(ZTG(output_final_path), '\\');
            if (bslash && (!slash || bslash > slash)) {
                slash = bslash;
            }
            keep_name = slash ? (slash + 1) : ZTG(output_final_path);
        }
        zt_prune_output_dir(ZTG(output_dir_path), ZTG(max_files), keep_name);
    }
    if (!write_ok) {
        php_log_err("zendtop: could not finish writing the profile.");
    }
    return write_ok;
}

static void zt_free_capture_data(void) {
    zt_sampler_stop();
    zt_free_line_samples();
    for (uint32_t i = 0; i < ZTG(func_count); i++) {
        free(ZTG(funcs)[i].name);
        free(ZTG(funcs)[i].file);
        free(ZTG(funcs)[i].raw_scope);
        free(ZTG(funcs)[i].raw_func);
    }
    free(ZTG(funcs));
    ZTG(funcs) = NULL;
    ZTG(func_count) = 0;
    ZTG(func_cap) = 0;

    free(ZTG(func_map));
    ZTG(func_map) = NULL;
    ZTG(func_map_cap) = 0;
    ZTG(func_map_used) = 0;
    ZTG(last_stable_func) = NULL;
    ZTG(last_stable_func_id) = UINT32_MAX;

    free(ZTG(id_map));
    ZTG(id_map) = NULL;
    ZTG(id_map_cap) = 0;
    ZTG(id_map_used) = 0;

    if (ZTG(worker_armed)) {
        zt_handle_map_prune(&ZTG(stmt_map));
        zt_handle_map_prune(&ZTG(curl_map));
        zt_multi_http_prune_idle();
        zt_redis_batches_prune_idle();
    } else {
        zt_multi_http_free_all();
    }

    free(ZTG(nodes));
    ZTG(nodes) = NULL;
    ZTG(node_count) = 0;
    ZTG(node_cap) = 0;

    free(ZTG(edge_map));
    ZTG(edge_map) = NULL;
    ZTG(edge_map_cap) = 0;

    for (uint32_t i = 0; i < ZTG(stack_count); i++) {
        free(ZTG(stacks)[i].frames);
        free(ZTG(stacks)[i].dtor_stack);
    }
    free(ZTG(stacks));
    ZTG(stacks) = NULL;
    ZTG(stack_count) = 0;
    ZTG(stack_cap) = 0;
    ZTG(current_stack) = NULL;

    for (uint32_t i = 0; i < ZTG(sql_count); i++) {
        free(ZTG(sql_events)[i].sql);
        free(ZTG(sql_events)[i].caller);
        free(ZTG(sql_events)[i].file);
    }
    free(ZTG(sql_events));
    ZTG(sql_events) = NULL;
    ZTG(sql_count) = 0;
    ZTG(sql_cap) = 0;

    for (uint32_t i = 0; i < ZTG(http_count); i++) {
        free(ZTG(http_events)[i].url);
        free(ZTG(http_events)[i].caller);
        free(ZTG(http_events)[i].file);
    }
    free(ZTG(http_events));
    ZTG(http_events) = NULL;
    ZTG(http_count) = 0;
    ZTG(http_cap) = 0;

    for (uint32_t i = 0; i < ZTG(redis_count); i++) {
        free(ZTG(redis_events)[i].caller);
        free(ZTG(redis_events)[i].file);
    }
    free(ZTG(redis_events));
    ZTG(redis_events) = NULL;
    ZTG(redis_count) = 0;
    ZTG(redis_cap) = 0;

    free(ZTG(session_caller));
    ZTG(session_caller) = NULL;
    ZTG(session_caller_len) = 0;
    free(ZTG(session_file));
    ZTG(session_file) = NULL;
    ZTG(session_file_len) = 0;
    ZTG(session_line) = 0;
    ZTG(session_calls) = 0;
    ZTG(session_ns) = 0;
    ZTG(session_max_ns) = 0;
    ZTG(session_node) = UINT32_MAX;

    ZTG(gc_func_id) = UINT32_MAX;
    ZTG(compile_func_id) = UINT32_MAX;
    ZTG(curlopt_url) = 0;

    zt_explain_free_plans();
    zt_explain_free_pending();
    zt_free_obj_snap(&ZTG(worker_start_objs), &ZTG(worker_start_obj_count));
}

static void zt_cleanup_session(void) {
    zt_free_capture_data();
    free(ZTG(output_path));
    ZTG(output_path) = NULL;
    free(ZTG(output_final_path));
    ZTG(output_final_path) = NULL;
    free(ZTG(output_dir_path));
    ZTG(output_dir_path) = NULL;
    free(ZTG(app_name));
    ZTG(app_name) = NULL;
    free(ZTG(profile_label));
    ZTG(profile_label) = NULL;
    free(ZTG(req_script));
    ZTG(req_script) = NULL;
    free(ZTG(req_uri));
    ZTG(req_uri) = NULL;
    ZTG(min_wall_ns) = 0;
    ZTG(max_nodes) = 0;
    ZTG(max_files) = 0;
    ZTG(nodes_dropped) = 0;
    ZTG(session_peak_mem) = 0;
    ZTG(worker_start_mem) = 0;
    ZTG(worker_start_gc_roots) = 0;
    ZTG(worker_start_gc_runs) = 0;
    ZTG(worker_start_obj_live) = 0;
    ZTG(worker_start_obj_truncated) = false;
    ZTG(sample_interval_ms) = 0;
    ZTG(in_sampler) = false;
    ZTG(sampler_last_ns) = 0;
    ZTG(explain_ns) = 0;
    ZTG(explain_cpu_ns) = 0;
    ZTG(in_explain) = false;
    if (ZTG(programmatic)) {
        zt_dtor_promote_survivors();
    }
    ZTG(programmatic) = false;
    ZTG(redact_sql) = false;
    ZTG(collecting) = false;
    ZTG(active) = false;
}

static bool zt_sample_pass(double rate) {
    if (rate >= 1.0) {
        return true;
    }
    if (rate <= 0.0) {
        return false;
    }
    uint64_t x = ZTG(rng_state);
    if (x == 0) {
        x = zt_now_ns() ^ ((uint64_t)(uintptr_t)&ZTG(rng_state) << 13) ^ ((uint64_t)getpid() << 32) ^ 0x9e3779b97f4a7c15ULL;
        if (x == 0) x = 0x2545f4914f6cdd1dULL;
    }
    x ^= x >> 12;
    x ^= x << 25;
    x ^= x >> 27;
    ZTG(rng_state) = x;
    uint64_t r = x * 0x2545f4914f6cdd1dULL;
    double u = (double)(r >> 11) * (1.0 / 9007199254740992.0);
    return u < rate;
}

static bool zt_has_ini_scope(void) {
    return (ZTG(ini_output) && ZTG(ini_output)[0] != '\0')
        || (ZTG(ini_output_dir) && ZTG(ini_output_dir)[0] != '\0')
        || (ZTG(ini_trigger) && ZTG(ini_trigger)[0] != '\0')
        || (ZTG(ini_internals) && ZTG(ini_internals)[0] != '\0')
        || (ZTG(ini_app) && ZTG(ini_app)[0] != '\0')
        || ZTG(ini_worker)
        || ZTG(ini_redact_sql);
}

static void zt_load_internals_config(bool has_ini_scope) {
    bool has_ini_internals = (ZTG(ini_internals) && ZTG(ini_internals)[0] != '\0');
    if (has_ini_scope) {
        ZTG(observe_all_internals) = ZTG(ini_all_internals);
        zt_parse_extra_internals(has_ini_internals ? ZTG(ini_internals) : NULL);
    } else {
        const char *all_int = getenv("ZENDTOP_ALL_INTERNALS");
        if (all_int && strcmp(all_int, "1") == 0) {
            ZTG(observe_all_internals) = true;
        } else {
            ZTG(observe_all_internals) = ZTG(ini_all_internals);
        }
        zt_parse_extra_internals(getenv("ZENDTOP_INTERNALS"));
    }
}

static bool zt_prepare_output_paths(const char *out, const char *out_dir) {
    if (out && out[0] != '\0') {
        ZTG(output_path) = strdup(out);
        if (!ZTG(output_path)) {
            return false;
        }
        ZTG(output_final_path) = NULL;
        ZTG(output_dir_path) = NULL;
        return true;
    }
    if (out_dir && out_dir[0] != '\0') {
        uint64_t seq = ++ZTG(request_seq);
        long pid = (long)getpid();
        unsigned long long ts_us = 0;
#ifdef PHP_WIN32
        FILETIME ft;
        GetSystemTimeAsFileTime(&ft);
        uint64_t win_ticks = (((uint64_t)ft.dwHighDateTime) << 32) | (uint64_t)ft.dwLowDateTime;
        if (win_ticks > 116444736000000000ULL) {
            ts_us = (unsigned long long)((win_ticks - 116444736000000000ULL) / 10ULL);
        } else {
            ts_us = (unsigned long long)time(NULL) * 1000000ULL;
        }
#else
        struct timeval tv;
        if (gettimeofday(&tv, NULL) == 0) {
            ts_us = (unsigned long long)tv.tv_sec * 1000000ULL + (unsigned long long)tv.tv_usec;
        } else {
            ts_us = (unsigned long long)time(NULL) * 1000000ULL;
        }
#endif
        size_t dlen = strlen(out_dir);
        while (dlen > 1 && (out_dir[dlen - 1] == '/' || out_dir[dlen - 1] == '\\')) {
            dlen--;
        }
        size_t buf_len = dlen + 128;
        char *tmp = (char *)malloc(buf_len);
        char *fin = (char *)malloc(buf_len);
        char *dir_copy = zt_memdup_z(out_dir, dlen);
        if (!tmp || !fin || !dir_copy) {
            free(tmp);
            free(fin);
            free(dir_copy);
            return false;
        }
#ifdef ZTS
#ifdef PHP_WIN32
        unsigned long long tid = (unsigned long long)GetCurrentThreadId();
#else
        unsigned long long tid = (unsigned long long)(uintptr_t)tsrm_thread_id();
#endif
        snprintf(tmp, buf_len, "%.*s/.ztp-%ld-%llx-%llu.tmp", (int)dlen, out_dir, pid, tid, (unsigned long long)seq);
        snprintf(fin, buf_len, "%.*s/%016llu-%ld-%llx-%06llu.ztp", (int)dlen, out_dir, ts_us, pid, tid, (unsigned long long)seq);
#else
        snprintf(tmp, buf_len, "%.*s/.ztp-%ld-%llu.tmp", (int)dlen, out_dir, pid, (unsigned long long)seq);
        snprintf(fin, buf_len, "%.*s/%016llu-%ld-%06llu.ztp", (int)dlen, out_dir, ts_us, pid, (unsigned long long)seq);
#endif
        ZTG(output_path) = tmp;
        ZTG(output_final_path) = fin;
        ZTG(output_dir_path) = dir_copy;
        return true;
    }
    ZTG(output_path) = NULL;
    ZTG(output_final_path) = NULL;
    ZTG(output_dir_path) = NULL;
    return true;
}

static zend_long zt_parse_positive_long(const char *s) {
    if (!s) {
        return 0;
    }
    while (*s == ' ' || *s == '\t' || *s == '\n' || *s == '\r') {
        s++;
    }
    if (*s == '+') {
        s++;
    }
    if (*s < '0' || *s > '9') {
        return 0;
    }
    zend_long val = 0;
    while (*s >= '0' && *s <= '9') {
        zend_long digit = (zend_long)(*s - '0');
        if (val > (ZEND_LONG_MAX - digit) / 10) {
            return ZEND_LONG_MAX;
        }
        val = val * 10 + digit;
        s++;
    }
    return val;
}

static void zt_begin_capture(bool programmatic);

static bool zt_start_session(
    const char *explicit_out,
    const char *label,
    size_t label_len,
    bool programmatic
) {
    bool has_ini_output = (ZTG(ini_output) && ZTG(ini_output)[0] != '\0');
    bool has_ini_output_dir = (ZTG(ini_output_dir) && ZTG(ini_output_dir)[0] != '\0');
    bool has_ini_app = (ZTG(ini_app) && ZTG(ini_app)[0] != '\0');
    bool has_ini_scope = zt_has_ini_scope();

    const char *out = NULL;
    const char *out_dir = NULL;
    if (explicit_out && explicit_out[0] != '\0') {
        out = explicit_out;
    } else if (has_ini_output) {
        out = ZTG(ini_output);
    } else if (has_ini_output_dir) {
        out_dir = ZTG(ini_output_dir);
    } else {
        out = getenv("ZENDTOP_OUT");
        if (!out || out[0] == '\0') {
            out_dir = getenv("ZENDTOP_OUT_DIR");
        }
    }

    /* A worker may fork between jobs. Never reuse the parent's single file
     * by default, but allow an explicit path or a changed ZENDTOP_OUT. */
    if (!explicit_out && out && ZTG(inherited_output) && strcmp(out, ZTG(inherited_output)) == 0) {
        out = NULL;
        out_dir = has_ini_output ? ZTG(ini_output_dir) : getenv("ZENDTOP_OUT_DIR");
    }

    if (!programmatic && (!out || out[0] == '\0') && (!out_dir || out_dir[0] == '\0')) {
        return false;
    }
    if (!zt_prepare_output_paths(out, out_dir)) {
        return false;
    }

    if (!ZTG(worker_armed)) {
        zt_load_internals_config(has_ini_scope);
    }
    if (has_ini_scope) {
        ZTG(app_name) = has_ini_app ? strdup(ZTG(ini_app)) : NULL;
    } else {
        const char *env_app = getenv("ZENDTOP_APP");
        ZTG(app_name) = (env_app && env_app[0] != '\0') ? strdup(env_app) : NULL;
    }

    if (label && label_len > 0) {
        size_t clen = label_len > ZT_MAX_LABEL_LEN ? ZT_MAX_LABEL_LEN : label_len;
        ZTG(profile_label) = zt_memdup_z(label, clen);
    } else {
        ZTG(profile_label) = NULL;
    }

    ZTG(min_wall_ns) = ZTG(ini_min_wall_ms) > 0 ? (uint64_t)ZTG(ini_min_wall_ms) * 1000000ULL : 0;
    ZTG(max_nodes) = (ZTG(ini_max_nodes) > 0 && ZTG(ini_max_nodes) < (zend_long)UINT32_MAX) ? (uint32_t)ZTG(ini_max_nodes) : 0;
    ZTG(max_files) = (ZTG(ini_max_files) > 0 && ZTG(ini_max_files) < (zend_long)UINT32_MAX) ? (uint32_t)ZTG(ini_max_files) : 0;

    ZTG(req_script) = (SG(request_info).path_translated && SG(request_info).path_translated[0] != '\0')
        ? strdup(SG(request_info).path_translated)
        : zt_sapi_getenv_dup("SCRIPT_FILENAME", sizeof("SCRIPT_FILENAME") - 1);
    ZTG(req_uri) = zt_sapi_getenv_dup("REQUEST_URI", sizeof("REQUEST_URI") - 1);
    if ((!ZTG(req_uri) || ZTG(req_uri)[0] == '\0')
        && SG(request_info).request_uri
        && SG(request_info).request_uri[0] != '\0'
    ) {
        free(ZTG(req_uri));
        ZTG(req_uri) = strdup(SG(request_info).request_uri);
    }

    if (has_ini_scope) {
        ZTG(redact_sql) = ZTG(ini_redact_sql);
    } else {
        const char *env_redact = getenv("ZENDTOP_REDACT_SQL");
        ZTG(redact_sql) = ZTG(ini_redact_sql) || (env_redact && strcmp(env_redact, "1") == 0);
    }
    ZTG(sample_interval_ms) = 0;
    ZTG(sample_only) = false;
    {
        zend_long ms = ZTG(ini_sample_interval_ms);
        bool so = ZTG(ini_sample_only);
        if (!has_ini_scope) {
            const char *env_ms = getenv("ZENDTOP_SAMPLE_MS");
            if (env_ms && env_ms[0] != '\0') {
                zend_long parsed = zt_parse_positive_long(env_ms);
                if (parsed > 0) {
                    ms = parsed;
                }
            }
            const char *env_so = getenv("ZENDTOP_SAMPLE_ONLY");
            if (env_so && strcmp(env_so, "1") == 0) {
                so = true;
            }
        }
        if (so && ms <= 0) {
            ms = 2;
        }
        if (ms > 0) {
            ZTG(sample_interval_ms) = ms > 1000 ? 1000U : (uint32_t)ms;
            ZTG(sample_only) = so;
        }
    }
    {
        bool exp = ZTG(ini_explain);
        if (!exp && !has_ini_scope) {
            const char *env_exp = getenv("ZENDTOP_EXPLAIN");
            if (env_exp && strcmp(env_exp, "1") == 0) {
                exp = true;
            }
        }
        ZTG(explain_enabled) = exp && !ZTG(sample_only);
    }
    {
        bool rs = ZTG(ini_redis_streams);
        if (!rs && !has_ini_scope) {
            const char *env_rs = getenv("ZENDTOP_REDIS_STREAMS");
            if (env_rs && strcmp(env_rs, "1") == 0) {
                rs = true;
            }
        }
        ZTG(redis_streams_enabled) = rs;
    }

    zt_begin_capture(programmatic);
    return true;
}

static void zt_begin_capture(bool programmatic) {
    ZTG(request_start_ns) = zt_now_ns();
    ZTG(request_start_cpu_ns) = zt_thread_cpu_ns();
    ZTG(session_peak_mem) = zend_memory_usage(0);
    ZTG(nodes_dropped) = 0;
    ZTG(explain_ns) = 0;
    ZTG(explain_cpu_ns) = 0;
    ZTG(in_explain) = false;
    ZTG(total_calls) = 0;
    ZTG(total_sql_ns) = 0;
    ZTG(sql_dropped) = 0;
    ZTG(total_http_ns) = 0;
    ZTG(http_dropped) = 0;
    ZTG(total_redis_ns) = 0;
    ZTG(redis_dropped) = 0;
    ZTG(session_calls) = 0;
    ZTG(session_ns) = 0;
    ZTG(session_max_ns) = 0;
    ZTG(session_node) = UINT32_MAX;
    ZTG(session_caller) = NULL;
    ZTG(session_caller_len) = 0;
    ZTG(session_file) = NULL;
    ZTG(session_file_len) = 0;
    ZTG(session_line) = 0;
    ZTG(collecting) = false;
    ZTG(gc_runs) = 0;
    ZTG(gc_collected) = 0;
    ZTG(gc_ns) = 0;
    ZTG(gc_freed_bytes) = 0;
    ZTG(compile_count) = 0;
    ZTG(compile_ns) = 0;
    ZTG(gc_func_id) = UINT32_MAX;
    ZTG(compile_func_id) = UINT32_MAX;
    ZTG(curlopt_url) = 0;
    ZTG(last_stable_func) = NULL;
    ZTG(last_stable_func_id) = UINT32_MAX;
    ZTG(current_stack) = NULL;
    ZTG(programmatic) = programmatic;
    if (programmatic) {
        ++ZTG(dtor_capture_seq);
        ZTG(dtor_count) = 0;
        ZTG(dtor_skipped) = 0;
        zend_gc_status gcs;
        zend_gc_get_status(&gcs);
        ZTG(worker_start_mem) = ZTG(session_peak_mem);
        ZTG(worker_start_gc_roots) = gcs.num_roots;
        ZTG(worker_start_gc_runs) = gcs.runs;
        zt_free_obj_snap(&ZTG(worker_start_objs), &ZTG(worker_start_obj_count));
        zt_snapshot_live_objects(
            &ZTG(worker_start_objs),
            &ZTG(worker_start_obj_count),
            &ZTG(worker_start_obj_live),
            &ZTG(worker_start_obj_truncated)
        );
    }
    ZTG(active) = true;
    if (ZTG(sample_interval_ms) > 0) {
        zt_sampler_start(ZTG(sample_interval_ms));
    }
}

static void zt_clear_worker_history(void) {
    free(ZTG(inherited_output));
    ZTG(inherited_output) = NULL;
    ZTG(dtor_capture_seq) = 0;
    zt_weak_set_destroy(&ZTG(dtor_first));
    ZTG(dtor_last_obj) = NULL;
    ZTG(dtor_last_handle) = 0;
    free(ZTG(dtor_cur));
    ZTG(dtor_cur) = NULL;
    free(ZTG(dtor_calls));
    ZTG(dtor_calls) = NULL;
    ZTG(dtor_cur_count) = 0;
    ZTG(dtor_cur_used) = 0;
}

#ifndef PHP_WIN32
/* Sample-only mode has no fcall observers. Wrap just pcntl_fork so the child
 * starts its own counters and ticker before any user code can run. */
static zif_handler orig_pcntl_fork = NULL;
static zif_handler orig_pcntl_async_signals = NULL;

static PHP_FUNCTION(zt_pcntl_async_signals) {
    orig_pcntl_async_signals(INTERNAL_FUNCTION_PARAM_PASSTHRU);
    if (EG(exception) != NULL) {
        return;
    }
    if (ZEND_CALL_NUM_ARGS(execute_data) >= 1) {
        zval *arg = ZEND_CALL_ARG(execute_data, 1);
        ZVAL_DEREF(arg);
        if (Z_TYPE_P(arg) != IS_NULL) {
            ZTG(pcntl_async_enabled) = zend_is_true(arg);
            return;
        }
    }
    if (Z_TYPE_P(return_value) == IS_TRUE || Z_TYPE_P(return_value) == IS_FALSE) {
        ZTG(pcntl_async_enabled) = (Z_TYPE_P(return_value) == IS_TRUE);
    }
}

static PHP_FUNCTION(zt_pcntl_fork) {
    orig_pcntl_fork(INTERNAL_FUNCTION_PARAM_PASSTHRU);
    if (Z_TYPE_P(return_value) != IS_LONG || Z_LVAL_P(return_value) != 0) {
        return;
    }

    ZTG(rng_state) = 0;
    if (ZTG(worker_armed)) {
        zt_clear_worker_history();
        const char *out = ZTG(ini_output);
        if (!out || !out[0]) {
            out = getenv("ZENDTOP_OUT");
        }
        if (out && out[0]) {
            ZTG(inherited_output) = strdup(out);
        }
    }
    if (!ZTG(active)) {
        return;
    }

    /* A specific file belongs to the parent. A worker can still choose its
     * own path at stop. Directory captures get a fresh PID-based filename. */
    if (!ZTG(output_dir_path) && !ZTG(programmatic)) {
        zt_cleanup_session();
        return;
    }
    char *tmp = ZTG(output_path);
    char *final = ZTG(output_final_path);
    char *dir = ZTG(output_dir_path);
    if (!zt_prepare_output_paths(NULL, dir)) {
        zt_cleanup_session();
        return;
    }
    free(tmp);
    free(final);
    free(dir);

    ZTG(active) = false;
    zt_free_capture_data();
    zt_weak_set_destroy(&ZTG(redis_batches));
    zt_begin_capture(ZTG(programmatic));
}
#endif

/* ---- Userland lifecycle bindings: zendtop_start(), zendtop_stop(), zendtop_discard() ---- */

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_start, 0, 0, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, label, IS_STRING, 1, "null")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, outputPath, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(zendtop_start) {
    char *label = NULL;
    size_t label_len = 0;
    char *out_path = NULL;
    size_t out_path_len = 0;

    ZEND_PARSE_PARAMETERS_START(0, 2)
        Z_PARAM_OPTIONAL
        Z_PARAM_STRING_OR_NULL(label, label_len)
        Z_PARAM_PATH_OR_NULL(out_path, out_path_len)
    ZEND_PARSE_PARAMETERS_END();

    /* Zend caches observer decisions when each function first runs. */
    if (!ZTG(worker_armed) || ZTG(active)) {
        RETURN_FALSE;
    }
    if (!zt_sample_pass(ZTG(ini_sample_rate))) {
        RETURN_FALSE;
    }

    const char *explicit_out = (out_path && out_path_len > 0) ? out_path : NULL;
    RETURN_BOOL(zt_start_session(explicit_out, label, label_len, true));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_stop, 0, 0, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, outputPath, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(zendtop_stop) {
    char *out_path = NULL;
    size_t out_path_len = 0;

    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_PATH_OR_NULL(out_path, out_path_len)
    ZEND_PARSE_PARAMETERS_END();

    if (!ZTG(active) || !ZTG(programmatic)) {
        RETURN_NULL();
    }

    bool override_ok = true;
    if (out_path && out_path_len > 0) {
        char *copy = zt_memdup_z(out_path, out_path_len);
        if (copy) {
            free(ZTG(output_path));
            free(ZTG(output_final_path));
            free(ZTG(output_dir_path));
            ZTG(output_path) = copy;
            ZTG(output_final_path) = NULL;
            ZTG(output_dir_path) = NULL;
        } else {
            override_ok = false;
        }
    }

    ZTG(active) = false;
    bool ok = override_ok && zt_flush_profile();
    zend_string *ret = NULL;
    if (ok) {
        const char *written = (ZTG(output_final_path) && ZTG(output_final_path)[0] != '\0')
            ? ZTG(output_final_path)
            : ZTG(output_path);
        if (written && written[0] != '\0') {
            ret = zend_string_init(written, strlen(written), 0);
        }
    }
    zt_cleanup_session();

    if (ret) {
        RETURN_STR(ret);
    }
    RETURN_NULL();
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_discard, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(zendtop_discard) {
    (void)return_value;
    ZEND_PARSE_PARAMETERS_NONE();
    if (ZTG(active)) {
        ZTG(active) = false;
        zt_cleanup_session();
    }
}

static const zend_function_entry zendtop_functions[] = {
    PHP_FE(zendtop_tty_enter, arginfo_zendtop_tty_enter)
    PHP_FE(zendtop_tty_leave, arginfo_zendtop_tty_leave)
    PHP_FE(zendtop_tty_size, arginfo_zendtop_tty_size)
    PHP_FE(zendtop_tty_read_key, arginfo_zendtop_tty_read_key)
    PHP_FE(zendtop_tty_is_mintty, arginfo_zendtop_tty_is_mintty)
    PHP_FE(zendtop_start, arginfo_zendtop_start)
    PHP_FE(zendtop_stop, arginfo_zendtop_stop)
    PHP_FE(zendtop_discard, arginfo_zendtop_discard)
    PHP_FE_END
};

/* ---- PHP Module Lifecycle ---- */

PHP_INI_BEGIN()
    STD_PHP_INI_ENTRY("zendtop.output", "", PHP_INI_SYSTEM, OnUpdateString, ini_output, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.output_dir", "", PHP_INI_SYSTEM, OnUpdateString, ini_output_dir, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.trigger", "", PHP_INI_SYSTEM, OnUpdateString, ini_trigger, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.all_internals", "0", PHP_INI_SYSTEM, OnUpdateBool, ini_all_internals, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.internals", "", PHP_INI_SYSTEM, OnUpdateString, ini_internals, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.app", "", PHP_INI_SYSTEM, OnUpdateString, ini_app, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.sample_rate", "1.0", PHP_INI_SYSTEM, OnUpdateReal, ini_sample_rate, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.min_wall_ms", "0", PHP_INI_SYSTEM, OnUpdateLongGEZero, ini_min_wall_ms, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.max_nodes", "0", PHP_INI_SYSTEM, OnUpdateLongGEZero, ini_max_nodes, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.max_files", "0", PHP_INI_SYSTEM, OnUpdateLongGEZero, ini_max_files, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.worker", "0", PHP_INI_SYSTEM, OnUpdateBool, ini_worker, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.redact_sql", "0", PHP_INI_SYSTEM, OnUpdateBool, ini_redact_sql, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.sample_interval_ms", "0", PHP_INI_SYSTEM, OnUpdateLongGEZero, ini_sample_interval_ms, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.sample_only", "0", PHP_INI_SYSTEM, OnUpdateBool, ini_sample_only, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.explain", "0", PHP_INI_SYSTEM, OnUpdateBool, ini_explain, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.redis_streams", "0", PHP_INI_SYSTEM, OnUpdateBool, ini_redis_streams, zend_zendtop_globals, zendtop_globals)
PHP_INI_END()

static bool zt_consttime_eq(const char *a, size_t a_len, const char *b, size_t b_len) {
    if (a_len != b_len) {
        return false;
    }
    unsigned char diff = 0;
    for (size_t i = 0; i < a_len; i++) {
        diff |= (unsigned char)(a[i] ^ b[i]);
    }
    return diff == 0;
}

static bool zt_trigger_matches(const char *expected) {
    if (!expected || expected[0] == '\0') {
        return true;
    }

    size_t exp_len = strlen(expected);

    /* 1. Check X-ZendTop HTTP request header (PHP-FPM, Apache, CGI, FrankenPHP, php -S) */
    if (sapi_module.getenv) {
        char *hdr = sapi_getenv("HTTP_X_ZENDTOP", sizeof("HTTP_X_ZENDTOP") - 1);
        if (hdr) {
            bool ok = zt_consttime_eq(hdr, strlen(hdr), expected, exp_len);
            efree(hdr);
            if (ok) return true;
        }
    } else if (SG(request_info).request_method != NULL) {
        /* SAPIs without sapi_module.getenv (e.g. php -S cli-server) expose HTTP_* via $_SERVER */
        zend_is_auto_global_str("_SERVER", sizeof("_SERVER") - 1);
        zval *server = &PG(http_globals)[TRACK_VARS_SERVER];
        if (Z_TYPE_P(server) == IS_ARRAY) {
            zval *val = zend_hash_str_find(Z_ARRVAL_P(server), "HTTP_X_ZENDTOP", sizeof("HTTP_X_ZENDTOP") - 1);
            if (val && Z_TYPE_P(val) == IS_STRING && zt_consttime_eq(Z_STRVAL_P(val), Z_STRLEN_P(val), expected, exp_len)) {
                return true;
            }
        }
    }

    /* 2. Check Cookie: zendtop=<token> */
    const char *cookies = SG(request_info).cookie_data;
    if (cookies && cookies[0] != '\0') {
        const char *p = cookies;
        while ((p = strstr(p, "zendtop=")) != NULL) {
            if (p == cookies || p[-1] == ';' || p[-1] == ' ') {
                const char *val = p + 8;
                const char *end = val;
                while (*end != '\0' && *end != ';' && *end != ' ') {
                    end++;
                }
                if (zt_consttime_eq(val, (size_t)(end - val), expected, exp_len)) {
                    return true;
                }
            }
            p += 8;
        }
    }

    return false;
}

static PHP_GINIT_FUNCTION(zendtop) {
#if defined(COMPILE_DL_ZENDTOP) && defined(ZTS)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    memset(zendtop_globals, 0, sizeof(zend_zendtop_globals));
    zendtop_globals->gc_func_id = UINT32_MAX;
    zendtop_globals->compile_func_id = UINT32_MAX;
}

static PHP_MINIT_FUNCTION(zendtop) {
    (void)type;
    /* Initialize shared clock settings once, before any ZTS request threads run. */
#ifdef __APPLE__
    mach_timebase_info(&zt_timebase);
    if (zt_timebase.numer == zt_timebase.denom) {
        zt_timebase_mode = 1;
    } else if (zt_timebase.numer == 125 && zt_timebase.denom == 3) {
        zt_timebase_mode = 2;
    } else {
        zt_timebase_mode = 0;
    }
#elif defined(PHP_WIN32)
    QueryPerformanceFrequency(&zt_qpc_freq);
    zt_qpc_10mhz = (zt_qpc_freq.QuadPart == 10000000LL);
    zt_qpc_scale = 1000000000.0 / (double)zt_qpc_freq.QuadPart;
#endif
    REGISTER_INI_ENTRIES();
#ifndef PHP_WIN32
    zend_function *fork_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("pcntl_fork"));
    if (fork_func && fork_func->type == ZEND_INTERNAL_FUNCTION) {
        orig_pcntl_fork = fork_func->internal_function.handler;
        fork_func->internal_function.handler = PHP_FN(zt_pcntl_fork);
    }
    zend_function *async_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("pcntl_async_signals"));
    if (async_func && async_func->type == ZEND_INTERNAL_FUNCTION) {
        orig_pcntl_async_signals = async_func->internal_function.handler;
        async_func->internal_function.handler = PHP_FN(zt_pcntl_async_signals);
        zt_has_pcntl = true;
    }
#endif
    if (!ZTG(ini_sample_only)) {
        zend_observer_fcall_register(zendtop_fcall_init);
        zend_observer_fiber_switch_register(zendtop_fiber_switch);
        zend_observer_fiber_destroy_register(zendtop_fiber_destroy);
    }
    orig_gc_collect_cycles = gc_collect_cycles;
    gc_collect_cycles = zt_gc_collect_cycles;
    orig_zend_compile_file = zend_compile_file;
    zend_compile_file = zt_compile_file;
    orig_zend_interrupt_function = zend_interrupt_function;
    zend_interrupt_function = zt_interrupt_function;
    return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(zendtop) {
    (void)type;
    (void)module_number;
#ifndef PHP_WIN32
    zend_function *fork_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("pcntl_fork"));
    if (fork_func && fork_func->type == ZEND_INTERNAL_FUNCTION
        && fork_func->internal_function.handler == PHP_FN(zt_pcntl_fork)) {
        fork_func->internal_function.handler = orig_pcntl_fork;
    }
    zend_function *async_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("pcntl_async_signals"));
    if (async_func && async_func->type == ZEND_INTERNAL_FUNCTION
        && async_func->internal_function.handler == PHP_FN(zt_pcntl_async_signals)) {
        async_func->internal_function.handler = orig_pcntl_async_signals;
    }
    zt_has_pcntl = false;
#endif
    if (zend_interrupt_function == zt_interrupt_function) {
        zend_interrupt_function = orig_zend_interrupt_function;
    }
    if (gc_collect_cycles == zt_gc_collect_cycles) {
        gc_collect_cycles = orig_gc_collect_cycles;
    }
    if (zend_compile_file == zt_compile_file) {
        zend_compile_file = orig_zend_compile_file;
    }
    UNREGISTER_INI_ENTRIES();
    return SUCCESS;
}

static PHP_RINIT_FUNCTION(zendtop) {
    (void)type;
    (void)module_number;

    ZTG(active) = false;
    ZTG(worker_armed) = false;
    ZTG(reading_curl_info) = false;

    bool has_ini_scope = zt_has_ini_scope();
    ZTG(inherited_output) = NULL;
    ZTG(dtor_first) = NULL;
    ZTG(dtor_last_obj) = NULL;
    ZTG(dtor_last_handle) = 0;
    ZTG(dtor_cur) = NULL;
    ZTG(dtor_calls) = NULL;
    ZTG(dtor_cur_count) = 0;
    ZTG(dtor_cur_used) = 0;
    ZTG(dtor_capture_seq) = 0;
    ZTG(mysqli_tx_conns) = NULL;
    ZTG(pg_tx_conns) = NULL;
    ZTG(sqlite3_auth_conns) = NULL;
    ZTG(redis_batches) = NULL;
    ZTG(redis_events) = NULL;
    ZTG(redis_count) = 0;
    ZTG(redis_cap) = 0;
    ZTG(total_redis_ns) = 0;
    ZTG(redis_dropped) = 0;
    ZTG(worker_start_mem) = 0;
    ZTG(worker_start_gc_roots) = 0;
    ZTG(worker_start_gc_runs) = 0;
    ZTG(worker_start_objs) = NULL;
    ZTG(worker_start_obj_count) = 0;
    ZTG(worker_start_obj_live) = 0;
    ZTG(worker_start_obj_truncated) = false;
    ZTG(sample_only) = ZTG(ini_sample_only);
    if (!ZTG(sample_only) && !has_ini_scope) {
        const char *env_so = getenv("ZENDTOP_SAMPLE_ONLY");
        if (env_so && strcmp(env_so, "1") == 0) {
            ZTG(sample_only) = true;
        }
    }
    ZTG(sample_interval_ms) = 0;
    ZTG(in_sampler) = false;
    ZTG(sampler_stale_interrupt) = false;
    ZTG(pcntl_async_enabled) = false;
    ZTG(sampler) = NULL;
    ZTG(sampler_last_ns) = 0;
    ZTG(sampler_total_samples) = 0;
    ZTG(sampler_dropped) = 0;
    ZTG(line_samples) = NULL;
    ZTG(line_sample_count) = 0;
    ZTG(line_sample_ht) = NULL;
    ZTG(explain_enabled) = false;
    ZTG(in_explain) = false;
    ZTG(redis_streams_enabled) = false;
    ZTG(explain_ns) = 0;
    ZTG(explain_cpu_ns) = 0;
    ZTG(sql_plans) = NULL;
    ZTG(sql_plan_count) = 0;
    ZTG(sql_plan_cap) = 0;
    ZTG(explain_cache) = NULL;
    ZTG(explain_cache_count) = 0;
    ZTG(explain_cache_cap) = 0;
    ZTG(pending_explains) = NULL;
    ZTG(pending_explain_count) = 0;
    ZTG(pending_explain_cap) = 0;
    ZTG(stmt_conns) = NULL;
    ZTG(stmt_conn_count) = 0;
    ZTG(stmt_conn_cap) = 0;
    ZTG(stmt_conn_cursor) = 0;
    ZTG(stmt_binds) = NULL;
    ZTG(stmt_bind_count) = 0;
    ZTG(stmt_bind_cap) = 0;
    ZTG(stmt_bind_cursor) = 0;
    ZTG(explain_conn_ids) = NULL;
    ZTG(explain_conn_seq) = 0;
    {
        bool exp = ZTG(ini_explain);
        if (!exp && !has_ini_scope) {
            const char *env_exp = getenv("ZENDTOP_EXPLAIN");
            if (env_exp && strcmp(env_exp, "1") == 0) {
                exp = true;
            }
        }
        ZTG(explain_enabled) = exp && !ZTG(sample_only);
    }
    {
        bool rs = ZTG(ini_redis_streams);
        if (!rs && !has_ini_scope) {
            const char *env_rs = getenv("ZENDTOP_REDIS_STREAMS");
            if (env_rs && strcmp(env_rs, "1") == 0) {
                rs = true;
            }
        }
        ZTG(redis_streams_enabled) = rs;
    }
    bool worker_mode = ZTG(ini_worker);
    if (!worker_mode && !has_ini_scope) {
        const char *env_worker = getenv("ZENDTOP_WORKER");
        if (env_worker && strcmp(env_worker, "1") == 0) {
            worker_mode = true;
        }
    }
    if (worker_mode) {
        ZTG(worker_armed) = true;
        zt_load_internals_config(has_ini_scope);
        return SUCCESS;
    }

    bool has_ini_trigger = (ZTG(ini_trigger) && ZTG(ini_trigger)[0] != '\0');
    const char *trigger = has_ini_trigger ? ZTG(ini_trigger) : getenv("ZENDTOP_TRIGGER");
    double sample_rate = ZTG(ini_sample_rate);

    if (zt_trigger_matches(trigger) && zt_sample_pass(sample_rate)) {
        zt_start_session(NULL, NULL, 0, false);
    }

    return SUCCESS;
}

static PHP_RSHUTDOWN_FUNCTION(zendtop) {
    (void)type;
    (void)module_number;
    zt_tty_leave_native();
    if (ZTG(active)) {
        ZTG(active) = false;
        zt_flush_profile();
        zt_cleanup_session();
    }
    zt_handle_map_free(&ZTG(stmt_map));
    if (ZTG(pg_statements)) {
        zend_ulong key;
        ZEND_HASH_FOREACH_NUM_KEY(ZTG(pg_statements), key) {
            zend_weakrefs_hash_del(ZTG(pg_statements), zend_weakref_key_to_object(key));
        } ZEND_HASH_FOREACH_END();
        zend_array_destroy(ZTG(pg_statements));
        ZTG(pg_statements) = NULL;
    }
    zt_handle_map_free(&ZTG(curl_map));
    zt_multi_http_free_all();
    if (ZTG(pdo_tx_conns)) {
        zend_ulong key;
        ZEND_HASH_FOREACH_NUM_KEY(ZTG(pdo_tx_conns), key) {
            zend_weakrefs_hash_del(ZTG(pdo_tx_conns), zend_weakref_key_to_object(key));
        } ZEND_HASH_FOREACH_END();
        zend_array_destroy(ZTG(pdo_tx_conns));
        ZTG(pdo_tx_conns) = NULL;
    }
    zt_weak_set_destroy(&ZTG(mysqli_tx_conns));
    zt_weak_set_destroy(&ZTG(pg_tx_conns));
    zt_weak_set_destroy(&ZTG(sqlite3_auth_conns));
    zt_weak_set_destroy(&ZTG(redis_batches));
    zt_clear_worker_history();
    zt_free_obj_snap(&ZTG(worker_start_objs), &ZTG(worker_start_obj_count));
    zt_sampler_stop();
    zt_free_line_samples();
    zt_explain_free_plans();
    zt_explain_free_pending();
    zt_explain_free_request_maps();
    ZTG(explain_enabled) = false;
    ZTG(in_explain) = false;
    ZTG(redis_streams_enabled) = false;
    zt_free_extra_internals();
    ZTG(worker_armed) = false;
    ZTG(observe_all_internals) = false;
    return SUCCESS;
}

static PHP_MINFO_FUNCTION(zendtop) {
    (void)zend_module;
    php_info_print_table_start();
    php_info_print_table_header(2, "zendtop support", "enabled");
    php_info_print_table_row(2, "Version", PHP_ZENDTOP_VERSION);
    php_info_print_table_row(2, "Observer API", "zend_observer (fcall + fiber)");
    php_info_print_table_end();
    DISPLAY_INI_ENTRIES();
}

static const zend_module_dep zendtop_deps[] = {
    ZEND_MOD_OPTIONAL("pcntl")
    ZEND_MOD_END
};

zend_module_entry zendtop_module_entry = {
    STANDARD_MODULE_HEADER_EX,
    NULL,
    zendtop_deps,
    "zendtop",
    zendtop_functions,
    PHP_MINIT(zendtop),
    PHP_MSHUTDOWN(zendtop),
    PHP_RINIT(zendtop),
    PHP_RSHUTDOWN(zendtop),
    PHP_MINFO(zendtop),
    PHP_ZENDTOP_VERSION,
    PHP_MODULE_GLOBALS(zendtop),
    PHP_GINIT(zendtop),
    NULL,
    NULL,
    STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_ZENDTOP
#ifdef ZTS
ZEND_TSRMLS_CACHE_DEFINE()
#endif
ZEND_GET_MODULE(zendtop)
#endif
