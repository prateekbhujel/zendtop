#ifndef ZENDTOP_ZT_EXPLAIN_H
#define ZENDTOP_ZT_EXPLAIN_H

/*
 * Safe, zero-side-effect automatic SQL EXPLAIN plan collector for
 * SQLite (PDO + SQLite3), MySQL (PDO + mysqli), and PostgreSQL (PDO + ext-pgsql).
 *
 * Security & safety invariants:
 *  - Strict read-only gate: only SELECT / read-only WITH queries; rejects multi-statements,
 *    write CTEs, SELECT INTO, SQL_CALC_FOUND_ROWS, EXPLAIN, unclosed comments/quotes, and
 *    ambiguous backslash-escaped quotes.
 *  - Never executes EXPLAIN ANALYZE (query planner only).
 *  - Never runs mid-request inside open MySQL/PostgreSQL transactions or while unbuffered
 *    cursors / async pgsql queries are active; defers to commit/rollback/buffer/close/flush.
 *  - Invokes native base-class internal methods directly (invisible to userland PDO/mysqli subclasses).
 *  - Isolates exceptions, error_reporting, user_error_handler, observer hooks, sampler, GC,
 *    frame wall time (paused_ns), and frame memory accounting.
 *  - Scrubs SQL literals/PII from MySQL/PostgreSQL EXPLAIN JSON before emitting to profiles.
 *  - Holds zero strong Zend object references (validates EG(objects_store) before every use).
 */

static inline bool zt_explain_obj_is_live(zend_object *obj, uint32_t handle) {
    return obj != NULL
        && handle > 0
        && EG(objects_store).object_buckets != NULL
        && handle < EG(objects_store).top
        && EG(objects_store).object_buckets[handle] == obj
        && IS_OBJ_VALID(obj)
        && !(OBJ_FLAGS(obj) & IS_OBJ_DESTRUCTOR_CALLED);
}

/*
 * Monotonic per-connection identity backed by Zend weak references.
 * When a connection object is destroyed, Zend removes its weakref entry before
 * its pointer or object handle can be reused by a subsequent connection.
 */
static uint32_t zt_explain_conn_id_lookup(zend_object *conn_obj) {
    if (!conn_obj || !ZTG(explain_conn_ids)) {
        return 0;
    }
    zval *zv = zend_hash_index_find(ZTG(explain_conn_ids), zend_object_to_weakref_key(conn_obj));
    if (!zv || Z_TYPE_P(zv) != IS_LONG) {
        return 0;
    }
    return (uint32_t)Z_LVAL_P(zv);
}

static uint32_t zt_explain_conn_id(zend_object *conn_obj) {
    if (!conn_obj) {
        return 0;
    }
    uint32_t existing = zt_explain_conn_id_lookup(conn_obj);
    if (existing != 0) {
        return existing;
    }
    if (!ZTG(explain_conn_ids)) {
        HashTable *ht = (HashTable *)pemalloc(sizeof(HashTable), 1);
        zend_hash_init(ht, 8, NULL, NULL, 1);
        ZTG(explain_conn_ids) = ht;
    }
    uint32_t id = ++ZTG(explain_conn_seq);
    if (id == 0) {
        id = ++ZTG(explain_conn_seq);
    }
    zval zv;
    ZVAL_LONG(&zv, (zend_long)id);
    zend_weakrefs_hash_add(ZTG(explain_conn_ids), conn_obj, &zv);
    return id;
}

static zend_function *zt_explain_find_method(zend_object *obj, const char *base_cls, const char *method, size_t method_len) {
    if (!obj || !obj->ce) {
        return NULL;
    }
    zend_class_entry *ce = obj->ce;
    while (ce && ce->name && strcasecmp(ZSTR_VAL(ce->name), base_cls) != 0) {
        ce = ce->parent;
    }
    if (!ce) {
        return NULL;
    }
    zend_function *fn = zend_hash_str_find_ptr(&ce->function_table, method, method_len);
    if (!fn || fn->type != ZEND_INTERNAL_FUNCTION) {
        return NULL;
    }
    return fn;
}

static zend_function *zt_explain_find_func(const char *name, size_t len) {
    zend_function *fn = zend_hash_str_find_ptr(EG(function_table), name, len);
    if (!fn || fn->type != ZEND_INTERNAL_FUNCTION) {
        return NULL;
    }
    return fn;
}

typedef struct {
    bool prev_curl_guard;
    bool prev_in_explain;
    int prev_error_reporting;
    zval prev_user_error_handler;
    uint64_t start_ns;
    uint64_t start_cpu_ns;
} zt_explain_guard_t;

static void zt_explain_guard_enter(zt_explain_guard_t *g) {
    g->prev_curl_guard = ZTG(reading_curl_info);
    g->prev_in_explain = ZTG(in_explain);
    g->prev_error_reporting = EG(error_reporting);
    ZVAL_COPY_VALUE(&g->prev_user_error_handler, &EG(user_error_handler));
    ZVAL_UNDEF(&EG(user_error_handler));
    EG(error_reporting) = 0;
    ZTG(reading_curl_info) = true;
    ZTG(in_explain) = true;
    g->start_ns = zt_now_ns();
    g->start_cpu_ns = zt_thread_cpu_ns();
}

static void zt_explain_guard_leave(zt_explain_guard_t *g) {
    if (EG(exception)) {
        zend_clear_exception();
    }
    uint64_t end_ns = zt_now_ns();
    uint64_t end_cpu_ns = zt_thread_cpu_ns();
    uint64_t dt = end_ns >= g->start_ns ? (end_ns - g->start_ns) : 0;
    uint64_t cpu_dt = end_cpu_ns >= g->start_cpu_ns ? (end_cpu_ns - g->start_cpu_ns) : 0;
    ZTG(explain_ns) += dt;
    ZTG(explain_cpu_ns) += cpu_dt;

    /* Pause active stacks for dt so EXPLAIN latency never bills to user frames. */
    for (uint32_t s = 0; s < ZTG(stack_count); s++) {
        zt_stack_t *st = &ZTG(stacks)[s];
        if (st->depth > 0 && st->pause_start_ns == 0) {
            st->paused_ns += dt;
        }
    }
    if (ZTG(current_stack) && ZTG(current_stack)->depth > 0) {
        ZTG(current_stack)->frames[ZTG(current_stack)->depth - 1].last_mem = zend_memory_usage(0);
    }

    ZVAL_COPY_VALUE(&EG(user_error_handler), &g->prev_user_error_handler);
    EG(error_reporting) = g->prev_error_reporting;
    ZTG(in_explain) = g->prev_in_explain;
    ZTG(reading_curl_info) = g->prev_curl_guard;
}

/* ---- Statement -> Connection & Bound Param C-heap Tables ---- */

static void zt_explain_param_free(zt_explain_param_t *p) {
    free(p->name);
    free(p->sval);
    memset(p, 0, sizeof(*p));
}

static void zt_explain_params_free(zt_explain_param_t *params, uint32_t count) {
    if (!params) return;
    for (uint32_t i = 0; i < count; i++) {
        zt_explain_param_free(&params[i]);
    }
    free(params);
}

static void zt_explain_param_from_zval(zt_explain_param_t *dst, zval *val) {
    dst->val_type = 0;
    dst->lval = 0;
    dst->dval = 0.0;
    dst->sval = NULL;
    dst->sval_len = 0;
    if (!val) return;
    ZVAL_DEREF(val);
    switch (Z_TYPE_P(val)) {
        case IS_NULL:
            dst->val_type = 0;
            break;
        case IS_TRUE:
            dst->val_type = 1;
            dst->lval = 1;
            break;
        case IS_FALSE:
            dst->val_type = 1;
            dst->lval = 0;
            break;
        case IS_LONG:
            dst->val_type = 2;
            dst->lval = (int64_t)Z_LVAL_P(val);
            break;
        case IS_DOUBLE:
            dst->val_type = 3;
            dst->dval = Z_DVAL_P(val);
            break;
        case IS_STRING: {
            size_t slen = Z_STRLEN_P(val);
            if (slen > ZT_MAX_BIND_STR_LEN) {
                slen = ZT_MAX_BIND_STR_LEN;
            }
            dst->sval = zt_memdup_z(Z_STRVAL_P(val), slen);
            if (dst->sval) {
                dst->val_type = 4;
                dst->sval_len = slen;
            }
            break;
        }
        default:
            dst->val_type = 0;
            break;
    }
}

static void zt_explain_param_to_zval(const zt_explain_param_t *src, zval *zv) {
    switch (src->val_type) {
        case 1:
            ZVAL_BOOL(zv, src->lval != 0);
            break;
        case 2:
            ZVAL_LONG(zv, (zend_long)src->lval);
            break;
        case 3:
            ZVAL_DOUBLE(zv, src->dval);
            break;
        case 4:
            if (src->sval) {
                ZVAL_STRINGL(zv, src->sval, src->sval_len);
            } else {
                ZVAL_EMPTY_STRING(zv);
            }
            break;
        default:
            ZVAL_NULL(zv);
            break;
    }
}

static zt_explain_param_t *zt_explain_clone_params_from_ht(HashTable *ht, uint32_t *out_count) {
    *out_count = 0;
    if (!ht || zend_hash_num_elements(ht) == 0) {
        return NULL;
    }
    uint32_t n = zend_hash_num_elements(ht);
    if (n > ZT_MAX_BIND_PARAMS) {
        return NULL;
    }
    zt_explain_param_t *arr = (zt_explain_param_t *)calloc(n, sizeof(zt_explain_param_t));
    if (!arr) {
        return NULL;
    }
    uint32_t idx = 0;
    zend_ulong num_key;
    zend_string *str_key;
    zval *val;
    ZEND_HASH_FOREACH_KEY_VAL(ht, num_key, str_key, val) {
        if (idx >= n) break;
        zt_explain_param_t *p = &arr[idx++];
        if (str_key) {
            p->is_named = true;
            p->name = zt_memdup_z(ZSTR_VAL(str_key), ZSTR_LEN(str_key));
            p->name_len = p->name ? ZSTR_LEN(str_key) : 0;
            p->index = 0;
        } else {
            p->is_named = false;
            p->index = (int64_t)num_key + 1; /* 0-based execute() array -> 1-based PDO positional */
        }
        p->pdo_type = 2; /* PDO::PARAM_STR */
        zt_explain_param_from_zval(p, val);
        if (p->val_type == 0) p->pdo_type = 0; /* PDO::PARAM_NULL */
        else if (p->val_type == 1) p->pdo_type = 5; /* PDO::PARAM_BOOL */
        else if (p->val_type == 2) p->pdo_type = 1; /* PDO::PARAM_INT */
    } ZEND_HASH_FOREACH_END();
    *out_count = idx;
    return arr;
}

static zt_explain_param_t *zt_explain_clone_params_arr(const zt_explain_param_t *src, uint32_t count) {
    if (!src || count == 0) return NULL;
    zt_explain_param_t *dst = (zt_explain_param_t *)calloc(count, sizeof(zt_explain_param_t));
    if (!dst) return NULL;
    for (uint32_t i = 0; i < count; i++) {
        dst[i] = src[i];
        dst[i].name = src[i].name ? zt_memdup_z(src[i].name, src[i].name_len) : NULL;
        dst[i].sval = src[i].sval ? zt_memdup_z(src[i].sval, src[i].sval_len) : NULL;
    }
    return dst;
}

static void zt_stmt_conn_put(uint32_t stmt_handle, zend_object *conn_obj, uint32_t conn_handle, uint8_t conn_kind) {
    if (stmt_handle == 0 || !zt_explain_obj_is_live(conn_obj, conn_handle)) return;
    uint32_t conn_id = zt_explain_conn_id(conn_obj);
    if (conn_id == 0) return;
    for (uint32_t i = 0; i < ZTG(stmt_conn_count); i++) {
        if (ZTG(stmt_conns)[i].stmt_handle == stmt_handle) {
            ZTG(stmt_conns)[i].conn_obj = conn_obj;
            ZTG(stmt_conns)[i].conn_handle = conn_handle;
            ZTG(stmt_conns)[i].conn_id = conn_id;
            ZTG(stmt_conns)[i].conn_kind = conn_kind;
            return;
        }
    }
    if (ZTG(stmt_conn_count) >= ZT_MAX_STMT_CONNS) {
        /* Evict oldest slot */
        uint32_t slot = ZTG(stmt_conn_cursor) % ZT_MAX_STMT_CONNS;
        ZTG(stmt_conn_cursor)++;
        ZTG(stmt_conns)[slot].stmt_handle = stmt_handle;
        ZTG(stmt_conns)[slot].conn_obj = conn_obj;
        ZTG(stmt_conns)[slot].conn_handle = conn_handle;
        ZTG(stmt_conns)[slot].conn_id = conn_id;
        ZTG(stmt_conns)[slot].conn_kind = conn_kind;
        return;
    }
    if (ZTG(stmt_conn_count) >= ZTG(stmt_conn_cap)) {
        uint32_t ncap = ZTG(stmt_conn_cap) ? ZTG(stmt_conn_cap) * 2 : 32;
        if (ncap > ZT_MAX_STMT_CONNS) ncap = ZT_MAX_STMT_CONNS;
        zt_stmt_conn_entry_t *next = (zt_stmt_conn_entry_t *)realloc(ZTG(stmt_conns), ncap * sizeof(zt_stmt_conn_entry_t));
        if (!next) return;
        ZTG(stmt_conns) = next;
        ZTG(stmt_conn_cap) = ncap;
    }
    zt_stmt_conn_entry_t *e = &ZTG(stmt_conns)[ZTG(stmt_conn_count)++];
    e->stmt_handle = stmt_handle;
    e->conn_obj = conn_obj;
    e->conn_handle = conn_handle;
    e->conn_id = conn_id;
    e->conn_kind = conn_kind;
}

static bool zt_stmt_conn_get(uint32_t stmt_handle, zend_object **out_obj, uint32_t *out_handle, uint8_t *out_kind) {
    if (stmt_handle == 0) return false;
    for (uint32_t i = 0; i < ZTG(stmt_conn_count); i++) {
        if (ZTG(stmt_conns)[i].stmt_handle == stmt_handle) {
            if (!zt_explain_obj_is_live(ZTG(stmt_conns)[i].conn_obj, ZTG(stmt_conns)[i].conn_handle)
                || zt_explain_conn_id_lookup(ZTG(stmt_conns)[i].conn_obj) != ZTG(stmt_conns)[i].conn_id) {
                return false;
            }
            *out_obj = ZTG(stmt_conns)[i].conn_obj;
            *out_handle = ZTG(stmt_conns)[i].conn_handle;
            *out_kind = ZTG(stmt_conns)[i].conn_kind;
            return true;
        }
    }
    return false;
}

static void zt_stmt_conn_del(uint32_t stmt_handle) {
    for (uint32_t i = 0; i < ZTG(stmt_conn_count); i++) {
        if (ZTG(stmt_conns)[i].stmt_handle == stmt_handle) {
            ZTG(stmt_conns)[i] = ZTG(stmt_conns)[ZTG(stmt_conn_count) - 1];
            ZTG(stmt_conn_count)--;
            return;
        }
    }
}

static void zt_stmt_bind_del(uint32_t stmt_handle) {
    for (uint32_t i = 0; i < ZTG(stmt_bind_count); i++) {
        if (ZTG(stmt_binds)[i].stmt_handle == stmt_handle) {
            zt_explain_params_free(ZTG(stmt_binds)[i].params, ZTG(stmt_binds)[i].param_count);
            ZTG(stmt_binds)[i] = ZTG(stmt_binds)[ZTG(stmt_bind_count) - 1];
            ZTG(stmt_bind_count)--;
            return;
        }
    }
}

