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
#elif defined(PHP_WIN32)
#include <windows.h>
#include <process.h>
#ifndef strcasecmp
#define strcasecmp _stricmp
#endif
#ifndef getpid
#define getpid _getpid
#endif
#else
#include <strings.h>
#include <unistd.h>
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
    ZT_SQL_MYSQLI_FUNC = 5
} zt_sql_kind;

typedef struct {
    uint32_t id;
    char *name;
    char *file;
    uint32_t line;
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
} zt_frame_t;

typedef struct {
    zend_fiber_context *fiber;
    zt_frame_t *frames;
    uint32_t depth;
    uint32_t capacity;
} zt_stack_t;

typedef struct {
    char *sql;
    uint64_t ns;
    uint64_t alloc;
    char *caller;
    char *file;
    uint32_t line;
} zt_sql_event_t;

typedef struct {
    uintptr_t func_ptr;
    uint32_t func_id;
    bool used;
} zt_func_slot_t;

#define ZT_MAX_SQL_EVENTS 50000

ZEND_BEGIN_MODULE_GLOBALS(zendtop)
    char *ini_output;
    char *ini_output_dir;
    char *ini_trigger;
    bool ini_all_internals;

    bool active;
    bool observe_all_internals;
    char *output_path;
    char *output_final_path;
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

/* ---- Fast hash helpers ---- */

static inline uint64_t zt_mix64(uint64_t k) {
    k ^= k >> 33;
    k *= 0xff51afd7ed558ccdULL;
    k ^= k >> 33;
    k *= 0xc4ceb9fe1a85ec53ULL;
    k ^= k >> 33;
    return k;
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

static bool zt_func_map_get(uintptr_t ptr, uint32_t *out_id) {
    if (!ZTG(func_map_cap)) return false;
    uint32_t mask = ZTG(func_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)ptr) & mask);
    while (ZTG(func_map)[idx].used) {
        if (ZTG(func_map)[idx].func_ptr == ptr) {
            *out_id = ZTG(func_map)[idx].func_id;
            return true;
        }
        idx = (idx + 1) & mask;
    }
    return false;
}

