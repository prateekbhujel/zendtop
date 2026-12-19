#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

#include "php.h"
#include "php_ini.h"
#include "SAPI.h"
#include "ext/standard/info.h"
#include "zend_observer.h"
#include "zend_exceptions.h"
#include "zend_fibers.h"
#include "zend_vm_opcodes.h"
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
#include <strings.h>
#include <unistd.h>
#include <fcntl.h>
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
#include <strings.h>
#include <unistd.h>
#include <fcntl.h>
#endif

/* ---- Timing helper (nanoseconds, monotonic) ---- */

#ifdef __APPLE__
static mach_timebase_info_data_t zt_timebase;
static bool zt_timebase_ready = false;

static inline uint64_t zt_now_ns(void) {
    uint64_t t = mach_absolute_time();
    if (UNEXPECTED(!zt_timebase_ready)) {
        mach_timebase_info(&zt_timebase);
        zt_timebase_ready = true;
    }
    if (zt_timebase.numer == zt_timebase.denom) {
        return t;
    }
    return (uint64_t)((__uint128_t)t * zt_timebase.numer / zt_timebase.denom);
}
#elif defined(PHP_WIN32)
static LARGE_INTEGER zt_qpc_freq;
static bool zt_qpc_ready = false;

static inline uint64_t zt_now_ns(void) {
    LARGE_INTEGER now;
    if (UNEXPECTED(!zt_qpc_ready)) {
        QueryPerformanceFrequency(&zt_qpc_freq);
        zt_qpc_ready = true;
    }
    QueryPerformanceCounter(&now);
    return (uint64_t)((double)now.QuadPart * (1000000000.0 / (double)zt_qpc_freq.QuadPart));
}
#else
static inline uint64_t zt_now_ns(void) {
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t)ts.tv_sec * 1000000000ULL + (uint64_t)ts.tv_nsec;
}
#endif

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
    ZT_SQL_PG_FUNC = 15
} zt_sql_kind;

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
    zt_sql_kind sql_kind;
    uint64_t calls;
    uint64_t self_ns;
    uint64_t incl_ns;
    uint64_t self_alloc;
    uint64_t incl_alloc;
    uint32_t recursion_depth;
} zt_func_t;

typedef struct {
    uint32_t id;
    int32_t parent_id;
    uint32_t func_id;
    uint64_t calls;
    uint64_t self_ns;
    uint64_t incl_ns;
    uint64_t self_alloc;
    uint64_t incl_alloc;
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
    uint64_t start_ns;
    uint64_t child_ns;
    uint64_t pause_start_ns;
    size_t start_mem;
    uint64_t child_alloc;
    uint64_t self_alloc_acc;
    size_t last_mem;
    bool is_gen_resume;
} zt_frame_t;

typedef struct {
    zend_fiber_context *fiber;
    zt_frame_t *frames;
    uint32_t depth;
    uint32_t capacity;
} zt_stack_t;

typedef struct {
    char *sql;
    size_t sql_len;
    uint64_t ns;
    uint64_t alloc;
    char *caller;
    size_t caller_len;
    char *file;
    size_t file_len;
    uint32_t line;
} zt_sql_event_t;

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
    char *sql;
    size_t sql_len;
} zt_stmt_slot_t;

#define ZT_MAX_SQL_EVENTS 50000
#define ZT_MAX_SQL_LEN    16384