static zt_stmt_bind_entry_t *zt_stmt_bind_get_or_create(uint32_t stmt_handle) {
    for (uint32_t i = 0; i < ZTG(stmt_bind_count); i++) {
        if (ZTG(stmt_binds)[i].stmt_handle == stmt_handle) {
            return &ZTG(stmt_binds)[i];
        }
    }
    if (ZTG(stmt_bind_count) >= ZT_MAX_BIND_STMTS) {
        uint32_t slot = ZTG(stmt_bind_cursor) % ZT_MAX_BIND_STMTS;
        ZTG(stmt_bind_cursor)++;
        zt_explain_params_free(ZTG(stmt_binds)[slot].params, ZTG(stmt_binds)[slot].param_count);
        memset(&ZTG(stmt_binds)[slot], 0, sizeof(zt_stmt_bind_entry_t));
        ZTG(stmt_binds)[slot].stmt_handle = stmt_handle;
        return &ZTG(stmt_binds)[slot];
    }
    if (ZTG(stmt_bind_count) >= ZTG(stmt_bind_cap)) {
        uint32_t ncap = ZTG(stmt_bind_cap) ? ZTG(stmt_bind_cap) * 2 : 16;
        if (ncap > ZT_MAX_BIND_STMTS) ncap = ZT_MAX_BIND_STMTS;
        zt_stmt_bind_entry_t *next = (zt_stmt_bind_entry_t *)realloc(ZTG(stmt_binds), ncap * sizeof(zt_stmt_bind_entry_t));
        if (!next) return NULL;
        ZTG(stmt_binds) = next;
        ZTG(stmt_bind_cap) = ncap;
    }
    zt_stmt_bind_entry_t *e = &ZTG(stmt_binds)[ZTG(stmt_bind_count)++];
    memset(e, 0, sizeof(*e));
    e->stmt_handle = stmt_handle;
    return e;
}

static zt_stmt_bind_entry_t *zt_stmt_bind_find(uint32_t stmt_handle) {
    for (uint32_t i = 0; i < ZTG(stmt_bind_count); i++) {
        if (ZTG(stmt_binds)[i].stmt_handle == stmt_handle) {
            return &ZTG(stmt_binds)[i];
        }
    }
    return NULL;
}

static void zt_explain_param_fill_placeholder(zt_explain_param_t *p, int64_t pdo_type) {
    if (p->val_type != 0 || pdo_type == 0) {
        return;
    }
    if (pdo_type == 1) { /* PDO::PARAM_INT */
        p->val_type = 2;
        p->lval = 1;
    } else if (pdo_type == 5) { /* PDO::PARAM_BOOL */
        p->val_type = 1;
        p->lval = 1;
    } else {
        p->sval = zt_memdup_z("1", 1);
        if (p->sval) {
            p->val_type = 4;
            p->sval_len = 1;
        }
    }
}

static void zt_stmt_bind_replace_pdo_array(uint32_t stmt_handle, HashTable *ht) {
    if (stmt_handle == 0 || !ht) {
        return;
    }
    uint32_t n = zend_hash_num_elements(ht);
    if (n == 0 || n > ZT_MAX_BIND_PARAMS) {
        zt_stmt_bind_del(stmt_handle);
        return;
    }
    zval *val;
    ZEND_HASH_FOREACH_VAL(ht, val) {
        ZVAL_DEREF(val);
        if (Z_TYPE_P(val) > IS_STRING) {
            /* Non-scalar / object param: clear stale scalar binds so later execute() fails closed. */
            zt_stmt_bind_del(stmt_handle);
            return;
        }
    } ZEND_HASH_FOREACH_END();
    uint32_t count = 0;
    zt_explain_param_t *cloned = zt_explain_clone_params_from_ht(ht, &count);
    if (!cloned || count == 0) {
        zt_stmt_bind_del(stmt_handle);
        return;
    }
    /* PDOStatement::execute($params) binds every non-null array value as PDO::PARAM_STR. */
    for (uint32_t i = 0; i < count; i++) {
        cloned[i].pdo_type = (cloned[i].val_type == 0) ? 0 : 2;
    }
    zt_stmt_bind_entry_t *e = zt_stmt_bind_get_or_create(stmt_handle);
    if (!e) {
        zt_explain_params_free(cloned, count);
        return;
    }
    zt_explain_params_free(e->params, e->param_count);
    e->params = cloned;
    e->param_count = count;
}

static void zt_stmt_bind_record_pdo(uint32_t stmt_handle, zval *key, zval *val, int64_t pdo_type, bool is_bind_param) {
    if (stmt_handle == 0 || !key) return;
    ZVAL_DEREF(key);
    bool is_named = (Z_TYPE_P(key) == IS_STRING);
    int64_t idx_key = (!is_named && Z_TYPE_P(key) == IS_LONG) ? (int64_t)Z_LVAL_P(key) : 0;
    if (!is_named && idx_key <= 0) return;

    zt_stmt_bind_entry_t *e = zt_stmt_bind_get_or_create(stmt_handle);
    if (!e) return;

    for (uint32_t i = 0; i < e->param_count; i++) {
        zt_explain_param_t *p = &e->params[i];
        bool match = is_named
            ? (p->is_named && p->name && p->name_len == Z_STRLEN_P(key) && memcmp(p->name, Z_STRVAL_P(key), p->name_len) == 0)
            : (!p->is_named && p->index == idx_key);
        if (match) {
            free(p->sval);
            p->sval = NULL;
            p->sval_len = 0;
            p->pdo_type = pdo_type;
            p->is_bind_param = is_bind_param;
            zt_explain_param_from_zval(p, val);
            if (is_bind_param) {
                zt_explain_param_fill_placeholder(p, pdo_type);
            }
            return;
        }
    }

    if (e->param_count >= ZT_MAX_BIND_PARAMS) return;
    zt_explain_param_t *next = (zt_explain_param_t *)realloc(e->params, (e->param_count + 1) * sizeof(zt_explain_param_t));
    if (!next) return;
    e->params = next;
    zt_explain_param_t *p = &e->params[e->param_count++];
    memset(p, 0, sizeof(*p));
    p->is_named = is_named;
    p->index = idx_key;
    if (is_named) {
        p->name = zt_memdup_z(Z_STRVAL_P(key), Z_STRLEN_P(key));
        p->name_len = p->name ? Z_STRLEN_P(key) : 0;
    }
    p->pdo_type = pdo_type;
    p->is_bind_param = is_bind_param;
    zt_explain_param_from_zval(p, val);
    if (is_bind_param) {
        zt_explain_param_fill_placeholder(p, pdo_type);
    }
}

static void zt_stmt_bind_record_mysqli(uint32_t stmt_handle, zend_execute_data *ex, uint32_t types_arg, uint32_t first_val_arg) {
    uint32_t nargs = ZEND_CALL_NUM_ARGS(ex);
    if (stmt_handle == 0 || nargs < first_val_arg) return;
    const char *types = NULL;
    size_t types_len = 0;
    if (nargs >= types_arg) {
        zval *tv = ZEND_CALL_ARG(ex, types_arg);
        ZVAL_DEREF(tv);
        if (Z_TYPE_P(tv) == IS_STRING) {
            types = Z_STRVAL_P(tv);
            types_len = Z_STRLEN_P(tv);
        }
    }
    uint32_t count = nargs - first_val_arg + 1;
    if (count > ZT_MAX_BIND_PARAMS) count = ZT_MAX_BIND_PARAMS;
    zt_stmt_bind_entry_t *e = zt_stmt_bind_get_or_create(stmt_handle);
    if (!e) return;
    zt_explain_params_free(e->params, e->param_count);
    e->params = (zt_explain_param_t *)calloc(count, sizeof(zt_explain_param_t));
    e->param_count = 0;
    if (!e->params) return;
    for (uint32_t i = 0; i < count; i++) {
        zt_explain_param_t *p = &e->params[e->param_count++];
        p->is_named = false;
        p->is_bind_param = true;
        p->index = (int64_t)(i + 1);
        zt_explain_param_from_zval(p, ZEND_CALL_ARG(ex, first_val_arg + i));
        /* bind_param binds by reference; if variable is null at bind time, use a typed non-null placeholder. */
        if (p->val_type == 0 && types && i < types_len) {
            char tc = types[i];
            if (tc == 'i') {
                p->val_type = 2;
                p->lval = 1;
            } else if (tc == 'd') {
                p->val_type = 3;
                p->dval = 1.0;
            } else if (tc == 's' || tc == 'b') {
                p->sval = zt_memdup_z("1", 1);
                if (p->sval) {
                    p->val_type = 4;
                    p->sval_len = 1;
                }
            }
        }
    }
}

static void zt_explain_free_plans(void) {
    for (uint32_t i = 0; i < ZTG(sql_plan_count); i++) {
        zt_sql_plan_t *p = &ZTG(sql_plans)[i];
        free(p->json);
        if (p->steps) {
            for (uint32_t j = 0; j < p->step_count; j++) {
                free(p->steps[j].detail);
            }
            free(p->steps);
        }
    }
    free(ZTG(sql_plans));
    ZTG(sql_plans) = NULL;
    ZTG(sql_plan_count) = 0;
    ZTG(sql_plan_cap) = 0;

    free(ZTG(explain_cache));
    ZTG(explain_cache) = NULL;
    ZTG(explain_cache_count) = 0;
    ZTG(explain_cache_cap) = 0;
}

static void zt_explain_free_pending(void) {
    for (uint32_t i = 0; i < ZTG(pending_explain_count); i++) {
        zt_pending_explain_t *pe = &ZTG(pending_explains)[i];
        free(pe->sql);
        zt_explain_params_free(pe->params, pe->param_count);
    }
    free(ZTG(pending_explains));
    ZTG(pending_explains) = NULL;
    ZTG(pending_explain_count) = 0;
    ZTG(pending_explain_cap) = 0;
}

static void zt_explain_free_request_maps(void) {
    free(ZTG(stmt_conns));
    ZTG(stmt_conns) = NULL;
    ZTG(stmt_conn_count) = 0;
    ZTG(stmt_conn_cap) = 0;
    ZTG(stmt_conn_cursor) = 0;

    for (uint32_t i = 0; i < ZTG(stmt_bind_count); i++) {
        zt_explain_params_free(ZTG(stmt_binds)[i].params, ZTG(stmt_binds)[i].param_count);
    }
    free(ZTG(stmt_binds));
    ZTG(stmt_binds) = NULL;
    ZTG(stmt_bind_count) = 0;
    ZTG(stmt_bind_cap) = 0;
    ZTG(stmt_bind_cursor) = 0;

    zt_weak_set_destroy(&ZTG(explain_conn_ids));
    ZTG(explain_conn_seq) = 0;
}

/* ---- Strict Read-Only SQL Gate (fail-closed) ---- */

static bool zt_explain_word_eq(const char *w, size_t len, const char *lit) {
    size_t l = strlen(lit);
    return len == l && strncasecmp(w, lit, l) == 0;
}

static bool zt_explain_is_write_kw(const char *w, size_t len) {
    return zt_explain_word_eq(w, len, "INSERT")
        || zt_explain_word_eq(w, len, "UPDATE")
        || zt_explain_word_eq(w, len, "DELETE")
        || zt_explain_word_eq(w, len, "MERGE")
        || zt_explain_word_eq(w, len, "REPLACE")
        || zt_explain_word_eq(w, len, "CREATE")
        || zt_explain_word_eq(w, len, "DROP")
        || zt_explain_word_eq(w, len, "ALTER")
        || zt_explain_word_eq(w, len, "TRUNCATE")
        || zt_explain_word_eq(w, len, "CALL")
        || zt_explain_word_eq(w, len, "DO")
        || zt_explain_word_eq(w, len, "GRANT")
        || zt_explain_word_eq(w, len, "REVOKE")
        || zt_explain_word_eq(w, len, "LOCK")
        || zt_explain_word_eq(w, len, "COPY")
        || zt_explain_word_eq(w, len, "EXPLAIN")
        || zt_explain_word_eq(w, len, "ATTACH")
        || zt_explain_word_eq(w, len, "DETACH")
        || zt_explain_word_eq(w, len, "VACUUM")
        || zt_explain_word_eq(w, len, "PRAGMA");
}

static inline void zt_strip_utf8_bom(const char **sql, size_t *len) {
    if (sql && *sql && len && *len >= 3
        && (unsigned char)(*sql)[0] == 0xEF
        && (unsigned char)(*sql)[1] == 0xBB
        && (unsigned char)(*sql)[2] == 0xBF) {
        *sql += 3;
        *len -= 3;
    }
}