static void zt_func_map_put(uintptr_t ptr, uint32_t func_id) {
    if (ZTG(func_count) * 2 >= ZTG(func_map_cap)) {
        zt_func_map_grow();
    }
    if (!ZTG(func_map_cap)) return;
    uint32_t mask = ZTG(func_map_cap) - 1;
    uint32_t idx = (uint32_t)(zt_mix64((uint64_t)ptr) & mask);
    while (ZTG(func_map)[idx].used) {
        if (ZTG(func_map)[idx].func_ptr == ptr) {
            ZTG(func_map)[idx].func_id = func_id;
            return;
        }
        idx = (idx + 1) & mask;
    }
    ZTG(func_map)[idx].used = true;
    ZTG(func_map)[idx].func_ptr = ptr;
    ZTG(func_map)[idx].func_id = func_id;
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
        if (!next) return 0;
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
    for (uint32_t i = 0; i < ZTG(stack_count); i++) {
        if (ZTG(stacks)[i].fiber == fiber) {
            return &ZTG(stacks)[i];
        }
    }
    if (ZTG(stack_count) >= ZTG(stack_cap)) {
        uint32_t new_cap = ZTG(stack_cap) ? ZTG(stack_cap) * 2 : 8;
        zt_stack_t *next = (zt_stack_t *)realloc(ZTG(stacks), new_cap * sizeof(zt_stack_t));
        if (!next) return NULL;
        ZTG(stacks) = next;
        ZTG(stack_cap) = new_cap;
    }
    zt_stack_t *st = &ZTG(stacks)[ZTG(stack_count)++];
    st->fiber = fiber;
    st->capacity = 64;
    st->depth = 0;
    st->frames = (zt_frame_t *)malloc(st->capacity * sizeof(zt_frame_t));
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

static zt_sql_kind zt_classify_sql_func(zend_function *func) {
    if (func->type != ZEND_INTERNAL_FUNCTION || !func->common.function_name) {
        return ZT_SQL_NONE;
    }
    const char *fn = ZSTR_VAL(func->common.function_name);

    if (!func->common.scope) {
        if (strcasecmp(fn, "mysqli_query") == 0 || strcasecmp(fn, "mysqli_real_query") == 0) {
            return ZT_SQL_MYSQLI_FUNC;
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
        if (strcasecmp(fn, "query") == 0 || strcasecmp(fn, "real_query") == 0) {
            return ZT_SQL_MYSQLI_METHOD;
        }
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

static char *zt_format_func_name(zend_function *func) {
    if (!func) {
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
            snprintf(buf, len, "{main:%s}", base);
            return buf;
        }
        return strdup("{main}");
    }

    const char *fn = func->common.function_name ? ZSTR_VAL(func->common.function_name) : "{unknown}";
    if (func->common.scope && func->common.scope->name) {
        const char *cls = ZSTR_VAL(func->common.scope->name);
        size_t len = strlen(cls) + 2 + strlen(fn) + 1;
        char *buf = (char *)malloc(len);
        snprintf(buf, len, "%s::%s", cls, fn);
        return buf;
    }
    return strdup(fn);
}

static uint32_t zt_register_func(zend_function *func) {
    uint32_t existing;
    if (zt_func_map_get((uintptr_t)func, &existing)) {
        return existing;
    }

    if (ZTG(func_count) >= ZTG(func_cap)) {
        uint32_t new_cap = ZTG(func_cap) ? ZTG(func_cap) * 2 : 512;
        zt_func_t *next = (zt_func_t *)realloc(ZTG(funcs), new_cap * sizeof(zt_func_t));
        if (!next) return 0;
        ZTG(funcs) = next;
        ZTG(func_cap) = new_cap;
    }

    uint32_t fid = ZTG(func_count)++;
    zt_func_t *f = &ZTG(funcs)[fid];
    memset(f, 0, sizeof(zt_func_t));
    f->id = fid;
    f->name = zt_format_func_name(func);
    f->is_internal = (func->type == ZEND_INTERNAL_FUNCTION);
    f->sql_kind = zt_classify_sql_func(func);

    if (ZEND_USER_CODE(func->type)) {
        f->file = func->op_array.filename ? strdup(ZSTR_VAL(func->op_array.filename)) : strdup("");
        f->line = func->op_array.line_start;
    } else {
        f->file = strdup("[internal]");
        f->line = 0;
    }

    zt_func_map_put((uintptr_t)func, fid);
    return fid;
}

/* ---- SQL capture ---- */

static void zt_record_sql(zend_execute_data *ex, zt_sql_kind kind, uint64_t dur_ns, uint64_t alloc_bytes) {
    if (ZTG(sql_count) >= ZT_MAX_SQL_EVENTS) {
        ZTG(sql_dropped)++;
        return;
    }

    const char *sql_str = NULL;
    zval rv;
    ZVAL_UNDEF(&rv);

    if (kind == ZT_SQL_PDO_QUERY || kind == ZT_SQL_PDO_EXEC || kind == ZT_SQL_MYSQLI_METHOD) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *arg = ZEND_CALL_ARG(ex, 1);
            if (Z_TYPE_P(arg) == IS_STRING) {
                sql_str = Z_STRVAL_P(arg);
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_FUNC) {
        if (ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *arg = ZEND_CALL_ARG(ex, 2);
            if (Z_TYPE_P(arg) == IS_STRING) {
                sql_str = Z_STRVAL_P(arg);
            }
        }
    } else if (kind == ZT_SQL_STMT_EXEC) {
        if (Z_TYPE(ex->This) == IS_OBJECT) {
            zend_object *obj = Z_OBJ(ex->This);
            zval *prop = zend_read_property(obj->ce, obj, "queryString", sizeof("queryString") - 1, 1, &rv);
            if (prop && Z_TYPE_P(prop) == IS_STRING) {
                sql_str = Z_STRVAL_P(prop);
            }
        }
    }

    if (!sql_str || sql_str[0] == '\0') {
        if (Z_TYPE(rv) != IS_UNDEF) {
            zval_ptr_dtor(&rv);
        }
        return;
    }

    /* Walk to nearest user PHP callsite */
    const char *caller_file = "";
    uint32_t caller_line = 0;
    char *caller_name = NULL;

    zend_execute_data *prev = ex->prev_execute_data;
    while (prev) {
        if (prev->func && ZEND_USER_CODE(prev->func->type)) {
            caller_name = zt_format_func_name(prev->func);
            if (prev->func->op_array.filename) {
                caller_file = ZSTR_VAL(prev->func->op_array.filename);
            }
            if (prev->opline) {
                caller_line = prev->opline->lineno;
            }
            break;
        }
        prev = prev->prev_execute_data;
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

    zt_sql_event_t *ev = &ZTG(sql_events)[ZTG(sql_count)++];
    ev->sql = strdup(sql_str);
    ev->ns = dur_ns;
    ev->alloc = alloc_bytes;
    ev->caller = caller_name ? caller_name : strdup("{main}");
    ev->file = strdup(caller_file);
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
    if (UNEXPECTED(!zt_func_map_get((uintptr_t)execute_data->func, &func_id))) {
        func_id = zt_register_func(execute_data->func);
    }

    zt_stack_t *st = ZTG(current_stack);
    if (UNEXPECTED(!st)) {
        st = zt_find_or_create_stack(EG(current_fiber_context));
        ZTG(current_stack) = st;
        if (!st) return;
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

    ZTG(funcs)[func_id].recursion_depth++;
    ZTG(total_calls)++;
}

static void zendtop_fcall_end(zend_execute_data *execute_data, zval *retval) {
    (void)retval;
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
        f->calls++;
        f->self_ns += self_ns;
        f->self_alloc += self_alloc;
        if (f->recursion_depth == 0) {
            f->incl_ns += elapsed;
            f->incl_alloc += incl_alloc;
        }

        zt_node_t *node = &ZTG(nodes)[frame->node_id];
        node->calls++;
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
            zt_record_sql(execute_data, f->sql_kind, elapsed, incl_alloc);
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

    zt_register_func(func);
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
            free(ZTG(stacks)[i].frames);
            ZTG(stacks)[i].frames = NULL;
            ZTG(stacks)[i].depth = 0;
            ZTG(stacks)[i].capacity = 0;
            ZTG(stacks)[i].fiber = (zend_fiber_context *)(uintptr_t)1;
            break;
        }
    }
}

/* ---- JSON serializer ---- */

static void zt_json_write_escaped(FILE *fp, const char *s) {
    fputc('"', fp);
    if (s) {
        for (const unsigned char *p = (const unsigned char *)s; *p; p++) {
            switch (*p) {
                case '"':  fputs("\\\"", fp); break;
                case '\\': fputs("\\\\", fp); break;
                case '\b': fputs("\\b", fp); break;
                case '\f': fputs("\\f", fp); break;
                case '\n': fputs("\\n", fp); break;
                case '\r': fputs("\\r", fp); break;
                case '\t': fputs("\\t", fp); break;
                default:
                    if (*p < 0x20) {
                        fprintf(fp, "\\u%04x", *p);
                    } else {
                        fputc(*p, fp);
                    }
                    break;
            }
        }
    }
    fputc('"', fp);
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
            uint64_t elapsed = (end_ns >= frame->start_ns) ? (end_ns - frame->start_ns) : 0;
            uint64_t self_ns = (elapsed >= frame->child_ns) ? (elapsed - frame->child_ns) : 0;
            if (end_mem > frame->last_mem) {
                frame->self_alloc_acc += (uint64_t)(end_mem - frame->last_mem);
            }
            uint64_t self_alloc = frame->self_alloc_acc;
            uint64_t incl_alloc = self_alloc + frame->child_alloc;

            zt_func_t *f = &ZTG(funcs)[frame->func_id];
            if (f->recursion_depth > 0) f->recursion_depth--;
            f->calls++;
            f->self_ns += self_ns;
            f->self_alloc += self_alloc;
            if (f->recursion_depth == 0) {
                f->incl_ns += elapsed;
                f->incl_alloc += incl_alloc;
            }

            zt_node_t *node = &ZTG(nodes)[frame->node_id];
            node->calls++;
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

    FILE *fp = fopen(ZTG(output_path), "wb");
    if (!fp) {
        return;
    }

    size_t peak_mem = zend_memory_peak_usage(0);
    const char *script_name = SG(request_info).path_translated ? SG(request_info).path_translated : "";
    const char *http_method = SG(request_info).request_method ? SG(request_info).request_method : "";
    const char *http_uri = SG(request_info).request_uri ? SG(request_info).request_uri : "";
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
    fprintf(fp, "},\"funcs\":[");

    for (uint32_t i = 0; i < ZTG(func_count); i++) {
        zt_func_t *f = &ZTG(funcs)[i];
        if (i > 0) fputc(',', fp);
        fprintf(fp, "{\"id\":%u,\"name\":", f->id);
        zt_json_write_escaped(fp, f->name);
        fprintf(fp, ",\"file\":");
        zt_json_write_escaped(fp, f->file);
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
        zt_json_write_escaped(fp, ev->sql);
        fprintf(fp, ",\"ns\":%llu,\"alloc\":%llu,\"caller\":",
            (unsigned long long)ev->ns,
            (unsigned long long)ev->alloc
        );
        zt_json_write_escaped(fp, ev->caller);
        fprintf(fp, ",\"file\":");
        zt_json_write_escaped(fp, ev->file);
        fprintf(fp, ",\"line\":%u}", ev->line);
    }

    fprintf(fp, "]}\n");
    fclose(fp);

    if (ZTG(output_final_path) && ZTG(output_final_path)[0] != '\0') {
        rename(ZTG(output_path), ZTG(output_final_path));
    }
}

static void zt_cleanup_state(void) {
    for (uint32_t i = 0; i < ZTG(func_count); i++) {
        free(ZTG(funcs)[i].name);
        free(ZTG(funcs)[i].file);
    }
    free(ZTG(funcs));
    ZTG(funcs) = NULL;
    ZTG(func_count) = 0;
    ZTG(func_cap) = 0;

    free(ZTG(func_map));
    ZTG(func_map) = NULL;
    ZTG(func_map_cap) = 0;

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
    ZTG(active) = false;
}

/* ---- PHP Module Lifecycle ---- */

PHP_INI_BEGIN()
    STD_PHP_INI_ENTRY("zendtop.output", "", PHP_INI_ALL, OnUpdateString, ini_output, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.output_dir", "", PHP_INI_ALL, OnUpdateString, ini_output_dir, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.trigger", "", PHP_INI_ALL, OnUpdateString, ini_trigger, zend_zendtop_globals, zendtop_globals)
    STD_PHP_INI_ENTRY("zendtop.all_internals", "0", PHP_INI_ALL, OnUpdateBool, ini_all_internals, zend_zendtop_globals, zendtop_globals)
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
    const char *out = getenv("ZENDTOP_OUT");
    if (!out || out[0] == '\0') {
        out = ZTG(ini_output);
    }

    const char *out_dir = NULL;
    if (!out || out[0] == '\0') {
        out_dir = getenv("ZENDTOP_OUT_DIR");
        if (!out_dir || out_dir[0] == '\0') {
            out_dir = ZTG(ini_output_dir);
        }
    }

    const char *trigger = getenv("ZENDTOP_TRIGGER");
    if (!trigger || trigger[0] == '\0') {
        trigger = ZTG(ini_trigger);
    }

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
            size_t buf_len = dlen + 96;
            char *tmp = (char *)malloc(buf_len);
            char *fin = (char *)malloc(buf_len);
            if (!tmp || !fin) {
                free(tmp);
                free(fin);
                ZTG(active) = false;
                return SUCCESS;
            }
            snprintf(tmp, buf_len, "%.*s/.ztp-%ld-%llu.tmp", (int)dlen, out_dir, pid, (unsigned long long)seq);
            snprintf(fin, buf_len, "%.*s/%lld-%ld-%06llu.ztp", (int)dlen, out_dir, ts, pid, (unsigned long long)seq);
            ZTG(output_path) = tmp;
            ZTG(output_final_path) = fin;
        }
        const char *all_int = getenv("ZENDTOP_ALL_INTERNALS");
        if (all_int && strcmp(all_int, "1") == 0) {
            ZTG(observe_all_internals) = true;
        } else {
            ZTG(observe_all_internals) = ZTG(ini_all_internals);
        }
        ZTG(active) = true;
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