ZEND_BEGIN_MODULE_GLOBALS(zendtop)
    char *ini_output;
    char *ini_output_dir;
    char *ini_trigger;
    bool ini_all_internals;
    char *ini_internals;

    bool active;
    bool observe_all_internals;
    zt_internal_pat_t *extra_internals;
    uint32_t extra_internal_count;
    char *output_path;
    char *output_final_path;
    char *req_script;
    char *req_uri;
    uint64_t request_seq;

    uint64_t request_start_ns;
    uint64_t total_calls;
    uint64_t total_sql_ns;
    uint64_t sql_dropped;

    zt_func_t *funcs;
    uint32_t func_count;
    uint32_t func_cap;

    zt_func_slot_t *func_map;
    uint32_t func_map_cap;
    uint32_t func_map_used;

    zt_id_slot_t *id_map;
    uint32_t id_map_cap;
    uint32_t id_map_used;

    zt_stmt_slot_t *stmt_map;
    uint32_t stmt_map_cap;
    uint32_t stmt_map_used;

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
    if (UNEXPECTED(!ZTG(func_map_cap))) return false;
    uintptr_t ptr = (uintptr_t)func;
    uint32_t mask = ZTG(func_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)ptr) & mask);
    zt_func_slot_t *map = ZTG(func_map);
    while (map[idx].used) {
        if (map[idx].func_ptr == ptr) {
            zt_func_slot_t *slot = &map[idx];
            if (EXPECTED(slot->is_stable_ptr && zt_has_stable_ptr(func))) {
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

/* ---- Prepared mysqli_stmt SQL map (handle -> sql) ---- */

static void zt_stmt_map_rehash(uint32_t new_cap) {
    zt_stmt_slot_t *new_map = (zt_stmt_slot_t *)calloc(new_cap, sizeof(zt_stmt_slot_t));
    if (!new_map) return;

    uint32_t mask = new_cap - 1;
    uint32_t live = 0;
    for (uint32_t i = 0; i < ZTG(stmt_map_cap); i++) {
        if (ZTG(stmt_map)[i].state == 1) {
            uint32_t idx = (uint32_t)(zt_mix64((uint64_t)ZTG(stmt_map)[i].handle) & mask);
            while (new_map[idx].state == 1) {
                idx = (idx + 1) & mask;
            }
            new_map[idx] = ZTG(stmt_map)[i];
            live++;
        }
    }
    free(ZTG(stmt_map));
    ZTG(stmt_map) = new_map;
    ZTG(stmt_map_cap) = new_cap;
    ZTG(stmt_map_used) = live;
}

static void zt_stmt_map_put(uint32_t handle, const char *sql, size_t sql_len) {
    if (sql_len > ZT_MAX_SQL_LEN) {
        sql_len = ZT_MAX_SQL_LEN;
    }
    if ((ZTG(stmt_map_used) + 1) * 2 >= ZTG(stmt_map_cap)) {
        uint32_t next_cap = ZTG(stmt_map_cap) ? ZTG(stmt_map_cap) * 2 : 64;
        zt_stmt_map_rehash(next_cap);
    }
    if (!ZTG(stmt_map_cap)) return;

    char *copy = zt_memdup_z(sql, sql_len);
    if (!copy) return;

    uint32_t mask = ZTG(stmt_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)handle) & mask);
    int32_t first_tomb = -1;
    while (ZTG(stmt_map)[idx].state != 0) {
        if (ZTG(stmt_map)[idx].state == 1 && ZTG(stmt_map)[idx].handle == handle) {
            free(ZTG(stmt_map)[idx].sql);
            ZTG(stmt_map)[idx].sql = copy;
            ZTG(stmt_map)[idx].sql_len = sql_len;
            return;
        }
        if (ZTG(stmt_map)[idx].state == 2 && first_tomb < 0) {
            first_tomb = (int32_t)idx;
        }
        idx = (idx + 1) & mask;
    }
    uint32_t dst = (first_tomb >= 0) ? (uint32_t)first_tomb : idx;
    if (ZTG(stmt_map)[dst].state == 0) {
        ZTG(stmt_map_used)++;
    }
    ZTG(stmt_map)[dst].state = 1;
    ZTG(stmt_map)[dst].handle = handle;
    ZTG(stmt_map)[dst].sql = copy;
    ZTG(stmt_map)[dst].sql_len = sql_len;
}

static bool zt_stmt_map_get(uint32_t handle, const char **out_sql, size_t *out_len) {
    if (!ZTG(stmt_map_cap)) return false;
    uint32_t mask = ZTG(stmt_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)handle) & mask);
    while (ZTG(stmt_map)[idx].state != 0) {
        if (ZTG(stmt_map)[idx].state == 1 && ZTG(stmt_map)[idx].handle == handle) {
            *out_sql = ZTG(stmt_map)[idx].sql;
            *out_len = ZTG(stmt_map)[idx].sql_len;
            return true;
        }
        idx = (idx + 1) & mask;
    }
    return false;
}