static bool zt_sql_is_safe_to_explain(const char *sql, size_t len, const char *driver, size_t *out_trim_len) {
    zt_strip_utf8_bom(&sql, &len);
    if (!sql || len < 6 || len > ZT_MAX_EXPLAIN_SQL_LEN) {
        return false;
    }
    bool pgsql = strcmp(driver, "pgsql") == 0;
    bool sqlite = strcmp(driver, "sqlite") == 0;
    bool mysql = strcmp(driver, "mysql") == 0;
    if (!pgsql && !sqlite && !mysql) {
        return false;
    }

    size_t i = 0;
    bool saw_first_word = false;
    bool is_with = false;
    bool saw_semi = false;
    size_t trim_end = len;

    while (i < len) {
        unsigned char c = (unsigned char)sql[i];
        /* Whitespace */
        if (c == ' ' || c == '\t' || c == '\n' || c == '\r' || c == '\f' || c == '\v') {
            i++;
            continue;
        }
        /* Line comments: -- or # (MySQL) */
        if ((c == '-' && i + 1 < len && sql[i + 1] == '-') || (mysql && c == '#')) {
            i += (c == '-') ? 2 : 1;
            while (i < len && sql[i] != '\n' && sql[i] != '\r') {
                i++;
            }
            continue;
        }
        /* Block comments (nested in PostgreSQL, fail-closed on unclosed and MySQL executable comments) */
        if (c == '/' && i + 1 < len && sql[i + 1] == '*') {
            if (mysql && i + 2 < len && sql[i + 2] == '!') {
                return false;
            }
            i += 2;
            size_t depth = 1;
            while (depth > 0 && i < len) {
                if (i + 1 < len && sql[i] == '*' && sql[i + 1] == '/') {
                    depth--;
                    i += 2;
                } else if (pgsql && i + 1 < len && sql[i] == '/' && sql[i + 1] == '*') {
                    depth++;
                    i += 2;
                } else {
                    i++;
                }
            }
            if (depth > 0) {
                return false;
            }
            continue;
        }
        /* Any non-whitespace/non-comment token after ';' means multi-statement -> reject. */
        if (saw_semi) {
            return false;
        }
        if (c == ';') {
            saw_semi = true;
            trim_end = i;
            i++;
            continue;
        }

        /* Quoted strings & identifiers */
        if (c == '\'' || c == '"') {
            if (!saw_first_word) return false;
            char q = (char)c;
            i++;
            bool closed = false;
            while (i < len) {
                if (!sqlite && sql[i] == '\\' && i + 1 < len) {
                    /* Ambiguous backslash escape across SQL modes: fail closed. */
                    if (sql[i + 1] == q) {
                        return false;
                    }
                    i += 2;
                    continue;
                }
                if (sql[i] == q) {
                    i++;
                    if (i < len && sql[i] == q) {
                        i++;
                        continue;
                    }
                    closed = true;
                    break;
                }
                i++;
            }
            if (!closed) return false;
            continue;
        }
        if (c == '`' || (sqlite && c == '[')) {
            if (!saw_first_word) return false;
            char q = (c == '[') ? ']' : '`';
            i++;
            bool closed = false;
            while (i < len) {
                if (sql[i] == q) {
                    i++;
                    if (q == '`' && i < len && sql[i] == '`') {
                        i++;
                        continue;
                    }
                    closed = true;
                    break;
                }
                i++;
            }
            if (!closed) return false;
            continue;
        }
        /* PostgreSQL dollar-quoted string $tag$...$tag$ (not positional $1) */
        if (pgsql && c == '$') {
            if (!saw_first_word) return false;
            size_t j = i + 1;
            if (j < len && (sql[j] == '$' || ((unsigned char)sql[j] >= 'A' && (unsigned char)sql[j] <= 'Z')
                || ((unsigned char)sql[j] >= 'a' && (unsigned char)sql[j] <= 'z') || sql[j] == '_')) {
                while (j < len && sql[j] != '$' && zt_is_ident_char((unsigned char)sql[j])) {
                    j++;
                }
                if (j < len && sql[j] == '$') {
                    size_t tag_len = (j - i) + 1;
                    const char *tag = sql + i;
                    i = j + 1;
                    bool closed = false;
                    while (i + tag_len <= len) {
                        if (memcmp(sql + i, tag, tag_len) == 0) {
                            i += tag_len;
                            closed = true;
                            break;
                        }
                        i++;
                    }
                    if (!closed) return false;
                    continue;
                }
            }
            i++;
            continue;
        }

        /* Identifier / keyword token */
        if ((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || c == '_') {
            size_t start = i;
            i++;
            while (i < len && zt_is_ident_char((unsigned char)sql[i])) {
                i++;
            }
            size_t wlen = i - start;
            const char *w = sql + start;
            if (!saw_first_word) {
                saw_first_word = true;
                if (zt_explain_word_eq(w, wlen, "SELECT")) {
                    is_with = false;
                } else if (zt_explain_word_eq(w, wlen, "WITH")) {
                    is_with = true;
                } else {
                    return false;
                }
                continue;
            }
            /* Reject SELECT ... INTO and SQL_CALC_FOUND_ROWS */
            if (zt_explain_word_eq(w, wlen, "INTO")
                || zt_explain_word_eq(w, wlen, "SQL_CALC_FOUND_ROWS")) {
                return false;
            }
            /* Reject write CTEs and modifying keywords inside WITH */
            if (is_with && zt_explain_is_write_kw(w, wlen)) {
                return false;
            }
            continue;
        }

        if (!saw_first_word) {
            return false;
        }
        i++;
    }

    if (!saw_first_word) {
        return false;
    }
    while (trim_end > 0 && (sql[trim_end - 1] == ' ' || sql[trim_end - 1] == '\t'
        || sql[trim_end - 1] == '\n' || sql[trim_end - 1] == '\r')) {
        trim_end--;
    }
    if (trim_end < 6) {
        return false;
    }
    *out_trim_len = trim_end;
    return true;
}

/* ---- PII / Literal Scrubber for MySQL & PostgreSQL EXPLAIN FORMAT=JSON ---- */

typedef struct {
    char *buf;
    size_t len;
    size_t cap;
    bool overflow;
} zt_sbuf_t;

static void zt_sbuf_append(zt_sbuf_t *sb, const char *data, size_t n) {
    if (sb->overflow || n == 0) return;
    if (sb->len + n > ZT_MAX_EXPLAIN_JSON_LEN) {
        sb->overflow = true;
        return;
    }
    if (sb->len + n + 1 > sb->cap) {
        size_t ncap = sb->cap ? sb->cap * 2 : 1024;
        while (ncap < sb->len + n + 1) ncap *= 2;
        if (ncap > ZT_MAX_EXPLAIN_JSON_LEN + 1) ncap = ZT_MAX_EXPLAIN_JSON_LEN + 1;
        char *next = (char *)realloc(sb->buf, ncap);
        if (!next) {
            sb->overflow = true;
            return;
        }
        sb->buf = next;
        sb->cap = ncap;
    }
    memcpy(sb->buf + sb->len, data, n);
    sb->len += n;
    sb->buf[sb->len] = '\0';
}

static void zt_sbuf_append_json_str(zt_sbuf_t *sb, const char *s, size_t len) {
    zt_sbuf_append(sb, "\"", 1);
    for (size_t i = 0; i < len && !sb->overflow; i++) {
        unsigned char c = (unsigned char)s[i];
        switch (c) {
            case '"':  zt_sbuf_append(sb, "\\\"", 2); break;
            case '\\': zt_sbuf_append(sb, "\\\\", 2); break;
            case '\b': zt_sbuf_append(sb, "\\b", 2); break;
            case '\f': zt_sbuf_append(sb, "\\f", 2); break;
            case '\n': zt_sbuf_append(sb, "\\n", 2); break;
            case '\r': zt_sbuf_append(sb, "\\r", 2); break;
            case '\t': zt_sbuf_append(sb, "\\t", 2); break;
            default:
                if (c < 0x20) {
                    char esc[7];
                    snprintf(esc, sizeof(esc), "\\u%04x", c);
                    zt_sbuf_append(sb, esc, 6);
                } else {
                    char ch = (char)c;
                    zt_sbuf_append(sb, &ch, 1);
                }
                break;
        }
    }
    zt_sbuf_append(sb, "\"", 1);
}

static bool zt_explain_key_is_sensitive(const char *k, size_t len) {
    return zt_explain_word_eq(k, len, "attached_condition")
        || zt_explain_word_eq(k, len, "Filter")
        || zt_explain_word_eq(k, len, "Index Cond")
        || zt_explain_word_eq(k, len, "Recheck Cond")
        || zt_explain_word_eq(k, len, "Hash Cond")
        || zt_explain_word_eq(k, len, "Merge Cond")
        || zt_explain_word_eq(k, len, "Join Filter")
        || zt_explain_word_eq(k, len, "One-Time Filter")
        || zt_explain_word_eq(k, len, "Output")
        || zt_explain_word_eq(k, len, "message")
        || zt_explain_word_eq(k, len, "Sort Key")
        || zt_explain_word_eq(k, len, "Group Key")
        || zt_explain_word_eq(k, len, "Presorted Key");
}

static char *zt_explain_unescape_json_str(const char *raw, size_t len, size_t *out_len) {
    char *dst = (char *)malloc(len + 1);
    if (!dst) {
        *out_len = 0;
        return NULL;
    }
    size_t i = 0, o = 0;
    while (i < len) {
        if (raw[i] == '\\' && i + 1 < len) {
            char next = raw[i + 1];
            switch (next) {
                case '"':  dst[o++] = '"'; i += 2; continue;
                case '\\': dst[o++] = '\\'; i += 2; continue;
                case '/':  dst[o++] = '/'; i += 2; continue;
                case 'n':  dst[o++] = '\n'; i += 2; continue;
                case 'r':  dst[o++] = '\r'; i += 2; continue;
                case 't':  dst[o++] = '\t'; i += 2; continue;
                case 'b':  dst[o++] = '\b'; i += 2; continue;
                case 'f':  dst[o++] = '\f'; i += 2; continue;
                default: break;
            }
        }
        dst[o++] = raw[i++];
    }
    dst[o] = '\0';
    *out_len = o;
    return dst;
}

static char *zt_sanitize_explain_json(const char *src, size_t len, const char *driver, size_t *out_len) {
    *out_len = 0;
    if (!src || len < 2 || len > ZT_MAX_EXPLAIN_JSON_LEN * 2) {
        return NULL;
    }
    zt_sbuf_t sb;
    memset(&sb, 0, sizeof(sb));

    bool redact_value = false;
    int array_redact_depth = 0;
    size_t i = 0;

    while (i < len && !sb.overflow) {
        char c = src[i];
        if (c == '"') {
            size_t str_start = i + 1;
            size_t j = str_start;
            while (j < len) {
                if (src[j] == '\\' && j + 1 < len) {
                    j += 2;
                    continue;
                }
                if (src[j] == '"') {
                    break;
                }
                j++;
            }
            if (j >= len) {
                free(sb.buf);
                return NULL;
            }
            size_t inner_len = j - str_start;
            size_t after = j + 1;
            size_t peek = after;
            while (peek < len && (src[peek] == ' ' || src[peek] == '\t' || src[peek] == '\n' || src[peek] == '\r')) {
                peek++;
            }
            bool is_key = (peek < len && src[peek] == ':');
            if (is_key) {
                redact_value = zt_explain_key_is_sensitive(src + str_start, inner_len);
                zt_sbuf_append(&sb, src + i, after - i);
            } else if (redact_value || array_redact_depth > 0) {
                size_t unesc_len = 0;
                char *unesc = zt_explain_unescape_json_str(src + str_start, inner_len, &unesc_len);
                if (unesc) {
                    size_t red_len = 0;
                    char *red = zt_redact_sql(unesc, unesc_len, driver, &red_len);
                    free(unesc);
                    if (red) {
                        zt_sbuf_append_json_str(&sb, red, red_len);
                        free(red);
                    } else {
                        zt_sbuf_append(&sb, "\"?\"", 3);
                    }
                } else {
                    zt_sbuf_append(&sb, "\"?\"", 3);
                }
                if (array_redact_depth == 0) {
                    redact_value = false;
                }
            } else {
                zt_sbuf_append(&sb, src + i, after - i);
            }
            i = after;
            continue;
        }
        if (c == '[') {
            if (redact_value && array_redact_depth == 0) {
                array_redact_depth = 1;
                redact_value = false;
            } else if (array_redact_depth > 0) {
                array_redact_depth++;
            }
        } else if (c == ']') {
            if (array_redact_depth > 0) {
                array_redact_depth--;
            }
        } else if (c == '{' || c == '}' || c == ',') {
            if (array_redact_depth == 0 && c != ':') {
                redact_value = false;
            }
        }
        /* Compact unnecessary whitespace outside JSON strings to keep .ztp lean */
        if (c == ' ' || c == '\t' || c == '\n' || c == '\r') {
            i++;
            continue;
        }
        zt_sbuf_append(&sb, &c, 1);
        i++;
    }

    if (sb.overflow || !sb.buf || sb.len == 0) {
        free(sb.buf);
        return NULL;
    }
    *out_len = sb.len;
    return sb.buf;
}

/* ---- Plan Store & Deduplication ---- */

#define ZT_SQL_PAT_LIKE 1U
#define ZT_SQL_PAT_GLOB 2U

static uint8_t zt_sql_pattern_flags(const char *sql, size_t len, const char *driver) {
    bool pgsql = strcmp(driver, "pgsql") == 0;
    bool sqlite = strcmp(driver, "sqlite") == 0;
    bool mysql = strcmp(driver, "mysql") == 0;
    uint8_t flags = 0;
    size_t i = 0;

    while (i < len) {
        unsigned char c = (unsigned char)sql[i];
        if ((c == '-' && i + 1 < len && sql[i + 1] == '-') || (mysql && c == '#')) {
            i += (c == '-') ? 2 : 1;
            while (i < len && sql[i] != '\n' && sql[i] != '\r') i++;
            continue;
        }
        if (c == '/' && i + 1 < len && sql[i + 1] == '*') {
            i += 2;
            size_t depth = 1;
            while (depth > 0 && i < len) {
                if (i + 1 < len && sql[i] == '*' && sql[i + 1] == '/') {
                    depth--;
                    i += 2;
                } else if (pgsql && i + 1 < len && sql[i] == '/' && sql[i + 1] == '*') {
                    depth++;
                    i += 2;
                } else {
                    i++;
                }
            }
            continue;
        }
        if (c == '\'' || c == '"') {
            char q = (char)c;
            i++;
            while (i < len) {
                if (!sqlite && sql[i] == '\\' && i + 1 < len) {
                    i += 2;
                    continue;
                }
                if (sql[i] == q) {
                    i++;
                    if (i < len && sql[i] == q) {
                        i++;
                        continue;
                    }
                    break;
                }
                i++;
            }
            continue;
        }
        if (c == '`' || (sqlite && c == '[')) {
            char q = (c == '[') ? ']' : '`';
            i++;
            while (i < len) {
                if (sql[i] == q) {
                    i++;
                    if (q == '`' && i < len && sql[i] == '`') {
                        i++;
                        continue;
                    }
                    break;
                }
                i++;
            }
            continue;
        }
        if ((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || c == '_') {
            size_t start = i;
            i++;
            while (i < len && zt_is_ident_char((unsigned char)sql[i])) i++;
            size_t wlen = i - start;
            const char *w = sql + start;
            if (zt_explain_word_eq(w, wlen, "LIKE")
                || zt_explain_word_eq(w, wlen, "ILIKE")
                || zt_explain_word_eq(w, wlen, "SIMILAR")
                || zt_explain_word_eq(w, wlen, "REGEXP")
                || zt_explain_word_eq(w, wlen, "RLIKE")
            ) {
                flags |= ZT_SQL_PAT_LIKE;
            } else if (zt_explain_word_eq(w, wlen, "GLOB")) {
                flags |= ZT_SQL_PAT_GLOB;
            }
            continue;
        }
        i++;
    }
    return flags;
}

static char zt_explain_str_pattern_tag(const char *s, size_t len, uint8_t pat_flags) {
    if (!pat_flags) {
        return 'S';
    }
    if (len == 0) {
        return 'E';
    }
    unsigned char c0 = (unsigned char)s[0];
    bool has_like = (pat_flags & ZT_SQL_PAT_LIKE) != 0;
    bool has_glob = (pat_flags & ZT_SQL_PAT_GLOB) != 0;
    if ((has_like && (c0 == '%' || c0 == '_'))
        || (has_glob && (c0 == '*' || c0 == '?' || c0 == '['))
        || c0 == 0xff
    ) {
        return 'W';
    }
    for (size_t i = 1; i < len; i++) {
        unsigned char c = (unsigned char)s[i];
        if ((has_like && (c == '%' || c == '_'))
            || (has_glob && (c == '*' || c == '?' || c == '['))
        ) {
            return 'P';
        }
    }
    return 'S';
}

/* Classify inline string literals when a query uses LIKE/GLOB/etc., so
 * `LIKE 'sku-1%'` and `LIKE '%-1'` never share a cached plan. */
static uint64_t zt_explain_hash_literal_patterns(
    uint64_t h,
    const char *sql,
    size_t len,
    const char *driver,
    uint8_t pat_flags
) {
    if (!pat_flags) {
        return h;
    }
    bool pgsql = strcmp(driver, "pgsql") == 0;
    bool sqlite = strcmp(driver, "sqlite") == 0;
    bool mysql = strcmp(driver, "mysql") == 0;
    bool has_like = (pat_flags & ZT_SQL_PAT_LIKE) != 0;
    bool has_glob = (pat_flags & ZT_SQL_PAT_GLOB) != 0;

    h = zt_fnv1a_bytes(h, "\x02", 1);
    size_t i = 0;
    while (i < len) {
        unsigned char c = (unsigned char)sql[i];
        if ((c == '-' && i + 1 < len && sql[i + 1] == '-') || (mysql && c == '#')) {
            i += (c == '-') ? 2 : 1;
            while (i < len && sql[i] != '\n' && sql[i] != '\r') i++;
            continue;
        }
        if (c == '/' && i + 1 < len && sql[i + 1] == '*') {
            i += 2;
            size_t depth = 1;
            while (depth > 0 && i < len) {
                if (i + 1 < len && sql[i] == '*' && sql[i + 1] == '/') {
                    depth--;
                    i += 2;
                } else if (pgsql && i + 1 < len && sql[i] == '/' && sql[i + 1] == '*') {
                    depth++;
                    i += 2;
                } else {
                    i++;
                }
            }
            continue;
        }
        if (c == '\'' || (mysql && c == '"')) {
            char q = (char)c;
            i++;
            bool empty = true;
            bool leading_wild = false;
            bool any_wild = false;
            while (i < len) {
                unsigned char ch;
                if (!sqlite && sql[i] == '\\' && i + 1 < len) {
                    ch = (unsigned char)sql[i + 1];
                    i += 2;
                } else if (sql[i] == q) {
                    i++;
                    if (i < len && sql[i] == q) {
                        ch = (unsigned char)q;
                        i++;
                    } else {
                        break;
                    }
                } else {
                    ch = (unsigned char)sql[i++];
                }
                bool is_wild = (has_like && (ch == '%' || ch == '_'))
                    || (has_glob && (ch == '*' || ch == '?' || ch == '['));
                if (empty) {
                    empty = false;
                    if (is_wild || ch == 0xff) leading_wild = true;
                } else if (is_wild) {
                    any_wild = true;
                }
            }
            char tag = empty ? 'E' : (leading_wild ? 'W' : (any_wild ? 'P' : 'S'));
            h = zt_fnv1a_bytes(h, &tag, 1);
            continue;
        }
        if (c == '"' || c == '`' || (sqlite && c == '[')) {
            char q = (c == '[') ? ']' : (char)c;
            i++;
            while (i < len) {
                if (sql[i] == q) {
                    i++;
                    if (q != ']' && i < len && sql[i] == q) {
                        i++;
                        continue;
                    }
                    break;
                }
                i++;
            }
            continue;
        }
        i++;
    }
    return h;
}

static uint64_t zt_explain_hash_params(
    uint64_t h,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count,
    uint8_t pat_flags
) {
    if (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY) {
        HashTable *ht = Z_ARRVAL_P(direct_params);
        uint32_t n = zend_hash_num_elements(ht);
        h = zt_fnv1a_bytes(h, "\x01", 1);
        h = zt_fnv1a_bytes(h, (const char *)&n, sizeof(n));
        zend_ulong num_key;
        zend_string *str_key;
        zval *val;
        ZEND_HASH_FOREACH_KEY_VAL(ht, num_key, str_key, val) {
            if (str_key) {
                const char *kn = ZSTR_VAL(str_key);
                size_t kl = ZSTR_LEN(str_key);
                if (kl > 0 && kn[0] == ':') { kn++; kl--; }
                h = zt_fnv1a_bytes(h, "K", 1);
                h = zt_fnv1a_bytes(h, kn, kl);
            } else {
                uint64_t idx = (uint64_t)num_key;
                h = zt_fnv1a_bytes(h, "I", 1);
                h = zt_fnv1a_bytes(h, (const char *)&idx, sizeof(idx));
            }
            ZVAL_DEREF(val);
            char tag = 'N';
            switch (Z_TYPE_P(val)) {
                case IS_NULL:   tag = 'N'; break;
                case IS_TRUE:   tag = 'T'; break;
                case IS_FALSE:  tag = 'F'; break;
                case IS_LONG:
                case IS_DOUBLE: tag = '#'; break;
                case IS_STRING: tag = zt_explain_str_pattern_tag(Z_STRVAL_P(val), Z_STRLEN_P(val), pat_flags); break;
                default:        tag = '?'; break;
            }
            h = zt_fnv1a_bytes(h, &tag, 1);
        } ZEND_HASH_FOREACH_END();
    } else if (saved_params && saved_param_count > 0) {
        h = zt_fnv1a_bytes(h, "\x01", 1);
        h = zt_fnv1a_bytes(h, (const char *)&saved_param_count, sizeof(saved_param_count));
        for (uint32_t i = 0; i < saved_param_count; i++) {
            const zt_explain_param_t *p = &saved_params[i];
            if (p->is_named && p->name) {
                const char *kn = p->name;
                size_t kl = p->name_len;
                if (kl > 0 && kn[0] == ':') { kn++; kl--; }
                h = zt_fnv1a_bytes(h, "K", 1);
                h = zt_fnv1a_bytes(h, kn, kl);
            } else {
                uint64_t idx = p->index > 0 ? (uint64_t)(p->index - 1) : 0;
                h = zt_fnv1a_bytes(h, "I", 1);
                h = zt_fnv1a_bytes(h, (const char *)&idx, sizeof(idx));
            }
            char tag = 'N';
            switch (p->val_type) {
                case 0: tag = 'N'; break;
                case 1: tag = p->lval ? 'T' : 'F'; break;
                case 2:
                case 3: tag = '#'; break;
                case 4: tag = zt_explain_str_pattern_tag(p->sval ? p->sval : "", p->sval_len, pat_flags); break;
                default: tag = 'N'; break;
            }
            h = zt_fnv1a_bytes(h, &tag, 1);
        }
    }
    return h;
}

static uint64_t zt_explain_shape_hash(
    uint32_t conn_id,
    const char *driver,
    const char *sql,
    size_t len,
    uint8_t pat_flags,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count
) {
    size_t red_len = 0;
    /* Preserve double-quoted identifiers on SQLite as well as PostgreSQL so two
     * queries against different quoted tables/columns never share a cached plan. */
    bool preserve_double_quotes = (strcmp(driver, "pgsql") == 0 || strcmp(driver, "sqlite") == 0);
    char *red = zt_redact_sql_ex(sql, len, driver, preserve_double_quotes, &red_len);
    uint64_t h = 14695981039346656037ULL;
    h = zt_fnv1a_bytes(h, (const char *)&conn_id, sizeof(conn_id));
    h = zt_fnv1a_bytes(h, "\0", 1);
    h = zt_fnv1a_bytes(h, driver, strlen(driver));
    h = zt_fnv1a_bytes(h, "\0", 1);
    if (red) {
        /* Collapse whitespace runs so formatting differences hash together */
        bool prev_ws = true;
        for (size_t i = 0; i < red_len; i++) {
            unsigned char c = (unsigned char)red[i];
            if (c == ' ' || c == '\t' || c == '\n' || c == '\r') {
                if (!prev_ws) {
                    char sp = ' ';
                    h = zt_fnv1a_bytes(h, &sp, 1);
                    prev_ws = true;
                }
            } else {
                char lc = (c >= 'A' && c <= 'Z') ? (char)(c + 32) : (char)c;
                h = zt_fnv1a_bytes(h, &lc, 1);
                prev_ws = false;
            }
        }
        free(red);
    } else {
        h = zt_fnv1a_bytes(h, sql, len);
    }
    h = zt_explain_hash_literal_patterns(h, sql, len, driver, pat_flags);
    h = zt_explain_hash_params(h, direct_params, saved_params, saved_param_count, pat_flags);
    return h ? h : 1ULL;
}

typedef struct {
    uint64_t exact;
    uint64_t disc;
    uint64_t tmpl;
} zt_explain_key_t;

static uint64_t zt_explain_hash_sql_literals(
    uint64_t h,
    const char *sql,
    size_t len,
    const char *driver,
    bool include_strings,
    bool include_numbers
) {
    bool pgsql = strcmp(driver, "pgsql") == 0;
    bool sqlite = strcmp(driver, "sqlite") == 0;
    bool mysql = strcmp(driver, "mysql") == 0;
    size_t i = 0;

    while (i < len) {
        unsigned char c = (unsigned char)sql[i];
        if ((c == '-' && i + 1 < len && sql[i + 1] == '-') || (mysql && c == '#')) {
            i += (c == '-') ? 2 : 1;
            while (i < len && sql[i] != '\n' && sql[i] != '\r') i++;
            continue;
        }
        if (c == '/' && i + 1 < len && sql[i + 1] == '*') {
            i += 2;
            size_t depth = 1;
            while (depth > 0 && i < len) {
                if (i + 1 < len && sql[i] == '*' && sql[i + 1] == '/') {
                    depth--;
                    i += 2;
                } else if (pgsql && i + 1 < len && sql[i] == '/' && sql[i + 1] == '*') {
                    depth++;
                    i += 2;
                } else {
                    i++;
                }
            }
            continue;
        }
        if (c == '\'' || (mysql && c == '"')) {
            char q = (char)c;
            size_t start = i + 1;
            i++;
            while (i < len) {
                if (!sqlite && sql[i] == '\\' && i + 1 < len) {
                    i += 2;
                    continue;
                }
                if (sql[i] == q) {
                    i++;
                    if (i < len && sql[i] == q) {
                        i++;
                        continue;
                    }
                    break;
                }
                i++;
            }
            if (include_strings) {
                size_t raw_len = (i > start) ? (i - start - 1) : 0;
                if (raw_len > ZT_MAX_BIND_STR_LEN) raw_len = ZT_MAX_BIND_STR_LEN;
                uint32_t l32 = (uint32_t)raw_len;
                h = zt_fnv1a_bytes(h, "\x11", 1);
                h = zt_fnv1a_bytes(h, (const char *)&l32, sizeof(l32));
                if (raw_len > 0) {
                    h = zt_fnv1a_bytes(h, sql + start, raw_len);
                }
            }
            continue;
        }
        if (c == '"' || c == '`' || (sqlite && c == '[')) {
            char q = (c == '[') ? ']' : (char)c;
            i++;
            while (i < len) {
                if (sql[i] == q) {
                    i++;
                    if (q != ']' && i < len && sql[i] == q) {
                        i++;
                        continue;
                    }
                    break;
                }
                i++;
            }
            continue;
        }
        if (pgsql && c == '$') {
            size_t j = i + 1;
            if (j < len && (sql[j] == '$' || ((unsigned char)sql[j] >= 'A' && (unsigned char)sql[j] <= 'Z')
                || ((unsigned char)sql[j] >= 'a' && (unsigned char)sql[j] <= 'z') || sql[j] == '_')) {
                while (j < len && sql[j] != '$' && zt_is_ident_char((unsigned char)sql[j])) j++;
                if (j < len && sql[j] == '$') {
                    size_t tag_len = (j - i) + 1;
                    const char *tag = sql + i;
                    size_t body_start = j + 1;
                    i = body_start;
                    while (i + tag_len <= len) {
                        if (memcmp(sql + i, tag, tag_len) == 0) {
                            if (include_strings) {
                                size_t raw_len = i - body_start;
                                if (raw_len > ZT_MAX_BIND_STR_LEN) raw_len = ZT_MAX_BIND_STR_LEN;
                                uint32_t l32 = (uint32_t)raw_len;
                                h = zt_fnv1a_bytes(h, "\x11", 1);
                                h = zt_fnv1a_bytes(h, (const char *)&l32, sizeof(l32));
                                if (raw_len > 0) {
                                    h = zt_fnv1a_bytes(h, sql + body_start, raw_len);
                                }
                            }
                            i += tag_len;
                            break;
                        }
                        i++;
                    }
                    continue;
                }
            }
            i++;
            continue;
        }
        if ((c >= '0' && c <= '9')
            && (i == 0 || (!zt_is_ident_char((unsigned char)sql[i - 1]) && sql[i - 1] != '$'))) {
            size_t start = i;
            if (c == '0' && i + 1 < len && (sql[i + 1] == 'x' || sql[i + 1] == 'X')) {
                i += 2;
                while (i < len && ((sql[i] >= '0' && sql[i] <= '9') || (sql[i] >= 'a' && sql[i] <= 'f') || (sql[i] >= 'A' && sql[i] <= 'F'))) i++;
            } else {
                while (i < len && sql[i] >= '0' && sql[i] <= '9') i++;
                if (i < len && sql[i] == '.') {
                    i++;
                    while (i < len && sql[i] >= '0' && sql[i] <= '9') i++;
                }
                if (i < len && (sql[i] == 'e' || sql[i] == 'E')) {
                    size_t epos = i + 1;
                    if (epos < len && (sql[epos] == '+' || sql[epos] == '-')) epos++;
                    if (epos < len && sql[epos] >= '0' && sql[epos] <= '9') {
                        i = epos + 1;
                        while (i < len && sql[i] >= '0' && sql[i] <= '9') i++;
                    }
                }
            }
            if (include_numbers) {
                size_t nlen = i - start;
                if (nlen > 64) nlen = 64;
                uint32_t l32 = (uint32_t)nlen;
                h = zt_fnv1a_bytes(h, "\x12", 1);
                h = zt_fnv1a_bytes(h, (const char *)&l32, sizeof(l32));
                h = zt_fnv1a_bytes(h, sql + start, nlen);
            }
            continue;
        }
        i++;
    }
    return h;
}

static uint64_t zt_explain_hash_param_values(
    uint64_t h,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count,
    bool include_discrete,
    bool include_numeric
) {
    if (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY) {
        HashTable *ht = Z_ARRVAL_P(direct_params);
        zval *val;
        ZEND_HASH_FOREACH_VAL(ht, val) {
            ZVAL_DEREF(val);
            switch (Z_TYPE_P(val)) {
                case IS_NULL:
                    if (include_discrete) h = zt_fnv1a_bytes(h, "\x13N", 2);
                    break;
                case IS_TRUE:
                    if (include_discrete) h = zt_fnv1a_bytes(h, "\x13T", 2);
                    break;
                case IS_FALSE:
                    if (include_discrete) h = zt_fnv1a_bytes(h, "\x13" "F", 2);
                    break;
                case IS_STRING:
                    if (include_discrete) {
                        size_t slen = Z_STRLEN_P(val);
                        if (slen > ZT_MAX_BIND_STR_LEN) slen = ZT_MAX_BIND_STR_LEN;
                        uint32_t l32 = (uint32_t)slen;
                        h = zt_fnv1a_bytes(h, "\x13S", 2);
                        h = zt_fnv1a_bytes(h, (const char *)&l32, sizeof(l32));
                        if (slen > 0) h = zt_fnv1a_bytes(h, Z_STRVAL_P(val), slen);
                    }
                    break;
                case IS_LONG:
                    if (include_numeric) {
                        int64_t lv = (int64_t)Z_LVAL_P(val);
                        h = zt_fnv1a_bytes(h, "\x14L", 2);
                        h = zt_fnv1a_bytes(h, (const char *)&lv, sizeof(lv));
                    }
                    break;
                case IS_DOUBLE:
                    if (include_numeric) {
                        double dv = Z_DVAL_P(val);
                        if (dv == 0.0) dv = 0.0;
                        h = zt_fnv1a_bytes(h, "\x14" "D", 2);
                        h = zt_fnv1a_bytes(h, (const char *)&dv, sizeof(dv));
                    }
                    break;
                default:
                    break;
            }
        } ZEND_HASH_FOREACH_END();
    } else if (saved_params && saved_param_count > 0) {
        for (uint32_t i = 0; i < saved_param_count; i++) {
            const zt_explain_param_t *p = &saved_params[i];
            switch (p->val_type) {
                case 0:
                    if (include_discrete) h = zt_fnv1a_bytes(h, "\x13N", 2);
                    break;
                case 1:
                    if (include_discrete) h = zt_fnv1a_bytes(h, p->lval ? "\x13" "T" : "\x13" "F", 2);
                    break;
                case 4:
                    if (include_discrete) {
                        size_t slen = p->sval ? p->sval_len : 0;
                        if (slen > ZT_MAX_BIND_STR_LEN) slen = ZT_MAX_BIND_STR_LEN;
                        uint32_t l32 = (uint32_t)slen;
                        h = zt_fnv1a_bytes(h, "\x13S", 2);
                        h = zt_fnv1a_bytes(h, (const char *)&l32, sizeof(l32));
                        if (slen > 0) h = zt_fnv1a_bytes(h, p->sval, slen);
                    }
                    break;
                case 2:
                    if (include_numeric) {
                        int64_t lv = p->lval;
                        h = zt_fnv1a_bytes(h, "\x14L", 2);
                        h = zt_fnv1a_bytes(h, (const char *)&lv, sizeof(lv));
                    }
                    break;
                case 3:
                    if (include_numeric) {
                        double dv = p->dval;
                        if (dv == 0.0) dv = 0.0;
                        h = zt_fnv1a_bytes(h, "\x14" "D", 2);
                        h = zt_fnv1a_bytes(h, (const char *)&dv, sizeof(dv));
                    }
                    break;
                default:
                    break;
            }
        }
    }
    return h;
}

static zt_explain_key_t zt_explain_build_key(
    uint32_t conn_id,
    const char *driver,
    const char *sql,
    size_t len,
    uint8_t pat_flags,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count
) {
    zt_explain_key_t k;
    k.tmpl = zt_explain_shape_hash(
        conn_id, driver, sql, len, pat_flags,
        direct_params, saved_params, saved_param_count
    );
    uint64_t dh = zt_explain_hash_sql_literals(k.tmpl, sql, len, driver, true, false);
    dh = zt_explain_hash_param_values(dh, direct_params, saved_params, saved_param_count, true, false);
    k.disc = dh ? dh : 1ULL;
    uint64_t eh = zt_explain_hash_sql_literals(k.disc, sql, len, driver, false, true);
    eh = zt_explain_hash_param_values(eh, direct_params, saved_params, saved_param_count, false, true);
    k.exact = eh ? eh : 1ULL;
    return k;
}

static int32_t zt_explain_cache_find_exact(uint64_t exact_hash) {
    for (uint32_t i = 0; i < ZTG(explain_cache_count); i++) {
        if (ZTG(explain_cache)[i].exact_hash == exact_hash) {
            return ZTG(explain_cache)[i].plan_id;
        }
    }
    return -1;
}

static void zt_explain_cache_put(const zt_explain_key_t *key, int32_t plan_id) {
    if (!key || plan_id < 0) return;
    for (uint32_t i = 0; i < ZTG(explain_cache_count); i++) {
        if (ZTG(explain_cache)[i].exact_hash == key->exact) {
            ZTG(explain_cache)[i].plan_id = plan_id;
            return;
        }
    }
    if (ZTG(explain_cache_count) >= ZT_MAX_EXPLAIN_CACHE) return;
    if (ZTG(explain_cache_count) >= ZTG(explain_cache_cap)) {
        uint32_t ncap = ZTG(explain_cache_cap) ? ZTG(explain_cache_cap) * 2 : 16;
        if (ncap > ZT_MAX_EXPLAIN_CACHE) ncap = ZT_MAX_EXPLAIN_CACHE;
        zt_explain_cache_t *next = (zt_explain_cache_t *)realloc(ZTG(explain_cache), ncap * sizeof(zt_explain_cache_t));
        if (!next) return;
        ZTG(explain_cache) = next;
        ZTG(explain_cache_cap) = ncap;
    }
    zt_explain_cache_t *c = &ZTG(explain_cache)[ZTG(explain_cache_count)++];
    c->exact_hash = key->exact;
    c->disc_hash = key->disc;
    c->template_hash = key->tmpl;
    c->plan_id = plan_id;
}

/* Decide whether to run a new EXPLAIN probe for `key` (catching partial-index / value-skew
 * plan changes) or reuse an already-captured/pending plan once per-template probe caps are hit. */
static bool zt_explain_should_probe(
    const zt_explain_key_t *key,
    int32_t *out_fallback_plan_id,
    uint64_t *out_fallback_hash
) {
    *out_fallback_plan_id = -1;
    *out_fallback_hash = 0;

    uint32_t num_for_disc = 0;
    int32_t disc_plan = -1;
    uint64_t disc_pending_hash = 0;
    int32_t tmpl_plan = -1;
    uint64_t tmpl_pending_hash = 0;
    uint64_t seen_discs[ZT_MAX_DISC_PER_TEMPLATE];
    uint32_t seen_disc_count = 0;
    bool disc_seen = false;

    for (uint32_t i = 0; i < ZTG(explain_cache_count); i++) {
        const zt_explain_cache_t *c = &ZTG(explain_cache)[i];
        if (c->template_hash != key->tmpl) continue;
        if (tmpl_plan < 0 && c->plan_id >= 0) tmpl_plan = c->plan_id;
        if (c->disc_hash == key->disc) {
            disc_seen = true;
            num_for_disc++;
            if (disc_plan < 0 && c->plan_id >= 0) disc_plan = c->plan_id;
        }
        bool dup = false;
        for (uint32_t j = 0; j < seen_disc_count; j++) {
            if (seen_discs[j] == c->disc_hash) { dup = true; break; }
        }
        if (!dup && seen_disc_count < ZT_MAX_DISC_PER_TEMPLATE) {
            seen_discs[seen_disc_count++] = c->disc_hash;
        }
    }
    for (uint32_t i = 0; i < ZTG(pending_explain_count); i++) {
        const zt_pending_explain_t *pe = &ZTG(pending_explains)[i];
        if (pe->done || pe->template_hash != key->tmpl) continue;
        if (tmpl_pending_hash == 0) tmpl_pending_hash = pe->shape_hash;
        if (pe->disc_hash == key->disc) {
            disc_seen = true;
            num_for_disc++;
            if (disc_pending_hash == 0) disc_pending_hash = pe->shape_hash;
        }
        bool dup = false;
        for (uint32_t j = 0; j < seen_disc_count; j++) {
            if (seen_discs[j] == pe->disc_hash) { dup = true; break; }
        }
        if (!dup && seen_disc_count < ZT_MAX_DISC_PER_TEMPLATE) {
            seen_discs[seen_disc_count++] = pe->disc_hash;
        }
    }

    if (num_for_disc >= ZT_MAX_NUM_PER_DISC) {
        *out_fallback_plan_id = disc_plan >= 0 ? disc_plan : tmpl_plan;
        *out_fallback_hash = disc_pending_hash ? disc_pending_hash : tmpl_pending_hash;
        return false;
    }
    if (!disc_seen && seen_disc_count >= ZT_MAX_DISC_PER_TEMPLATE) {
        *out_fallback_plan_id = tmpl_plan;
        *out_fallback_hash = tmpl_pending_hash;
        return false;
    }
    return true;
}

static bool zt_explain_plan_equals(
    const zt_sql_plan_t *p,
    const char *driver,
    const char *json,
    size_t json_len,
    const zt_sql_plan_step_t *steps,
    uint32_t step_count
) {
    if (strcmp(p->driver, driver) != 0) return false;
    if (p->json_len != json_len || p->step_count != step_count) return false;
    if (json_len > 0 && (!p->json || !json || memcmp(p->json, json, json_len) != 0)) return false;
    for (uint32_t i = 0; i < step_count; i++) {
        if (p->steps[i].id != steps[i].id
            || p->steps[i].parent != steps[i].parent
            || p->steps[i].detail_len != steps[i].detail_len) {
            return false;
        }
        if (steps[i].detail_len > 0
            && memcmp(p->steps[i].detail, steps[i].detail, steps[i].detail_len) != 0) {
            return false;
        }
    }
    return true;
}

static int32_t zt_explain_find_plan(uint64_t shape_hash) {
    int32_t cached = zt_explain_cache_find_exact(shape_hash);
    if (cached >= 0) {
        return cached;
    }
    for (uint32_t i = 0; i < ZTG(sql_plan_count); i++) {
        if (ZTG(sql_plans)[i].shape_hash == shape_hash) {
            return (int32_t)i;
        }
    }
    return -1;
}

static bool zt_explain_is_pending(uint64_t shape_hash) {
    for (uint32_t i = 0; i < ZTG(pending_explain_count); i++) {
        if (!ZTG(pending_explains)[i].done && ZTG(pending_explains)[i].shape_hash == shape_hash) {
            return true;
        }
    }
    return false;
}

static int32_t zt_explain_store_plan(
    const zt_explain_key_t *key,
    const char *driver,
    char *sanitized_json,
    size_t json_len,
    zt_sql_plan_step_t *steps,
    uint32_t step_count
) {
    int32_t idx = -1;
    for (uint32_t i = 0; i < ZTG(sql_plan_count); i++) {
        if (ZTG(sql_plans)[i].template_hash == key->tmpl
            && zt_explain_plan_equals(&ZTG(sql_plans)[i], driver, sanitized_json, json_len, steps, step_count)) {
            idx = (int32_t)i;
            break;
        }
    }
    if (idx >= 0) {
        free(sanitized_json);
        if (steps) {
            for (uint32_t i = 0; i < step_count; i++) free(steps[i].detail);
            free(steps);
        }
        zt_explain_cache_put(key, idx);
        for (uint32_t i = 0; i < ZTG(sql_count); i++) {
            if (ZTG(sql_events)[i].plan_id < 0 && ZTG(sql_events)[i].plan_hash == key->exact) {
                ZTG(sql_events)[i].plan_id = idx;
            }
        }
        return idx;
    }
    if (ZTG(sql_plan_count) >= ZT_MAX_SQL_PLANS) {
        free(sanitized_json);
        if (steps) {
            for (uint32_t i = 0; i < step_count; i++) free(steps[i].detail);
            free(steps);
        }
        return -1;
    }
    if (ZTG(sql_plan_count) >= ZTG(sql_plan_cap)) {
        uint32_t ncap = ZTG(sql_plan_cap) ? ZTG(sql_plan_cap) * 2 : 8;
        if (ncap > ZT_MAX_SQL_PLANS) ncap = ZT_MAX_SQL_PLANS;
        zt_sql_plan_t *next = (zt_sql_plan_t *)realloc(ZTG(sql_plans), ncap * sizeof(zt_sql_plan_t));
        if (!next) {
            free(sanitized_json);
            if (steps) {
                for (uint32_t i = 0; i < step_count; i++) free(steps[i].detail);
                free(steps);
            }
            return -1;
        }
        ZTG(sql_plans) = next;
        ZTG(sql_plan_cap) = ncap;
    }
    idx = (int32_t)ZTG(sql_plan_count);
    zt_sql_plan_t *p = &ZTG(sql_plans)[ZTG(sql_plan_count)++];
    p->shape_hash = key->exact;
    p->template_hash = key->tmpl;
    p->driver = driver;
    p->json = sanitized_json;
    p->json_len = json_len;
    p->steps = steps;
    p->step_count = step_count;

    zt_explain_cache_put(key, idx);

    /* Link any already-recorded SQL events sharing this exact hash (e.g. deferred tx queries). */
    for (uint32_t i = 0; i < ZTG(sql_count); i++) {
        if (ZTG(sql_events)[i].plan_id < 0 && ZTG(sql_events)[i].plan_hash == key->exact) {
            ZTG(sql_events)[i].plan_id = idx;
        }
    }
    return idx;
}

/* ---- Native Driver EXPLAIN Executors ---- */

static bool zt_explain_pdo_in_tx(zend_object *pdo_obj) {
    if (ZTG(pdo_tx_conns) && zend_hash_index_exists(ZTG(pdo_tx_conns), zend_object_to_weakref_key(pdo_obj))) {
        return true;
    }
    zend_function *fn = zt_explain_find_method(pdo_obj, "PDO", ZEND_STRL("intransaction"));
    if (!fn) return false;
    zval rv;
    ZVAL_UNDEF(&rv);
    zend_call_known_function(fn, pdo_obj, pdo_obj->ce, &rv, 0, NULL, NULL);
    bool in_tx = (EG(exception) != NULL) || (Z_TYPE(rv) == IS_TRUE);
    if (EG(exception)) zend_clear_exception();
    zval_ptr_dtor(&rv);
    return in_tx;
}

static bool zt_explain_pdo_mysql_is_buffered(zend_object *pdo_obj) {
    zend_function *fn = zt_explain_find_method(pdo_obj, "PDO", ZEND_STRL("getattribute"));
    if (!fn) return false;
    zval arg, rv;
    ZVAL_LONG(&arg, 1000); /* PDO::MYSQL_ATTR_USE_BUFFERED_QUERY */
    ZVAL_UNDEF(&rv);
    zend_call_known_function(fn, pdo_obj, pdo_obj->ce, &rv, 1, &arg, NULL);
    bool buffered = (EG(exception) == NULL) && (Z_TYPE(rv) != IS_FALSE) && !(Z_TYPE(rv) == IS_LONG && Z_LVAL(rv) == 0);
    if (EG(exception)) zend_clear_exception();
    zval_ptr_dtor(&rv);
    return buffered;
}

static const char *zt_explain_pdo_driver_fallback(zend_object *pdo_obj) {
    zend_function *fn = zt_explain_find_method(pdo_obj, "PDO", ZEND_STRL("getattribute"));
    if (!fn) return "pdo";
    zval arg, rv;
    ZVAL_LONG(&arg, 16); /* PDO::ATTR_DRIVER_NAME */
    ZVAL_UNDEF(&rv);
    zend_call_known_function(fn, pdo_obj, pdo_obj->ce, &rv, 1, &arg, NULL);
    const char *drv = "pdo";
    if (EG(exception) == NULL && Z_TYPE(rv) == IS_STRING) {
        if (strcmp(Z_STRVAL(rv), "sqlite") == 0) drv = "sqlite";
        else if (strcmp(Z_STRVAL(rv), "mysql") == 0) drv = "mysql";
        else if (strcmp(Z_STRVAL(rv), "pgsql") == 0) drv = "pgsql";
    }
    if (EG(exception)) zend_clear_exception();
    zval_ptr_dtor(&rv);
    return drv;
}

static int32_t zt_explain_read_pdo_stmt(zend_object *stmt_obj, const zt_explain_key_t *key, const char *driver) {
    zend_function *close_fn = zt_explain_find_method(stmt_obj, "PDOStatement", ZEND_STRL("closecursor"));
    int32_t plan_id = -1;

    if (strcmp(driver, "sqlite") == 0) {
        zend_function *fetch_all = zt_explain_find_method(stmt_obj, "PDOStatement", ZEND_STRL("fetchall"));
        if (fetch_all) {
            zval mode, rows;
            ZVAL_LONG(&mode, 3); /* PDO::FETCH_NUM */
            ZVAL_UNDEF(&rows);
            zend_call_known_function(fetch_all, stmt_obj, stmt_obj->ce, &rows, 1, &mode, NULL);
            if (EG(exception) == NULL && Z_TYPE(rows) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL(rows)) > 0) {
                uint32_t rcount = zend_hash_num_elements(Z_ARRVAL(rows));
                if (rcount > ZT_MAX_SQLITE_PLAN_STEPS) rcount = ZT_MAX_SQLITE_PLAN_STEPS;
                zt_sql_plan_step_t *steps = (zt_sql_plan_step_t *)calloc(rcount, sizeof(zt_sql_plan_step_t));
                uint32_t sc = 0;
                if (steps) {
                    zval *row;
                    ZEND_HASH_FOREACH_VAL(Z_ARRVAL(rows), row) {
                        if (sc >= rcount) break;
                        if (Z_TYPE_P(row) != IS_ARRAY) continue;
                        zval *c0 = zend_hash_index_find(Z_ARRVAL_P(row), 0);
                        zval *c1 = zend_hash_index_find(Z_ARRVAL_P(row), 1);
                        zval *c3 = zend_hash_index_find(Z_ARRVAL_P(row), 3);
                        if (!c3 || Z_TYPE_P(c3) != IS_STRING) continue;
                        steps[sc].id = c0 ? (int32_t)zval_get_long(c0) : 0;
                        steps[sc].parent = c1 ? (int32_t)zval_get_long(c1) : 0;
                        steps[sc].detail = zt_memdup_z(Z_STRVAL_P(c3), Z_STRLEN_P(c3));
                        steps[sc].detail_len = steps[sc].detail ? Z_STRLEN_P(c3) : 0;
                        if (steps[sc].detail) sc++;
                    } ZEND_HASH_FOREACH_END();
                    if (sc > 0) {
                        plan_id = zt_explain_store_plan(key, "sqlite", NULL, 0, steps, sc);
                    } else {
                        free(steps);
                    }
                }
            }
            if (EG(exception)) zend_clear_exception();
            zval_ptr_dtor(&rows);
        }
    } else {
        zend_function *fetch_fn = zt_explain_find_method(stmt_obj, "PDOStatement", ZEND_STRL("fetch"));
        if (fetch_fn) {
            zval mode, row;
            ZVAL_LONG(&mode, 3); /* PDO::FETCH_NUM */
            ZVAL_UNDEF(&row);
            zend_call_known_function(fetch_fn, stmt_obj, stmt_obj->ce, &row, 1, &mode, NULL);
            if (EG(exception) == NULL && Z_TYPE(row) == IS_ARRAY) {
                zval *c0 = zend_hash_index_find(Z_ARRVAL(row), 0);
                if (c0 && Z_TYPE_P(c0) == IS_STRING && Z_STRLEN_P(c0) > 0) {
                    size_t slen = 0;
                    char *san = zt_sanitize_explain_json(Z_STRVAL_P(c0), Z_STRLEN_P(c0), driver, &slen);
                    if (san) {
                        plan_id = zt_explain_store_plan(key, driver, san, slen, NULL, 0);
                    }
                }
            }
            if (EG(exception)) zend_clear_exception();
            zval_ptr_dtor(&row);
        }
    }

    if (close_fn) {
        zval crv;
        ZVAL_UNDEF(&crv);
        zend_call_known_function(close_fn, stmt_obj, stmt_obj->ce, &crv, 0, NULL, NULL);
        if (EG(exception)) zend_clear_exception();
        zval_ptr_dtor(&crv);
    }
    return plan_id;
}

static int32_t zt_explain_exec_pdo(
    zend_object *pdo_obj,
    const char *driver,
    const zt_explain_key_t *key,
    const char *sql,
    size_t sql_len,
    bool is_prepared,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count
) {
    const char *prefix = strcmp(driver, "sqlite") == 0
        ? "EXPLAIN QUERY PLAN "
        : (strcmp(driver, "mysql") == 0 ? "EXPLAIN FORMAT=JSON " : "EXPLAIN (FORMAT JSON) ");
    size_t plen = strlen(prefix);
    char *esql = (char *)malloc(plen + sql_len + 1);
    if (!esql) return -1;
    memcpy(esql, prefix, plen);
    memcpy(esql + plen, sql, sql_len);
    esql[plen + sql_len] = '\0';

    int32_t plan_id = -1;
    zval sql_zv, stmt_zv;
    ZVAL_STRINGL(&sql_zv, esql, plen + sql_len);
    ZVAL_UNDEF(&stmt_zv);
    free(esql);

    /* Even the native PDO::query() constructs the application's configured
     * statement class. Override it per prepare, never on the connection. */
#ifdef ZT_HAVE_PDO_HEADERS
    pdo_dbh_t *dbh = php_pdo_dbh_fetch_inner(pdo_obj);
    bool custom_stmt = !dbh || !dbh->def_stmt_ce || dbh->def_stmt_ce->type != ZEND_INTERNAL_CLASS;
#else
    bool custom_stmt = true;
#endif
    if (!is_prepared && !custom_stmt) {
        zend_function *query_fn = zt_explain_find_method(pdo_obj, "PDO", ZEND_STRL("query"));
        if (query_fn) {
            zend_call_known_function(query_fn, pdo_obj, pdo_obj->ce, &stmt_zv, 1, &sql_zv, NULL);
            if (EG(exception) == NULL && Z_TYPE(stmt_zv) == IS_OBJECT) {
                plan_id = zt_explain_read_pdo_stmt(Z_OBJ(stmt_zv), key, driver);
            }
            if (EG(exception)) zend_clear_exception();
        }
    } else {
        zend_function *prep_fn = zt_explain_find_method(pdo_obj, "PDO", ZEND_STRL("prepare"));
        if (prep_fn) {
            if (custom_stmt) {
                zval args[2], stmt_class;
                ZVAL_COPY_VALUE(&args[0], &sql_zv);
                array_init_size(&args[1], 1);
                array_init_size(&stmt_class, 1);
                add_next_index_string(&stmt_class, "PDOStatement");
                add_index_zval(&args[1], 13, &stmt_class); /* PDO::ATTR_STATEMENT_CLASS */
                zend_call_known_function(prep_fn, pdo_obj, pdo_obj->ce, &stmt_zv, 2, args, NULL);
                zval_ptr_dtor(&args[1]);
            } else {
                zend_call_known_function(prep_fn, pdo_obj, pdo_obj->ce, &stmt_zv, 1, &sql_zv, NULL);
            }
            if (EG(exception) == NULL && Z_TYPE(stmt_zv) == IS_OBJECT) {
                zend_object *st_obj = Z_OBJ(stmt_zv);
                zend_function *exec_fn = zt_explain_find_method(st_obj, "PDOStatement", ZEND_STRL("execute"));
                bool ok = false;
                if (exec_fn) {
                    zval erv;
                    ZVAL_UNDEF(&erv);
                    if (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY) {
                        zend_call_known_function(exec_fn, st_obj, st_obj->ce, &erv, 1, direct_params, NULL);
                    } else if (saved_params && saved_param_count > 0) {
                        zend_function *bind_fn = zt_explain_find_method(st_obj, "PDOStatement", ZEND_STRL("bindvalue"));
                        if (bind_fn) {
                            for (uint32_t i = 0; i < saved_param_count; i++) {
                                zval bargs[3], brv;
                                if (saved_params[i].is_named && saved_params[i].name) {
                                    ZVAL_STRINGL(&bargs[0], saved_params[i].name, saved_params[i].name_len);
                                } else {
                                    ZVAL_LONG(&bargs[0], (zend_long)saved_params[i].index);
                                }
                                zt_explain_param_to_zval(&saved_params[i], &bargs[1]);
                                ZVAL_LONG(&bargs[2], (zend_long)saved_params[i].pdo_type);
                                ZVAL_UNDEF(&brv);
                                zend_call_known_function(bind_fn, st_obj, st_obj->ce, &brv, 3, bargs, NULL);
                                if (EG(exception)) zend_clear_exception();
                                zval_ptr_dtor(&bargs[0]);
                                zval_ptr_dtor(&bargs[1]);
                                zval_ptr_dtor(&brv);
                            }
                        }
                        zend_call_known_function(exec_fn, st_obj, st_obj->ce, &erv, 0, NULL, NULL);
                    } else {
                        zend_call_known_function(exec_fn, st_obj, st_obj->ce, &erv, 0, NULL, NULL);
                    }
                    ok = (EG(exception) == NULL) && (Z_TYPE(erv) == IS_TRUE);
                    if (EG(exception)) zend_clear_exception();
                    zval_ptr_dtor(&erv);
                }
                if (ok) {
                    plan_id = zt_explain_read_pdo_stmt(st_obj, key, driver);
                }
            }
            if (EG(exception)) zend_clear_exception();
        }

        /* PostgreSQL 16+ fallback for prepared queries without captured params */
        if (plan_id < 0 && !custom_stmt && strcmp(driver, "pgsql") == 0) {
            zend_function *query_fn = zt_explain_find_method(pdo_obj, "PDO", ZEND_STRL("query"));
            if (query_fn) {
                static const char gp[] = "EXPLAIN (GENERIC_PLAN, FORMAT JSON) ";
                size_t gplen = sizeof(gp) - 1;
                char *gsql = (char *)malloc(gplen + sql_len + 1);
                if (gsql) {
                    memcpy(gsql, gp, gplen);
                    memcpy(gsql + gplen, sql, sql_len);
                    gsql[gplen + sql_len] = '\0';
                    zval gzv, grv;
                    ZVAL_STRINGL(&gzv, gsql, gplen + sql_len);
                    ZVAL_UNDEF(&grv);
                    free(gsql);
                    zend_call_known_function(query_fn, pdo_obj, pdo_obj->ce, &grv, 1, &gzv, NULL);
                    if (EG(exception) == NULL && Z_TYPE(grv) == IS_OBJECT) {
                        plan_id = zt_explain_read_pdo_stmt(Z_OBJ(grv), key, "pgsql");
                    }
                    if (EG(exception)) zend_clear_exception();
                    zval_ptr_dtor(&gzv);
                    zval_ptr_dtor(&grv);
                }
            }
        }
    }

    zval_ptr_dtor(&stmt_zv);
    zval_ptr_dtor(&sql_zv);
    return plan_id;
}

static int32_t zt_explain_read_sqlite3_result(zend_object *res_obj, const zt_explain_key_t *key) {
    zend_function *fetch_fn = zt_explain_find_method(res_obj, "SQLite3Result", ZEND_STRL("fetcharray"));
    zend_function *fin_fn = zt_explain_find_method(res_obj, "SQLite3Result", ZEND_STRL("finalize"));
    int32_t plan_id = -1;

    if (fetch_fn) {
        zt_sql_plan_step_t *steps = (zt_sql_plan_step_t *)calloc(ZT_MAX_SQLITE_PLAN_STEPS, sizeof(zt_sql_plan_step_t));
        uint32_t sc = 0;
        if (steps) {
            while (sc < ZT_MAX_SQLITE_PLAN_STEPS) {
                zval mode, row;
                ZVAL_LONG(&mode, 2); /* SQLITE3_NUM */
                ZVAL_UNDEF(&row);
                zend_call_known_function(fetch_fn, res_obj, res_obj->ce, &row, 1, &mode, NULL);
                bool valid = (EG(exception) == NULL) && (Z_TYPE(row) == IS_ARRAY);
                if (valid) {
                    zval *c0 = zend_hash_index_find(Z_ARRVAL(row), 0);
                    zval *c1 = zend_hash_index_find(Z_ARRVAL(row), 1);
                    zval *c3 = zend_hash_index_find(Z_ARRVAL(row), 3);
                    if (c3 && Z_TYPE_P(c3) == IS_STRING) {
                        steps[sc].id = c0 ? (int32_t)zval_get_long(c0) : 0;
                        steps[sc].parent = c1 ? (int32_t)zval_get_long(c1) : 0;
                        steps[sc].detail = zt_memdup_z(Z_STRVAL_P(c3), Z_STRLEN_P(c3));
                        steps[sc].detail_len = steps[sc].detail ? Z_STRLEN_P(c3) : 0;
                        if (steps[sc].detail) sc++;
                    }
                }
                if (EG(exception)) zend_clear_exception();
                zval_ptr_dtor(&row);
                if (!valid) break;
            }
            if (sc > 0) {
                plan_id = zt_explain_store_plan(key, "sqlite", NULL, 0, steps, sc);
            } else {
                free(steps);
            }
        }
    }

    if (fin_fn) {
        zval frv;
        ZVAL_UNDEF(&frv);
        zend_call_known_function(fin_fn, res_obj, res_obj->ce, &frv, 0, NULL, NULL);
        if (EG(exception)) zend_clear_exception();
        zval_ptr_dtor(&frv);
    }
    return plan_id;
}

static int32_t zt_explain_exec_sqlite3(
    zend_object *db_obj,
    const zt_explain_key_t *key,
    const char *sql,
    size_t sql_len,
    bool is_prepared
) {
    static const char prefix[] = "EXPLAIN QUERY PLAN ";
    size_t plen = sizeof(prefix) - 1;
    char *esql = (char *)malloc(plen + sql_len + 1);
    if (!esql) return -1;
    memcpy(esql, prefix, plen);
    memcpy(esql + plen, sql, sql_len);
    esql[plen + sql_len] = '\0';

    zval sql_zv;
    ZVAL_STRINGL(&sql_zv, esql, plen + sql_len);
    free(esql);

    int32_t plan_id = -1;
    if (!is_prepared) {
        zend_function *query_fn = zt_explain_find_method(db_obj, "SQLite3", ZEND_STRL("query"));
        if (query_fn) {
            zval res_zv;
            ZVAL_UNDEF(&res_zv);
            zend_call_known_function(query_fn, db_obj, db_obj->ce, &res_zv, 1, &sql_zv, NULL);
            if (EG(exception) == NULL && Z_TYPE(res_zv) == IS_OBJECT) {
                plan_id = zt_explain_read_sqlite3_result(Z_OBJ(res_zv), key);
            }
            if (EG(exception)) zend_clear_exception();
            zval_ptr_dtor(&res_zv);
        }
    } else {
        zend_function *prep_fn = zt_explain_find_method(db_obj, "SQLite3", ZEND_STRL("prepare"));
        if (prep_fn) {
            zval stmt_zv;
            ZVAL_UNDEF(&stmt_zv);
            zend_call_known_function(prep_fn, db_obj, db_obj->ce, &stmt_zv, 1, &sql_zv, NULL);
            if (EG(exception) == NULL && Z_TYPE(stmt_zv) == IS_OBJECT) {
                zend_object *st_obj = Z_OBJ(stmt_zv);
                zend_function *exec_fn = zt_explain_find_method(st_obj, "SQLite3Stmt", ZEND_STRL("execute"));
                zend_function *close_fn = zt_explain_find_method(st_obj, "SQLite3Stmt", ZEND_STRL("close"));
                if (exec_fn) {
                    zval res_zv;
                    ZVAL_UNDEF(&res_zv);
                    zend_call_known_function(exec_fn, st_obj, st_obj->ce, &res_zv, 0, NULL, NULL);
                    if (EG(exception) == NULL && Z_TYPE(res_zv) == IS_OBJECT) {
                        plan_id = zt_explain_read_sqlite3_result(Z_OBJ(res_zv), key);
                    }
                    if (EG(exception)) zend_clear_exception();
                    zval_ptr_dtor(&res_zv);
                }
                if (close_fn) {
                    zval crv;
                    ZVAL_UNDEF(&crv);
                    zend_call_known_function(close_fn, st_obj, st_obj->ce, &crv, 0, NULL, NULL);
                    if (EG(exception)) zend_clear_exception();
                    zval_ptr_dtor(&crv);
                }
            }
            if (EG(exception)) zend_clear_exception();
            zval_ptr_dtor(&stmt_zv);
        }
    }

    zval_ptr_dtor(&sql_zv);
    return plan_id;
}

static int32_t zt_explain_read_mysqli_result(zend_object *res_obj, const zt_explain_key_t *key) {
    zend_function *fetch_fn = zt_explain_find_method(res_obj, "mysqli_result", ZEND_STRL("fetch_row"));
    zend_function *free_fn = zt_explain_find_method(res_obj, "mysqli_result", ZEND_STRL("free"));
    int32_t plan_id = -1;

    if (fetch_fn) {
        zval row;
        ZVAL_UNDEF(&row);
        zend_call_known_function(fetch_fn, res_obj, res_obj->ce, &row, 0, NULL, NULL);
        if (EG(exception) == NULL && Z_TYPE(row) == IS_ARRAY) {
            zval *c0 = zend_hash_index_find(Z_ARRVAL(row), 0);
            if (c0 && Z_TYPE_P(c0) == IS_STRING && Z_STRLEN_P(c0) > 0) {
                size_t slen = 0;
                char *san = zt_sanitize_explain_json(Z_STRVAL_P(c0), Z_STRLEN_P(c0), "mysql", &slen);
                if (san) {
                    plan_id = zt_explain_store_plan(key, "mysql", san, slen, NULL, 0);
                }
            }
        }
        if (EG(exception)) zend_clear_exception();
        zval_ptr_dtor(&row);
    }

    if (free_fn) {
        zval frv;
        ZVAL_UNDEF(&frv);
        zend_call_known_function(free_fn, res_obj, res_obj->ce, &frv, 0, NULL, NULL);
        if (EG(exception)) zend_clear_exception();
        zval_ptr_dtor(&frv);
    }
    return plan_id;
}

static int32_t zt_explain_exec_mysqli(
    zend_object *conn_obj,
    const zt_explain_key_t *key,
    const char *sql,
    size_t sql_len,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count
) {
    static const char prefix[] = "EXPLAIN FORMAT=JSON ";
    size_t plen = sizeof(prefix) - 1;
    char *esql = (char *)malloc(plen + sql_len + 1);
    if (!esql) return -1;
    memcpy(esql, prefix, plen);
    memcpy(esql + plen, sql, sql_len);
    esql[plen + sql_len] = '\0';

    zval sql_zv, res_zv;
    ZVAL_STRINGL(&sql_zv, esql, plen + sql_len);
    ZVAL_UNDEF(&res_zv);
    free(esql);

    int32_t plan_id = -1;
    bool has_params = (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY)
        || (saved_params && saved_param_count > 0);

    if (has_params) {
        zend_function *exec_q = zt_explain_find_method(conn_obj, "mysqli", ZEND_STRL("execute_query"));
        if (exec_q) {
            zval args[2];
            ZVAL_COPY_VALUE(&args[0], &sql_zv);
            bool own_arr = false;
            if (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY) {
                ZVAL_COPY_VALUE(&args[1], direct_params);
            } else {
                array_init_size(&args[1], saved_param_count);
                for (uint32_t i = 0; i < saved_param_count; i++) {
                    zval pv;
                    zt_explain_param_to_zval(&saved_params[i], &pv);
                    add_next_index_zval(&args[1], &pv);
                }
                own_arr = true;
            }
            zend_call_known_function(exec_q, conn_obj, conn_obj->ce, &res_zv, 2, args, NULL);
            if (EG(exception) == NULL && Z_TYPE(res_zv) == IS_OBJECT) {
                plan_id = zt_explain_read_mysqli_result(Z_OBJ(res_zv), key);
            }
            if (EG(exception)) zend_clear_exception();
            if (own_arr) zval_ptr_dtor(&args[1]);
        }
    } else {
        zend_function *query_fn = zt_explain_find_method(conn_obj, "mysqli", ZEND_STRL("query"));
        if (query_fn) {
            zend_call_known_function(query_fn, conn_obj, conn_obj->ce, &res_zv, 1, &sql_zv, NULL);
            if (EG(exception) == NULL && Z_TYPE(res_zv) == IS_OBJECT) {
                plan_id = zt_explain_read_mysqli_result(Z_OBJ(res_zv), key);
            }
            if (EG(exception)) zend_clear_exception();
        }
    }

    zval_ptr_dtor(&res_zv);
    zval_ptr_dtor(&sql_zv);
    return plan_id;
}

static bool zt_explain_pgsql_is_idle(zend_object *conn_obj) {
    if (ZTG(pg_tx_conns) && zend_hash_index_exists(ZTG(pg_tx_conns), zend_object_to_weakref_key(conn_obj))) {
        return false;
    }
    zend_function *busy_fn = zt_explain_find_func(ZEND_STRL("pg_connection_busy"));
    zend_function *tx_fn = zt_explain_find_func(ZEND_STRL("pg_transaction_status"));
    if (!busy_fn || !tx_fn) return false;

    zval conn_zv, rv;
    ZVAL_OBJ(&conn_zv, conn_obj);
    ZVAL_UNDEF(&rv);
    zend_call_known_function(busy_fn, NULL, NULL, &rv, 1, &conn_zv, NULL);
    bool busy = (EG(exception) != NULL) || (Z_TYPE(rv) != IS_FALSE);
    if (EG(exception)) zend_clear_exception();
    zval_ptr_dtor(&rv);
    if (busy) return false;

    ZVAL_UNDEF(&rv);
    zend_call_known_function(tx_fn, NULL, NULL, &rv, 1, &conn_zv, NULL);
    /* PGSQL_TRANSACTION_IDLE == 0 */
    bool idle = (EG(exception) == NULL) && (Z_TYPE(rv) == IS_LONG) && (Z_LVAL(rv) == 0);
    if (EG(exception)) zend_clear_exception();
    zval_ptr_dtor(&rv);
    return idle;
}

static int32_t zt_explain_read_pgsql_result(zval *res_zv, const zt_explain_key_t *key) {
    zend_function *fetch_fn = zt_explain_find_func(ZEND_STRL("pg_fetch_result"));
    zend_function *free_fn = zt_explain_find_func(ZEND_STRL("pg_free_result"));
    int32_t plan_id = -1;

    if (fetch_fn) {
        zval args[3], rv;
        ZVAL_COPY_VALUE(&args[0], res_zv);
        ZVAL_LONG(&args[1], 0);
        ZVAL_LONG(&args[2], 0);
        ZVAL_UNDEF(&rv);
        zend_call_known_function(fetch_fn, NULL, NULL, &rv, 3, args, NULL);
        if (EG(exception) == NULL && Z_TYPE(rv) == IS_STRING && Z_STRLEN(rv) > 0) {
            size_t slen = 0;
            char *san = zt_sanitize_explain_json(Z_STRVAL(rv), Z_STRLEN(rv), "pgsql", &slen);
            if (san) {
                plan_id = zt_explain_store_plan(key, "pgsql", san, slen, NULL, 0);
            }
        }
        if (EG(exception)) zend_clear_exception();
        zval_ptr_dtor(&rv);
    }

    if (free_fn) {
        zval frv;
        ZVAL_UNDEF(&frv);
        zend_call_known_function(free_fn, NULL, NULL, &frv, 1, res_zv, NULL);
        if (EG(exception)) zend_clear_exception();
        zval_ptr_dtor(&frv);
    }
    return plan_id;
}

static int32_t zt_explain_exec_pgsql(
    zend_object *conn_obj,
    const zt_explain_key_t *key,
    const char *sql,
    size_t sql_len,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count
) {
    static const char prefix[] = "EXPLAIN (FORMAT JSON) ";
    size_t plen = sizeof(prefix) - 1;
    char *esql = (char *)malloc(plen + sql_len + 1);
    if (!esql) return -1;
    memcpy(esql, prefix, plen);
    memcpy(esql + plen, sql, sql_len);
    esql[plen + sql_len] = '\0';

    zval conn_zv, sql_zv, res_zv;
    ZVAL_OBJ(&conn_zv, conn_obj);
    ZVAL_STRINGL(&sql_zv, esql, plen + sql_len);
    ZVAL_UNDEF(&res_zv);
    free(esql);

    int32_t plan_id = -1;
    bool has_params = (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY)
        || (saved_params && saved_param_count > 0);

    if (has_params) {
        zend_function *qp_fn = zt_explain_find_func(ZEND_STRL("pg_query_params"));
        if (qp_fn) {
            zval args[3];
            ZVAL_COPY_VALUE(&args[0], &conn_zv);
            ZVAL_COPY_VALUE(&args[1], &sql_zv);
            bool own_arr = false;
            if (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY) {
                ZVAL_COPY_VALUE(&args[2], direct_params);
            } else {
                array_init_size(&args[2], saved_param_count);
                for (uint32_t i = 0; i < saved_param_count; i++) {
                    zval pv;
                    zt_explain_param_to_zval(&saved_params[i], &pv);
                    add_next_index_zval(&args[2], &pv);
                }
                own_arr = true;
            }
            zend_call_known_function(qp_fn, NULL, NULL, &res_zv, 3, args, NULL);
            if (EG(exception) == NULL && Z_TYPE(res_zv) == IS_OBJECT) {
                plan_id = zt_explain_read_pgsql_result(&res_zv, key);
            }
            if (EG(exception)) zend_clear_exception();
            if (own_arr) zval_ptr_dtor(&args[2]);
        }
    } else {
        zend_function *q_fn = zt_explain_find_func(ZEND_STRL("pg_query"));
        if (q_fn) {
            zval args[2];
            ZVAL_COPY_VALUE(&args[0], &conn_zv);
            ZVAL_COPY_VALUE(&args[1], &sql_zv);
            zend_call_known_function(q_fn, NULL, NULL, &res_zv, 2, args, NULL);
            if (EG(exception) == NULL && Z_TYPE(res_zv) == IS_OBJECT) {
                plan_id = zt_explain_read_pgsql_result(&res_zv, key);
            }
            if (EG(exception)) zend_clear_exception();
        }
    }

    zval_ptr_dtor(&res_zv);
    zval_ptr_dtor(&sql_zv);

    /* PostgreSQL 16+ GENERIC_PLAN fallback if $1 placeholders lacked values */
    if (plan_id < 0) {
        zend_function *q_fn = zt_explain_find_func(ZEND_STRL("pg_query"));
        if (q_fn) {
            static const char gp[] = "EXPLAIN (GENERIC_PLAN, FORMAT JSON) ";
            size_t gplen = sizeof(gp) - 1;
            char *gsql = (char *)malloc(gplen + sql_len + 1);
            if (gsql) {
                memcpy(gsql, gp, gplen);
                memcpy(gsql + gplen, sql, sql_len);
                gsql[gplen + sql_len] = '\0';
                zval args[2], grv;
                ZVAL_COPY_VALUE(&args[0], &conn_zv);
                ZVAL_STRINGL(&args[1], gsql, gplen + sql_len);
                ZVAL_UNDEF(&grv);
                free(gsql);
                zend_call_known_function(q_fn, NULL, NULL, &grv, 2, args, NULL);
                if (EG(exception) == NULL && Z_TYPE(grv) == IS_OBJECT) {
                    plan_id = zt_explain_read_pgsql_result(&grv, key);
                }
                if (EG(exception)) zend_clear_exception();
                zval_ptr_dtor(&args[1]);
                zval_ptr_dtor(&grv);
            }
        }
    }
    return plan_id;
}

/* ---- Deferred Explain Queue & Drain ---- */

static void zt_explain_enqueue(
    const zt_explain_key_t *key,
    zend_object *conn_obj,
    uint32_t conn_handle,
    uint32_t conn_id,
    uint8_t conn_kind,
    const char *driver,
    const char *sql,
    size_t sql_len,
    bool is_prepared,
    zval *direct_params,
    const zt_explain_param_t *saved_params,
    uint32_t saved_param_count
) {
    if (!key || !conn_obj || conn_handle == 0 || conn_id == 0 || ZTG(sql_plan_count) >= ZT_MAX_SQL_PLANS) return;
    if (zt_explain_find_plan(key->exact) >= 0 || zt_explain_is_pending(key->exact)) return;
    if (ZTG(pending_explain_count) >= ZT_MAX_PENDING_EXPLAINS) return;

    if (ZTG(pending_explain_count) >= ZTG(pending_explain_cap)) {
        uint32_t ncap = ZTG(pending_explain_cap) ? ZTG(pending_explain_cap) * 2 : 8;
        if (ncap > ZT_MAX_PENDING_EXPLAINS) ncap = ZT_MAX_PENDING_EXPLAINS;
        zt_pending_explain_t *next = (zt_pending_explain_t *)realloc(ZTG(pending_explains), ncap * sizeof(zt_pending_explain_t));
        if (!next) return;
        ZTG(pending_explains) = next;
        ZTG(pending_explain_cap) = ncap;
    }

    char *sql_dup = zt_memdup_z(sql, sql_len);
    if (!sql_dup) return;

    zt_pending_explain_t *pe = &ZTG(pending_explains)[ZTG(pending_explain_count)++];
    memset(pe, 0, sizeof(*pe));
    pe->shape_hash = key->exact;
    pe->disc_hash = key->disc;
    pe->template_hash = key->tmpl;
    pe->conn_obj = conn_obj;
    pe->conn_handle = conn_handle;
    pe->conn_id = conn_id;
    pe->conn_kind = conn_kind;
    pe->driver = driver;
    pe->sql = sql_dup;
    pe->sql_len = sql_len;
    pe->is_prepared = is_prepared;
    if (direct_params && Z_TYPE_P(direct_params) == IS_ARRAY) {
        pe->params = zt_explain_clone_params_from_ht(Z_ARRVAL_P(direct_params), &pe->param_count);
    } else if (saved_params && saved_param_count > 0) {
        pe->params = zt_explain_clone_params_arr(saved_params, saved_param_count);
        pe->param_count = pe->params ? saved_param_count : 0;
    }
}

static void zt_explain_drain_conn(zend_object *filter_conn) {
    if (!ZTG(explain_enabled) || ZTG(in_explain) || ZTG(pending_explain_count) == 0) {
        return;
    }
    if (!EG(objects_store).object_buckets) {
        return;
    }
    /* At {main} exit a real exception belongs to the application. Only UnwindExit /
     * GracefulExit from exit() may be temporarily saved and restored to drain plans
     * while {main}'s DB connections are still alive. */
    zend_object *saved_exit_ex = NULL;
    const zend_op *saved_opline_before_ex = NULL;
    zend_execute_data *saved_cur_ex = NULL;
    const zend_op *saved_cur_opline = NULL;
    if (EG(exception)) {
        if (filter_conn != NULL || (!zend_is_unwind_exit(EG(exception)) && !zend_is_graceful_exit(EG(exception)))) {
            return;
        }
        saved_exit_ex = EG(exception);
        saved_opline_before_ex = EG(opline_before_exception);
        saved_cur_ex = EG(current_execute_data);
        saved_cur_opline = saved_cur_ex ? saved_cur_ex->opline : NULL;
        EG(exception) = NULL;
    }

    zt_explain_guard_t guard;
    zt_explain_guard_enter(&guard);

    for (uint32_t i = 0; i < ZTG(pending_explain_count); i++) {
        zt_pending_explain_t *pe = &ZTG(pending_explains)[i];
        if (pe->done) continue;
        if (filter_conn && pe->conn_obj != filter_conn) continue;
        if (zt_explain_find_plan(pe->shape_hash) >= 0) {
            pe->done = true;
            continue;
        }
        if (!zt_explain_obj_is_live(pe->conn_obj, pe->conn_handle)
            || zt_explain_conn_id_lookup(pe->conn_obj) != pe->conn_id) {
            pe->done = true;
            continue;
        }
        zt_explain_key_t pkey = { pe->shape_hash, pe->disc_hash, pe->template_hash };
        if (pe->conn_kind == ZT_CONN_PDO) {
            /* Never drain MySQL PDO mid-request (e.g. on commit/rollback) so SHOW WARNINGS stays untouched. */
            if (filter_conn && strcmp(pe->driver, "mysql") == 0) {
                continue;
            }
            if (strcmp(pe->driver, "sqlite") != 0 && zt_explain_pdo_in_tx(pe->conn_obj)) {
                continue;
            }
            if (strcmp(pe->driver, "mysql") == 0 && !zt_explain_pdo_mysql_is_buffered(pe->conn_obj)) {
                continue;
            }
            zt_explain_exec_pdo(
                pe->conn_obj, pe->driver, &pkey, pe->sql, pe->sql_len,
                pe->is_prepared, NULL, pe->params, pe->param_count
            );
            pe->done = true;
        } else if (pe->conn_kind == ZT_CONN_MYSQLI) {
            if (ZTG(mysqli_tx_conns) && zend_hash_index_exists(ZTG(mysqli_tx_conns), zend_object_to_weakref_key(pe->conn_obj))) {
                continue;
            }
            zt_explain_exec_mysqli(
                pe->conn_obj, &pkey, pe->sql, pe->sql_len,
                NULL, pe->params, pe->param_count
            );
            pe->done = true;
        } else if (pe->conn_kind == ZT_CONN_PGSQL) {
            if (!zt_explain_pgsql_is_idle(pe->conn_obj)) {
                continue;
            }
            zt_explain_exec_pgsql(
                pe->conn_obj, &pkey, pe->sql, pe->sql_len,
                NULL, pe->params, pe->param_count
            );
            pe->done = true;
        }
    }

    zt_explain_guard_leave(&guard);
    if (saved_exit_ex) {
        if (EG(exception)) {
            zend_clear_exception();
        }
        EG(exception) = saved_exit_ex;
        EG(opline_before_exception) = saved_opline_before_ex;
        if (saved_cur_ex) {
            saved_cur_ex->opline = saved_cur_opline;
        }
    }
}

/* ---- Main Entry Point Called From zt_handle_sql ---- */

static void zt_explain_maybe_capture(
    zend_execute_data *ex,
    zval *retval,
    zt_sql_kind kind,
    const char *sql_str,
    size_t sql_len,
    const char *driver,
    zt_sql_event_t *ev
) {
    ev->plan_id = -1;
    ev->plan_hash = 0;

    if (!ZTG(explain_enabled) || ZTG(in_explain) || ZTG(sample_only)) {
        return;
    }
    /* Only explain queries that succeeded without throwing */
    if (EG(exception) != NULL || !retval || Z_TYPE_P(retval) == IS_FALSE) {
        return;
    }
    if (kind == ZT_SQL_PDO_EXEC) {
        return;
    }

    /* Resolve connection object & kind */
    zend_object *conn_obj = NULL;
    uint32_t conn_handle = 0;
    uint8_t conn_kind = 0;
    bool is_prepared = false;
    bool must_defer = false;
    zval *direct_params = NULL;
    const zt_explain_param_t *saved_params = NULL;
    uint32_t saved_param_count = 0;

    if (kind == ZT_SQL_PDO_QUERY) {
        conn_obj = zt_sql_receiver(ex);
        if (conn_obj) {
            conn_handle = conn_obj->handle;
            conn_kind = ZT_CONN_PDO;
        }
    } else if (kind == ZT_SQL_STMT_EXEC) {
        zend_object *stmt_obj = zt_sql_receiver(ex);
        if (stmt_obj) {
            if (zt_stmt_conn_get(stmt_obj->handle, &conn_obj, &conn_handle, &conn_kind)) {
                is_prepared = true;
                if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
                    zval *p = ZEND_CALL_ARG(ex, 1);
                    ZVAL_DEREF(p);
                    if (Z_TYPE_P(p) == IS_ARRAY) {
                        direct_params = p;
                        /* PDOStatement::execute($params) replaces persistent bound params for subsequent execute() calls. */
                        zt_stmt_bind_replace_pdo_array(stmt_obj->handle, Z_ARRVAL_P(p));
                    }
                }
                if (!direct_params) {
                    zt_stmt_bind_entry_t *be = zt_stmt_bind_find(stmt_obj->handle);
                    if (be && be->param_count > 0) {
                        saved_params = be->params;
                        saved_param_count = be->param_count;
                    }
                }
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_METHOD) {
        zend_class_entry *scope = ex->func->common.scope;
        const char *fn = ZSTR_VAL(ex->func->common.function_name);
        conn_obj = zt_sql_receiver(ex);
        if (conn_obj) {
            conn_handle = conn_obj->handle;
            if (scope && strncasecmp(ZSTR_VAL(scope->name), "SQLite3", 7) == 0) {
                conn_kind = ZT_CONN_SQLITE3;
                if (strcasecmp(fn, "exec") == 0) return;
            } else {
                conn_kind = ZT_CONN_MYSQLI;
                /* Always defer mysqli EXPLAINs so connection-level affected_rows / field_count / errno stay intact. */
                must_defer = true;
                if (strcasecmp(fn, "real_query") == 0 || strcasecmp(fn, "multi_query") == 0) {
                    return; /* unbuffered / multi-result: never interfere */
                }
                if (strcasecmp(fn, "execute_query") == 0 && ZEND_CALL_NUM_ARGS(ex) >= 2) {
                    zval *p = ZEND_CALL_ARG(ex, 2);
                    ZVAL_DEREF(p);
                    if (Z_TYPE_P(p) == IS_ARRAY) {
                        direct_params = p;
                    }
                }
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_FUNC) {
        const char *fn = ZSTR_VAL(ex->func->common.function_name);
        if (strcasecmp(fn, "mysqli_real_query") == 0 || strcasecmp(fn, "mysqli_multi_query") == 0) {
            return;
        }
        if (ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zval *c = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(c);
            if (Z_TYPE_P(c) == IS_OBJECT) {
                conn_obj = Z_OBJ_P(c);
                conn_handle = conn_obj->handle;
                conn_kind = ZT_CONN_MYSQLI;
                must_defer = true;
                if (strcasecmp(fn, "mysqli_execute_query") == 0 && ZEND_CALL_NUM_ARGS(ex) >= 3) {
                    zval *p = ZEND_CALL_ARG(ex, 3);
                    ZVAL_DEREF(p);
                    if (Z_TYPE_P(p) == IS_ARRAY) {
                        direct_params = p;
                    }
                }
            }
        }
    } else if (kind == ZT_SQL_MYSQLI_STMT_EXEC_METHOD || kind == ZT_SQL_MYSQLI_STMT_EXEC_FUNC) {
        zend_object *stmt_obj = NULL;
        if (kind == ZT_SQL_MYSQLI_STMT_EXEC_METHOD) {
            stmt_obj = zt_sql_receiver(ex);
        } else if (ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *s = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(s);
            if (Z_TYPE_P(s) == IS_OBJECT) stmt_obj = Z_OBJ_P(s);
        }
        if (stmt_obj && zt_stmt_conn_get(stmt_obj->handle, &conn_obj, &conn_handle, &conn_kind)) {
            is_prepared = true;
            if (conn_kind == ZT_CONN_MYSQLI) {
                /* mysqli_stmt::execute leaves result unbuffered until store_result/get_result/close */
                must_defer = true;
                uint32_t param_arg = (kind == ZT_SQL_MYSQLI_STMT_EXEC_METHOD) ? 1 : 2;
                if (ZEND_CALL_NUM_ARGS(ex) >= param_arg) {
                    zval *p = ZEND_CALL_ARG(ex, param_arg);
                    ZVAL_DEREF(p);
                    if (Z_TYPE_P(p) == IS_ARRAY) direct_params = p;
                }
                if (!direct_params) {
                    zt_stmt_bind_entry_t *be = zt_stmt_bind_find(stmt_obj->handle);
                    if (be && be->param_count > 0) {
                        saved_params = be->params;
                        saved_param_count = be->param_count;
                    }
                }
            }
        }
    } else if (kind == ZT_SQL_PG_FUNC || kind == ZT_SQL_PG_EXECUTE || kind == ZT_SQL_PG_SEND_QUERY || kind == ZT_SQL_PG_SEND_EXECUTE) {
        const char *fn = ZSTR_VAL(ex->func->common.function_name);
        uint32_t nargs = ZEND_CALL_NUM_ARGS(ex);
        if (nargs >= 2) {
            zval *c = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(c);
            if (Z_TYPE_P(c) == IS_OBJECT) {
                conn_obj = Z_OBJ_P(c);
                conn_handle = conn_obj->handle;
                conn_kind = ZT_CONN_PGSQL;
                if (kind == ZT_SQL_PG_SEND_QUERY || kind == ZT_SQL_PG_SEND_EXECUTE) {
                    must_defer = true;
                }
                if ((strcasecmp(fn, "pg_query_params") == 0 || strcasecmp(fn, "pg_send_query_params") == 0
                    || kind == ZT_SQL_PG_EXECUTE || kind == ZT_SQL_PG_SEND_EXECUTE) && nargs >= 3) {
                    zval *p = ZEND_CALL_ARG(ex, 3);
                    ZVAL_DEREF(p);
                    if (Z_TYPE_P(p) == IS_ARRAY) direct_params = p;
                }
            }
        }
    }

    if (!conn_obj || conn_handle == 0 || !zt_explain_obj_is_live(conn_obj, conn_handle)) {
        return;
    }

    if (conn_kind == ZT_CONN_SQLITE3
        && ZTG(sqlite3_auth_conns)
        && zend_hash_index_exists(ZTG(sqlite3_auth_conns), zend_object_to_weakref_key(conn_obj))
    ) {
        return;
    }

    /* Resolve "pdo" driver via getAttribute() if PDO C headers were unavailable at compile time */
    const char *eff_driver = driver;
    if (conn_kind == ZT_CONN_PDO && strcmp(eff_driver, "pdo") == 0) {
        zt_explain_guard_t dg;
        zt_explain_guard_enter(&dg);
        eff_driver = zt_explain_pdo_driver_fallback(conn_obj);
        zt_explain_guard_leave(&dg);
    }
    /* Always defer MySQL PDO EXPLAINs just like mysqli so EXPLAIN's Note 1003 never
     * replaces application warnings visible via SHOW WARNINGS / @@warning_count. */
    if (conn_kind == ZT_CONN_PDO && strcmp(eff_driver, "mysql") == 0) {
        must_defer = true;
    }

    zt_strip_utf8_bom(&sql_str, &sql_len);
    size_t trim_len = 0;
    if (!zt_sql_is_safe_to_explain(sql_str, sql_len, eff_driver, &trim_len)) {
        return;
    }

    uint32_t conn_id = zt_explain_conn_id(conn_obj);
    if (conn_id == 0) {
        return;
    }

    /* Replaying a parameter object can run application code in __toString().
     * Keep the SQL event, but fail closed before cache lookup so an opaque object
     * cannot borrow a cached plan from a different scalar value. */
    if (direct_params) {
        zval *param;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(direct_params), param) {
            ZVAL_DEREF(param);
            if (Z_TYPE_P(param) > IS_STRING) return;
        } ZEND_HASH_FOREACH_END();
    }

    uint8_t pat_flags = zt_sql_pattern_flags(sql_str, trim_len, eff_driver);
    if (pat_flags != 0 && !direct_params && saved_params && saved_param_count > 0) {
        for (uint32_t i = 0; i < saved_param_count; i++) {
            if (saved_params[i].is_bind_param) {
                /* bindParam() binds by reference, so the snapshot captured at bind time
                 * may no longer reflect the pattern executed here. Fail closed. */
                return;
            }
        }
    }

    zt_explain_key_t key = zt_explain_build_key(
        conn_id, eff_driver, sql_str, trim_len, pat_flags,
        direct_params, saved_params, saved_param_count
    );
    ev->plan_hash = key.exact;

    int32_t existing = zt_explain_find_plan(key.exact);
    if (existing >= 0) {
        ev->plan_id = existing;
        return;
    }
    if (ZTG(sql_plan_count) >= ZT_MAX_SQL_PLANS) {
        return;
    }
    if (zt_explain_is_pending(key.exact)) {
        return;
    }

    int32_t fallback_plan_id = -1;
    uint64_t fallback_hash = 0;
    if (!zt_explain_should_probe(&key, &fallback_plan_id, &fallback_hash)) {
        if (fallback_plan_id >= 0) {
            ev->plan_id = fallback_plan_id;
        } else if (fallback_hash != 0) {
            ev->plan_hash = fallback_hash;
        }
        return;
    }

    if (must_defer) {
        zt_explain_enqueue(
            &key, conn_obj, conn_handle, conn_id, conn_kind, eff_driver,
            sql_str, trim_len, is_prepared, direct_params, saved_params, saved_param_count
        );
        return;
    }

    zt_explain_guard_t guard;
    zt_explain_guard_enter(&guard);

    int32_t plan_id = -1;
    if (conn_kind == ZT_CONN_PDO) {
        bool in_tx = strcmp(eff_driver, "sqlite") != 0 && zt_explain_pdo_in_tx(conn_obj);
        bool unbuf = !in_tx && strcmp(eff_driver, "mysql") == 0 && !zt_explain_pdo_mysql_is_buffered(conn_obj);
        if (in_tx || unbuf) {
            zt_explain_enqueue(
                &key, conn_obj, conn_handle, conn_id, conn_kind, eff_driver,
                sql_str, trim_len, is_prepared, direct_params, saved_params, saved_param_count
            );
        } else {
            plan_id = zt_explain_exec_pdo(
                conn_obj, eff_driver, &key, sql_str, trim_len,
                is_prepared, direct_params, saved_params, saved_param_count
            );
        }
    } else if (conn_kind == ZT_CONN_SQLITE3) {
        plan_id = zt_explain_exec_sqlite3(conn_obj, &key, sql_str, trim_len, is_prepared);
    } else if (conn_kind == ZT_CONN_MYSQLI) {
        bool in_tx = ZTG(mysqli_tx_conns)
            && zend_hash_index_exists(ZTG(mysqli_tx_conns), zend_object_to_weakref_key(conn_obj));
        if (in_tx) {
            zt_explain_enqueue(
                &key, conn_obj, conn_handle, conn_id, conn_kind, "mysql",
                sql_str, trim_len, is_prepared, direct_params, saved_params, saved_param_count
            );
        } else {
            plan_id = zt_explain_exec_mysqli(
                conn_obj, &key, sql_str, trim_len,
                direct_params, saved_params, saved_param_count
            );
        }
    } else if (conn_kind == ZT_CONN_PGSQL) {
        if (!zt_explain_pgsql_is_idle(conn_obj)) {
            zt_explain_enqueue(
                &key, conn_obj, conn_handle, conn_id, conn_kind, "pgsql",
                sql_str, trim_len, is_prepared, direct_params, saved_params, saved_param_count
            );
        } else {
            plan_id = zt_explain_exec_pgsql(
                conn_obj, &key, sql_str, trim_len,
                direct_params, saved_params, saved_param_count
            );
        }
    }

    zt_explain_guard_leave(&guard);

    if (plan_id >= 0) {
        ev->plan_id = plan_id;
    }
}

static void zt_explain_maybe_pre_close(zend_execute_data *ex) {
    if (!ZTG(explain_enabled) || ZTG(in_explain) || ZTG(pending_explain_count) == 0 || !ex || !ex->func || !ex->func->common.function_name) {
        return;
    }
    const char *fn = ZSTR_VAL(ex->func->common.function_name);
    zend_class_entry *scope = ex->func->common.scope;
    if (scope && strcasecmp(ZSTR_VAL(scope->name), "mysqli") == 0 && strcasecmp(fn, "close") == 0) {
        zend_object *conn = zt_sql_receiver(ex);
        if (conn) {
            zt_explain_drain_conn(conn);
        }
        return;
    }
    if (!scope && (strcasecmp(fn, "mysqli_close") == 0 || strcasecmp(fn, "pg_close") == 0) && ZEND_CALL_NUM_ARGS(ex) >= 1) {
        zval *c = ZEND_CALL_ARG(ex, 1);
        ZVAL_DEREF(c);
        if (Z_TYPE_P(c) == IS_OBJECT) {
            zt_explain_drain_conn(Z_OBJ_P(c));
        }
    }
}

/* ---- Lightweight Metadata Observer for PDO::prepare / bindValue / mysqli_stmt ---- */

static void zendtop_explain_meta_end(zend_execute_data *ex, zval *retval) {
    if (UNEXPECTED(ZTG(reading_curl_info) || ZTG(in_explain))) {
        return;
    }
    if (UNEXPECTED(!ZTG(active) && !ZTG(worker_armed))) {
        return;
    }
    if (UNEXPECTED(EG(exception) != NULL || !ex || !ex->func || !ex->func->common.function_name)) {
        return;
    }
    const char *fn = ZSTR_VAL(ex->func->common.function_name);
    zend_class_entry *scope = ex->func->common.scope;

    if (scope && strcasecmp(ZSTR_VAL(scope->name), "PDO") == 0) {
        if (strcasecmp(fn, "prepare") == 0 && retval && Z_TYPE_P(retval) == IS_OBJECT) {
            zend_object *pdo_obj = zt_sql_receiver(ex);
            if (pdo_obj) {
                zt_stmt_conn_put(Z_OBJ_HANDLE_P(retval), pdo_obj, pdo_obj->handle, ZT_CONN_PDO);
                zt_stmt_bind_del(Z_OBJ_HANDLE_P(retval));
            }
        }
        return;
    }
    if (!ZTG(explain_enabled)) {
        return;
    }
    if (scope && strcasecmp(ZSTR_VAL(scope->name), "PDOStatement") == 0) {
        bool is_bind_param = (strcasecmp(fn, "bindParam") == 0);
        if ((is_bind_param || strcasecmp(fn, "bindValue") == 0)
            && retval && Z_TYPE_P(retval) == IS_TRUE && ZEND_CALL_NUM_ARGS(ex) >= 2) {
            zend_object *stmt_obj = zt_sql_receiver(ex);
            if (stmt_obj) {
                int64_t ptype = 2; /* PDO::PARAM_STR */
                if (ZEND_CALL_NUM_ARGS(ex) >= 3) {
                    zval *t = ZEND_CALL_ARG(ex, 3);
                    ZVAL_DEREF(t);
                    if (Z_TYPE_P(t) == IS_LONG) ptype = (int64_t)Z_LVAL_P(t);
                }
                zt_stmt_bind_record_pdo(stmt_obj->handle, ZEND_CALL_ARG(ex, 1), ZEND_CALL_ARG(ex, 2), ptype, is_bind_param);
            }
        }
        return;
    }
    if (scope && strcasecmp(ZSTR_VAL(scope->name), "SQLite3") == 0) {
        zend_object *db_obj = zt_sql_receiver(ex);
        if (!db_obj) return;
        if (strcasecmp(fn, "setAuthorizer") == 0) {
            if (retval && Z_TYPE_P(retval) == IS_TRUE && ZEND_CALL_NUM_ARGS(ex) >= 1) {
                zval *cb = ZEND_CALL_ARG(ex, 1);
                ZVAL_DEREF(cb);
                if (Z_TYPE_P(cb) == IS_NULL) {
                    zt_weak_set_del(ZTG(sqlite3_auth_conns), db_obj);
                } else {
                    zt_weak_set_add(&ZTG(sqlite3_auth_conns), db_obj);
                }
            }
        } else if (strcasecmp(fn, "open") == 0 || strcasecmp(fn, "close") == 0) {
            zt_weak_set_del(ZTG(sqlite3_auth_conns), db_obj);
        }
        return;
    }
    if (scope && strcasecmp(ZSTR_VAL(scope->name), "mysqli_stmt") == 0) {
        zend_object *stmt_obj = zt_sql_receiver(ex);
        if (!stmt_obj) return;
        if (strcasecmp(fn, "bind_param") == 0 && retval && Z_TYPE_P(retval) == IS_TRUE) {
            zt_stmt_bind_record_mysqli(stmt_obj->handle, ex, 1, 2);
        }
        return;
    }
    if (!scope) {
        if (strcasecmp(fn, "mysqli_stmt_bind_param") == 0 && retval && Z_TYPE_P(retval) == IS_TRUE
            && ZEND_CALL_NUM_ARGS(ex) >= 3) {
            zval *s = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(s);
            if (Z_TYPE_P(s) == IS_OBJECT) {
                zt_stmt_bind_record_mysqli(Z_OBJ_HANDLE_P(s), ex, 2, 3);
            }
        } else if (ZTG(active) && ZTG(explain_enabled) && strcasecmp(fn, "pg_get_result") == 0 && ZEND_CALL_NUM_ARGS(ex) >= 1) {
            zval *c = ZEND_CALL_ARG(ex, 1);
            ZVAL_DEREF(c);
            if (Z_TYPE_P(c) == IS_OBJECT && (!retval || Z_TYPE_P(retval) == IS_FALSE)) {
                /* pg_get_result() returns false once all async results are consumed */
                zt_explain_drain_conn(Z_OBJ_P(c));
            }
        }
    }
}

static bool zt_is_explain_meta_func(zend_function *func) {
    if (func->type != ZEND_INTERNAL_FUNCTION || !func->common.function_name) {
        return false;
    }
    const char *fn = ZSTR_VAL(func->common.function_name);
    zend_class_entry *scope = func->common.scope;
    if (scope) {
        const char *cls = ZSTR_VAL(scope->name);
        if (strcasecmp(cls, "PDO") == 0 && strcasecmp(fn, "prepare") == 0) return true;
        if (strcasecmp(cls, "PDOStatement") == 0
            && (strcasecmp(fn, "bindValue") == 0 || strcasecmp(fn, "bindParam") == 0)) return true;
        if (strcasecmp(cls, "SQLite3") == 0
            && (strcasecmp(fn, "setAuthorizer") == 0
                || strcasecmp(fn, "open") == 0
                || strcasecmp(fn, "close") == 0)) return true;
        if (strcasecmp(cls, "mysqli_stmt") == 0 && strcasecmp(fn, "bind_param") == 0) return true;
        return false;
    }
    return strcasecmp(fn, "mysqli_stmt_bind_param") == 0
        || strcasecmp(fn, "pg_get_result") == 0;
}

#endif /* ZENDTOP_ZT_EXPLAIN_H */