static void zt_stmt_map_del(uint32_t handle) {
    if (!ZTG(stmt_map_cap)) return;
    uint32_t mask = ZTG(stmt_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)handle) & mask);
    while (ZTG(stmt_map)[idx].state != 0) {
        if (ZTG(stmt_map)[idx].state == 1 && ZTG(stmt_map)[idx].handle == handle) {
            free(ZTG(stmt_map)[idx].sql);
            ZTG(stmt_map)[idx].sql = NULL;
            ZTG(stmt_map)[idx].sql_len = 0;
            ZTG(stmt_map)[idx].state = 2;
            return;
        }
        idx = (idx + 1) & mask;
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
    st->capacity = 64;
    st->depth = 0;
    st->frames = frames;
    return st;
}

static zt_frame_t *zt_stack_push(zt_stack_t *st) {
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

static bool zt_is_tracked_internal(zend_function *func) {
    if (ZTG(observe_all_internals)) {
        return true;
    }
    if (zt_classify_sql_func(func) != ZT_SQL_NONE) {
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
            || strcmp(fn, "file_get_contents") == 0
            || strcmp(fn, "file_put_contents") == 0
            || strcmp(fn, "curl_exec") == 0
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
    f->sql_kind = zt_classify_sql_func(func);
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

static void zt_handle_sql(
    zend_execute_data *ex,
    zval *retval,
    zt_sql_kind kind,
    uint64_t dur_ns,
    uint64_t alloc_bytes
) {
    /* Prepared statement lifecycle (mysqli::prepare / mysqli_stmt::prepare / close) */
    if (kind == ZT_SQL_MYSQLI_PREPARE_METHOD) {
        if (retval && Z_TYPE_P(retval) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_stmt_map_put(Z_OBJ_HANDLE_P(retval), Z_STRVAL_P(arg), Z_STRLEN_P(arg));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_PREPARE_FUNC) {
        if (retval && Z_TYPE_P(retval) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_stmt_map_put(Z_OBJ_HANDLE_P(retval), Z_STRVAL_P(arg), Z_STRLEN_P(arg));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_PREP_METHOD) {
        if (Z_TYPE(ex->This) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_stmt_map_put(Z_OBJ_HANDLE(ex->This), Z_STRVAL_P(arg), Z_STRLEN_P(arg));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_CTOR) {
        if (Z_TYPE(ex->This) == IS_OBJECT && ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_stmt_map_put(Z_OBJ_HANDLE(ex->This), Z_STRVAL_P(arg), Z_STRLEN_P(arg));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_PREP_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *stmt = ZEND_CALL_ARG(ex, 1);
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(stmt) == IS_OBJECT && Z_TYPE_P(arg) == IS_STRING && Z_STRLEN_P(arg) > 0) {
                zt_stmt_map_put(Z_OBJ_HANDLE_P(stmt), Z_STRVAL_P(arg), Z_STRLEN_P(arg));
            }
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_CLOSE_METHOD) {
        if (Z_TYPE(ex->This) == IS_OBJECT) {
            zt_stmt_map_del(Z_OBJ_HANDLE(ex->This));
        }
        return;
    }
    if (kind == ZT_SQL_MYSQLI_STMT_CLOSE_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *stmt = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(stmt) == IS_OBJECT) {
                zt_stmt_map_del(Z_OBJ_HANDLE_P(stmt));
            }
        }
        return;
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
    } else if (kind == ZT_SQL_PG_FUNC) {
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
    } else if (kind == ZT_SQL_STMT_EXEC) {
        if (Z_TYPE(ex->This) == IS_OBJECT) {
            zend_object *obj = Z_OBJ(ex->This);
            zval *prop = zend_read_property(obj->ce, obj, "queryString", sizeof("queryString") - 1, 1, &rv);
            if (prop && Z_TYPE_P(prop) == IS_STRING) {
                sql_str = Z_STRVAL_P(prop);
                sql_len = Z_STRLEN_P(prop);
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_STMT_EXEC_METHOD) {
        if (Z_TYPE(ex->This) == IS_OBJECT) {
            zt_stmt_map_get(Z_OBJ_HANDLE(ex->This), &sql_str, &sql_len);
        }
    } else if (kind == ZT_SQL_MYSQLI_STMT_EXEC_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *stmt = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(stmt) == IS_OBJECT) {
                zt_stmt_map_get(Z_OBJ_HANDLE_P(stmt), &sql_str, &sql_len);
            }
        }
    }

    if (!sql_str || sql_len == 0) {
        if (Z_TYPE(rv) != IS_UNDEF) {
            zval_ptr_dtor(&rv);
        }
        return;
    }

    /* Walk to nearest application PHP callsite (skipping vendor/ and wp-includes/ DB wrappers) */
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
    const char *caller_file = "";
    size_t caller_file_len = 0;
    uint32_t caller_line = 0;
    char *caller_name = NULL;
    size_t caller_name_len = 0;

    if (chosen) {
        caller_name = zt_format_func_name(chosen->func, &caller_name_len);
        if (chosen->func->op_array.filename) {
            caller_file = ZSTR_VAL(chosen->func->op_array.filename);
            caller_file_len = ZSTR_LEN(chosen->func->op_array.filename);
        }
        if (chosen->opline) {
            caller_line = chosen->opline->lineno;
        }
    }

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
    if (sql_len > ZT_MAX_SQL_LEN) {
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
    ev->sql = sql_copy;
    ev->sql_len = copy_len;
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
    ZTG(total_sql_ns) += dur_ns;

    if (Z_TYPE(rv) != IS_UNDEF) {
        zval_ptr_dtor(&rv);
    }
}

/* ---- Observer callbacks ---- */

static void zendtop_fcall_begin(zend_execute_data *execute_data) {
    if (UNEXPECTED(!ZTG(active))) {
        return;
    }

    uint32_t func_id;
    if (UNEXPECTED(!zt_func_map_lookup(execute_data->func, &func_id))) {
        func_id = zt_register_func(execute_data->func);
        if (UNEXPECTED(func_id == UINT32_MAX)) {
            return;
        }
    }

    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st)) {
        st = zt_find_or_create_stack(EG(current_fiber_context));
        ZTG(current_stack) = st;
        if (!st) return;
    }

    bool is_gen_resume = false;
    if (UNEXPECTED((execute_data->func->common.fn_flags & ZEND_ACC_GENERATOR) && ZEND_USER_CODE(execute_data->func->type))) {
        const zend_op *opcodes = execute_data->func->op_array.opcodes;
        const zend_op *cur_op = execute_data->opline;
        if (!opcodes || !cur_op || cur_op <= opcodes || (cur_op - 1)->opcode != ZEND_GENERATOR_CREATE) {
            is_gen_resume = true;
        }
    }

    size_t mem = zend_memory_usage(0);

    /* Attribute parent's own allocation delta since last frame event */
    int32_t parent_node_id = -1;
    if (st->depth > 0) {
        zt_frame_t *parent = &st->frames[st->depth - 1];
        if (mem > parent->last_mem) {
            parent->self_alloc_acc += (uint64_t)(mem - parent->last_mem);
        }
        parent->last_mem = mem;
        parent_node_id = (int32_t)parent->node_id;
    }

    uint32_t node_id = zt_trie_get_or_create(parent_node_id, func_id);
    if (UNEXPECTED(node_id == UINT32_MAX)) {
        return;
    }
    zt_frame_t *frame = zt_stack_push(st);
    if (UNEXPECTED(!frame)) {
        return;
    }

    frame->ex = execute_data;
    frame->func_id = func_id;
    frame->node_id = node_id;
    frame->start_ns = zt_now_ns();
    frame->child_ns = 0;
    frame->pause_start_ns = 0;
    frame->start_mem = mem;
    frame->child_alloc = 0;
    frame->self_alloc_acc = 0;
    frame->last_mem = mem;
    frame->is_gen_resume = is_gen_resume;

    ZTG(funcs)[func_id].recursion_depth++;
    if (!is_gen_resume) {
        ZTG(total_calls)++;
    }
}

static void zendtop_fcall_end(zend_execute_data *execute_data, zval *retval) {
    if (UNEXPECTED(!ZTG(active))) {
        return;
    }

    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st || st->depth == 0)) {
        return;
    }

    /* Locate matching frame (usually top of stack) */
    int32_t match_idx = (int32_t)st->depth - 1;
    while (match_idx >= 0 && st->frames[match_idx].ex != execute_data) {
        match_idx--;
    }
    if (UNEXPECTED(match_idx < 0)) {
        return;
    }

    uint64_t end_ns = zt_now_ns();
    size_t end_mem = zend_memory_usage(0);

    /* Unwind any orphaned frames above match_idx cleanly */
    while ((int32_t)st->depth - 1 >= match_idx) {
        zt_frame_t *frame = &st->frames[--st->depth];
        uint64_t elapsed = (end_ns >= frame->start_ns) ? (end_ns - frame->start_ns) : 0;
        uint64_t self_ns = (elapsed >= frame->child_ns) ? (elapsed - frame->child_ns) : 0;

        if (end_mem > frame->last_mem) {
            frame->self_alloc_acc += (uint64_t)(end_mem - frame->last_mem);
        }
        uint64_t self_alloc = frame->self_alloc_acc;
        uint64_t incl_alloc = self_alloc + frame->child_alloc;

        zt_func_t *f = &ZTG(funcs)[frame->func_id];
        if (f->recursion_depth > 0) {
            f->recursion_depth--;
        }
        if (!frame->is_gen_resume) {
            f->calls++;
        }
        f->self_ns += self_ns;
        f->self_alloc += self_alloc;
        if (f->recursion_depth == 0) {
            f->incl_ns += elapsed;
            f->incl_alloc += incl_alloc;
        }

        zt_node_t *node = &ZTG(nodes)[frame->node_id];
        if (!frame->is_gen_resume || node->calls == 0) {
            node->calls++;
        }
        node->self_ns += self_ns;
        node->incl_ns += elapsed;
        node->self_alloc += self_alloc;
        node->incl_alloc += incl_alloc;

        if (st->depth > 0) {
            zt_frame_t *parent = &st->frames[st->depth - 1];
            parent->child_ns += elapsed;
            parent->child_alloc += incl_alloc;
            parent->last_mem = end_mem;
        }

        if (UNEXPECTED(f->sql_kind != ZT_SQL_NONE && frame->ex == execute_data)) {
            zt_handle_sql(execute_data, retval, f->sql_kind, elapsed, incl_alloc);
        }
    }
}

static zend_observer_fcall_handlers zendtop_fcall_init(zend_execute_data *execute_data) {
    zend_observer_fcall_handlers handlers = {NULL, NULL};

    if (!ZTG(active) || !execute_data || !execute_data->func) {
        return handlers;
    }

    zend_function *func = execute_data->func;
    if (func->type == ZEND_INTERNAL_FUNCTION && !zt_is_tracked_internal(func)) {
        return handlers;
    }

    if (UNEXPECTED(zt_register_func(func) == UINT32_MAX)) {
        return handlers;
    }
    handlers.begin = zendtop_fcall_begin;
    handlers.end = zendtop_fcall_end;
    return handlers;
}

static void zendtop_fiber_switch(zend_fiber_context *from, zend_fiber_context *to) {
    if (!ZTG(active)) {
        return;
    }

    uint64_t now = zt_now_ns();
    if (ZTG(stack_count) > 0 && ZTG(stacks)[0].fiber == NULL && from != NULL) {
        ZTG(stacks)[0].fiber = from;
    }

    zt_stack_t *from_st = zt_find_or_create_stack(from);
    if (from_st && from_st->depth > 0) {
        from_st->frames[from_st->depth - 1].pause_start_ns = now;
    }

    zt_stack_t *to_st = zt_find_or_create_stack(to);
    if (to_st && to_st->depth > 0) {
        zt_frame_t *top = &to_st->frames[to_st->depth - 1];
        if (top->pause_start_ns > 0 && now >= top->pause_start_ns) {
            top->child_ns += (now - top->pause_start_ns);
            top->pause_start_ns = 0;
        }
        top->last_mem = zend_memory_usage(0);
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
            ZTG(stacks)[i].frames = NULL;
            ZTG(stacks)[i].depth = 0;
            ZTG(stacks)[i].capacity = 0;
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
                        if (c < 0x20 || c == 0x7f) {
                            fprintf(fp, "\\u%04x", c);
                        } else {
                            fputc(c, fp);
                        }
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
#if PHP_VERSION_ID >= 80700
    zend_string *val = sapi_getenv(name, len);
    if (!val) {
        return NULL;
    }
    char *copy = zt_memdup_z(ZSTR_VAL(val), ZSTR_LEN(val));
    zend_string_release(val);
    return copy;
#else
    char *val = sapi_getenv(name, len);
    if (!val) {
        return NULL;
    }
    char *copy = strdup(val);
    efree(val);
    return copy;
#endif
}

static void zt_flush_profile(void) {
    if (!ZTG(output_path) || ZTG(output_path)[0] == '\0') {
        return;
    }

    uint64_t end_ns = zt_now_ns();
    uint64_t wall_ns = (end_ns >= ZTG(request_start_ns)) ? (end_ns - ZTG(request_start_ns)) : 0;

    /* Unwind any remaining open frames (e.g. exit() / top-level {main}) */
    for (uint32_t s = 0; s < ZTG(stack_count); s++) {
        zt_stack_t *st = &ZTG(stacks)[s];
        if (!st->frames) continue;
        size_t end_mem = zend_memory_usage(0);
        while (st->depth > 0) {
            zt_frame_t *frame = &st->frames[--st->depth];
            if (frame->pause_start_ns > 0 && end_ns >= frame->pause_start_ns) {
                frame->child_ns += (end_ns - frame->pause_start_ns);
                frame->pause_start_ns = 0;
            }
            uint64_t elapsed = (end_ns >= frame->start_ns) ? (end_ns - frame->start_ns) : 0;
            uint64_t self_ns = (elapsed >= frame->child_ns) ? (elapsed - frame->child_ns) : 0;
            if (end_mem > frame->last_mem) {
                frame->self_alloc_acc += (uint64_t)(end_mem - frame->last_mem);
            }
            uint64_t self_alloc = frame->self_alloc_acc;
            uint64_t incl_alloc = self_alloc + frame->child_alloc;

            zt_func_t *f = &ZTG(funcs)[frame->func_id];
            if (f->recursion_depth > 0) f->recursion_depth--;
            if (!frame->is_gen_resume) {
                f->calls++;
            }
            f->self_ns += self_ns;
            f->self_alloc += self_alloc;
            if (f->recursion_depth == 0) {
                f->incl_ns += elapsed;
                f->incl_alloc += incl_alloc;
            }

            zt_node_t *node = &ZTG(nodes)[frame->node_id];
            if (!frame->is_gen_resume || node->calls == 0) {
                node->calls++;
            }
            node->self_ns += self_ns;
            node->incl_ns += elapsed;
            node->self_alloc += self_alloc;
            node->incl_alloc += incl_alloc;

            if (st->depth > 0) {
                zt_frame_t *parent = &st->frames[st->depth - 1];
                parent->child_ns += elapsed;
                parent->child_alloc += incl_alloc;
                parent->last_mem = end_mem;
            }
        }
    }

    bool is_tmp = (ZTG(output_final_path) && ZTG(output_final_path)[0] != '\0');
    FILE *fp = zt_open_output_file(ZTG(output_path), is_tmp);
    if (!fp) {
        return;
    }

    size_t peak_mem = zend_memory_peak_usage(0);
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
    if (http_method[0] != '\0') {
        fprintf(fp, ",\"http_method\":");
        zt_json_write_escaped(fp, http_method);
        fprintf(fp, ",\"http_uri\":");
        zt_json_write_escaped(fp, http_uri);
        fprintf(fp, ",\"http_status\":%d", http_status);
    }
    fprintf(fp, ",\"started_at\":%lld", (long long)time(NULL));
    fprintf(fp, ",\"wall_ns\":%llu", (unsigned long long)wall_ns);
    fprintf(fp, ",\"peak_mem_bytes\":%zu", peak_mem);
    fprintf(fp, ",\"total_calls\":%llu", (unsigned long long)ZTG(total_calls));
    fprintf(fp, ",\"total_sql\":%u", ZTG(sql_count));
    fprintf(fp, ",\"sql_dropped\":%llu", (unsigned long long)ZTG(sql_dropped));
    fprintf(fp, ",\"total_sql_ns\":%llu", (unsigned long long)ZTG(total_sql_ns));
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
        fprintf(fp, ",\"line\":%u,\"internal\":%s,\"calls\":%llu,\"self_ns\":%llu,\"incl_ns\":%llu,\"self_alloc\":%llu,\"incl_alloc\":%llu}",
            f->line,
            f->is_internal ? "true" : "false",
            (unsigned long long)f->calls,
            (unsigned long long)f->self_ns,
            (unsigned long long)f->incl_ns,
            (unsigned long long)f->self_alloc,
            (unsigned long long)f->incl_alloc
        );
    }

    fprintf(fp, "],\"nodes\":[");
    for (uint32_t i = 0; i < ZTG(node_count); i++) {
        zt_node_t *n = &ZTG(nodes)[i];
        if (i > 0) fputc(',', fp);
        fprintf(fp, "{\"id\":%u,\"parent\":%d,\"func\":%u,\"calls\":%llu,\"self_ns\":%llu,\"incl_ns\":%llu,\"self_alloc\":%llu,\"incl_alloc\":%llu}",
            n->id,
            n->parent_id,
            n->func_id,
            (unsigned long long)n->calls,
            (unsigned long long)n->self_ns,
            (unsigned long long)n->incl_ns,
            (unsigned long long)n->self_alloc,
            (unsigned long long)n->incl_alloc
        );
    }

    fprintf(fp, "],\"sql\":[");
    for (uint32_t i = 0; i < ZTG(sql_count); i++) {
        zt_sql_event_t *ev = &ZTG(sql_events)[i];
        if (i > 0) fputc(',', fp);
        fprintf(fp, "{\"sql\":");
        zt_json_write_escaped_len(fp, ev->sql, ev->sql_len);
        fprintf(fp, ",\"ns\":%llu,\"alloc\":%llu,\"caller\":",
            (unsigned long long)ev->ns,
            (unsigned long long)ev->alloc
        );
        zt_json_write_escaped_len(fp, ev->caller, ev->caller_len);
        fprintf(fp, ",\"file\":");
        zt_json_write_escaped_len(fp, ev->file, ev->file_len);
        fprintf(fp, ",\"line\":%u}", ev->line);
    }

    fprintf(fp, "]}\n");
    bool write_ok = !ferror(fp);
    if (fclose(fp) != 0) {
        write_ok = false;
    }
    free(env_script);
    free(env_uri);

    if (is_tmp) {
        if (!write_ok || rename(ZTG(output_path), ZTG(output_final_path)) != 0) {
            remove(ZTG(output_path));
        }
    }
}

static void zt_cleanup_state(void) {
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

    free(ZTG(id_map));
    ZTG(id_map) = NULL;
    ZTG(id_map_cap) = 0;
    ZTG(id_map_used) = 0;

    for (uint32_t i = 0; i < ZTG(stmt_map_cap); i++) {
        if (ZTG(stmt_map)[i].state == 1) {
            free(ZTG(stmt_map)[i].sql);
        }
    }
    free(ZTG(stmt_map));
    ZTG(stmt_map) = NULL;
    ZTG(stmt_map_cap) = 0;
    ZTG(stmt_map_used) = 0;

    free(ZTG(nodes));
    ZTG(nodes) = NULL;
    ZTG(node_count) = 0;
    ZTG(node_cap) = 0;

    free(ZTG(edge_map));
    ZTG(edge_map) = NULL;
    ZTG(edge_map_cap) = 0;

    for (uint32_t i = 0; i < ZTG(stack_count); i++) {
        free(ZTG(stacks)[i].frames);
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

    free(ZTG(output_path));
    ZTG(output_path) = NULL;
    free(ZTG(output_final_path));
    ZTG(output_final_path) = NULL;
    free(ZTG(req_script));
    ZTG(req_script) = NULL;
    free(ZTG(req_uri));
    ZTG(req_uri) = NULL;
    zt_free_extra_internals();
    ZTG(active) = false;
}

/* ---- Extra userland binding: zendtop_discard() ---- */

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_discard, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(zendtop_discard) {
    (void)return_value;
    ZEND_PARSE_PARAMETERS_NONE();
    if (ZTG(active)) {
        ZTG(active) = false;
        zt_cleanup_state();
    }
}

static const zend_function_entry zendtop_functions[] = {
    PHP_FE(zendtop_tty_enter, arginfo_zendtop_tty_enter)
    PHP_FE(zendtop_tty_leave, arginfo_zendtop_tty_leave)
    PHP_FE(zendtop_tty_size, arginfo_zendtop_tty_size)
    PHP_FE(zendtop_tty_read_key, arginfo_zendtop_tty_read_key)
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
#if PHP_VERSION_ID >= 80700
        zend_string *hdr = sapi_getenv("HTTP_X_ZENDTOP", sizeof("HTTP_X_ZENDTOP") - 1);
        if (hdr) {
            bool ok = zt_consttime_eq(ZSTR_VAL(hdr), ZSTR_LEN(hdr), expected, exp_len);
            zend_string_release(hdr);
            if (ok) return true;
        }
#else
        char *hdr = sapi_getenv("HTTP_X_ZENDTOP", sizeof("HTTP_X_ZENDTOP") - 1);
        if (hdr) {
            bool ok = zt_consttime_eq(hdr, strlen(hdr), expected, exp_len);
            efree(hdr);
            if (ok) return true;
        }
#endif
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
}

static PHP_MINIT_FUNCTION(zendtop) {
    (void)type;
    REGISTER_INI_ENTRIES();
    zend_observer_fcall_register(zendtop_fcall_init);
    zend_observer_fiber_switch_register(zendtop_fiber_switch);
    zend_observer_fiber_destroy_register(zendtop_fiber_destroy);
    return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(zendtop) {
    (void)type;
    (void)module_number;
    UNREGISTER_INI_ENTRIES();
    return SUCCESS;
}

static PHP_RINIT_FUNCTION(zendtop) {
    (void)type;
    (void)module_number;

    /* System-configured PHP_INI_SYSTEM settings always take precedence over process env vars */
    bool has_ini_output = (ZTG(ini_output) && ZTG(ini_output)[0] != '\0');
    bool has_ini_output_dir = (ZTG(ini_output_dir) && ZTG(ini_output_dir)[0] != '\0');
    bool has_ini_trigger = (ZTG(ini_trigger) && ZTG(ini_trigger)[0] != '\0');

    const char *out = NULL;
    const char *out_dir = NULL;
    if (has_ini_output) {
        out = ZTG(ini_output);
    } else if (has_ini_output_dir) {
        out_dir = ZTG(ini_output_dir);
    } else {
        out = getenv("ZENDTOP_OUT");
        if (!out || out[0] == '\0') {
            out_dir = getenv("ZENDTOP_OUT_DIR");
        }
    }

    const char *trigger = has_ini_trigger ? ZTG(ini_trigger) : getenv("ZENDTOP_TRIGGER");

    if (((out && out[0] != '\0') || (out_dir && out_dir[0] != '\0')) && zt_trigger_matches(trigger)) {
        if (out && out[0] != '\0') {
            ZTG(output_path) = strdup(out);
            ZTG(output_final_path) = NULL;
        } else {
            uint64_t seq = ++ZTG(request_seq);
            long pid = (long)getpid();
            long long ts = (long long)time(NULL);
            size_t dlen = strlen(out_dir);
            while (dlen > 1 && (out_dir[dlen - 1] == '/' || out_dir[dlen - 1] == '\\')) {
                dlen--;
            }
            size_t buf_len = dlen + 128;
            char *tmp = (char *)malloc(buf_len);
            char *fin = (char *)malloc(buf_len);
            if (!tmp || !fin) {
                free(tmp);
                free(fin);
                ZTG(active) = false;
                return SUCCESS;
            }
#ifdef ZTS
#ifdef PHP_WIN32
            unsigned long long tid = (unsigned long long)GetCurrentThreadId();
#else
            unsigned long long tid = (unsigned long long)(uintptr_t)tsrm_thread_id();
#endif
            snprintf(tmp, buf_len, "%.*s/.ztp-%ld-%llx-%llu.tmp", (int)dlen, out_dir, pid, tid, (unsigned long long)seq);
            snprintf(fin, buf_len, "%.*s/%lld-%ld-%llx-%06llu.ztp", (int)dlen, out_dir, ts, pid, tid, (unsigned long long)seq);
#else
            snprintf(tmp, buf_len, "%.*s/.ztp-%ld-%llu.tmp", (int)dlen, out_dir, pid, (unsigned long long)seq);
            snprintf(fin, buf_len, "%.*s/%lld-%ld-%06llu.ztp", (int)dlen, out_dir, ts, pid, (unsigned long long)seq);
#endif
            ZTG(output_path) = tmp;
            ZTG(output_final_path) = fin;
        }
        bool has_ini_internals = (ZTG(ini_internals) && ZTG(ini_internals)[0] != '\0');
        if (has_ini_output || has_ini_output_dir || has_ini_trigger || has_ini_internals) {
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
        ZTG(active) = true;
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
        ZTG(request_start_ns) = zt_now_ns();
        ZTG(total_calls) = 0;
        ZTG(total_sql_ns) = 0;
        ZTG(sql_dropped) = 0;
        ZTG(current_stack) = NULL;
    } else {
        ZTG(active) = false;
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
        zt_cleanup_state();
    }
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

zend_module_entry zendtop_module_entry = {
    STANDARD_MODULE_HEADER,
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
