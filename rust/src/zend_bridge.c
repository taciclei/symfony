#include <php.h>
#include <ext/json/php_json.h>
#include <ext/standard/file.h>
#include <ext/standard/php_var.h>
#include <Zend/zend_smart_str.h>
#include <ext/standard/php_fopen_wrappers.h>
#include <main/php_memory_streams.h>
#include <main/SAPI.h>
#include <main/php_output.h>
#if PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80600 && (defined(HAVE_BUNDLED_PCRE) || __has_include(<pcre2.h>))
# include <ext/standard/basic_functions.h>
# include <ext/pcre/php_pcre.h>
# define SYMFONY_HAS_PCRE_CACHE 1
#endif
#include <Zend/zend_attributes.h>
#include <Zend/zend_observer.h>
#include <Zend/zend_closures.h>
#include <Zend/zend_enum.h>
#include <Zend/zend_exceptions.h>
#include <Zend/zend_execute.h>
#include <Zend/zend_frameless_function.h>
#include <Zend/zend_lazy_objects.h>

/* Zend macros are kept here; listener policy and traversal live in Rust. */
bool symfony_zend_has_exception(void)
{
    return EG(exception) != NULL;
}

bool symfony_zend_ascii_pcre(void);
bool symfony_zend_pcre_success(void)
{
#ifdef SYMFONY_HAS_PCRE_CACHE
    return symfony_zend_ascii_pcre() && PCRE_G(backtrack_limit) >= 1000000 && PCRE_G(recursion_limit) >= 100000 && !(PCRE_G(error_code) = 0);
#endif
    return false;
}
void symfony_zend_reference(zval *value, zval *result)
{
    ZVAL_MAKE_REF(value);
    ZVAL_COPY(result, value);
}

void symfony_zend_append_reference(zval *array, zval *result)
{
    ZVAL_DEREF(array);
    SEPARATE_ARRAY(array);
    zval value;
    ZVAL_NULL(&value);
    zval *slot = zend_hash_next_index_insert(Z_ARRVAL_P(array), &value);
    if (!slot) {
        zend_throw_error(NULL, "Cannot add element to the array as the next element is already occupied");
        return;
    }
    symfony_zend_reference(slot, result);
}

uint32_t symfony_zend_iter_init(zval *array)
{
    ZVAL_DEREF(array);
    SEPARATE_ARRAY(array);
    return zend_hash_iterator_add(Z_ARRVAL_P(array), 0);
}

bool symfony_zend_iter_next(uint32_t iterator, zval *array, zval *key, zval *result)
{
    ZVAL_DEREF(array);
    HashPosition pos = zend_hash_iterator_pos_ex(iterator, array);
    HashTable *ht = Z_ARRVAL_P(array);
    while (pos < ht->nNumUsed) {
        zval *value;
        zend_string *name = NULL;
        zend_ulong index = pos;
        if (HT_IS_PACKED(ht)) {
            value = &ht->arPacked[pos];
        } else {
            Bucket *bucket = &ht->arData[pos];
            value = &bucket->val;
            name = bucket->key;
            index = bucket->h;
        }
        ++pos;
        if (Z_TYPE_P(value) == IS_UNDEF) {
            continue;
        }
        EG(ht_iterators)[iterator].pos = pos;
        if (name) {
            ZVAL_STR_COPY(key, name);
        } else {
            ZVAL_LONG(key, (zend_long) index);
        }
        ZVAL_MAKE_REF(value);
        ZVAL_COPY(result, value);
        return true;
    }
    return false;
}

/* Resolve the public method on the actual receiver on every call. The name
 * is a lowercase literal supplied by Rust. No handler outlives the call. */
bool symfony_zend_call_public(const zval *receiver, const char *name, size_t length,
    uint32_t count, zval *arguments, zval *result)
{
    if (Z_TYPE_P(receiver) != IS_OBJECT) {
        return false;
    }
    zend_object *object = Z_OBJ_P(receiver);
    zend_function *method = zend_hash_str_find_ptr(&object->ce->function_table, name, length);
    if (!method || !(method->common.fn_flags & ZEND_ACC_PUBLIC)
        || (method->common.fn_flags & (ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT))) {
        return false;
    }
    zend_call_known_instance_method(method, object, result, count, arguments);
    return true;
}

/* An initialized public declared property without hooks. */
const zval *symfony_zend_public_slot(const zval *value, zend_string *name)
{
    zend_object *object = Z_OBJ_P(value);
    if (object->handlers->read_property != zend_std_read_property || zend_object_is_lazy(object)) {
        return NULL;
    }
    const zend_property_info *info = zend_hash_find_ptr(&object->ce->properties_info, name);
    if (!info || !(info->flags & ZEND_ACC_PUBLIC) || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_VIRTUAL)) || info->hooks) {
        return NULL;
    }
    const zval *slot = OBJ_PROP(object, info->offset);
    ZVAL_DEREF(slot);
    return Z_TYPE_P(slot) == IS_UNDEF ? NULL : slot;
}

/* Whether a method name ends with the property name, ignoring case and underscores. */
bool symfony_zend_property_method(const zval *value, const zend_string *name)
{
    zend_string *method;
    ZEND_HASH_MAP_FOREACH_STR_KEY(&Z_OBJCE_P(value)->function_table, method) {
        size_t left = ZSTR_LEN(method), right = ZSTR_LEN(name);
        while (right) {
            if (ZSTR_VAL(name)[right - 1] == '_') {
                --right;
            } else if (left && ZSTR_VAL(method)[left - 1] == '_') {
                --left;
            } else if (left && zend_tolower_ascii(ZSTR_VAL(name)[right - 1]) == ZSTR_VAL(method)[left - 1]) {
                --left;
                --right;
            } else {
                break;
            }
        }
        if (!right) {
            return true;
        }
    } ZEND_HASH_FOREACH_END();
    return false;
}

bool symfony_zend_closure_scope(const zval *closure, const char *name, size_t length)
{
    if (Z_TYPE_P(closure) != IS_OBJECT || Z_OBJCE_P(closure) != zend_ce_closure) {
        return false;
    }
    const zend_function *function = zend_get_closure_method_def(Z_OBJ_P(closure));
    return function->type == ZEND_USER_FUNCTION && function->common.scope
        && zend_string_equals_cstr(function->common.scope->name, name, length);
}

/* Link the public constructor and setter without autoloading anything.
 * Links expire with the current PHP request. */
typedef struct {
    zend_class_entry *type;
    zend_function *setter;
    uint32_t offset;
} symfony_bag_binding;

static zend_always_inline bool request_bag_owner(const zend_class_entry *ce)
{
    return ce->type == ZEND_USER_CLASS
        && zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpFoundation\\Request");
}

bool symfony_zend_is_request(const zval *value)
{
    if (Z_TYPE_P(value) != IS_OBJECT) {
        return false;
    }
    for (const zend_class_entry *ce = Z_OBJCE_P(value); ce; ce = ce->parent) {
        if (request_bag_owner(ce)) {
            return true;
        }
    }
    return false;
}

bool symfony_zend_bag_bind(const zval *receiver, const char *name, size_t length, symfony_bag_binding *link, bool cloning)
{
    zend_object *object = Z_OBJ_P(receiver);
    zend_class_entry *ce = object->ce;
    zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, name, length);
    if (!info || !request_bag_owner(info->ce) || !info->hooks || !info->hooks[ZEND_PROPERTY_HOOK_SET]
        || !(info->flags & ZEND_ACC_PUBLIC) || !ZEND_TYPE_HAS_NAME(info->type)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY | ZEND_ACC_PRIVATE_SET | ZEND_ACC_PROTECTED_SET))
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || (cloning && info->hooks[ZEND_PROPERTY_HOOK_GET])
        || (!cloning && Z_TYPE_P(OBJ_PROP(object, info->offset)) != IS_UNDEF)) {
        return false;
    }
    zend_string *class_name = ZEND_TYPE_NAME(info->type);
    zend_class_entry *type = ZSTR_HAS_CE_CACHE(class_name) ? ZSTR_GET_CE_CACHE(class_name) : NULL;
    if (!type) {
        type = zend_lookup_class_ex(class_name, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    }
    if (!type || type->type != ZEND_USER_CLASS || type->create_object || (cloning && (type->clone || type->destructor))
        || (type->ce_flags & ZEND_ACC_UNINSTANTIABLE)
        || !type->constructor || !(type->constructor->common.fn_flags & ZEND_ACC_PUBLIC)
        || type->constructor->common.num_args != 1 || ARG_SHOULD_BE_SENT_BY_REF(type->constructor, 1)) {
        return false;
    }
    link->offset = info->offset;
    link->type = type;
    link->setter = info->hooks[ZEND_PROPERTY_HOOK_SET];
    return true;
}

static PHP_METHOD(ParameterBagConstructor, __construct);
static bool initialize_parameters(zend_object *object, const zval *parameters);

bool symfony_zend_bag_publish(const zval *receiver, const symfony_bag_binding *link, const zval *parameters)
{
    zval bag, argument;
    if (object_init_ex(&bag, link->type) == FAILURE) {
        return false;
    }
    /* Reuse the native promoted-property write only for the identical
     * internal constructor. Preloaded and user constructors still run. */
    const zend_function *constructor = link->type->constructor;
    if (constructor->type != ZEND_INTERNAL_FUNCTION
        || constructor->internal_function.handler != zim_ParameterBagConstructor___construct
        || !initialize_parameters(Z_OBJ(bag), parameters)) {
        /* The PHP frame owns the array until the by-value call returns. */
        ZVAL_COPY_VALUE(&argument, parameters);
        zend_call_known_instance_method_with_1_params(link->type->constructor, Z_OBJ(bag), NULL, &argument);
    }
    if (EG(exception)) {
        zend_object_store_ctor_failed(Z_OBJ(bag));
    } else {
        zend_call_known_instance_method_with_1_params(link->setter, Z_OBJ_P(receiver), NULL, &bag);
    }
    zval_ptr_dtor(&bag);
    return !EG(exception);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(request_bag_args, 0, 7, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, receiver, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, body, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, query, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, attributes, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, cookies, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, files, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, server, IS_MIXED, 0)
ZEND_END_ARG_INFO()

extern bool symfony_request_bags(const zval *args);

static PHP_FUNCTION(symfony_rust_request_bags)
{
    if (UNEXPECTED(ZEND_NUM_ARGS() != 7)) {
        zend_wrong_parameters_count_error(7, 7);
        return;
    }
    /* The seven by-value arguments are contiguous and rooted by Zend. */
    RETURN_BOOL(symfony_request_bags(ZEND_CALL_ARG(execute_data, 1)));
}

extern bool symfony_request_replacements(const zval *args);

static PHP_FUNCTION(symfony_rust_request_replacements)
{
    if (UNEXPECTED(ZEND_NUM_ARGS() != 7)) {
        zend_wrong_parameters_count_error(7, 7);
        return;
    }
    RETURN_BOOL(symfony_request_replacements(ZEND_CALL_ARG(execute_data, 1)));
}

/* Borrow a concrete, initialized property without materializing a properties
 * table. Use only metadata from this object's class, never fixed offsets. */
static const zval *declared_field(const zval *receiver, const char *name, size_t length, bool private_only)
{
    if (Z_TYPE_P(receiver) != IS_OBJECT) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(receiver);
    if (object->ce->type != ZEND_USER_CLASS || zend_object_is_lazy(object)) {
        return NULL;
    }
    zend_property_info *info = zend_hash_str_find_ptr(&object->ce->properties_info, name, length);
    if (!info || info->ce != object->ce || (info->flags & ZEND_ACC_STATIC)
        || (private_only && !(info->flags & ZEND_ACC_PRIVATE))
        || (info->hooks && (private_only || info->hooks[ZEND_PROPERTY_HOOK_GET]))
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return NULL;
    }
    const zval *field = OBJ_PROP(object, info->offset);
    return Z_TYPE_P(field) == IS_UNDEF ? NULL : field;
}

const zval *symfony_zend_private_field(const zval *receiver, const char *name, size_t length)
{
    return declared_field(receiver, name, length, true);
}

/* The slot that the nearest class of the receiver declares. */
const zval *symfony_zend_inherited_field(const zval *receiver, const char *name, size_t length)
{
    zend_object *object = Z_OBJ_P(receiver);
    for (const zend_class_entry *ce = object->ce; ce && !zend_object_is_lazy(object); ce = ce->parent) {
        const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, name, length);
        if (info && info->ce == ce && !(info->flags & ZEND_ACC_STATIC) && !info->hooks) {
            return OBJ_PROP(object, info->offset);
        }
    }
    return NULL;
}

/* Exact owners only. A set hook does not change a read of a backed field. */
const zval *symfony_zend_read_field(const zval *receiver, const char *class_name,
    size_t class_length, const char *name, size_t length)
{
    if (Z_TYPE_P(receiver) != IS_OBJECT
        || !zend_string_equals_cstr(Z_OBJCE_P(receiver)->name, class_name, class_length)) {
        return NULL;
    }
    return declared_field(receiver, name, length, false);
}

/* Use the closure's own handler, receiver and called scope. Keep the
 * function cache on the stack, including during recursive invocations. */
bool symfony_zend_call_closure(const zval *reader, uint32_t count, zval *arguments, zval *result)
{
    if (Z_TYPE_P(reader) != IS_OBJECT || Z_OBJCE_P(reader) != zend_ce_closure) {
        return false;
    }
    zend_object *closure = Z_OBJ_P(reader);
    zend_fcall_info_cache fcc = {0};
    if (closure->handlers->get_closure(closure, &fcc.called_scope, &fcc.function_handler,
            &fcc.object, false) != SUCCESS) {
        return false;
    }
    zend_call_known_fcc(&fcc, result, count, arguments, NULL);
    return true;
}

/* Duplicate a dense named array of null slots, with the head followed by a
 * packed list of values. No callback or release of an existing value occurs. */
bool symfony_zend_fill_template(const HashTable *shape, const zval *head,
    const HashTable *tail, uint32_t count, zval *result)
{
    if (!count || HT_IS_PACKED(shape) || !HT_IS_PACKED(tail)
        || shape->nNumUsed != count || shape->nNumOfElements != count
        || tail->nNumUsed != count - 1 || tail->nNumOfElements != count - 1) {
        return false;
    }
    for (uint32_t i = 0; i < count; ++i) {
        if (Z_TYPE(shape->arData[i].val) != IS_NULL || !shape->arData[i].key) {
            return false;
        }
    }
    HashTable *values = zend_array_dup((HashTable *) shape);
    ZVAL_COPY_DEREF(&values->arData[0].val, (zval *) head);
    for (uint32_t i = 1; i < count; ++i) {
        ZVAL_COPY_DEREF(&values->arData[i].val, &tail->arPacked[i - 1]);
    }
    ZVAL_ARR(result, values);
    return true;
}

bool symfony_zend_is_lazy(const zval *value)
{
    return Z_TYPE_P(value) == IS_OBJECT && zend_object_is_lazy(Z_OBJ_P(value));
}

/* Borrow one live pair. Callers must copy both values before running
 * PCRE or invoking a PHP handler that can change the source arrays. */
bool symfony_zend_next_pair(const HashTable *source, const HashTable *other,
    uint32_t *position, const zval **left, const zval **right)
{
    while (*position < source->nNumUsed) {
        uint32_t i = (*position)++;
        zval *value;
        zval *match;
        if (HT_IS_PACKED(source)) {
            value = &source->arPacked[i];
            if (Z_TYPE_P(value) == IS_UNDEF) {
                continue;
            }
            match = zend_hash_index_find(other, i);
        } else {
            Bucket *bucket = &source->arData[i];
            value = &bucket->val;
            if (Z_TYPE_P(value) == IS_UNDEF) {
                continue;
            }
            match = bucket->key
                ? zend_hash_find(other, bucket->key)
                : zend_hash_index_find(other, bucket->h);
        }
        if (!match) {
            return false;
        }
        ZVAL_DEREF(match);
        if (Z_TYPE_P(match) != IS_STRING) {
            return false;
        }
        ZVAL_DEREF(value);
        *left = value;
        *right = match;
        return true;
    }
    return false;
}

void symfony_zend_iter_destroy(uint32_t iterator)
{
    zend_hash_iterator_del(iterator);
}

void symfony_zend_assign_index(zval *array, zend_long index, zval *value)
{
    ZVAL_DEREF(array);
    SEPARATE_ARRAY(array);
    zval *slot = zend_hash_index_find(Z_ARRVAL_P(array), index);
    if (slot) {
        zend_assign_to_variable(slot, value, IS_CV, false);
    } else {
        zval copy;
        ZVAL_COPY_DEREF(&copy, value);
        zend_hash_index_add_new(Z_ARRVAL_P(array), index, &copy);
    }
}

void symfony_zend_assign(zval *reference, zval *value)
{
    zend_assign_to_variable(reference, value, IS_CV, false);
}

bool symfony_zend_is_closure(zval *value)
{
    ZVAL_DEREF(value);
    return Z_TYPE_P(value) == IS_OBJECT && Z_OBJCE_P(value) == zend_ce_closure;
}

int symfony_zend_compare(zval *left, zval *right)
{
    ZVAL_DEREF(left);
    ZVAL_DEREF(right);
    return zend_compare(left, right);
}

void symfony_zend_sort(zval *array, bucket_compare_func_t compare)
{
    ZVAL_DEREF(array);
    SEPARATE_ARRAY(array);
    zend_hash_sort(Z_ARRVAL_P(array), compare, false);
}

void symfony_zend_read_offset(zval *value, zval *key, zval *result, bool silent)
{
    ZVAL_DEREF(value);
    zend_fetch_dimension_const(result, value, key, silent ? BP_VAR_IS : BP_VAR_R);
}

bool symfony_zend_isset_string(zval *value, zval *key)
{
    ZVAL_DEREF(value);
    if (Z_TYPE_P(value) == IS_OBJECT) {
        return Z_OBJ_HT_P(value)->has_dimension(Z_OBJ_P(value), key, 0);
    }
    if (Z_TYPE_P(value) == IS_ARRAY) {
        zval *slot = zend_symtable_find(Z_ARRVAL_P(value), Z_STR_P(key));
        if (slot) {
            ZVAL_DEREF(slot);
            return Z_TYPE_P(slot) != IS_NULL && Z_TYPE_P(slot) != IS_UNDEF;
        }
    }
    return false;
}

bool symfony_zend_array_cast_nonempty(zval *value)
{
    zval array;
    ZVAL_COPY_DEREF(&array, value);
    convert_to_array(&array);
    bool result = Z_TYPE(array) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL(array)) != 0;
    zval_ptr_dtor(&array);
    return result;
}

void symfony_zend_assign_key(zval *array, zval *key, zval *value)
{
    ZVAL_DEREF(array);
    SEPARATE_ARRAY(array);
    zval *slot = Z_TYPE_P(key) == IS_LONG
        ? zend_hash_index_find(Z_ARRVAL_P(array), Z_LVAL_P(key))
        : zend_symtable_find(Z_ARRVAL_P(array), Z_STR_P(key));
    if (slot) {
        zend_assign_to_variable(slot, value, IS_CV, false);
    } else {
        zval copy;
        ZVAL_COPY_DEREF(&copy, value);
        if (Z_TYPE_P(key) == IS_LONG) {
            zend_hash_index_add_new(Z_ARRVAL_P(array), Z_LVAL_P(key), &copy);
        } else {
            zend_symtable_add_new(Z_ARRVAL_P(array), Z_STR_P(key), &copy);
        }
    }
}

void symfony_zend_cast_array(zval *value)
{
    convert_to_array(value);
}

void symfony_zend_cast_string(zval *value)
{
    convert_to_string(value);
}

void symfony_zend_array_key(zval *value, zval *result)
{
    zval array, empty;
    array_init(&array);
    ZVAL_NULL(&empty);
    if (array_set_zval_key(Z_ARRVAL(array), value, &empty) == SUCCESS) {
        zend_hash_get_current_key_zval(Z_ARRVAL(array), result);
    }
    zval_ptr_dtor(&array);
}

void symfony_zend_bitwise(zval *value, zend_long mask, zval *result, bool use_or)
{
    zval operand;
    ZVAL_LONG(&operand, mask);
    if (use_or) {
        bitwise_or_function(result, value, &operand);
    } else {
        bitwise_and_function(result, value, &operand);
    }
}

/* PHP 8.5 keys compiled patterns by LC_CTYPE and the complete framed pattern.
 * Mirror pcre_get_compiled_regex_cache_ex only for an existing entry. Let
 * preg_match compile on misses so diagnostics still originate in PHP. */
static bool match_cached(const zval *pattern, const zval *subject, zval *result, zval *captures)
{
#ifdef SYMFONY_HAS_PCRE_CACHE
    if (ZEND_OBSERVER_ENABLED || zend_execute_internal || Z_TYPE_P(pattern) != IS_STRING
        || Z_TYPE_P(subject) != IS_STRING) {
        return false;
    }
    zend_string *key = Z_STR_P(pattern);
    zend_string *locale = BG(ctype_string);
    if (locale) {
        key = zend_string_concat2(ZSTR_VAL(locale), ZSTR_LEN(locale), ZSTR_VAL(key), ZSTR_LEN(key));
    }
    zval *entry = zend_hash_find(&PCRE_G(pcre_cache), key);
    if (locale) {
        zend_string_release(key);
    }
    if (!entry || Z_TYPE_P(entry) != IS_PTR || !Z_PTR_P(entry)) {
        return false;
    }
    pcre_cache_entry *compiled = Z_PTR_P(entry);
    php_pcre_pce_incref(compiled);
    php_pcre_match_impl(compiled, Z_STR_P(subject), result, captures, false, 0, 0);
    php_pcre_pce_decref(compiled);
    return true;
#else
    (void) pattern;
    (void) subject;
    (void) result;
    (void) captures;
    return false;
#endif
}

bool symfony_zend_match_cached(const zval *pattern, const zval *subject, zval *result)
{
    return match_cached(pattern, subject, result, NULL);
}

static zend_always_inline bool regular_pcre_settings(void)
{
#ifdef SYMFONY_HAS_PCRE_CACHE
    return !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && PCRE_G(backtrack_limit) == 1000000 && PCRE_G(recursion_limit) == 100000;
#else
    return false;
#endif
}

/* Only skip a successful, bounded PCRE call when this cannot hide an
 * earlier error, a configured resource limit or an execution observer. */
bool symfony_zend_pcre_defaults(void)
{
#ifdef SYMFONY_HAS_PCRE_CACHE
    return regular_pcre_settings() && PCRE_G(error_code) == PHP_PCRE_NO_ERROR;
#else
    return false;
#endif
}

/* Expose contiguous storage only for the lifetime of a read-only borrow. */
const zval *symfony_zend_packed_values(const HashTable *array)
{
    return HT_IS_PACKED(array) && array->nNumUsed == array->nNumOfElements
        ? array->arPacked : NULL;
}

const Bucket *symfony_zend_dense_buckets(const HashTable *array)
{
    return !HT_IS_PACKED(array) && array->nNumUsed == array->nNumOfElements
        ? array->arData : NULL;
}

/* The caller owns a fresh array. Use Zend's numeric-string key rules for
 * both raw values and the one-element lists used by HeaderBag. Like strtr(),
 * keep the source string if it already is the normalized name. */
void symfony_zend_header_insert(HashTable *result, zend_string *source, const char *name, size_t length,
    const zval *value, bool as_list)
{
    zval copy;
    ZVAL_COPY(&copy, value);
    if (as_list) {
        zval list;
        array_init_size(&list, 1);
        zend_hash_next_index_insert_new(Z_ARRVAL(list), &copy);
        ZVAL_COPY_VALUE(&copy, &list);
    }
    if (source && zend_string_equals_cstr(source, name, length)) {
        zend_symtable_update(result, source, &copy);
    } else {
        zend_symtable_str_update(result, name, length, &copy);
    }
}

ZEND_TLS uint32_t header_map_functions;

extern void symfony_header_map(const HashTable *parts, zval *output);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(header_map_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, parts, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

/* Keep the ordinary frame and parameter redaction for invalid calls. */
static PHP_FUNCTION(symfony_rust_header_utils_map)
{
    zval *parts;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ZVAL(parts)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(parts);
    if (UNEXPECTED(Z_TYPE_P(parts) != IS_ARRAY)) {
        zend_type_error("Invalid value given for argument `parts`.");
        RETURN_THROWS();
    }
    ZVAL_NULL(return_value);
    /* A new declaration can change strtolower resolution. Cache only the
     * successful check, never a function pointer or a user callback. */
    if (UNEXPECTED(header_map_functions != EG(function_table)->nNumUsed)) {
        if (zend_hash_str_exists(EG(function_table), ZEND_STRL("symfony\\component\\httpfoundation\\strtolower"))) {
            return;
        }
        const zend_function *lower = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("strtolower"));
        if (!lower || lower->type != ZEND_INTERNAL_FUNCTION) {
            return;
        }
        header_map_functions = EG(function_table)->nNumUsed;
    }
    symfony_header_map(Z_ARRVAL_P(parts), return_value);
}

void symfony_zend_lower_key(HashTable *result, const zval *name, const zval *value)
{
    zend_string *key = zend_string_tolower(Z_STR_P(name));
    zval copy;
    ZVAL_COPY(&copy, value);
    zend_symtable_update(result, key, &copy);
    zend_string_release(key);
}

/* Provide the same Rust lookup to ordinary calls and Zend's direct opcode.
 * The module builder currently has no API for frameless entries. */
typedef struct {
    const zval *value;
    bool warn_if_missing;
} symfony_stack_read_t;

extern symfony_stack_read_t symfony_stack_read(const HashTable *requests, const zval *packed, int64_t offset);

/* The lookup helper exposes false for a missing main key. The status
 * lets method adapters distinguish that warning from a real false value. */
static zend_always_inline bool symfony_stack_select(zval *result, HashTable *requests, zend_long offset)
{
    symfony_stack_read_t read = symfony_stack_read(requests, symfony_zend_packed_values(requests), offset);
    if (read.value) {
        ZVAL_COPY_DEREF(result, (zval *) read.value);
    } else if (read.warn_if_missing) {
        ZVAL_FALSE(result);
        return false;
    } else {
        ZVAL_NULL(result);
    }
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(stack_lookup_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, requests, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, offset, IS_LONG, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_stack_lookup)
{
    HashTable *requests;
    zend_long offset;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ARRAY_HT(requests)
        Z_PARAM_LONG(offset)
    ZEND_PARSE_PARAMETERS_END();
    symfony_stack_select(return_value, requests, offset);
}

typedef struct {
    zend_class_entry *type;
    zend_function *check;
    uint32_t stopped;
} symfony_propagation;

#define SF_PROPAGATION_SLOTS 8

typedef struct {
    zend_class_entry *owner;
    uint32_t listeners, sorted, removed, optimized;
    bool native_dispatch;
    /* The last subclass, with its virtual read and call hooks. */
    zend_class_entry *derived;
    zend_function *read, *call;
    /* Lambda declarations owned by optimizeListeners(). */
    zend_function *lazy, *convert;
    uint8_t next;
    symfony_propagation propagation[SF_PROPAGATION_SLOTS];
} symfony_event_layout;
ZEND_TLS symfony_event_layout event_slots;
typedef struct {
    zend_class_entry *owner;
    uint32_t name, variadic, nullable, type, declared, value, attributes;
} symfony_argument_layout;
ZEND_TLS symfony_argument_layout argument_slots;
ZEND_TLS zend_class_entry *generic_owner;
ZEND_TLS uint32_t argument_slot;

/* RequestStack has one declared field. Check its private mangled name and
 * the runtime offset before borrowing it. A different layout, any hooks,
 * an uninitialized slot or a lazy object requires normal PHP access. */
ZEND_TLS zend_class_entry *stack_owner;
ZEND_TLS zend_class_entry *stack_request_class;
ZEND_TLS uint32_t stack_offset;
/* Index by the offset in STACK_METHODS plus one, including pop at -1. */
ZEND_TLS const zend_function *stack_readers[4];

static bool stack_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || ce->default_properties_count != 1
        || !ce->properties_info_table) {
        return false;
    }
    const zend_property_info *info = ce->properties_info_table[0];
    if (!info || info->ce != ce || info->hooks || (info->flags & (ZEND_ACC_READONLY | ZEND_ACC_STATIC))
        || !(info->flags & ZEND_ACC_PRIVATE) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || !zend_string_equals_literal(info->name, "\0Symfony\\Component\\HttpFoundation\\RequestStack\0requests")) {
        return false;
    }
    stack_owner = ce;
    stack_offset = info->offset;
    return true;
}

static zend_always_inline zval *stack_field(const zval *stack)
{
    ZVAL_DEREF(stack);
    if (UNEXPECTED(Z_TYPE_P(stack) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(stack)))) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(stack);
    if (UNEXPECTED(object->ce != stack_owner) && !stack_layout(object->ce)) {
        return NULL;
    }
    zval *field = OBJ_PROP(object, stack_offset);
    return Z_TYPE_P(field) == IS_ARRAY ? field : NULL;
}

/* Like a property read opcode, remember only the verified class and offset.
 * Zend owns its class table for this request. A lazy proxy must initialize
 * through the PHP reader before any slot can be inspected. */
typedef struct {
    zend_class_entry *owner, *refused[3][4];
    uint32_t method, server, headers, query, body, allowed, enabled;
    uint32_t functions;
    uint32_t proxies, mask, literals, regexps, trusted_cache, network_functions;
    zend_class_entry *ip_utils;
    uint32_t checked_ips;
    uint32_t attributes, format, preferred, accepted, formats, accept_functions;
    uint8_t accept_sites[2];
    uint32_t content, body_functions, safe_content;
    uint32_t cookies, render_functions;
    uint32_t languages, charsets, encodings, base_path, language_functions, cache_control;
    uint32_t path_functions, request_uri, path_info, iis_rewrite, query_functions;
    bool preference_layout;
    /* One verified subclass per request. Never retain object pointers here. */
    zend_class_entry *format_inheritor, *method_inheritor, *method_dispatcher;
    zend_function *method_matches;
    zval *structured_suffixes;
    uint32_t suffix_functions;
    uint8_t suffix_sites;
} symfony_http_layout;
ZEND_TLS symfony_http_layout http_slots;

/* A child keeps the slots of the original class if it overrides no reader,
 * no writer, or none of the methods that a dispatched method calls itself. */
enum header_use { SF_READS, SF_WRITES, SF_OWN };
extern zend_class_entry *symfony_inherited_base(zend_class_entry *ce, uint8_t use);

static zend_always_inline zend_class_entry *inherited_base(zend_class_entry *ce, uint8_t use)
{
    zend_class_entry **refused = &http_slots.refused[use][(uintptr_t) ce / sizeof(*ce) % 4], *base;
    if (*refused == ce) {
        return NULL;
    }
    base = symfony_inherited_base(ce, use);
    if (!base) {
        *refused = ce;
    }
    return base;
}

/* Indexed by absolute. Zero initializes the Rust Bound::Cold state. */
ZEND_TLS uint8_t url_bindings[2];
enum request_adapter {
    SF_REQUEST_FORMAT, SF_REQUEST_PREFERRED, SF_REQUEST_DEFAULT_LOCALE, SF_REQUEST_LOCALE, SF_REQUEST_SUFFIX,
    SF_STACK_RESET, SF_REQUEST_SESSION, SF_REQUEST_HAS_SESSION, SF_STACK_SESSION,
    SF_SET_FORMAT, SF_GET_MIME_TYPES, SF_REQUEST_ADAPTER_COUNT
};
ZEND_TLS const zend_function *request_adapters[SF_REQUEST_ADAPTER_COUNT];
typedef struct {
    const zend_function *method;
    zif_handler handler;
    zend_class_entry *layout;
    uint32_t offset;
    int type;
} symfony_read_binding;
ZEND_TLS symfony_read_binding request_readers[32];
typedef struct {
    zend_class_entry *owner;
    uint32_t current, fallback;
    zend_function *setter;
} symfony_locale_layout;
ZEND_TLS symfony_locale_layout locale_slots;
ZEND_TLS zend_class_entry *session_owner;
ZEND_TLS zend_class_entry *session_method_owner;
ZEND_TLS const zend_property_info *session_property;
ZEND_TLS uint32_t session_method_offset;
ZEND_TLS zend_function *session_setter;
ZEND_TLS zend_class_entry *session_exception;
ZEND_TLS zend_function *session_constructor;
ZEND_TLS zend_class_entry *session_interface;
static zend_string *session_missing_message;
static zend_string *session_exception_name;
ZEND_TLS uint32_t session_offset;
ZEND_TLS zend_class_entry *parameter_bag;
ZEND_TLS zend_class_entry *inherited_bag;
ZEND_TLS zend_class_entry *input_bag;
ZEND_TLS zend_class_entry *server_bag;
ZEND_TLS zend_class_entry *header_bag;
ZEND_TLS zend_class_entry *response_bag;
typedef struct {
    zend_class_entry *owner, *json, *cookie, *writer;
    uint32_t cookie_fields[11];
    uint32_t status, text, texts, version, headers, content, charset;
    uint32_t header_names, computed, control, tokens, functions;
} symfony_response_layout;
ZEND_TLS symfony_response_layout response_slots;
/* Only class entries and bounded string pairs can survive a match.
 * No object, attribute array or expression context is retained. */
typedef struct {
    zend_string *raw, *decoded;
} symfony_matcher_path;
ZEND_TLS symfony_matcher_path matcher_paths[2];
typedef struct {
    zend_string *source, *pattern;
} symfony_path_frame;
ZEND_TLS symfony_path_frame path_frames[2];
typedef struct {
    const zend_class_entry *type;
    bool direct;
} symfony_matcher_reader;
ZEND_TLS symfony_matcher_reader matcher_types[16];
ZEND_TLS uint32_t matcher_known;
ZEND_TLS struct {
    const zend_class_entry *owner;
    uint32_t id, deprecation;
} route_alias_slots;
ZEND_TLS struct {
    const zend_class_entry *owner;
    const zend_function *defaults, *options, *set_defaults, *set_options;
    const zend_function *requirements, *set_requirements, *sanitize;
    uint32_t defaults_offset, options_offset, requirements_offset, schemes_offset, compiled_offset;
    uint32_t methods_offset, condition_offset;
} route_value_fields;
ZEND_TLS struct {
    zend_class_entry *owner;
    const zend_function *add, *get;
    uint32_t offsets[3];
    bool builtin_search;
} route_import_fields;
ZEND_TLS struct {
    zend_class_entry *owner;
    uint32_t offset;
} compiled_prefix;
ZEND_TLS struct {
    zend_class_entry *owner;
    uint32_t offset, http_port, https_port;
} compiled_context;
/* Request-local array of [string, bool] pairs. No objects or callbacks. */
ZEND_TLS zend_array *route_expressions;
ZEND_TLS zend_class_entry *status_class;
ZEND_TLS zend_class_entry *exception_status_class;
/* Shared with dependency_injection::lookup::direct::Layout. */
_Static_assert(ZEND_USER_CLASS == 2 && ZEND_VIRTUAL_PROPERTY_OFFSET == UINT32_MAX,
    "The Rust container layout expects Zend user classes and virtual property offsets.");
typedef struct {
    zend_class_entry *owner, *container;
    uint32_t aliases, services, files, methods, factories, maker, loading, privates;
} symfony_container_fields;
ZEND_TLS symfony_container_fields container_slots;


ZEND_TLS uint8_t parameter_patterns_ready;
ZEND_TLS uint8_t parameter_replace_ready;
ZEND_TLS uint8_t config_key_sites;
ZEND_TLS bool config_group_ready;
typedef struct {
    zend_class_entry *ce;
    uint32_t required, deprecation, validators, attributes, handling;
    uint32_t normalizers, equivalents, name;
    uint32_t declared, value, allow_empty, nullable, min, max;
} config_child_layout;

ZEND_TLS struct {
    config_child_layout layouts[7];
    zend_class_entry *base;
    uint32_t placeholders, prefixes;
} config_nodes;

ZEND_TLS struct {
    zend_class_entry *ce;
    uint32_t prototype, key, remove, overrides;
    bool keys_bound;
} config_prototypes;

ZEND_TLS struct {
    zend_class_entry *resource, *self_checking, *skipping, *checker;
    uint32_t skipped_types, cache;
    zend_class_entry *classes[5];
    uint32_t offsets[5];
    bool tracking_bound;
} config_resources;

ZEND_TLS struct {
    zend_class_entry *node;
    uint32_t offsets[5];
    bool processor, key_bound;
} config_arrays;
ZEND_TLS struct {
    zend_class_entry *reference, *typed, *definition, *child;
    uint32_t id, behavior, type, tags, inner, decoration, decorated;
    uint32_t synthetic, abstract_flag, arguments, properties, calls, changes;
    uint32_t factory, class_name, configurator, bindings;
    uint32_t name, attributes;
    bool plain_writer, typed_writer;
    bool factory_bound, resource_bound;
    bool bound;
    int argument_sites, binding_sites;
    uint32_t constraint_sites;
    uint8_t dumper_sites;
} reference_layout;
ZEND_TLS struct {
    zend_class_entry *pass, *arguments[3];
    uint32_t definitions, aliases, only, proxy, values[3];
    uint32_t graph, current, value, constructor, multi, expression;
    zend_function *clear;
    bool writer;
} analysis_layout;
ZEND_TLS struct {
    zend_class_entry *dumper;
    zend_class_entry *env_argument, *frozen;
    uint32_t parameters, dynamic, deprecated, required;
    uint32_t env_value, env_default, env_stringable;
    uint32_t container, reserved, calls, circular, shared;
    uint32_t star, autowired, sorted, used, preload;
    bool sprintf_bound, filter_bound;
    uint32_t single, methods, files, factories, tag, exported, directory, locals, plan, depth, located;
} inline_slots;
ZEND_TLS struct {
    zend_class_entry *builder, *alias, *definition;
    uint32_t aliases, definitions, id, deprecation, bag, visibility, compiled, removed;
    uint32_t setter_functions;
    zend_class_entry *tag_owner;
    uint32_t used_tags, tag_offset;
    bool parent_listed, builder_listed, tags_listed, unused_listed, behavior_bound;
} alias_layout;
ZEND_TLS struct {
    zend_class_entry *node, *edge, *graph;
    uint32_t id, value, edges, incoming, target, source, lazy, weak, nodes;
} cycle_layout;

ZEND_TLS struct {
    zend_class_entry *owner, *builder, *compiler, *contract;
    uint32_t merge, phase[5], extensions, compiler_slot, config_slot;
    bool merged, sorted;
} pass_config;

ZEND_TLS struct {
    zend_class_entry *base, *child, *parameter, *argument_bag;
    uint32_t parameters, deprecated, non_empty, resolved, parameter_id;
    bool log_bound, resolution_bound, alias_contains, alias_env, runtime_env, setter_conditions, setter_text, receiver_text, expression_unescape;
    uint32_t constructor_functions;
} build_bag;

ZEND_TLS bool autowire_bound[5];
ZEND_TLS uint8_t rule_bound[3];
ZEND_TLS struct {
    zend_class_entry *owner;
    uint32_t automatic, abstract_service, tags;
    bool targets_bound, lookup_bound, decorator_filters, decorator_order_bound;
} attribute_layout;
ZEND_TLS struct {
    zend_class_entry *owner;
    uint32_t errors, synthetic, is_public, abstract_service, class_name, tags, deprecation;
    uint32_t file, lazy;
    bool trivial_bound;
    zend_class_entry *reader;
    bool inherited;
} validity_layout;
ZEND_TLS struct {
    zend_class_entry *target;
    zend_class_entry *child;
    uint32_t offsets[2];
    int bound;
} inheritance_layout;
ZEND_TLS const zend_function *export_readers[3 + 16];

ZEND_TLS struct {
    zend_class_entry *lazy, *proxy, *shutdown, *container;
    uint32_t classes;
} reset_contracts;
ZEND_TLS const zend_property_info *response_status_info;
ZEND_TLS const zend_property_info *response_headers_info;
ZEND_TLS const zend_property_info *raw_directives;
ZEND_TLS const zend_property_info *computed_directives;
ZEND_TLS uint32_t header_offset;
ZEND_TLS uint32_t response_header_offset;
ZEND_TLS uint32_t response_cookie_offset;

ZEND_TLS struct {
    zend_class_entry *request, *chain, *source, *other;
    zend_function *read, *reset, *alternate, *scoped;
} limiter_slots;

void symfony_route_generator_reset(void);
int symfony_zend_reset_read_slots(int type, int module_number)
{
    symfony_route_generator_reset();
    (void) type;
    (void) module_number;
    http_slots = (symfony_http_layout) {0};
    memset(&limiter_slots, 0, sizeof(limiter_slots));
    response_slots = (symfony_response_layout) {0};
    status_class = NULL;
    exception_status_class = NULL;
    container_slots.owner = NULL;
    parameter_patterns_ready = 0;
    parameter_replace_ready = 0;
    config_key_sites = 0;
    config_group_ready = false;
    memset(&config_nodes, 0, sizeof(config_nodes));
    memset(&config_prototypes, 0, sizeof(config_prototypes));
    memset(&config_resources, 0, sizeof(config_resources));
    memset(&config_arrays, 0, sizeof(config_arrays));
    memset(&reference_layout, 0, sizeof(reference_layout));
    memset(&analysis_layout, 0, sizeof(analysis_layout));
    memset(&inline_slots, 0, sizeof(inline_slots));
    memset(&alias_layout, 0, sizeof(alias_layout));
    memset(&cycle_layout, 0, sizeof(cycle_layout));
    memset(&pass_config, 0, sizeof(pass_config));
    memset(&build_bag, 0, sizeof(build_bag));
    memset(autowire_bound, 0, sizeof(autowire_bound));
    memset(rule_bound, 0, sizeof(rule_bound));
    memset(&attribute_layout, 0, sizeof(attribute_layout));
    memset(&validity_layout, 0, sizeof(validity_layout));
    memset(&inheritance_layout, 0, sizeof(inheritance_layout));
    memset(export_readers, 0, sizeof(export_readers));
    memset(&reset_contracts, 0, sizeof(reset_contracts));
    route_alias_slots.owner = NULL;
    memset(&route_import_fields, 0, sizeof(route_import_fields));
    compiled_prefix.owner = NULL;
    compiled_context.owner = NULL;
    if (route_expressions) {
        zend_array_release(route_expressions);
        route_expressions = NULL;
    }
    memset(&route_value_fields, 0, sizeof(route_value_fields));
    matcher_known = 0;
    memset(matcher_types, 0, sizeof(matcher_types));
    for (size_t i = 0; i < 2; ++i) {
        if (matcher_paths[i].raw) {
            zend_string_release(matcher_paths[i].raw);
            zend_string_release(matcher_paths[i].decoded);
            matcher_paths[i] = (symfony_matcher_path) {0};
        }
        if (path_frames[i].source) {
            zend_string_release(path_frames[i].source);
            zend_string_release(path_frames[i].pattern);
            path_frames[i] = (symfony_path_frame) {0};
        }
    }
    response_status_info = response_headers_info = NULL;
    raw_directives = computed_directives = NULL;
    stack_owner = stack_request_class = NULL;
    stack_offset = 0;
    memset(stack_readers, 0, sizeof(stack_readers));
    event_slots = (symfony_event_layout) {0};
    argument_slots = (symfony_argument_layout) {0};
    generic_owner = NULL;
    argument_slot = 0;
    locale_slots = (symfony_locale_layout) {0};
    memset(url_bindings, 0, sizeof(url_bindings));
    memset(request_adapters, 0, sizeof(request_adapters));
    memset(request_readers, 0, sizeof(request_readers));
    session_owner = session_method_owner = NULL;
    session_property = NULL;
    session_method_offset = 0;
    session_setter = NULL;
    session_exception = session_interface = NULL;
    session_constructor = NULL;
    session_offset = 0;
    parameter_bag = input_bag = server_bag = inherited_bag = NULL;
    header_bag = response_bag = NULL;
    header_map_functions = 0;
    header_offset = response_header_offset = response_cookie_offset = 0;
    return SUCCESS;
}

static zend_always_inline const zval *session_slot(const zval *request)
{
    ZVAL_DEREF(request);
    if (UNEXPECTED(Z_TYPE_P(request) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(request)))) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(request);
    if (UNEXPECTED(object->ce != session_owner)) {
        const zval *slot = symfony_zend_read_field(request,
            ZEND_STRL("Symfony\\Component\\HttpFoundation\\Request"), ZEND_STRL("session"));
        if (!slot) {
            return NULL;
        }
        session_offset = (uint32_t) ((const char *) slot - (const char *) object);
        session_owner = object->ce;
        return slot;
    }
    const zval *slot = OBJ_PROP(object, session_offset);
    return Z_TYPE_P(slot) == IS_UNDEF ? NULL : slot;
}

/* Borrow only through the return-value copy. No PHP callback can run here. */
const zval *symfony_zend_session_slot(const zval *request)
{
    return session_slot(request);
}

/* Keep these values in sync with SessionKind in request/state.rs. */
enum { SF_SESSION_MISSING, SF_SESSION_READY, SF_SESSION_DEFERRED, SF_SESSION_SCOPED };

typedef struct {
    const zval *value;
    uint8_t kind;
} symfony_session_target_t;

extern symfony_session_target_t symfony_stack_session_target(const HashTable *requests, const zval *packed);
extern symfony_session_target_t symfony_session_target(const zval *field, const zval *child);
extern const zval *symfony_session_ready(const zval *field);
extern bool symfony_session_present(const zval *field, bool initialized_only);
extern bool symfony_parameter_contains(const HashTable *parameters, const zval *key);

static zend_always_inline symfony_session_target_t stack_session_select(zval *stack)
{
    zval *field = stack_field(stack);
    if (field && !ZEND_OBSERVER_ENABLED && zend_execute_ex == execute_ex) {
        HashTable *requests = Z_ARRVAL_P(field);
        return symfony_stack_session_target(requests, symfony_zend_packed_values(requests));
    }
    return (symfony_session_target_t) {NULL, SF_SESSION_SCOPED};
}

static zend_always_inline void stack_session_read(zval *result, zval *stack, bool ready_only)
{
    symfony_session_target_t target = stack_session_select(stack);
    if (target.value && (!ready_only || target.kind == SF_SESSION_READY)) {
        ZVAL_COPY(result, (zval *) target.value);
    } else if (!ready_only && target.kind == SF_SESSION_MISSING) {
        ZVAL_FALSE(result);
    } else {
        ZVAL_NULL(result);
    }
}

static zend_always_inline void stack_session(zval *result, zval *stack)
{
    stack_session_read(result, stack, true);
}

static zend_always_inline void session_ready(zval *result, zval *request)
{
    const zval *field = session_slot(request);
    const zval *session = field ? symfony_session_ready(field) : NULL;
    if (session) {
        ZVAL_COPY(result, (zval *) session);
    } else {
        ZVAL_NULL(result);
    }
}

static zend_always_inline void session_present(zval *result, zval *request, bool initialized_only)
{
    const zval *field = session_slot(request);
    if (field) {
        ZVAL_BOOL(result, symfony_session_present(field, initialized_only));
    } else {
        ZVAL_NULL(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(session_cookies_args, 0, 1, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

extern int symfony_session_cookies(const zval *request, const zval *field);

static zend_always_inline void session_cookies(zval *result, zval *request)
{
    const zval *field = session_slot(request);
    int status = field ? symfony_session_cookies(request, field) : -1;
    if (status < 0) {
        ZVAL_NULL(result);
    } else {
        ZVAL_BOOL(result, status);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(session_target_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void session_target(zval *result, zval *request)
{
    const zval *field = session_slot(request);
    if (!field) {
        ZVAL_NULL(result);
        return;
    }
    symfony_session_target_t target = symfony_session_target(field, NULL);
    if (target.value) {
        ZVAL_COPY(result, (zval *) target.value);
    } else {
        ZVAL_BOOL(result, target.kind == SF_SESSION_DEFERRED);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(stack_session_target_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, stack, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void stack_session_target(zval *result, zval *stack)
{
    stack_session_read(result, stack, false);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(stack_session_args, 0, 1, IS_OBJECT, 1)
    ZEND_ARG_TYPE_INFO(0, stack, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(session_ready_args, 0, 1, IS_OBJECT, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(session_present_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, initializedOnly, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parameter_contains_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
ZEND_END_ARG_INFO()

/* Both call paths use the same guarded read and borrowed argument. */
#define SINGLE_READER(name, read) \
    static PHP_FUNCTION(name) { \
        zval *receiver; \
        ZEND_PARSE_PARAMETERS_START(1, 1) \
            Z_PARAM_ZVAL(receiver) \
        ZEND_PARSE_PARAMETERS_END(); \
        read(return_value, receiver); \
    } \
    static ZEND_FRAMELESS_FUNCTION(name, 1) { read(return_value, arg1); } \
    static const zend_frameless_function_info read##_direct[] = { \
        {(void *) ZEND_FRAMELESS_FUNCTION_NAME(name, 1), 1}, {0} \
    }

SINGLE_READER(symfony_rust_stack_ready_session, stack_session);
SINGLE_READER(symfony_rust_session_ready, session_ready);
SINGLE_READER(symfony_rust_session_cookies, session_cookies);
SINGLE_READER(symfony_rust_session_target, session_target);
SINGLE_READER(symfony_rust_stack_session_target, stack_session_target);

static PHP_FUNCTION(symfony_rust_session_present)
{
    zval *request;
    bool initialized_only;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ZVAL(request)
        Z_PARAM_BOOL(initialized_only)
    ZEND_PARSE_PARAMETERS_END();
    session_present(return_value, request, initialized_only);
}

/* Rust supplies a byte slice. The Zend numeric-key probe peeks at the
 * first byte and, after a minus sign, at the second. */
const zval *symfony_zend_header_find(HashTable *headers, const char *name, size_t length)
{
    if (!length || (length == 1 && *name == '-')) {
        return zend_hash_str_find(headers, name, length);
    }
    return zend_symtable_str_find(headers, name, length);
}

static bool header_layout(zend_class_entry *ce)
{
    const zend_property_info *headers = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("headers"));
    const zend_property_info *cookies = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("cookies"));
    const bool response = cookies && cookies->ce == ce;
    if (!headers || headers->hooks || (headers->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY))
        || headers->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || ZEND_TYPE_PURE_MASK(headers->type) != MAY_BE_ARRAY
        || headers->ce != (response ? ce->parent : ce)
        || (response && (cookies->hooks || (cookies->flags & ZEND_ACC_STATIC) || cookies->offset == ZEND_VIRTUAL_PROPERTY_OFFSET))) {
        return false;
    }
    if (response) {
        response_header_offset = headers->offset;
        response_cookie_offset = cookies->offset;
        response_bag = ce;
    } else {
        header_offset = headers->offset;
        header_bag = ce;
    }
    return true;
}

static zend_always_inline zend_class_entry *header_base(zend_class_entry *ce, uint8_t use)
{
    if (EXPECTED(ce == header_bag || ce == response_bag)) {
        return ce;
    }
    ce = inherited_base(ce, use);
    return ce && (ce == header_bag || ce == response_bag || header_layout(ce)) ? ce : NULL;
}

/* Full response reads and has() stringify every cookie, even for an
 * unrelated field. Never bypass that work when the cookie map is live. */
#define header_source(bag, full, response) header_source_for(bag, SF_READS, full, response)
static zend_always_inline const zval *header_source_for(zval *bag, uint8_t use, bool full, bool *response)
{
    ZVAL_DEREF(bag);
    if (UNEXPECTED(Z_TYPE_P(bag) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(bag)))) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(bag);
    const zend_class_entry *ce = header_base(object->ce, use);
    if (UNEXPECTED(!ce)) {
        return NULL;
    }
    *response = ce == response_bag;
    if (full && *response) {
        const zval *cookies = OBJ_PROP(object, response_cookie_offset);
        ZVAL_DEREF(cookies);
        if (Z_TYPE_P(cookies) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(cookies))) {
            return NULL;
        }
    }
    const uint32_t offset = *response ? response_header_offset : header_offset;
    const zval *field = OBJ_PROP(object, offset);
    ZVAL_DEREF(field);
    return Z_TYPE_P(field) == IS_ARRAY ? field : NULL;
}

extern const zval *symfony_header_values(const zval *headers, const zval *key, const zval *empty, bool response);
extern const zval *symfony_header_first(const zval *headers, const zval *key, const zval *fallback, bool response);
extern int symfony_header_exists(const zval *headers, const zval *key, bool response);
extern int symfony_header_includes(const zval *headers, const zval *key, const zval *needle, bool response);

static zend_always_inline void header_values(zval *result, zval *bag, zval *key)
{
    ZVAL_DEREF(key);
    bool response;
    const zval *headers = header_source_for(bag, SF_OWN, Z_TYPE_P(key) == IS_NULL, &response);
    zval empty;
    ZVAL_EMPTY_ARRAY(&empty);
    const zval *values = headers ? symfony_header_values(headers, key, &empty, response) : NULL;
    if (values) {
        ZVAL_COPY(result, (zval *) values);
    } else {
        ZVAL_NULL(result);
    }
}

static zend_always_inline void header_first(zval *result, zval *bag, zval *key, zval *fallback)
{
    bool response;
    const zval *headers = header_source_for(bag, SF_OWN, false, &response);
    const zval *value = headers ? symfony_header_first(headers, key, fallback, response) : NULL;
    if (value) {
        ZVAL_COPY(result, (zval *) value);
    } else {
        ZVAL_FALSE(result);
    }
}

static zend_always_inline void header_exists(zval *result, zval *bag, zval *key)
{
    bool response;
    const zval *headers = header_source_for(bag, SF_OWN, true, &response);
    int present = headers ? symfony_header_exists(headers, key, response) : -1;
    if (present < 0) {
        ZVAL_NULL(result);
    } else {
        ZVAL_BOOL(result, present);
    }
}

static zend_always_inline void header_includes(zval *result, zval *bag, zval *key, zval *needle)
{
    bool response;
    const zval *headers = header_source_for(bag, SF_OWN, false, &response);
    int found = headers ? symfony_header_includes(headers, key, needle, response) : -1;
    if (found < 0) {
        ZVAL_NULL(result);
    } else {
        ZVAL_BOOL(result, found);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(header_includes_args, 0, 3, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

/* Both calling conventions share the same arity and borrowed arguments. */
#define BAG_READER_2(name, read) \
    static PHP_FUNCTION(name) { \
        zval *bag, *key; \
        ZEND_PARSE_PARAMETERS_START(2, 2) \
            Z_PARAM_ZVAL(bag) \
            Z_PARAM_ZVAL(key) \
        ZEND_PARSE_PARAMETERS_END(); \
        read(return_value, bag, key); \
    } \
    static ZEND_FRAMELESS_FUNCTION(name, 2) { read(return_value, arg1, arg2); } \
    static const zend_frameless_function_info read##_direct[] = { \
        {(void *) ZEND_FRAMELESS_FUNCTION_NAME(name, 2), 2}, {0} \
    }
#define BAG_READER_3(name, read) \
    static PHP_FUNCTION(name) { \
        zval *bag, *key, *value; \
        ZEND_PARSE_PARAMETERS_START(3, 3) \
            Z_PARAM_ZVAL(bag) \
            Z_PARAM_ZVAL(key) \
            Z_PARAM_ZVAL(value) \
        ZEND_PARSE_PARAMETERS_END(); \
        read(return_value, bag, key, value); \
    } \
    static ZEND_FRAMELESS_FUNCTION(name, 3) { read(return_value, arg1, arg2, arg3); } \
    static const zend_frameless_function_info read##_direct[] = { \
        {(void *) ZEND_FRAMELESS_FUNCTION_NAME(name, 3), 3}, {0} \
    }

extern bool symfony_initial_headers(zval *result, const zval *bag, const HashTable *headers);

BAG_READER_2(symfony_rust_header_values, header_values);
BAG_READER_2(symfony_rust_header_exists, header_exists);
BAG_READER_3(symfony_rust_header_first, header_first);
BAG_READER_3(symfony_rust_header_includes, header_includes);

/* Let Zend apply its numeric key rules directly to the original bytes. */
const zval *symfony_zend_bag_find(const HashTable *parameters, const zval *key)
{
    ZVAL_DEREF(key);
    return Z_TYPE_P(key) == IS_STRING ? zend_symtable_find(parameters, Z_STR_P(key)) : NULL;
}

extern const zval *symfony_parameter_value(const HashTable *parameters, const zval *key, const zval *fallback);
extern const zval *symfony_input_scalar(const HashTable *parameters, const zval *key, const zval *fallback);

/* Only a method that already dispatched to ParameterBag may read the
 * inherited slot. External helpers must still honor virtual overrides. */
static bool verify_bag_layout(zend_class_entry *ce, bool inside_method)
{
    if (ce->type != ZEND_USER_CLASS || !ce->default_properties_count || !ce->properties_info_table) {
        return false;
    }
    const zend_property_info *info = ce->properties_info_table[0];
    if (!info || info->hooks || info->offset != OBJ_PROP_TO_OFFSET(0)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY
        || !zend_string_equals_literal(info->ce->name, "Symfony\\Component\\HttpFoundation\\ParameterBag")
        || !zend_string_equals_literal(info->name, "\0*\0parameters")) {
        return false;
    }
    if (ce->default_properties_count == 1 && ce == info->ce) {
        parameter_bag = ce;
    } else if (ce->default_properties_count == 1 && zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpFoundation\\InputBag")) {
        input_bag = ce;
    } else if (ce->default_properties_count == 1 && zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpFoundation\\ServerBag")) {
        server_bag = ce;
    } else if (inside_method && zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("parameters")) == info) {
        inherited_bag = ce;
    } else {
        return false;
    }
    return true;
}

/* Only after checking the class layout and lazy state. */
static zend_always_inline const zval *bag_field(zval *bag)
{
    zval *field = OBJ_PROP_NUM(Z_OBJ_P(bag), 0);
    ZVAL_DEREF(field);
    return Z_TYPE_P(field) == IS_ARRAY ? field : NULL;
}

static zend_always_inline const zval *bag_slot(zval *bag, bool inside_method)
{
    if (UNEXPECTED(Z_TYPE_P(bag) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(bag)))) {
        return NULL;
    }
    zend_class_entry *ce = Z_OBJCE_P(bag);
    if (UNEXPECTED(ce != input_bag && ce != parameter_bag && ce != server_bag
            && (!inside_method || ce != inherited_bag)) && !verify_bag_layout(ce, inside_method)) {
        return NULL;
    }
    return bag_field(bag);
}

static zend_always_inline const zval *bag_parameters(zval *bag)
{
    return bag_slot(bag, false);
}

extern bool symfony_http_builtins(void);
extern void symfony_http_resolve(const zval *request, const HashTable *parameters, bool real, zval *result);
extern int symfony_http_classify(const zval *method, const zval *kind, const zval *expected);

static bool http_layout(zend_class_entry *ce)
{
    ce = inherited_base(ce, SF_READS);
    if (!ce || ce == http_slots.owner) {
        return ce != NULL;
    }
    symfony_http_layout slots = { .owner = ce };
    const zend_property_info *info;
#define HTTP_FIELD(slot, name, is_static) \
    info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL(name)); \
    if (!info || info->ce != ce || !!(info->flags & ZEND_ACC_STATIC) != (is_static) \
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET \
        || (info->hooks && info->hooks[ZEND_PROPERTY_HOOK_GET])) { \
        return false; \
    } \
    slots.slot = info->offset
    HTTP_FIELD(server, "server", false);
    HTTP_FIELD(headers, "headers", false);
    HTTP_FIELD(query, "query", false);
    HTTP_FIELD(body, "request", false);
    HTTP_FIELD(allowed, "allowedHttpMethodOverride", true);
    HTTP_FIELD(enabled, "httpMethodParameterOverride", true);
    HTTP_FIELD(method, "method", false);
#undef HTTP_FIELD
    /* Only the original backed ?string can be populated without a setter. */
    if (info->hooks || (info->flags & ZEND_ACC_READONLY) || !(info->flags & ZEND_ACC_PROTECTED)
        || ZEND_TYPE_PURE_MASK(info->type) != (MAY_BE_STRING | MAY_BE_NULL)) {
        return false;
    }
    /* AcceptHeader may have run before the first Request. */
    slots.accept_sites[0] = http_slots.accept_sites[0];
    http_slots = slots;
    return true;
}

/* Return only borrowed values from an already verified Request. The static
 * member table is request-local and may not have been initialized yet. */
bool symfony_zend_http_policy(const zval **allowed, const zval **enabled)
{
    zval *members = CE_STATIC_MEMBERS(http_slots.owner);
    if (!members) {
        return false;
    }
    *allowed = &members[http_slots.allowed];
    *enabled = &members[http_slots.enabled];
    return true;
}

const zval *symfony_zend_http_headers(const zval *request)
{
    bool response;
    const zval *values = header_source(OBJ_PROP(Z_OBJ_P(request), http_slots.headers), false, &response);
    return values && !response ? values : NULL;
}

const zval *symfony_zend_http_input(const zval *request, bool body)
{
    zval *bag = OBJ_PROP(Z_OBJ_P(request), (body ? http_slots.body : http_slots.query));
    ZVAL_DEREF(bag);
    const zval *values = bag_parameters(bag);
    return values && Z_OBJCE_P(bag) == input_bag ? values : NULL;
}

static zend_always_inline zend_object *http_request(zval *request)
{
    if (UNEXPECTED(Z_TYPE_P(request) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(request))
            || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(request);
    if (UNEXPECTED(object->ce != http_slots.owner) && !http_layout(object->ce)) {
        return NULL;
    }
    return object;
}

static zend_always_inline const HashTable *http_server(zend_object *object)
{
    zval *server = OBJ_PROP(object, http_slots.server);
    ZVAL_DEREF(server);
    const zval *parameters = bag_parameters(server);
    if (!parameters || Z_OBJCE_P(server) != server_bag) {
        return NULL;
    }
    return Z_ARRVAL_P(parameters);
}

static zend_always_inline const zval *http_read_object(zend_object *object, const zval *request, bool real, zval *temporary)
{
    if (!object) {
        return NULL;
    }
    if (UNEXPECTED(http_slots.functions != EG(function_table)->nNumUsed)) {
        if (!symfony_http_builtins()) {
            return NULL;
        }
        http_slots.functions = EG(function_table)->nNumUsed;
    }

    zval *slot = OBJ_PROP(object, http_slots.method);
    if (!real && Z_TYPE_P(slot) != IS_NULL) {
        ZVAL_DEREF(slot);
        return Z_TYPE_P(slot) == IS_STRING ? slot : NULL;
    }
    const HashTable *parameters = http_server(object);
    if (!parameters) {
        return NULL;
    }
    /* No callback, reference assignment or release of an old value is
     * allowed here. An inconclusive read leaves the null cache untouched. */
    symfony_http_resolve(request, parameters, real, temporary);
    if (Z_TYPE_P(temporary) != IS_STRING) {
        return NULL;
    }
    if (real) {
        return temporary;
    }
    ZVAL_COPY_VALUE(slot, temporary);
    return slot;
}

static zend_always_inline const zval *http_read(zval *request, bool real, zval *temporary)
{
    ZVAL_DEREF(request);
    return http_read_object(http_request(request), request, real, temporary);
}

static zend_always_inline void http_method(zval *result, zval *request, zval *real)
{
    ZVAL_DEREF(real);
    const zval *method = Z_TYPE_P(real) == IS_TRUE || Z_TYPE_P(real) == IS_FALSE
        ? http_read(request, Z_TYPE_P(real) == IS_TRUE, result) : NULL;
    if (!method) {
        ZVAL_NULL(result);
    } else if (method != result) {
        ZVAL_COPY(result, method);
    }
}

static zend_always_inline void http_method_test(zval *result, zval *request, zval *kind, zval *expected)
{
    zval temporary;
    ZVAL_DEREF(kind);
    ZVAL_DEREF(expected);
    if (UNEXPECTED(Z_TYPE_P(kind) != IS_STRING
            || (Z_TYPE_P(expected) != IS_STRING && Z_TYPE_P(expected) != IS_NULL))) {
        ZVAL_NULL(result);
        return;
    }
    const zval *method = http_read(request, false, &temporary);
    const int answer = method ? symfony_http_classify(method, kind, expected) : -1;
    ZVAL_NULL(result);
    if (answer >= 0) {
        ZVAL_BOOL(result, answer);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(http_method_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, real, IS_MIXED, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(http_method_test_args, 0, 3, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, kind, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, expected, IS_MIXED, 0)
ZEND_END_ARG_INFO()

extern int symfony_parse_globals(const HashTable *server);

static zend_always_inline void parse_globals(zval *result, zval *server)
{
    ZVAL_DEREF(server);
    const int parse = Z_TYPE_P(server) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && zend_execute_ex == execute_ex ? symfony_parse_globals(Z_ARRVAL_P(server)) : -1;
    ZVAL_NULL(result);
    if (parse >= 0) {
        ZVAL_BOOL(result, parse);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parse_globals_args, 0, 1, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, server, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_parse_globals, parse_globals);
BAG_READER_2(symfony_rust_http_method, http_method);
BAG_READER_3(symfony_rust_http_method_test, http_method_test);

extern bool symfony_network_builtins(void);
extern bool symfony_network_select(const zval *request, const HashTable *parameters,
    const zval *key, const zval *proxies, const zval *mask, bool unrestricted, zval result[2]);

static bool http_static_offset(zend_class_entry *ce, const char *name, size_t length, uint32_t *offset)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, name, length);
    if (!info || info->ce != ce || !(info->flags & ZEND_ACC_STATIC) || info->hooks
        || info->offset >= (uint32_t) ce->default_static_members_count) {
        return false;
    }
    *offset = info->offset;
    return true;
}

static bool network_layout(zend_class_entry *ce)
{
    if (!http_static_offset(ce, ZEND_STRL("trustedProxies"), &http_slots.proxies)
        || !http_static_offset(ce, ZEND_STRL("trustedHeaderSet"), &http_slots.mask)
        || !http_static_offset(ce, ZEND_STRL("trustedHostsLiterals"), &http_slots.literals)
        || !http_static_offset(ce, ZEND_STRL("trustedHostsRegexps"), &http_slots.regexps)
        || !symfony_network_builtins()) {
        return false;
    }
    const zend_property_info *cache = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("trustedValuesCache"));
    if (!cache || cache->ce != ce || cache->hooks || !(cache->flags & ZEND_ACC_PRIVATE)
        || (cache->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY))
        || cache->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || ZEND_TYPE_PURE_MASK(cache->type) != MAY_BE_ARRAY) {
        return false;
    }
    http_slots.trusted_cache = cache->offset;
    http_slots.network_functions = EG(function_table)->nNumUsed;
    return true;
}

static zend_always_inline bool empty_policy(const zval *field)
{
    ZVAL_DEREF(field);
    return Z_TYPE_P(field) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(field)) == 0;
}

zval *symfony_zend_ip_cache(void)
{
    zend_class_entry *ce = http_slots.ip_utils;
    if (UNEXPECTED(!ce)) {
        ce = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("symfony\\component\\httpfoundation\\iputils"));
        if (!ce || ce->type != ZEND_USER_CLASS
            || !zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpFoundation\\IpUtils")
            || !http_static_offset(ce, ZEND_STRL("checkedIps"), &http_slots.checked_ips)) {
            return NULL;
        }
        http_slots.ip_utils = ce;
    }
    zval *members = CE_STATIC_MEMBERS(ce);
    return members ? &members[http_slots.checked_ips] : NULL;
}

/* IpUtils refreshes a hit by removing and appending the entry. Only the
 * most recent plain booleans of an unshared table can stay in place when
 * the complete sequence of hits preserves their order. A miss, a reference
 * or an entry that must move uses the actual LRU code. */
int symfony_zend_recent_ip(const char *key, size_t length, uint32_t previous)
{
    const zval *field = symfony_zend_ip_cache();
    if (!field || Z_TYPE_P(field) != IS_ARRAY) {
        return -1;
    }
    const HashTable *cache = Z_ARRVAL_P(field);
    if (GC_REFCOUNT(cache) != 1 || (GC_FLAGS(cache) & IS_ARRAY_IMMUTABLE) || HT_HAS_ITERATORS(cache)
        || HT_IS_PACKED(cache) || cache->nInternalPointer >= cache->nNumUsed) {
        return -1;
    }
    if (previous >= cache->nNumUsed) {
        return -1;
    }
    const Bucket *last = &cache->arData[cache->nNumUsed - 1 - previous];
    if (Z_TYPE(last->val) == IS_UNDEF || !last->key || !zend_string_equals_cstr(last->key, key, length)) {
        return -1;
    }
    return Z_TYPE(last->val) == IS_TRUE ? 1 : (Z_TYPE(last->val) == IS_FALSE ? 0 : -1);
}

/* Cache offsets, never trust decisions. Static policy and the live server
 * map can both change during the lifetime of a single request. */
static zend_always_inline bool try_network_read(zval *result, zval *request, zval *key)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(key);
    zend_object *object = http_request(request);
    if (object && Z_TYPE_P(key) == IS_STRING
        && (EXPECTED(http_slots.network_functions == EG(function_table)->nNumUsed)
            || network_layout(http_slots.owner))) {
        const zval *members = CE_STATIC_MEMBERS(http_slots.owner);
        if (members) {
            const HashTable *parameters = http_server(object);
            const bool unrestricted = empty_policy(&members[http_slots.literals])
                && empty_policy(&members[http_slots.regexps]);
            zval *cache = OBJ_PROP(object, http_slots.trusted_cache);
            zval selected[2];
            if (parameters && Z_TYPE_P(cache) == IS_ARRAY && !HT_HAS_ITERATORS(Z_ARRVAL_P(cache))
                && symfony_network_select(request, parameters, key,
                    &members[http_slots.proxies], &members[http_slots.mask], unrestricted, selected)) {
                /* A new map contains every old entry plus validated additions.
                 * Publish only after success, with no live borrows from Rust. */
                if (Z_TYPE(selected[1]) == IS_ARRAY) {
                    zval previous;
                    ZVAL_COPY_VALUE(&previous, cache);
                    ZVAL_COPY_VALUE(cache, &selected[1]);
                    zval_ptr_dtor(&previous);
                }
                ZVAL_COPY_VALUE(result, &selected[0]);
                return true;
            }
        }
    }
    return false;
}

static zend_always_inline void network_read(zval *result, zval *request, zval *key)
{
    if (try_network_read(result, request, key)) {
        return;
    }
    /* A request object cannot be a successful scalar or IP list result.
     * Reserve null for a missing server port, protocol or remote address. */
    ZVAL_COPY(result, request);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(network_read_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_2(symfony_rust_network_read, network_read);

/* Read several fields in order. Null leaves every one of them to PHP: the
 * reads that succeeded only filled the same cache as the PHP accessors. */
static zend_always_inline void network_reads(zval *result, zval *request, zval *keys)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(keys);
    if (Z_TYPE_P(keys) != IS_ARRAY) {
        return;
    }
    zval values, *key;
    array_init_size(&values, zend_hash_num_elements(Z_ARRVAL_P(keys)));
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(keys), key) {
        zval value;
        if (!try_network_read(&value, request, key)) {
            zval_ptr_dtor(&values);
            return;
        }
        zend_hash_next_index_insert_new(Z_ARRVAL(values), &value);
    } ZEND_HASH_FOREACH_END();
    ZVAL_COPY_VALUE(result, &values);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(network_reads_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, keys, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_2(symfony_rust_network_reads, network_reads);

static zend_always_inline void parameter_value(zval *result, zval *bag, zval *key, zval *fallback)
{
    ZVAL_DEREF(bag);
    const zval *parameters = bag_parameters(bag);
    const zval *value = parameters ? symfony_parameter_value(Z_ARRVAL_P(parameters), key, fallback) : bag;
    ZVAL_COPY(result, (zval *) value);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parameter_value_args, 0, 3, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, default, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_parameter_value, parameter_value);

extern void symfony_bag_integer(const HashTable *parameters, const zval *name, const zval *fallback, bool input, zval *result);

static zend_always_inline void bag_integer(zval *result, zval *bag, zval *key, zval *fallback)
{
    ZVAL_DEREF(bag);
    ZVAL_DEREF(key);
    ZVAL_DEREF(fallback);
    ZVAL_NULL(result);
    const zval *parameters = bag_parameters(bag);
    if (!parameters && Z_TYPE_P(bag) == IS_OBJECT && inherited_base(Z_OBJCE_P(bag), SF_READS)) {
        parameters = bag_slot(bag, true);
    }
    if (!parameters || Z_TYPE_P(key) != IS_STRING || Z_TYPE_P(fallback) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        return;
    }
    symfony_bag_integer(Z_ARRVAL_P(parameters), key, fallback, Z_OBJCE_P(bag) == input_bag, result);
}

BAG_READER_3(symfony_rust_bag_integer, bag_integer);

extern const zval *symfony_parameter_array(const zval *parameters, const zval *key, const zval *empty);
static zend_always_inline bool read_parameter_array(zval *result, const zval *parameters, zval *key)
{
    zval empty;
    ZVAL_EMPTY_ARRAY(&empty);
    const zval *value = symfony_parameter_array(parameters, key, &empty);
    if (!value) {
        return false;
    }
    ZVAL_COPY(result, (zval *) value);
    return true;
}

static zend_always_inline void parameter_array(zval *result, zval *bag, zval *key)
{
    ZVAL_DEREF(bag);
    const zval *parameters = bag_parameters(bag);
    if (!parameters || !read_parameter_array(result, parameters, key)) {
        ZVAL_NULL(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parameter_array_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_parameter_array, parameter_array);

extern void symfony_route_order(zval *result, const zval *routes, const HashTable *priorities);
static zend_always_inline void route_order(zval *result, zval *routes, zval *priorities)
{
    ZVAL_DEREF(routes);
    ZVAL_DEREF(priorities);
    if (Z_TYPE_P(routes) != IS_ARRAY || Z_TYPE_P(priorities) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        ZVAL_NULL(result);
        return;
    }
    symfony_route_order(result, routes, Z_ARRVAL_P(priorities));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_order_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, routes, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, priorities, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_order, route_order);

static ZEND_COLD bool route_alias_layout(const zval *alias)
{
    zend_object *object = Z_OBJ_P(alias);
    if (!zend_string_equals_literal(object->ce->name, "Symfony\\Component\\Routing\\Alias")) {
        return false;
    }
    const zval *id = declared_field(alias, ZEND_STRL("id"), true);
    const zval *deprecation = declared_field(alias, ZEND_STRL("deprecation"), true);
    if (!id || !deprecation) {
        return false;
    }
    route_alias_slots.id = (uint32_t) ((const char *) id - (const char *) object);
    route_alias_slots.deprecation = (uint32_t) ((const char *) deprecation - (const char *) object);
    route_alias_slots.owner = object->ce;
    return true;
}

/* No reference to an Alias survives this call. PHP executes all user
 * methods when an alias is deprecated, subclassed or lazy. */
const zval *symfony_zend_route_alias_id(const zval *alias)
{
    if (UNEXPECTED(Z_TYPE_P(alias) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(alias)))) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(alias);
    if (UNEXPECTED(object->ce != route_alias_slots.owner) && !route_alias_layout(alias)) {
        return NULL;
    }
    const zval *deprecated = OBJ_PROP(object, route_alias_slots.deprecation);
    const zval *id = OBJ_PROP(object, route_alias_slots.id);
    if (Z_TYPE_P(deprecated) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(deprecated)) || Z_TYPE_P(id) != IS_STRING) {
        return NULL;
    }
    return id;
}

extern void symfony_route_alias(zval *result, const zval *collection, const zval *name);
static zend_always_inline void route_alias(zval *result, zval *collection, zval *name)
{
    ZVAL_DEREF(collection);
    ZVAL_DEREF(name);
    if (Z_TYPE_P(name) != IS_STRING || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        ZVAL_NULL(result);
        return;
    }
    /* Only RouteCollection::get can confirm that this request has already
     * bound array_search to the builtin at the original call site. */
    if (UNEXPECTED(!route_import_fields.builtin_search && route_import_fields.get)) {
        const zend_execute_data *frame = EG(current_execute_data);
        if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
            frame = frame->prev_execute_data;
        }
        route_import_fields.builtin_search = frame && frame->func == route_import_fields.get;
    }
    symfony_route_alias(result, collection, name);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_alias_args, 0, 2, MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, collection, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_alias, route_alias);

/* The caller still owns every default. Replacing a value in this copy
 * cannot release the last reference to the original. */
bool symfony_zend_route_named_capture(zval *output, const zval *defaults, zend_string *name, const zval *value)
{
    if (Z_ISUNDEF_P(output)) {
        ZVAL_ARR(output, zend_array_dup(Z_ARRVAL_P(defaults)));
    }
    zval *slot = zend_hash_lookup(Z_ARRVAL_P(output), name);
    if (UNEXPECTED(Z_ISREF_P(slot) || Z_TYPE_P(slot) == IS_INDIRECT)) {
        return false;
    }
    zval_ptr_dtor(slot);
    ZVAL_COPY(slot, value);
    return true;
}

bool symfony_zend_route_capture(zval *output, const zval *defaults, const Bucket *entry, const zval *value)
{
    return symfony_zend_route_named_capture(output, defaults, entry->key, value);
}

extern bool symfony_route_single(const Bucket *entry);
extern bool symfony_route_defaults(zval *result, const Bucket *params, uint32_t count, const zval *defaults);
static zend_always_inline void route_defaults(zval *result, zval *params, const zval *defaults)
{
    ZVAL_DEREF(params);
    ZVAL_DEREF(defaults);
    if (Z_TYPE_P(params) != IS_ARRAY || Z_TYPE_P(defaults) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        ZVAL_NULL(result);
        return;
    }
    const HashTable *inputs = Z_ARRVAL_P(params);
    ZVAL_UNDEF(result);
    if (inputs->nNumUsed == 1 && inputs->nNumOfElements && !HT_IS_PACKED(inputs)
        && symfony_route_single(inputs->arData)) {
        const HashTable *original = Z_ARRVAL_P(defaults);
        // Share a single input only when the cursor and numeric append
        // position are the same as in a fresh destination.
        if (!original->nNumUsed && !inputs->nInternalPointer
            && inputs->nNextFreeElement == original->nNextFreeElement) {
            ZVAL_COPY(result, params);
        } else if (!symfony_zend_route_named_capture(result, defaults, inputs->arData->key, &inputs->arData->val)) {
            zval_ptr_dtor(result);
            ZVAL_NULL(result);
        }
        return;
    }
    if (!HT_IS_PACKED(inputs) && inputs->nNumOfElements
        && !symfony_route_defaults(result, inputs->arData, inputs->nNumUsed, defaults)) {
        zval_ptr_dtor(result);
        ZVAL_NULL(result);
    } else if (Z_ISUNDEF_P(result)) {
        ZVAL_COPY(result, defaults);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_defaults_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, params, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, defaults, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_defaults, route_defaults);

static ZEND_COLD bool route_value_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\Routing\\Route")) {
        return false;
    }
    zend_property_info *defaults = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("defaults"));
    zend_property_info *options = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("options"));
    zend_property_info *requirements = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("requirements"));
    zend_property_info *schemes = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("schemes"));
    zend_property_info *methods = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("methods"));
    const zend_property_info *fields[] = {defaults, options, requirements, schemes, methods};
    for (size_t i = 0; i < sizeof(fields) / sizeof(*fields); ++i) {
        const zend_property_info *info = fields[i];
        if (!info || info->ce != ce || !(info->flags & ZEND_ACC_PRIVATE) || info->hooks
            || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY
            || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
            return false;
        }
    }
    const zend_property_info *compiled = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("compiled"));
    if (!compiled || compiled->ce != ce || !(compiled->flags & ZEND_ACC_PRIVATE) || compiled->hooks
        || (compiled->flags & ZEND_ACC_STATIC) || compiled->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    const zend_property_info *condition = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("condition"));
    if (!condition || condition->ce != ce || !(condition->flags & ZEND_ACC_PRIVATE) || condition->hooks
        || (condition->flags & ZEND_ACC_STATIC) || ZEND_TYPE_PURE_MASK(condition->type) != MAY_BE_STRING
        || condition->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    route_value_fields.condition_offset = condition->offset;
    route_value_fields.methods_offset = methods->offset;
    route_value_fields.schemes_offset = schemes->offset;
    route_value_fields.compiled_offset = compiled->offset;
    route_value_fields.defaults_offset = defaults->offset;
    route_value_fields.options_offset = options->offset;
    route_value_fields.defaults = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("adddefaults"));
    route_value_fields.options = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("addoptions"));
    route_value_fields.set_defaults = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("setdefaults"));
    route_value_fields.set_options = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("setoptions"));
    route_value_fields.requirements_offset = requirements->offset;
    route_value_fields.requirements = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("addrequirements"));
    route_value_fields.set_requirements = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("setrequirements"));
    route_value_fields.sanitize = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("sanitizerequirement"));
    route_value_fields.owner = ce;
    return true;
}

const zval *symfony_zend_route_value_at(const HashTable *dest, const Bucket *key, size_t index)
{
    if (!key || !key->key) {
        return zend_hash_index_find(dest, key ? key->h : index);
    }
    return zend_hash_find(dest, key->key);
}

extern void symfony_route_requirement(zval *result, const zval *regex, int64_t seen);
/* Keep these values in sync with the Rust Write enum. */
enum { ROUTE_VALUES_PHP, ROUTE_VALUES_ASSIGN, ROUTE_VALUES_SHARE, ROUTE_VALUES_NORMALIZE };
extern uint8_t symfony_route_values(const void *src, uint32_t len, bool packed, const HashTable *dest,
    bool pristine, intptr_t next, int64_t sites);

extern bool symfony_route_replace_value(const zval *old, const zval *input, bool retained_array);

/* Only Route can update its own private properties. */
static zend_always_inline bool route_value_update(zval *values)
{
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (UNEXPECTED(!frame || !frame->func || Z_TYPE(frame->This) != IS_OBJECT
        || Z_TYPE_P(values) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return false;
    }
    zend_object *object = Z_OBJ(frame->This);
    if (UNEXPECTED(zend_object_is_lazy(object)
        || (object->ce != route_value_fields.owner && !route_value_layout(object->ce)))) {
        return false;
    }
    /* Invalidating a compiled route can release a user destructor. Keep
     * the add method frame and its foreach locals alive during that call. */
    if (UNEXPECTED(Z_TYPE_P(OBJ_PROP(object, route_value_fields.compiled_offset)) != IS_NULL)) {
        return false;
    }
    const zend_function *method = frame->func;
    uint32_t offset;
    int64_t sites = -1;
    if (method == route_value_fields.defaults) {
        offset = route_value_fields.defaults_offset;
    } else if (method == route_value_fields.options) {
        offset = route_value_fields.options_offset;
    } else if (method == route_value_fields.set_defaults || method == route_value_fields.set_options) {
        /* Only the exact class has no user override of the add method.
         * Keep that method call visible to custom executors. */
        if (zend_execute_ex != execute_ex) {
            return false;
        }
        if (!zend_hash_num_elements(Z_ARRVAL_P(values))) {
            return true;
        }
        offset = method == route_value_fields.set_defaults ? route_value_fields.defaults_offset : route_value_fields.options_offset;
    } else {
        if ((method != route_value_fields.requirements && method != route_value_fields.set_requirements)
            || zend_execute_ex != execute_ex) {
            return false;
        }
        if (!zend_hash_num_elements(Z_ARRVAL_P(values))) {
            return true;
        }
        /* Use only names already resolved by the PHP sanitizer in this
         * request. Never retain a pointer to a PHP static variable. */
        const zend_function *fn = route_value_fields.sanitize;
        if (!fn || fn->type != ZEND_USER_FUNCTION) {
            return false;
        }
        HashTable *vars = ZEND_MAP_PTR_GET(fn->op_array.static_variables_ptr);
        zval *mask = vars ? zend_hash_str_find(vars, ZEND_STRL("sites")) : NULL;
        if (!mask || !Z_ISREF_P(mask) || Z_TYPE_P(Z_REFVAL_P(mask)) != IS_LONG) {
            return false;
        }
        sites = Z_LVAL_P(Z_REFVAL_P(mask));
        if (sites < 0) {
            return false;
        }
        offset = route_value_fields.requirements_offset;
    }
    zval *slot = OBJ_PROP(object, offset);
    if (UNEXPECTED(Z_TYPE_P(slot) != IS_ARRAY)) {
        return false;
    }
    HashTable *src = Z_ARRVAL_P(values), *dest = Z_ARRVAL_P(slot);
    if (UNEXPECTED(!src->nNumUsed || src->nNumUsed != src->nNumOfElements)) {
        return false;
    }
    const bool packed = HT_IS_PACKED(src);
    if (sites < 0 && src->nNumUsed == 1 && !packed && src->arData->key && dest->nNumOfElements
        && GC_REFCOUNT(dest) == 1 && !(GC_FLAGS(dest) & IS_ARRAY_IMMUTABLE) && src != dest) {
        const Bucket *entry = src->arData;
        zval *old = zend_hash_find(dest, entry->key);
        if (old) {
            bool retained = Z_TYPE_P(old) == IS_ARRAY
                && ((GC_FLAGS(Z_ARR_P(old)) & IS_ARRAY_IMMUTABLE) || GC_REFCOUNT(Z_ARR_P(old)) > 1);
            if (!symfony_route_replace_value(old, &entry->val, retained)) {
                return false;
            }
            zval_ptr_dtor(old);
            ZVAL_COPY(old, &entry->val);
            return true;
        }
    }
    const bool pristine = !dest->nNumUsed && !src->nInternalPointer && dest->nNextFreeElement == ZEND_LONG_MIN;
    const uint8_t action = symfony_route_values(src->arData, src->nNumUsed, packed,
        dest->nNumOfElements ? dest : NULL, pristine, src->nNextFreeElement, sites);
    if (action == ROUTE_VALUES_PHP) {
        return false;
    }
    if (action == ROUTE_VALUES_SHARE) {
        Z_TRY_ADDREF_P(values);
        zval_ptr_dtor(slot);
        ZVAL_COPY_VALUE(slot, values);
    } else if (src != dest || action == ROUTE_VALUES_NORMALIZE) {
        /* The scan ruled out writes through references and final releases
         * that could reenter PHP while the buckets are borrowed. */
        SEPARATE_ARRAY(slot);
        dest = Z_ARRVAL_P(slot);
        zend_ulong index;
        zend_string *key;
        zval *value;
        ZEND_HASH_FOREACH_KEY_VAL(src, index, key, value) {
            zval output;
            if (action == ROUTE_VALUES_NORMALIZE) {
                symfony_route_requirement(&output, value, sites);
            } else {
                ZVAL_COPY(&output, value);
            }
            if (key) {
                zend_hash_update(dest, key, &output);
            } else {
                zend_hash_index_update(dest, index, &output);
            }
        } ZEND_HASH_FOREACH_END();
    }
    return true;
}

static zend_always_inline void route_values(zval *result, zval *values)
{
    ZVAL_BOOL(result, route_value_update(values));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_values_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_values, route_values);

static ZEND_COLD bool route_import_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\Routing\\RouteCollection")) {
        return false;
    }
    const char *names[] = {"routes", "aliases", "priorities"};
    for (size_t i = 0; i < sizeof(names) / sizeof(*names); ++i) {
        const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, names[i], strlen(names[i]));
        if (!info || info->ce != ce || !(info->flags & ZEND_ACC_PRIVATE) || info->hooks
            || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY
            || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
            return false;
        }
        route_import_fields.offsets[i] = info->offset;
    }
    route_import_fields.add = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("addcollection"));
    route_import_fields.get = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("get"));
    route_import_fields.owner = ce;
    return true;
}

/* Keep these values in sync with routing::imports::Import. */
enum { ROUTE_IMPORT_PHP, ROUTE_IMPORT_SHARE, ROUTE_IMPORT_APPEND, ROUTE_IMPORT_MERGE, ROUTE_IMPORT_REMOVE_CONFLICT };
extern uint8_t symfony_route_import(const Bucket *entries, uint32_t len, const HashTable *dest,
    const HashTable *other, const HashTable *current, const HashTable *incoming, bool fresh, bool shared, bool other_shared);

static zend_always_inline void collection_import(zval *result, zval *collection, zval *entries, bool importing_aliases)
{
    ZVAL_FALSE(result);
    ZVAL_DEREF(collection);
    ZVAL_DEREF(entries);
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (!frame || !frame->func || Z_TYPE(frame->This) != IS_OBJECT || Z_TYPE_P(collection) != IS_OBJECT
        || Z_TYPE_P(entries) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *object = Z_OBJ(frame->This), *source = Z_OBJ_P(collection);
    if (object == source || source->ce != object->ce || zend_object_is_lazy(object) || zend_object_is_lazy(source)
        || (object->ce != route_import_fields.owner && !route_import_layout(object->ce))
        || frame->func != route_import_fields.add) {
        return;
    }
    const uint32_t *offsets = route_import_fields.offsets;
    zval *slot = OBJ_PROP(object, offsets[importing_aliases]);
    zval *other = OBJ_PROP(object, offsets[!importing_aliases]);
    zval *priorities = OBJ_PROP(object, offsets[2]);
    const zval *from = OBJ_PROP(source, offsets[2]);
    if (Z_TYPE_P(slot) != IS_ARRAY || Z_TYPE_P(other) != IS_ARRAY
        || Z_TYPE_P(priorities) != IS_ARRAY || Z_TYPE_P(from) != IS_ARRAY) {
        return;
    }
    const HashTable *src = Z_ARRVAL_P(entries), *incoming = importing_aliases ? &zend_empty_array : Z_ARRVAL_P(from);
    HashTable *dest = Z_ARRVAL_P(slot), *current = Z_ARRVAL_P(priorities);
    if (!src->nNumUsed || src->nNumUsed != src->nNumOfElements || HT_IS_PACKED(src) || HT_IS_PACKED(dest)
        || (dest->nNumOfElements && dest == Z_ARRVAL_P(other))
        || (current->nNumOfElements && (current == dest || current == Z_ARRVAL_P(other)))
        || src == dest || src->nNumUsed > HT_MAX_SIZE - dest->nNumUsed) {
        return;
    }
    const bool fresh = !dest->nNumUsed && !src->nInternalPointer && dest->nNextFreeElement == ZEND_LONG_MIN
        && src->nNextFreeElement == ZEND_LONG_MIN;
    const uint8_t action = symfony_route_import(src->arData, src->nNumUsed, dest, Z_ARRVAL_P(other),
        current, incoming, fresh, GC_REFCOUNT(dest) > 1, GC_REFCOUNT(Z_ARRVAL_P(other)) > 1);
    if (action == ROUTE_IMPORT_PHP) {
        return;
    }
    if (action == ROUTE_IMPORT_SHARE) {
        zval_ptr_dtor(slot);
        ZVAL_COPY(slot, entries);
        if (incoming->nNumOfElements) {
            SEPARATE_ARRAY(priorities);
            current = Z_ARRVAL_P(priorities);
            zend_hash_extend(current, MIN(incoming->nNumOfElements, src->nNumUsed), false);
            const Bucket *entry;
            ZEND_HASH_FOREACH_BUCKET(src, entry) {
                zval *priority = zend_hash_find(incoming, entry->key);
                if (priority) {
                    zend_hash_add_new(current, entry->key, priority);
                }
            } ZEND_HASH_FOREACH_END();
        }
    } else {
        SEPARATE_ARRAY(slot);
        dest = Z_ARRVAL_P(slot);
        if (action == ROUTE_IMPORT_APPEND) {
            zend_hash_extend(dest, dest->nNumUsed + src->nNumUsed, false);
        }
        const bool ranked = current->nNumOfElements || incoming->nNumOfElements;
        if (ranked) {
            SEPARATE_ARRAY(priorities);
            current = Z_ARRVAL_P(priorities);
        }
        if (action == ROUTE_IMPORT_REMOVE_CONFLICT) {
            SEPARATE_ARRAY(other);
        }
        const Bucket *entry;
        ZEND_HASH_FOREACH_BUCKET(src, entry) {
            if (action == ROUTE_IMPORT_REMOVE_CONFLICT) {
                zend_hash_del(Z_ARRVAL_P(other), entry->key);
            }
            if (action != ROUTE_IMPORT_APPEND) {
                zend_hash_del(dest, entry->key);
            }
            zval value;
            ZVAL_COPY(&value, &entry->val);
            zend_hash_add_new(dest, entry->key, &value);
            if (ranked) {
                zend_hash_del(current, entry->key);
                zval *priority = zend_hash_find(incoming, entry->key);
                if (priority) {
                    zend_hash_add_new(current, entry->key, priority);
                }
            }
        } ZEND_HASH_FOREACH_END();
    }
    /* Mirror the final foreach value until addCollection returns. */
    ZVAL_COPY(result, &src->arData[src->nNumUsed - 1].val);
}

static zend_always_inline void route_import(zval *result, zval *collection, zval *routes)
{
    collection_import(result, collection, routes, false);
}

static zend_always_inline void alias_import(zval *result, zval *collection, zval *aliases)
{
    collection_import(result, collection, aliases, true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_import_args, 0, 2, MAY_BE_OBJECT | MAY_BE_FALSE)
    ZEND_ARG_TYPE_INFO(0, collection, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, routes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_import, route_import);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(alias_import_args, 0, 2, MAY_BE_OBJECT | MAY_BE_FALSE)
    ZEND_ARG_TYPE_INFO(0, collection, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_alias_import, alias_import);

extern bool symfony_route_prefix_matches(const zend_string *path, const zend_string *prefix);
static ZEND_COLD bool compiled_prefix_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\Routing\\CompiledRoute")) {
        return false;
    }
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("staticPrefix"));
    if (!info || info->ce != ce || !(info->flags & ZEND_ACC_PRIVATE) || info->hooks
        || (info->flags & ZEND_ACC_STATIC) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_STRING
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    compiled_prefix.offset = info->offset;
    compiled_prefix.owner = ce;
    return true;
}

static zend_always_inline void route_prefix(zval *result, zval *path, zval *compiled)
{
    ZVAL_DEREF(path);
    ZVAL_DEREF(compiled);
    ZVAL_NULL(result);
    if (Z_TYPE_P(compiled) != IS_OBJECT
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *object = Z_OBJ_P(compiled);
    if (zend_object_is_lazy(object) || (object->ce != compiled_prefix.owner && !compiled_prefix_layout(object->ce))) {
        return;
    }
    const zval *prefix = OBJ_PROP(object, compiled_prefix.offset);
    if (Z_TYPE_P(prefix) != IS_STRING) {
        return;
    }
    if (Z_TYPE_P(path) == IS_STRING) {
        ZVAL_BOOL(result, symfony_route_prefix_matches(Z_STR_P(path), Z_STR_P(prefix)));
    } else if (Z_TYPE_P(path) == IS_NULL && symfony_route_prefix_matches(ZSTR_EMPTY_ALLOC(), Z_STR_P(prefix))) {
        /* Only a prefix made entirely of slashes can match an empty string. */
        ZVAL_TRUE(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_prefix_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, compiled, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_prefix, route_prefix);

/* Only the concrete RequestContext has a known, side-effect-free scheme
 * getter. Keep subclass hooks, lazy objects and missing fields in PHP. */
static ZEND_COLD bool compiled_context_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\Routing\\RequestContext")) {
        return false;
    }
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("scheme"));
    if (!info || info->ce != ce || !(info->flags & ZEND_ACC_PRIVATE) || info->hooks
        || (info->flags & ZEND_ACC_STATIC) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_STRING
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    compiled_context.http_port = 0;
    compiled_context.https_port = 0;
    compiled_context.offset = info->offset;
    compiled_context.owner = ce;
    return true;
}

static zend_always_inline const zend_string *route_context_scheme(zval *context)
{
    if (context == NULL || Z_TYPE_P(context) != IS_OBJECT) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(context);
    if (zend_object_is_lazy(object) || object->handlers != zend_get_std_object_handlers()
        || (object->ce != compiled_context.owner && !compiled_context_layout(object->ce))) {
        return NULL;
    }
    const zval *value = OBJ_PROP(object, compiled_context.offset);
    return Z_TYPE_P(value) == IS_STRING ? Z_STR_P(value) : NULL;
}

static ZEND_COLD bool route_port_layout(zend_class_entry *ce)
{
    const zend_property_info *http = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("httpPort"));
    const zend_property_info *https = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("httpsPort"));
    if (!http || !https || http->ce != ce || https->ce != ce || http->hooks || https->hooks
        || !(http->flags & https->flags & ZEND_ACC_PRIVATE) || ((http->flags | https->flags) & ZEND_ACC_STATIC)
        || ZEND_TYPE_PURE_MASK(http->type) != MAY_BE_LONG || ZEND_TYPE_PURE_MASK(https->type) != MAY_BE_LONG
        || http->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || https->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    compiled_context.http_port = http->offset;
    compiled_context.https_port = https->offset;
    return true;
}

extern void symfony_route_authority(zval *result, const zend_string *scheme, const zend_string *host,
    bool network, int64_t http, int64_t https);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_authority_args, 0, 4, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, context, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, scheme, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, host, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, network, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_authority)
{
    zval *context, *scheme, *host, *network;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(context)
        Z_PARAM_ZVAL(scheme)
        Z_PARAM_ZVAL(host)
        Z_PARAM_ZVAL(network)
    ZEND_PARSE_PARAMETERS_END();
    if (Z_TYPE_P(scheme) != IS_STRING || Z_TYPE_P(host) != IS_STRING
        || (Z_TYPE_P(network) != IS_TRUE && Z_TYPE_P(network) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || !route_context_scheme(context)) {
        RETURN_NULL();
    }
    if (UNEXPECTED(!compiled_context.http_port && !route_port_layout(Z_OBJCE_P(context)))) {
        RETURN_NULL();
    }
    const zval *http = OBJ_PROP(Z_OBJ_P(context), compiled_context.http_port);
    const zval *https = OBJ_PROP(Z_OBJ_P(context), compiled_context.https_port);
    if (Z_TYPE_P(http) != IS_LONG || Z_TYPE_P(https) != IS_LONG) {
        RETURN_NULL();
    }
    symfony_route_authority(return_value, Z_STR_P(scheme), Z_STR_P(host),
        Z_TYPE_P(network) == IS_TRUE, Z_LVAL_P(http), Z_LVAL_P(https));
}

/* Only match patterns already compiled by PHP in the current locale.
 * A miss in the cache still goes through the original PHP call site. */
void symfony_zend_route_host_match(zval *result, const zval *pattern, const zval *host, const zval *defaults)
{
    zval matched, captures;
    ZVAL_NULL(&matched);
    ZVAL_NULL(&captures);
    if (!match_cached(pattern, host, &matched, &captures)) {
        return;
    }
    if (Z_TYPE(matched) != IS_LONG || !Z_LVAL(matched)) {
        ZVAL_FALSE(result);
    } else if (Z_TYPE(captures) == IS_ARRAY
        && !zend_hash_str_exists(Z_ARRVAL(captures), ZEND_STRL("_route"))) {
        route_defaults(result, &captures, defaults);
    }
    zval_ptr_dtor(&captures);
}

extern void symfony_route_static_selection(zval *result, const HashTable *rows,
    const zval *host, const zend_string *request, const zend_string *scheme, bool captures);

static zend_always_inline void route_static_selection(zval *result, zval *rows, zval *host, zval *request, zval *context, bool captures)
{
    ZVAL_DEREF(rows);
    ZVAL_DEREF(host);
    ZVAL_DEREF(request);
    if (Z_TYPE_P(rows) != IS_ARRAY || Z_TYPE_P(request) != IS_STRING
        || (Z_TYPE_P(host) != IS_NULL && Z_TYPE_P(host) != IS_STRING)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    symfony_route_static_selection(result, Z_ARRVAL_P(rows), host, Z_STR_P(request), route_context_scheme(context), captures);
}

static zend_always_inline void route_path_selection(zval *result, zval *rows, zval *request, zval *context)
{
    zval host;
    ZVAL_NULL(&host);
    route_static_selection(result, rows, &host, request, context, false);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_path_selection_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, rows, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, context, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_route_path_selection, route_path_selection);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_static_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, rows, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, host, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, context, IS_MIXED, 0, "null")
ZEND_END_ARG_INFO()

static zend_always_inline void route_select(INTERNAL_FUNCTION_PARAMETERS, bool captures)
{
    zval *rows, *host, *request, *context = NULL;
    ZEND_PARSE_PARAMETERS_START(3, 4)
        Z_PARAM_ZVAL(rows)
        Z_PARAM_ZVAL(host)
        Z_PARAM_ZVAL(request)
        Z_PARAM_OPTIONAL
        Z_PARAM_ZVAL(context)
    ZEND_PARSE_PARAMETERS_END();
    route_static_selection(return_value, rows, host, request, context, captures);
}

static PHP_FUNCTION(symfony_rust_route_static_selection)
{
    route_select(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

static PHP_FUNCTION(symfony_rust_route_host_selection)
{
    route_select(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

extern bool symfony_route_dynamic_selection(zval *result, const HashTable *rows,
    const HashTable *matches, const zend_string *request, const zend_string *scheme);

static zend_always_inline void route_dynamic_selection(zval *result, zval *rows, zval *matches, zval *request, zval *context)
{
    ZVAL_DEREF(rows);
    ZVAL_DEREF(matches);
    ZVAL_DEREF(request);
    if (Z_TYPE_P(rows) != IS_ARRAY || Z_TYPE_P(request) != IS_STRING || Z_TYPE_P(matches) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    ZVAL_UNDEF(result);
    if (!symfony_route_dynamic_selection(result, Z_ARRVAL_P(rows), Z_ARRVAL_P(matches), Z_STR_P(request), route_context_scheme(context))) {
        zval_ptr_dtor(result);
        ZVAL_NULL(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_dynamic_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, rows, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, matches, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, context, IS_MIXED, 0, "null")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_dynamic_selection)
{
    zval *rows, *matches, *request, *context = NULL;
    ZEND_PARSE_PARAMETERS_START(3, 4)
        Z_PARAM_ZVAL(rows)
        Z_PARAM_ZVAL(matches)
        Z_PARAM_ZVAL(request)
        Z_PARAM_OPTIONAL
        Z_PARAM_ZVAL(context)
    ZEND_PARSE_PARAMETERS_END();
    route_dynamic_selection(return_value, rows, matches, request, context);
}

extern bool symfony_route_accepts(const zend_string *request, const zval *values, uint32_t count, bool scheme);

static zend_always_inline void route_accepts(zval *result, zval *request, zval *values, bool scheme)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(values);
    if (Z_TYPE_P(request) != IS_STRING || Z_TYPE_P(values) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    const HashTable *list = Z_ARRVAL_P(values);
    if (!list->nNumOfElements) {
        ZVAL_BOOL(result, !scheme);
    } else if (HT_IS_PACKED(list) && list->nNumUsed == list->nNumOfElements) {
        ZVAL_BOOL(result, symfony_route_accepts(Z_STR_P(request), list->arPacked, list->nNumUsed, scheme));
    } else {
        ZVAL_NULL(result);
    }
}

extern void symfony_route_plain_match(zval *result, const zend_string *request, const HashTable *methods,
    const zval *condition, const zval *schemes);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_plain_match_args, 0, 4, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, matcher, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, route, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, methods, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_plain_match)
{
    zval *matcher, *route, *request, *methods;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(matcher)
        Z_PARAM_ZVAL(route)
        Z_PARAM_ZVAL(request)
        Z_PARAM_ZVAL(methods)
    ZEND_PARSE_PARAMETERS_END();
    if (Z_TYPE_P(matcher) != IS_OBJECT || Z_TYPE_P(route) != IS_OBJECT || Z_TYPE_P(request) != IS_STRING
        || Z_TYPE_P(methods) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        RETURN_NULL();
    }
    zend_object *object = Z_OBJ_P(route);
    if (zend_object_is_lazy(object) || object->handlers != zend_get_std_object_handlers()
        || (object->ce != route_value_fields.owner && !route_value_layout(object->ce))) {
        RETURN_NULL();
    }
    const HashTable *table = &Z_OBJCE_P(matcher)->function_table;
    const zend_function *check = zend_hash_str_find_ptr(table, ZEND_STRL("handlerouterequirements"));
    if (!check || !check->common.scope || !zend_string_equals_literal(check->common.scope->name, "Symfony\\Component\\Routing\\Matcher\\UrlMatcher")) {
        RETURN_NULL();
    }
    if (check->common.scope != Z_OBJCE_P(matcher)) {
        const zend_function *get = zend_hash_str_find_ptr(table, ZEND_STRL("getattributes"));
        const zend_function *merge = zend_hash_str_find_ptr(table, ZEND_STRL("mergedefaults"));
        if (!get || !merge || get->common.scope != check->common.scope || merge->common.scope != check->common.scope) {
            RETURN_NULL();
        }
    }
    symfony_route_plain_match(return_value, Z_STR_P(request), Z_ARRVAL_P(methods),
        OBJ_PROP(object, route_value_fields.condition_offset), OBJ_PROP(object, route_value_fields.schemes_offset));
}

extern void symfony_route_attributes(zval *result, const HashTable *defaults, const HashTable *options,
    const zval *name, const Bucket *entries, uint32_t used);

static zend_always_inline void route_attributes(zval *result, zval *route, zval *name, zval *captures)
{
    ZVAL_DEREF(route);
    ZVAL_DEREF(name);
    ZVAL_DEREF(captures);
    if (Z_TYPE_P(route) != IS_OBJECT || Z_TYPE_P(name) != IS_STRING || Z_TYPE_P(captures) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    zend_object *object = Z_OBJ_P(route);
    if (zend_object_is_lazy(object)
        || (object->ce != route_value_fields.owner && !route_value_layout(object->ce))) {
        ZVAL_NULL(result);
        return;
    }
    const zval *defaults = OBJ_PROP(object, route_value_fields.defaults_offset);
    const zval *options = OBJ_PROP(object, route_value_fields.options_offset);
    if (Z_TYPE_P(defaults) != IS_ARRAY || Z_TYPE_P(options) != IS_ARRAY) {
        ZVAL_NULL(result);
        return;
    }
    const HashTable *params = Z_ARRVAL_P(captures);
    symfony_route_attributes(result, Z_ARRVAL_P(defaults), Z_ARRVAL_P(options), name,
        params->arData, HT_IS_PACKED(params) ? 0 : params->nNumUsed);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_attributes_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, route, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, captures, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_route_attributes, route_attributes);

static zend_always_inline void route_scheme(zval *result, zval *query, zval *route)
{
    ZVAL_DEREF(route);
    if (Z_TYPE_P(route) != IS_OBJECT) {
        ZVAL_NULL(result);
        return;
    }
    zend_object *object = Z_OBJ_P(route);
    if (zend_object_is_lazy(object)
        || (object->ce != route_value_fields.owner && !route_value_layout(object->ce))) {
        ZVAL_NULL(result);
        return;
    }
    route_accepts(result, query, OBJ_PROP(object, route_value_fields.schemes_offset), true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_scheme_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, query, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, route, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_scheme, route_scheme);

static zend_always_inline void route_method(zval *result, zval *request, zval *methods)
{
    route_accepts(result, request, methods, false);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_method_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, methods, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_method, route_method);

extern size_t symfony_route_slash(zval *result, const zend_string *pattern,
    const HashTable *expressions, bool *trailing, bool *remember);

static zend_always_inline void route_slash(zval *result, zval *pattern)
{
    ZVAL_DEREF(pattern);
    if (UNEXPECTED(Z_TYPE_P(pattern) != IS_STRING || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        ZVAL_NULL(result);
        return;
    }
    bool trailing = false, remember = false;
    const size_t end = symfony_route_slash(result, Z_STR_P(pattern), route_expressions, &trailing, &remember);
    if (!end) {
        return;
    }
    const char *bytes = Z_STRVAL_P(pattern);
    zend_string *expression = zend_string_concat3(bytes, end - trailing, ZEND_STRL("/?$"),
        bytes + end + 1, Z_STRLEN_P(pattern) - end - 1);
    zend_array *list = zend_new_array(2);
    zend_hash_real_init_packed(list);
    zval flag = {0};
    ZVAL_BOOL(&flag, trailing);
    ZEND_HASH_FILL_PACKED(list) {
        ZEND_HASH_FILL_SET_STR(expression);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET(&flag);
        ZEND_HASH_FILL_NEXT();
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(result, list);
    if (remember) {
        if (!route_expressions) {
            route_expressions = zend_new_array(8);
        }
        // Rust checked this key before preparing the pair. Zend owns both
        // references and separates the array on any subsequent PHP write.
        GC_ADDREF(list);
        zend_hash_add_new(route_expressions, Z_STR_P(pattern), result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_slash_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, pattern, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_slash, route_slash);

extern const char *symfony_route_segment(const zend_string *pattern, size_t *length);
static zend_always_inline void route_path(zval *result, zval *pattern)
{
    ZVAL_DEREF(pattern);
    if (UNEXPECTED(Z_TYPE_P(pattern) != IS_STRING)) {
        ZVAL_NULL(result);
        return;
    }
    size_t length;
    const char *tail = symfony_route_segment(Z_STR_P(pattern), &length);
    if (!tail) {
        ZVAL_NULL(result);
    } else if (!length) {
        ZVAL_CHAR(result, '/');
    } else if (tail == Z_STRVAL_P(pattern) + 1 && length + 1 == Z_STRLEN_P(pattern) && Z_STRVAL_P(pattern)[0] == '/') {
        ZVAL_COPY(result, pattern);
    } else {
        ZVAL_STR(result, zend_string_concat2(ZEND_STRL("/"), tail, length));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_path_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, pattern, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_path, route_path);

extern void symfony_route_filter_query(zval *result, const zval *extra, const HashTable *defaults, const zval *empty);
static zend_always_inline void route_filter_query(zval *result, zval *extra, zval *defaults)
{
    ZVAL_DEREF(extra);
    ZVAL_DEREF(defaults);
    if (Z_TYPE_P(extra) == IS_ARRAY && Z_TYPE_P(defaults) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        zval empty;
        ZVAL_EMPTY_ARRAY(&empty);
        symfony_route_filter_query(result, extra, Z_ARRVAL_P(defaults), &empty);
        return;
    }
    ZVAL_NULL(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_filter_query_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, extra, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, defaults, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_filter_query, route_filter_query);

extern void symfony_route_parameter_slot(zval *result, const HashTable *variables, const HashTable *parameters, const HashTable *defaults);
static zend_always_inline void route_parameter_slot(zval *result, zval *variables, zval *parameters, zval *defaults)
{
    ZVAL_DEREF(variables);
    ZVAL_DEREF(parameters);
    if (Z_TYPE_P(variables) != IS_ARRAY || Z_TYPE_P(parameters) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    if (defaults) {
        ZVAL_DEREF(defaults);
    }
    symfony_route_parameter_slot(result, Z_ARRVAL_P(variables), Z_ARRVAL_P(parameters),
        defaults && Z_TYPE_P(defaults) == IS_ARRAY ? Z_ARRVAL_P(defaults) : NULL);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_parameter_slot_args, 0, 2, MAY_BE_LONG | MAY_BE_BOOL | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, variables, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, defaults, IS_MIXED, 0, "null")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_parameter_slot)
{
    zval *variables, *parameters, *defaults = NULL;
    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_ZVAL(variables)
        Z_PARAM_ZVAL(parameters)
        Z_PARAM_OPTIONAL
        Z_PARAM_ZVAL(defaults)
    ZEND_PARSE_PARAMETERS_END();
    route_parameter_slot(return_value, variables, parameters, defaults);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_route_parameter_slot, 2) { route_parameter_slot(return_value, arg1, arg2, NULL); }
static ZEND_FRAMELESS_FUNCTION(symfony_rust_route_parameter_slot, 3) { route_parameter_slot(return_value, arg1, arg2, arg3); }
static const zend_frameless_function_info route_parameter_slot_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_route_parameter_slot, 2), 2},
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_route_parameter_slot, 3), 3},
    {0}
};

extern void symfony_route_context_path(zval *result, const HashTable *tokens, const zval *defaults,
    const zval *context, const zval *parameters, const zval *empty);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_context_path_args, 0, 4, MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, tokens, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, defaults, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, context, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_context_path)
{
    zval *tokens, *defaults, *context, *parameters;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(tokens)
        Z_PARAM_ZVAL(defaults)
        Z_PARAM_ZVAL(context)
        Z_PARAM_ZVAL(parameters)
    ZEND_PARSE_PARAMETERS_END();
    if (Z_TYPE_P(tokens) != IS_ARRAY || Z_TYPE_P(defaults) != IS_ARRAY || Z_TYPE_P(context) != IS_ARRAY
        || Z_TYPE_P(parameters) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        RETURN_NULL();
    }
    zval empty;
    ZVAL_EMPTY_STRING(&empty);
    symfony_route_context_path(return_value, Z_ARRVAL_P(tokens), defaults, context, parameters, &empty);
}

extern void symfony_route_optional_path(zval *result, const HashTable *tokens, const HashTable *defaults, const HashTable *parameters, const zval *empty);
static zend_always_inline void route_optional_path(zval *result, zval *tokens, zval *defaults, zval *parameters)
{
    ZVAL_DEREF(tokens);
    ZVAL_DEREF(defaults);
    ZVAL_DEREF(parameters);
    if (Z_TYPE_P(tokens) == IS_ARRAY && Z_TYPE_P(defaults) == IS_ARRAY && Z_TYPE_P(parameters) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        zval empty;
        ZVAL_EMPTY_STRING(&empty);
        symfony_route_optional_path(result, Z_ARRVAL_P(tokens), Z_ARRVAL_P(defaults), Z_ARRVAL_P(parameters), &empty);
        return;
    }
    ZVAL_NULL(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_optional_path_args, 0, 3, MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, tokens, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, defaults, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_route_optional_path, route_optional_path);

extern void symfony_route_validation_pattern(zval *result, const HashTable *token);
static zend_always_inline void route_validation_pattern(zval *result, zval *token)
{
    ZVAL_DEREF(token);
    if (Z_TYPE_P(token) == IS_ARRAY && zend_execute_ex == execute_ex && symfony_zend_pcre_defaults()) {
        symfony_route_validation_pattern(result, Z_ARRVAL_P(token));
        return;
    }
    ZVAL_NULL(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_validation_pattern_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, token, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_validation_pattern, route_validation_pattern);

extern const zval *symfony_route_static_url(const HashTable *tokens);
static zend_always_inline void route_static_url(zval *result, zval *tokens)
{
    ZVAL_DEREF(tokens);
    if (Z_TYPE_P(tokens) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        const zval *value = symfony_route_static_url(Z_ARRVAL_P(tokens));
        if (value) {
            ZVAL_COPY(result, value);
            return;
        }
    }
    ZVAL_NULL(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_static_url_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, tokens, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_static_url, route_static_url);

extern bool symfony_route_scalar_parameters(const HashTable *parameters);

static zend_always_inline void route_scalar_parameters(zval *result, zval *parameters)
{
    ZVAL_DEREF(parameters);
    ZVAL_BOOL(result, Z_TYPE_P(parameters) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
        && symfony_route_scalar_parameters(Z_ARRVAL_P(parameters)));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_scalar_parameters_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_scalar_parameters, route_scalar_parameters);

extern void symfony_route_encode(zval *result, const zval *value, bool fragment);

static zend_always_inline void route_encode(zval *result, zval *value, zval *fragment)
{
    ZVAL_DEREF(value);
    ZVAL_DEREF(fragment);
    if ((Z_TYPE_P(fragment) != IS_TRUE && Z_TYPE_P(fragment) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    symfony_route_encode(result, value, Z_TYPE_P(fragment) == IS_TRUE);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_encode_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, fragment, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_encode, route_encode);

extern void symfony_route_encode_path(zval *result, const zval *value, int64_t sites);

static zend_always_inline void route_encode_path(zval *result, zval *value, zval *sites)
{
    ZVAL_DEREF(value);
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(sites) != IS_LONG || Z_LVAL_P(sites) < 1 || Z_LVAL_P(sites) > 7 || !(Z_LVAL_P(sites) & 1)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    symfony_route_encode_path(result, value, Z_LVAL_P(sites));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_encode_path_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, sites, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_encode_path, route_encode_path);

const HashTable *symfony_zend_localized_defaults(const zval *route)
{
    if (Z_TYPE_P(route) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(route))
        || (Z_OBJCE_P(route) != route_value_fields.owner && !route_value_layout(Z_OBJCE_P(route)))) {
        return NULL;
    }
    const zval *defaults = OBJ_PROP(Z_OBJ_P(route), route_value_fields.defaults_offset);
    return Z_TYPE_P(defaults) == IS_ARRAY ? Z_ARRVAL_P(defaults) : NULL;
}

extern void symfony_route_localized(zval *result, const HashTable *rows, const HashTable *aliases,
    const zend_string *name, const zend_string *locale, bool builtin_search);

static zend_always_inline void route_localized(zval *result, zval *rows, zval *name, zval *locale)
{
    ZVAL_DEREF(rows);
    ZVAL_DEREF(name);
    ZVAL_DEREF(locale);
    if (Z_TYPE_P(rows) != IS_ARRAY || Z_TYPE_P(name) != IS_STRING || Z_TYPE_P(locale) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    symfony_route_localized(result, Z_ARRVAL_P(rows), NULL, Z_STR_P(name), Z_STR_P(locale), false);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_localized_args, 0, 3, MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, rows, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, locale, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_route_localized, route_localized);

static zend_always_inline void route_localized_object(zval *result, zval *collection, zval *name, zval *locale)
{
    ZVAL_DEREF(collection);
    ZVAL_DEREF(name);
    ZVAL_DEREF(locale);
    ZVAL_NULL(result);
    if (Z_TYPE_P(collection) != IS_OBJECT || Z_TYPE_P(name) != IS_STRING || Z_TYPE_P(locale) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *object = Z_OBJ_P(collection);
    if (zend_object_is_lazy(object)
        || (object->ce != route_import_fields.owner && !route_import_layout(object->ce))) {
        return;
    }
    const zval *rows = OBJ_PROP(object, route_import_fields.offsets[0]);
    const zval *aliases = OBJ_PROP(object, route_import_fields.offsets[1]);
    if (Z_TYPE_P(rows) == IS_ARRAY && Z_TYPE_P(aliases) == IS_ARRAY) {
        symfony_route_localized(result, Z_ARRVAL_P(rows), Z_ARRVAL_P(aliases), Z_STR_P(name), Z_STR_P(locale),
            route_import_fields.builtin_search);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_TYPE_MASK_EX(route_localized_object_args, 0, 3, Symfony\\Component\\Routing\\Route, MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, collection, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, locale, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_route_localized_object, route_localized_object);

extern bool symfony_route_plain_host(const zend_string *pattern);
static zend_always_inline void route_host(zval *result, zval *pattern)
{
    ZVAL_DEREF(pattern);
    if (Z_TYPE_P(pattern) == IS_NULL) {
        ZVAL_EMPTY_STRING(result);
    } else if (Z_TYPE_P(pattern) == IS_STRING && symfony_route_plain_host(Z_STR_P(pattern))) {
        ZVAL_COPY(result, pattern);
    } else {
        ZVAL_NULL(result);
    }
}

SINGLE_READER(symfony_rust_route_host, route_host);

bool symfony_zend_route_map_observed(void)
{
    return ZEND_OBSERVER_ENABLED || zend_execute_internal;
}

zend_string *symfony_zend_route_buffer(size_t length, uint8_t **contents)
{
    zend_string *output = zend_string_alloc(length, false);
    ZSTR_VAL(output)[length] = '\0';
    *contents = (uint8_t *) ZSTR_VAL(output);
    return output;
}

extern zend_string *symfony_route_rule(const zend_string *input, bool upper);

static zend_always_inline zend_string *route_rule(zend_string *token, bool upper)
{
    zend_string *converted = symfony_route_rule(token, upper);
    return converted ? converted : zend_string_copy(token);
}

static zend_always_inline void route_rules(zval *result, zval *input, bool upper)
{
    ZVAL_DEREF(input);
    if (UNEXPECTED(ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        ZVAL_NULL(result);
        return;
    }
    if (Z_TYPE_P(input) == IS_STRING) {
        zend_array *list = zend_new_array(1);
        zend_hash_real_init_packed(list);
        ZEND_HASH_FILL_PACKED(list) {
            ZEND_HASH_FILL_SET_STR(route_rule(Z_STR_P(input), upper));
            ZEND_HASH_FILL_NEXT();
        } ZEND_HASH_FILL_END();
        ZVAL_ARR(result, list);
        return;
    }
    if (Z_TYPE_P(input) != IS_ARRAY) {
        ZVAL_NULL(result);
        return;
    }

    zend_array *source = Z_ARRVAL_P(input);
    uint32_t size = zend_hash_num_elements(source);
    /* An empty map can retain its next append index after removals. */
    if (size == 0) {
        ZVAL_COPY(result, input);
        return;
    }
    zend_array *list = zend_new_array(size);
    zval *value;
    if (HT_IS_PACKED(source) && HT_IS_WITHOUT_HOLES(source)) {
        zend_hash_real_init_packed(list);
        ZEND_HASH_FILL_PACKED(list) {
            ZEND_HASH_PACKED_FOREACH_VAL(source, value) {
                if (UNEXPECTED(Z_TYPE_P(value) != IS_STRING)) {
                    ZEND_HASH_FILL_FINISH();
                    goto fallback;
                }
                ZEND_HASH_FILL_SET_STR(route_rule(Z_STR_P(value), upper));
                ZEND_HASH_FILL_NEXT();
            } ZEND_HASH_FOREACH_END();
        } ZEND_HASH_FILL_END();
    } else {
        zend_ulong index;
        zend_string *name;
        ZEND_HASH_FOREACH_KEY_VAL(source, index, name, value) {
            if (UNEXPECTED(Z_TYPE_P(value) != IS_STRING)) {
                goto fallback;
            }
            zval mapped;
            ZVAL_STR(&mapped, route_rule(Z_STR_P(value), upper));
            if (name) {
                zend_hash_add_new(list, name, &mapped);
            } else {
                zend_hash_index_add_new(list, index, &mapped);
            }
        } ZEND_HASH_FOREACH_END();
    }
    ZVAL_ARR(result, list);
    return;

fallback:
    zend_array_destroy(list);
    ZVAL_NULL(result);
}

static zend_always_inline void route_methods(zval *result, zval *input)
{
    route_rules(result, input, true);
}

static zend_always_inline void route_schemes(zval *result, zval *input)
{
    route_rules(result, input, false);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_rules_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, input, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_methods, route_methods);
SINGLE_READER(symfony_rust_route_schemes, route_schemes);

void symfony_zend_entry_index(HashTable *map, zend_string *key, size_t index)
{
    zval value;
    ZVAL_LONG(&value, (zend_long) index);
    zend_symtable_update(map, key, &value);
}

static void entry_copy_default(zval *value)
{
    Z_TRY_ADDREF_P(value);
}

void symfony_zend_entry_defaults(zval *result, HashTable *defaults, const zval *name, bool canonical)
{
    HashTable *map = zend_new_array(zend_hash_num_elements(defaults) + 1);
    zval value;
    ZVAL_COPY(&value, name);
    zend_hash_str_update(map, ZEND_STRL("_route"), &value);
    if (zend_hash_num_elements(defaults)) {
        zend_hash_merge(map, defaults, entry_copy_default, false);
        if (canonical) {
            zend_hash_str_del(map, ZEND_STRL("_canonical_route"));
        }
    }
    ZVAL_ARR(result, map);
}

void symfony_zend_entry_pack(zval *result, const zval *fields)
{
    zend_array *list = zend_new_array(7);
    zend_hash_real_init_packed(list);
    ZEND_HASH_FILL_PACKED(list) {
        for (size_t i = 0; i < 7; ++i) {
            ZEND_HASH_FILL_SET(&fields[i]);
            ZEND_HASH_FILL_NEXT();
        }
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(result, list);
}

extern bool symfony_route_entry(zval *result, const zval *args, const zval *defaults,
    const zval *condition, const zval *methods, const zval *schemes);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_entry_args, 0, 5, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, route, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, vars, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, hasTrailingSlash, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, hasTrailingVar, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_entry)
{
    if (UNEXPECTED(ZEND_NUM_ARGS() != 5)) {
        zend_wrong_parameters_count_error(5, 5);
        return;
    }
    zval *args = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_TYPE_P(args) != IS_OBJECT || zend_execute_ex != execute_ex
        || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        RETURN_NULL();
    }
    zend_object *route = Z_OBJ_P(args);
    if (UNEXPECTED(zend_object_is_lazy(route)
        || (route->ce != route_value_fields.owner && !route_value_layout(route->ce)))) {
        RETURN_NULL();
    }
    if (!symfony_route_entry(return_value, args, OBJ_PROP(route, route_value_fields.defaults_offset),
            OBJ_PROP(route, route_value_fields.condition_offset), OBJ_PROP(route, route_value_fields.methods_offset),
            OBJ_PROP(route, route_value_fields.schemes_offset))) {
        RETURN_NULL();
    }
}

extern int64_t symfony_route_static_conflict(const zval *groups, const zval *url);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_static_conflict_args, 0, 2, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, groups, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, url, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void route_static_conflict(zval *result, zval *groups, zval *url)
{
    ZVAL_DEREF(groups);
    ZVAL_DEREF(url);
    if (zend_execute_ex != execute_ex || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        ZVAL_LONG(result, 1);
        return;
    }
    ZVAL_LONG(result, symfony_route_static_conflict(groups, url));
}

BAG_READER_2(symfony_rust_route_static_conflict, route_static_conflict);

extern bool symfony_route_hostless(const zval *entries);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_hostless_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, entries, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void route_hostless(zval *result, zval *entries)
{
    ZVAL_DEREF(entries);
    ZVAL_BOOL(result, zend_execute_ex == execute_ex && !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && symfony_route_hostless(entries));
}

SINGLE_READER(symfony_rust_route_hostless, route_hostless);

extern void symfony_route_cache_export(zval *result, const zval *value, int64_t seen);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_cache_export_args, 0, 2, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, sites, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void route_cache_export(zval *result, zval *value, zval *sites)
{
    ZVAL_DEREF(value);
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(sites) != IS_LONG || Z_LVAL_P(sites) < 0 || Z_LVAL_P(sites) > 3
        || zend_execute_ex != execute_ex || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        ZVAL_NULL(result);
        return;
    }
    symfony_route_cache_export(result, value, Z_LVAL_P(sites));
}

BAG_READER_2(symfony_rust_route_cache_export, route_cache_export);

extern int64_t symfony_route_prefix_candidate(const zval *prefix, const zval *literal, const zval *parent,
    const zval *prefixes, const zval *literals, const zval *items);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_prefix_candidate_args, 0, 6, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, prefix, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, literal, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, parent, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, prefixes, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, literals, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, items, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_prefix_candidate)
{
    zval *prefix, *literal, *parent, *prefixes, *literals, *items;
    ZEND_PARSE_PARAMETERS_START(6, 6)
        Z_PARAM_ZVAL(prefix)
        Z_PARAM_ZVAL(literal)
        Z_PARAM_ZVAL(parent)
        Z_PARAM_ZVAL(prefixes)
        Z_PARAM_ZVAL(literals)
        Z_PARAM_ZVAL(items)
    ZEND_PARSE_PARAMETERS_END();
    if (zend_execute_ex != execute_ex || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        RETURN_NULL();
    }
    int64_t count = symfony_route_prefix_candidate(prefix, literal, parent, prefixes, literals, items);
    if (count < 0) {
        RETURN_NULL();
    }
    RETURN_LONG(count - 1);
}

extern bool symfony_route_common_prefix(const zval *left, const zval *right, size_t base, bool pcre_defaults, int64_t *seen, size_t lengths[2]);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_common_prefix_args, 0, 4, MAY_BE_ARRAY | MAY_BE_LONG)
    ZEND_ARG_TYPE_INFO(0, prefix, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, anotherPrefix, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, baseLength, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, sites, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline zend_string *route_prefix_slice(zend_string *source, size_t length)
{
    if (length == ZSTR_LEN(source)) {
        return zend_string_copy(source);
    }
    return length ? zend_string_init(ZSTR_VAL(source), length, false) : ZSTR_EMPTY_ALLOC();
}

static PHP_FUNCTION(symfony_rust_route_common_prefix)
{
    zval *prefix, *another, *base, *sites;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(prefix)
        Z_PARAM_ZVAL(another)
        Z_PARAM_ZVAL(base)
        Z_PARAM_ZVAL(sites)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(prefix);
    ZVAL_DEREF(another);
    ZVAL_DEREF(base);
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(prefix) != IS_STRING || Z_TYPE_P(another) != IS_STRING
        || Z_TYPE_P(base) != IS_LONG || Z_LVAL_P(base) < 0
        || Z_TYPE_P(sites) != IS_LONG || Z_LVAL_P(sites) < 0 || Z_LVAL_P(sites) > 15) {
        RETURN_LONG(-1);
    }
    int64_t seen = Z_LVAL_P(sites);
    size_t lengths[2] = {0, 0};
    if (zend_execute_ex != execute_ex || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || !symfony_route_common_prefix(prefix, another, (size_t) Z_LVAL_P(base), symfony_zend_pcre_defaults(), &seen, lengths)) {
        RETURN_LONG(seen);
    }
    zend_string *full = route_prefix_slice(Z_STR_P(prefix), lengths[0]);
    zend_string *literal = lengths[0] == lengths[1] ? zend_string_copy(full) : route_prefix_slice(Z_STR_P(prefix), lengths[1]);
    zend_array *pair = zend_new_array(2);
    zend_hash_real_init_packed(pair);
    ZEND_HASH_FILL_PACKED(pair) {
        ZEND_HASH_FILL_SET_STR(full);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET_STR(literal);
        ZEND_HASH_FILL_NEXT();
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(return_value, pair);
}

void symfony_zend_prefix_join(zval *result, const unsigned char *text, size_t length,
    const unsigned char *separator, size_t separator_length)
{
    ZVAL_STR(result, zend_string_concat2((const char *) text, length, (const char *) separator, separator_length));
}

extern void symfony_route_static_prefix(zval *result, const zval *route, const zval *tokens);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_static_prefix_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, route, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, tokens, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void route_static_prefix(zval *result, zval *route, zval *tokens)
{
    ZVAL_DEREF(route);
    ZVAL_DEREF(tokens);
    if (Z_TYPE_P(route) != IS_OBJECT || Z_TYPE_P(tokens) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        ZVAL_NULL(result);
        return;
    }
    symfony_route_static_prefix(result, route, tokens);
}

BAG_READER_2(symfony_rust_route_static_prefix, route_static_prefix);

extern void symfony_route_expression(zval *result, const zval *tokens, size_t first, bool host, int64_t seen);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_expression_args, 0, 4, MAY_BE_STRING | MAY_BE_LONG)
    ZEND_ARG_TYPE_INFO(0, tokens, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, firstOptional, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, host, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, sites, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_expression)
{
    zval *tokens, *first, *host, *sites;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(tokens)
        Z_PARAM_ZVAL(first)
        Z_PARAM_ZVAL(host)
        Z_PARAM_ZVAL(sites)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(tokens);
    ZVAL_DEREF(first);
    ZVAL_DEREF(host);
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(tokens) != IS_ARRAY || (Z_TYPE_P(host) != IS_TRUE && Z_TYPE_P(host) != IS_FALSE)
        || Z_TYPE_P(first) != IS_LONG || Z_LVAL_P(first) < 0
        || Z_TYPE_P(sites) != IS_LONG || Z_LVAL_P(sites) < 0 || Z_LVAL_P(sites) > 15) {
        RETURN_LONG(-1);
    }
    if (zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults()) {
        RETURN_LONG(Z_LVAL_P(sites));
    }
    symfony_route_expression(return_value, tokens, (size_t) Z_LVAL_P(first), Z_TYPE_P(host) == IS_TRUE, Z_LVAL_P(sites));
}

static zend_string *route_terminal_patterns[2];
extern size_t symfony_route_terminal_pattern(unsigned char output[9], bool host);
extern void symfony_route_default_pattern(zval *result, const zval *following, bool host, bool utf8, int64_t seen);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_default_pattern_args, 0, 4, MAY_BE_STRING | MAY_BE_LONG)
    ZEND_ARG_TYPE_INFO(0, following, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, host, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, utf8, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, sites, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_default_pattern)
{
    zval *following, *host, *utf8, *sites;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(following)
        Z_PARAM_ZVAL(host)
        Z_PARAM_ZVAL(utf8)
        Z_PARAM_ZVAL(sites)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(following);
    ZVAL_DEREF(host);
    ZVAL_DEREF(utf8);
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(following) != IS_STRING || (Z_TYPE_P(host) != IS_TRUE && Z_TYPE_P(host) != IS_FALSE)
        || (Z_TYPE_P(utf8) != IS_FALSE && Z_TYPE_P(utf8) != IS_TRUE && Z_TYPE_P(utf8) != IS_LONG)
        || Z_TYPE_P(sites) != IS_LONG || Z_LVAL_P(sites) < 0 || Z_LVAL_P(sites) > 63) {
        RETURN_LONG(-1);
    }
    if (zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults()) {
        RETURN_LONG(Z_LVAL_P(sites));
    }
    /* The empty suffix only needs the default preg_quote call to be bound. */
    if (Z_STRLEN_P(following) == 0 && (Z_LVAL_P(sites) & 1)) {
        RETURN_STR_COPY(route_terminal_patterns[Z_TYPE_P(host) == IS_TRUE]);
    }
    symfony_route_default_pattern(return_value, following, Z_TYPE_P(host) == IS_TRUE, zend_is_true(utf8), Z_LVAL_P(sites));
}

extern void symfony_route_capture_groups(zval *result, const zval *regex, int64_t seen);
static zend_always_inline void route_capture_groups(zval *result, zval *regex, zval *sites)
{
    ZVAL_DEREF(regex);
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(regex) != IS_STRING || Z_TYPE_P(sites) != IS_LONG || Z_LVAL_P(sites) < 0 || Z_LVAL_P(sites) > 7) {
        ZVAL_LONG(result, -1);
        return;
    }
    if (zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults()) {
        ZVAL_LONG(result, Z_LVAL_P(sites));
        return;
    }
    symfony_route_capture_groups(result, regex, Z_LVAL_P(sites));
}

BAG_READER_2(symfony_rust_route_capture_groups, route_capture_groups);

static zend_always_inline void route_requirement(zval *result, zval *regex, zval *sites)
{
    ZVAL_DEREF(regex);
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(sites) != IS_LONG || Z_LVAL_P(sites) < 0) {
        ZVAL_LONG(result, -1);
        return;
    }
    symfony_route_requirement(result, regex, Z_LVAL_P(sites));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(route_requirement_args, 0, 2, MAY_BE_STRING | MAY_BE_LONG)
    ZEND_ARG_TYPE_INFO(0, regex, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, sites, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_route_requirement, route_requirement);

static zend_always_inline void input_scalar(zval *result, zval *bag, zval *key, zval *fallback)
{
    ZVAL_DEREF(bag);
    const zval *parameters = bag_parameters(bag);
    const zval *value = parameters ? symfony_input_scalar(Z_ARRVAL_P(parameters), key, fallback) : NULL;
    ZVAL_COPY(result, value ? (zval *) value : bag);
}

BAG_READER_3(symfony_rust_input_scalar, input_scalar);

static zend_always_inline void bag_contains(zval *result, zval *bag, zval *key)
{
    ZVAL_DEREF(bag);
    const zval *parameters = bag_parameters(bag);
    if (!parameters) {
        ZVAL_NULL(result);
    } else {
        ZVAL_BOOL(result, symfony_parameter_contains(Z_ARRVAL_P(parameters), key));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(bag_contains_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_bag_contains, bag_contains);

/* Borrow live PHP arrays only while Rust is scanning them. An ordinary
 * miss returns null or an empty list. False selects the scoped PHP path. */
void symfony_zend_format_key(zval *result, zend_string *key)
{
    ZVAL_STR_COPY(result, key);
}

void symfony_zend_mime_list(zval *result, zend_string *mime)
{
    if (!mime) {
        ZVAL_EMPTY_ARRAY(result);
        return;
    }
    zval value;
    ZVAL_STR_COPY(&value, mime);
    array_init_size(result, 1);
    zend_hash_next_index_insert_new(Z_ARRVAL_P(result), &value);
}

extern void symfony_mime_row(zval *result, zval *values);
extern bool symfony_mime_replacement(zval *result, const zval *current, const zval *mime);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(mime_row_args, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, mimeTypes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_mime_row, symfony_mime_row);

extern void symfony_mime_read(zval *result, const zval *row, bool all);
extern void symfony_format_read(zval *result, const zval *formats, const zval *mime, const zval *suffixes, bool fallback);
extern void symfony_suffix_read(zval *result, zval *mime, zval *suffixes);

static zend_always_inline void mime_lookup(zval *result, zval *formats, zval *format, bool all)
{
    ZVAL_DEREF(formats);
    ZVAL_DEREF(format);
    if (UNEXPECTED(Z_TYPE_P(formats) != IS_ARRAY || Z_TYPE_P(format) != IS_STRING)) {
        ZVAL_FALSE(result);
        return;
    }
    const zval *row = zend_symtable_find(Z_ARRVAL_P(formats), Z_STR_P(format));
    if (all && !row) {
        ZVAL_EMPTY_ARRAY(result);
        return;
    }
    symfony_mime_read(result, row, all);
}

static zend_always_inline void mime_first(zval *result, zval *formats, zval *format)
{
    mime_lookup(result, formats, format, false);
}

static zend_always_inline void mime_all(zval *result, zval *formats, zval *format)
{
    mime_lookup(result, formats, format, true);
}

static zend_always_inline void format_read(zval *result, zval *formats, zval *mime, zval *suffixes)
{
    symfony_format_read(result, formats, mime, suffixes, false);
}

static zend_always_inline void format_subtype(zval *result, zval *formats, zval *mime, zval *suffixes)
{
    symfony_format_read(result, formats, mime, suffixes, true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(mime_read_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, formats, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, format, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(format_read_args, 0, 3, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, formats, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, mime, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, suffixes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(suffix_read_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, mime, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, suffixes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_mime_first, mime_first);
BAG_READER_2(symfony_rust_mime_all, mime_all);
BAG_READER_3(symfony_rust_format_read, format_read);
BAG_READER_3(symfony_rust_format_subtype, format_subtype);
BAG_READER_2(symfony_rust_suffix_read, symfony_suffix_read);

extern bool symfony_preferred_select(zval *result, const zval *route, const zval *accepted, const zval *formats, const zval *suffixes);
extern bool symfony_accept_read(zval *result, const zval *request, const zval *key, uint8_t (*sites)[2], bool ready);
extern bool symfony_accept_builtins(uint8_t bound);

static bool preference_layout(zend_class_entry *ce)
{
    const zend_property_info *info;
#define FORMAT_SLOT(slot, name, mask, visibility) \
    info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL(name)); \
    if (!info || info->ce != ce || info->hooks || !(info->flags & (visibility)) \
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) \
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || ZEND_TYPE_PURE_MASK(info->type) != ((mask) | MAY_BE_NULL)) { \
        return false; \
    } \
    http_slots.slot = info->offset
    FORMAT_SLOT(preferred, "preferredFormat", MAY_BE_STRING, ZEND_ACC_PRIVATE);
    FORMAT_SLOT(format, "format", MAY_BE_STRING, ZEND_ACC_PROTECTED);
    FORMAT_SLOT(accepted, "acceptableContentTypes", MAY_BE_ARRAY, ZEND_ACC_PROTECTED);
#undef FORMAT_SLOT
    info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("attributes"));
    if (!info || info->ce != ce || (info->flags & ZEND_ACC_STATIC)
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || (info->hooks && info->hooks[ZEND_PROPERTY_HOOK_GET])) {
        return false;
    }
    http_slots.attributes = info->offset;
    info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("formats"));
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_STATIC)
        || !(info->flags & ZEND_ACC_PROTECTED) || (info->flags & ZEND_ACC_READONLY)
        || info->offset >= (uint32_t) ce->default_static_members_count
        || ZEND_TYPE_PURE_MASK(info->type) != (MAY_BE_ARRAY | MAY_BE_NULL)) {
        return false;
    }
    http_slots.formats = info->offset;
    zend_class_constant *suffixes = zend_hash_str_find_ptr(CE_CONSTANTS_TABLE(ce), ZEND_STRL("STRUCTURED_SUFFIX_FORMATS"));
    if (suffixes && suffixes->ce == ce && (ZEND_CLASS_CONST_FLAGS(suffixes) & ZEND_ACC_PRIVATE)
        && Z_TYPE(suffixes->value) == IS_ARRAY) {
        http_slots.structured_suffixes = &suffixes->value;
    }
    http_slots.preference_layout = true;
    return true;
}

bool symfony_zend_ascii_pcre(void)
{
#ifdef SYMFONY_HAS_PCRE_CACHE
    zend_string *locale = BG(ctype_string);
    return !locale || zend_string_equals_literal(locale, "C") || zend_string_equals_literal(locale, "C.UTF-8");
#else
    return false;
#endif
}

extern const zval *symfony_matcher_frames(const HashTable *rules, const HashTable *plan);
extern int symfony_matcher_single(const HashTable *frames, const HashTable *attributes);
extern bool symfony_matcher_run(const HashTable *frames, const HashTable *attributes, zval *result);

/* Subclasses keep their virtual get(). Bind only the standard bag once. */
static zend_always_inline const zval *matcher_parameters(zval *bag)
{
    ZVAL_DEREF(bag);
    if (Z_TYPE_P(bag) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(bag))) {
        return NULL;
    }
    zend_class_entry *ce = Z_OBJCE_P(bag);
    if (UNEXPECTED(!parameter_bag)) {
        verify_bag_layout(ce, false);
    }
    return ce == parameter_bag ? bag_field(bag) : NULL;
}

extern const zval *symfony_controller_attribute(const HashTable *attributes, const zval *key, const zval *missing);

static zend_always_inline void controller_attribute(zval *result, zval *request, zval *key)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(request);
    ZVAL_DEREF(key);
    zend_object *object = http_request(request);
    if (!object || zend_execute_ex != execute_ex
        || Z_TYPE_P(key) != IS_STRING
        || (!http_slots.preference_layout && !preference_layout(http_slots.owner))) {
        return;
    }
    const zval *params = matcher_parameters(OBJ_PROP(object, http_slots.attributes));
    if (params) {
        zval missing;
        ZVAL_FALSE(&missing);
        const zval *value = symfony_controller_attribute(Z_ARRVAL_P(params), key, &missing);
        ZVAL_COPY(result, (zval *) value);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(controller_attribute_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_controller_attribute, controller_attribute);

static ZEND_COLD bool argument_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpKernel\\ControllerMetadata\\ArgumentMetadata")) {
        return false;
    }
    symfony_argument_layout layout = { .owner = ce };
#define ARGUMENT_SLOT(field, key) do { \
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL(key)); \
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PRIVATE) \
        || (info->flags & ZEND_ACC_STATIC) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) { \
        return false; \
    } \
    layout.field = info->offset; \
} while (0)
    ARGUMENT_SLOT(name, "name");
    ARGUMENT_SLOT(variadic, "isVariadic");
    ARGUMENT_SLOT(nullable, "isNullable");
    ARGUMENT_SLOT(type, "type");
    ARGUMENT_SLOT(declared, "hasDefaultValue");
    ARGUMENT_SLOT(value, "defaultValue");
    ARGUMENT_SLOT(attributes, "attributes");
#undef ARGUMENT_SLOT
    argument_slots = layout;
    return true;
}

static zend_always_inline zend_object *argument_object(zval *argument)
{
    ZVAL_DEREF(argument);
    if (Z_TYPE_P(argument) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(argument))
        || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex || zend_execute_internal) {
        return NULL;
    }
    zend_object *meta = Z_OBJ_P(argument);
    if (meta->ce != argument_slots.owner && !argument_layout(meta->ce)) {
        return NULL;
    }
    return meta;
}

enum { ARGUMENT_ATTRIBUTE, ARGUMENT_VARIADIC, ARGUMENT_REQUEST };
extern int symfony_argument_attribute(const HashTable *attributes, const zval *name, const zval *type,
    uint8_t source, bool nullable, zend_long sites, zval *resolved);

/* Keep these values in sync with http_kernel::attributes::Resolution.
 * The bridge leaves the result null for scoped PHP resolution. */
enum { ARGUMENT_MISSING, ARGUMENT_PRESENT, ARGUMENT_SPREAD, ARGUMENT_INJECT_REQUEST, ARGUMENT_CHECK_SUBCLASS };

static zend_always_inline void single_argument(zval *result, zval *value)
{
    array_init_size(result, 1);
    zend_hash_next_index_insert(Z_ARRVAL_P(result), value);
}

static zend_always_inline void resolve_argument(zval *result, zval *request, zval *argument,
    uint8_t source, zend_long sites)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(request);
    zend_object *meta = argument_object(argument);
    if (!meta) {
        return;
    }
    const zval *variadic = OBJ_PROP(meta, argument_slots.variadic);
    if (Z_TYPE_P(variadic) != IS_TRUE && Z_TYPE_P(variadic) != IS_FALSE) {
        return;
    }
    if (source != ARGUMENT_REQUEST && (source == ARGUMENT_VARIADIC) != (Z_TYPE_P(variadic) == IS_TRUE)) {
        ZVAL_EMPTY_ARRAY(result);
        return;
    }
    zend_object *object = http_request(request);
    if (!object
        || (!http_slots.preference_layout && !preference_layout(http_slots.owner))) {
        return;
    }
    const zval *attributes = matcher_parameters(OBJ_PROP(object, http_slots.attributes));
    const zval *name = OBJ_PROP(meta, argument_slots.name);
    const zval *nullable = OBJ_PROP(meta, argument_slots.nullable);
    const zval *type = OBJ_PROP(meta, argument_slots.type);
    if (!attributes || Z_TYPE_P(name) != IS_STRING
        || (Z_TYPE_P(type) != IS_STRING && Z_TYPE_P(type) != IS_NULL)
        || (Z_TYPE_P(nullable) != IS_FALSE && Z_TYPE_P(nullable) != IS_TRUE)) {
        return;
    }
    zval value;
    switch (symfony_argument_attribute(Z_ARRVAL_P(attributes), name, type,
        source, Z_TYPE_P(nullable) == IS_TRUE, sites, &value)) {
        case ARGUMENT_MISSING:
            ZVAL_EMPTY_ARRAY(result);
            break;
        case ARGUMENT_PRESENT:
            single_argument(result, &value);
            break;
        case ARGUMENT_SPREAD:
            ZVAL_COPY_VALUE(result, &value);
            break;
        case ARGUMENT_INJECT_REQUEST:
            ZVAL_COPY(&value, request);
            single_argument(result, &value);
            break;
        case ARGUMENT_CHECK_SUBCLASS:
            ZVAL_FALSE(result);
            break;
    }
}

static zend_always_inline void argument_attribute(zval *result, zval *request, zval *argument, zval *sites)
{
    ZVAL_DEREF(sites);
    if (Z_TYPE_P(sites) != IS_LONG) {
        ZVAL_NULL(result);
        return;
    }
    resolve_argument(result, request, argument, ARGUMENT_ATTRIBUTE, Z_LVAL_P(sites));
}

static zend_always_inline void variadic_attribute(zval *result, zval *request, zval *argument)
{
    resolve_argument(result, request, argument, ARGUMENT_VARIADIC, 0);
}

static zend_always_inline void request_argument(zval *result, zval *request, zval *argument)
{
    resolve_argument(result, request, argument, ARGUMENT_REQUEST, 0);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(request_argument_args, 0, 2, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, argument, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(argument_value_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, argument, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_variadic_attribute, variadic_attribute);
BAG_READER_2(symfony_rust_request_argument, request_argument);

extern int symfony_argument_default(const zval *declared, const zval *value, const zval *type,
    const zval *nullable, const zval *variadic, zval *resolved);
extern int symfony_session_argument(const HashTable *attributes, const zval *name,
    const zval *session, zval *resolved);

static zend_always_inline void default_argument(zval *result, zval *argument)
{
    ZVAL_NULL(result);
    zend_object *meta = argument_object(argument);
    if (!meta) {
        return;
    }
    const zval *value = OBJ_PROP(meta, argument_slots.value);
    const zval *type = OBJ_PROP(meta, argument_slots.type);
    if (Z_TYPE_P(value) == IS_UNDEF || (Z_TYPE_P(type) != IS_STRING && Z_TYPE_P(type) != IS_NULL)) {
        return;
    }
    zval resolved;
    int status = symfony_argument_default(OBJ_PROP(meta, argument_slots.declared), value, type,
        OBJ_PROP(meta, argument_slots.nullable), OBJ_PROP(meta, argument_slots.variadic), &resolved);
    if (status == ARGUMENT_MISSING) {
        ZVAL_EMPTY_ARRAY(result);
    } else if (status == ARGUMENT_PRESENT) {
        single_argument(result, &resolved);
    }
}

static zend_always_inline void session_argument(zval *result, zval *request, zval *argument)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(request);
    zend_object *meta = argument_object(argument);
    zend_object *object = http_request(request);
    if (!meta || !object || (!http_slots.preference_layout && !preference_layout(http_slots.owner))) {
        return;
    }
    const zval *attrs = matcher_parameters(OBJ_PROP(object, http_slots.attributes));
    const zval *name = OBJ_PROP(meta, argument_slots.name);
    const zval *field = session_slot(request);
    if (!attrs || Z_TYPE_P(name) != IS_STRING || !field) {
        return;
    }
    zval value;
    int status = symfony_session_argument(Z_ARRVAL_P(attrs), name, symfony_session_ready(field), &value);
    if (status == ARGUMENT_MISSING) {
        ZVAL_FALSE(result);
    } else if (status == ARGUMENT_PRESENT) {
        ZVAL_COPY_VALUE(result, &value);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(session_argument_args, 0, 2, MAY_BE_OBJECT | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, argument, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(default_argument_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, argument, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_default_argument, default_argument);
BAG_READER_2(symfony_rust_session_argument, session_argument);

extern void symfony_named_arguments(const zend_function *fn, bool internal_names,
    bool variadic, const HashTable *arguments, zval *out);

/* A literal default lives in the function's opcode array. Expressions,
 * internal defaults and unfamiliar opcode layouts go through Reflection. */
const zval *symfony_zend_argument_default(const zend_function *fn, uint32_t index)
{
    if (fn->type != ZEND_USER_FUNCTION || index >= fn->op_array.last) {
        return NULL;
    }
    const zend_op *op = &fn->op_array.opcodes[index];
    if (op->opcode != ZEND_RECV_INIT || op->op1.num != index + 1 || op->op2_type != IS_CONST) {
        return NULL;
    }
    const zval *value = RT_CONSTANT(op, op->op2);
    return Z_TYPE_P(value) >= IS_NULL && Z_TYPE_P(value) <= IS_ARRAY ? value : NULL;
}

static zend_always_inline const zend_function *named_signature(zend_object *signature)
{
    if (signature->ce == zend_ce_closure) {
        return zend_get_closure_method_def(signature);
    }
    if (signature->ce->type != ZEND_INTERNAL_CLASS
        || !zend_string_equals_literal(signature->ce->name, "ReflectionMethod")) {
        return NULL;
    }

    /* Use the declaring class and name on the live reflector. A listener
     * can reinitialize it without replacing the original controller. */
    static uint32_t slots[2];
    if (UNEXPECTED(!slots[1])) {
        const zend_property_info *class_info = zend_hash_str_find_ptr(&signature->ce->properties_info, ZEND_STRL("class"));
        const zend_property_info *name_info = zend_hash_str_find_ptr(&signature->ce->properties_info, ZEND_STRL("name"));
        if (!class_info || !name_info || class_info->hooks || name_info->hooks
            || class_info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || name_info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
            return NULL;
        }
        slots[0] = class_info->offset, slots[1] = name_info->offset;
    }
    zval *class_name = OBJ_PROP(signature, slots[0]), *name = OBJ_PROP(signature, slots[1]);
    if (Z_TYPE_P(class_name) != IS_STRING || Z_TYPE_P(name) != IS_STRING) {
        return NULL;
    }
    zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(class_name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || ce->type != ZEND_USER_CLASS || !(ce->ce_flags & ZEND_ACC_LINKED)) {
        return NULL;
    }
    zend_string *key = zend_string_tolower(Z_STR_P(name));
    const zend_function *method = zend_hash_find_ptr(&ce->function_table, key);
    zend_string_release(key);
    return method;
}

static zend_always_inline void named_arguments(zval *result, zval *signature, zval *arguments)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(signature);
    ZVAL_DEREF(arguments);
    if (Z_TYPE_P(signature) != IS_OBJECT || Z_TYPE_P(arguments) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex || zend_execute_internal
        || zend_object_is_lazy(Z_OBJ_P(signature))) {
        return;
    }
    const zend_function *fn = named_signature(Z_OBJ_P(signature));
    if (!fn || (fn->type != ZEND_USER_FUNCTION && fn->type != ZEND_INTERNAL_FUNCTION)
        || (fn->common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE)) {
        return;
    }
    bool variadic = fn->common.fn_flags & ZEND_ACC_VARIADIC;
    if (!fn->common.num_args && !variadic) {
        ZVAL_EMPTY_ARRAY(result);
        return;
    }
    if (fn->common.arg_info) {
        bool internal_names = fn->type == ZEND_INTERNAL_FUNCTION && !(fn->common.fn_flags & ZEND_ACC_USER_ARG_INFO);
        symfony_named_arguments(fn, internal_names, variadic, Z_ARRVAL_P(arguments), result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(named_arguments_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, signature, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, arguments, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_named_arguments, named_arguments);

extern bool symfony_plain_metadata(const HashTable *rows);

static zend_always_inline void argument_metadata(zval *result, zval *rows)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(rows);
    if (Z_TYPE_P(rows) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex
        || zend_execute_internal || !symfony_plain_metadata(Z_ARRVAL_P(rows))) {
        return;
    }
    uint32_t count = zend_hash_num_elements(Z_ARRVAL_P(rows));
    if (!count) {
        ZVAL_EMPTY_ARRAY(result);
        return;
    }
    zend_class_entry *ce = argument_slots.owner;
    if (!ce) {
        ce = zend_hash_str_find_ptr(EG(class_table),
            ZEND_STRL("symfony\\component\\httpkernel\\controllermetadata\\argumentmetadata"));
        if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED) || !argument_layout(ce)) {
            return;
        }
    }
    if (!ce->constructor || ce->constructor->common.num_args != 8 || !(ce->constructor->common.fn_flags & ZEND_ACC_PUBLIC)) {
        return;
    }
    array_init_size(result, count);
    /* Rust validated both packed layouts and all seven fields. No borrowed
     * Rust data survives the call to the original PHP constructor. */
    zval *row = Z_ARRVAL_P(rows)->arPacked;
    for (uint32_t i = 0; i < count; ++i) {
        zval *fields = Z_ARRVAL(row[i])->arPacked;
        zval args[8], object;
        ZVAL_COPY_VALUE(&args[0], &fields[0]);
        ZVAL_COPY_VALUE(&args[1], &fields[1]);
        ZVAL_COPY_VALUE(&args[2], &fields[2]);
        ZVAL_FALSE(&args[3]);
        ZVAL_NULL(&args[4]);
        ZVAL_COPY_VALUE(&args[5], &fields[4]);
        ZVAL_COPY_VALUE(&args[6], &fields[5]);
        ZVAL_COPY_VALUE(&args[7], &fields[6]);
        if (object_init_ex(&object, ce) == FAILURE) {
            return;
        }
        zend_call_known_instance_method(ce->constructor, Z_OBJ(object), NULL, 8, args);
        if (EG(exception)) {
            zend_object_store_ctor_failed(Z_OBJ(object));
            zval_ptr_dtor(&object);
            return;
        }
        zend_hash_next_index_insert_new(Z_ARRVAL_P(result), &object);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(argument_metadata_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_argument_metadata, argument_metadata);

extern const zval *symfony_cached_parameters(const HashTable *entries,
    const zend_string *called, const zend_string *name, const zend_string *scope);

extern void symfony_closure_parameters(const zend_arg_info *parameters, uint32_t count,
    const zend_string *controller, zval *result);

static zend_always_inline void cached_parameters(zval *result, zval *function, zval *entries)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(function);
    ZVAL_DEREF(entries);
    if (Z_TYPE_P(function) != IS_OBJECT || Z_OBJCE_P(function) != zend_ce_closure
        || Z_TYPE_P(entries) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex || zend_execute_internal) {
        return;
    }
    zend_object *closure = Z_OBJ_P(function), *receiver = NULL;
    zend_class_entry *called = NULL;
    zend_function *handler;
    if (closure->handlers->get_closure(closure, &called, &handler, &receiver, true) != SUCCESS
        || (handler->common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE)) {
        return;
    }
    if (!(handler->common.fn_flags & ZEND_ACC_FAKE_CLOSURE)) {
        /* Anonymous closures have no shared key. Read only required,
         * untyped parameters that need no defaults or attribute callbacks. */
        const uint32_t flags = handler->common.fn_flags;
        if (handler->type != ZEND_USER_FUNCTION || !(flags & ZEND_ACC_CLOSURE) || (flags & ZEND_ACC_VARIADIC)) {
            return;
        }
        const uint32_t count = handler->common.num_args;
        if (!count) {
            ZVAL_EMPTY_ARRAY(result);
            return;
        }
        if (handler->common.attributes || !handler->common.function_name || !handler->common.arg_info
            || count != handler->common.required_num_args || count > handler->op_array.last) {
            return;
        }
        for (uint32_t i = 0; i < count; ++i) {
            if (ZEND_TYPE_IS_SET(handler->common.arg_info[i].type) || handler->op_array.opcodes[i].opcode != ZEND_RECV) {
                return;
            }
        }
        symfony_closure_parameters(handler->common.arg_info, count, handler->common.function_name, result);
        return;
    }
    if (!handler->common.function_name || !zend_hash_num_elements(Z_ARRVAL_P(entries))) {
        return;
    }
    const zend_class_entry *scope = handler->common.scope;
    const zval *cached = symfony_cached_parameters(Z_ARRVAL_P(entries),
        called ? called->name : NULL, handler->common.function_name, scope ? scope->name : NULL);
    if (cached && Z_TYPE_P(cached) == IS_ARRAY) {
        ZVAL_COPY(result, (zval *) cached);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(cached_parameters_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, function, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, entries, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_cached_parameters, cached_parameters);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(argument_attribute_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, argument, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, sites, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_argument_attribute, argument_attribute);

extern void symfony_resolve_attributes(const HashTable *attributes, const HashTable *parameters,
    const zval *empty, const zval *injectable, zend_long sites, bool plain, zval *result);

/* Call only after symfony_zend_argument_spec() accepted the argument. */
bool symfony_zend_argument_has_attributes(const zval *argument)
{
    const zval *list = OBJ_PROP(Z_OBJ_P(argument), argument_slots.attributes);
    return Z_TYPE_P(list) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(list));
}

bool symfony_zend_argument_spec(const zval *argument, const zval **name, const zval **type,
    bool *nullable, bool *variadic)
{
    if (Z_TYPE_P(argument) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(argument))) {
        return false;
    }
    zend_object *meta = Z_OBJ_P(argument);
    if (meta->ce != argument_slots.owner && !argument_layout(meta->ce)) {
        return false;
    }
    const zval *flag = OBJ_PROP(meta, argument_slots.nullable);
    const zval *tail = OBJ_PROP(meta, argument_slots.variadic);
    if ((Z_TYPE_P(tail) != IS_TRUE && Z_TYPE_P(tail) != IS_FALSE)
        || (Z_TYPE_P(flag) != IS_TRUE && Z_TYPE_P(flag) != IS_FALSE)) {
        return false;
    }
    *name = OBJ_PROP(meta, argument_slots.name);
    *type = OBJ_PROP(meta, argument_slots.type);
    *nullable = Z_TYPE_P(flag) == IS_TRUE;
    *variadic = Z_TYPE_P(tail) == IS_TRUE;
    return Z_TYPE_P(*name) == IS_STRING && (Z_TYPE_P(*type) == IS_STRING || Z_TYPE_P(*type) == IS_NULL);
}

static zend_always_inline void resolve_arguments(zval *result, zval *request, zval *parameters, zval *resolvers, bool plain)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(parameters);
    ZVAL_DEREF(resolvers);
    if (Z_TYPE_P(parameters) != IS_ARRAY || Z_TYPE_P(resolvers) != IS_ARRAY
        || !zend_hash_num_elements(Z_ARRVAL_P(resolvers))
        || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex || zend_execute_internal) {
        return;
    }
    if (!zend_hash_num_elements(Z_ARRVAL_P(parameters))) {
        ZVAL_EMPTY_ARRAY(result);
        return;
    }

    /* Only the first entry can win without consulting a previous resolver.
     * Retain iterators, named selections and decorators in PHP. */
    const zval *head = symfony_zend_packed_values(Z_ARRVAL_P(resolvers));
    if (!head || Z_TYPE_P(head) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(head))) {
        return;
    }
    zend_class_entry *ce = Z_OBJCE_P(head);
    if (ce->type != ZEND_USER_CLASS || !(ce->ce_flags & ZEND_ACC_FINAL)
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpKernel\\Controller\\ArgumentResolver\\RequestAttributeValueResolver")) {
        return;
    }
    zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("builtins"));
    const zval *members = CE_STATIC_MEMBERS(ce);
    if (!members || !info || info->ce != ce || !(info->flags & ZEND_ACC_PRIVATE)
        || !(info->flags & ZEND_ACC_STATIC) || info->offset >= (uint32_t) ce->default_static_members_count
        || Z_TYPE(members[info->offset]) != IS_LONG) {
        return;
    }
    ZVAL_DEREF(request);
    zend_object *object = http_request(request);
    if (!object || (!http_slots.preference_layout && !preference_layout(http_slots.owner))) {
        return;
    }
    const zval *attributes = matcher_parameters(OBJ_PROP(object, http_slots.attributes));
    if (!attributes) {
        return;
    }
    const zval *injectable = NULL;
    if (zend_hash_num_elements(Z_ARRVAL_P(resolvers)) > 1 && Z_TYPE(head[1]) == IS_OBJECT
        && !zend_object_is_lazy(Z_OBJ(head[1])) && Z_OBJCE(head[1])->type == ZEND_USER_CLASS
        && (Z_OBJCE(head[1])->ce_flags & ZEND_ACC_FINAL) && zend_string_equals_literal(Z_OBJCE(head[1])->name,
            "Symfony\\Component\\HttpKernel\\Controller\\ArgumentResolver\\RequestValueResolver")) {
        injectable = request;
    }
    zval empty;
    ZVAL_EMPTY_ARRAY(&empty);
    symfony_resolve_attributes(Z_ARRVAL_P(attributes), Z_ARRVAL_P(parameters), &empty,
        injectable, Z_LVAL(members[info->offset]), plain, result);
}

static zend_always_inline void resolve_attributes(zval *result, zval *request, zval *parameters, zval *resolvers)
{
    resolve_arguments(result, request, parameters, resolvers, false);
}

/* The caller checked the resolvers that run before the attributes. They
 * decline every parameter accepted here. */
static zend_always_inline void resolve_plain(zval *result, zval *request, zval *parameters, zval *resolvers)
{
    resolve_arguments(result, request, parameters, resolvers, true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(resolve_attributes_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, resolvers, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_resolve_attributes, resolve_attributes);
BAG_READER_3(symfony_rust_resolve_plain_arguments, resolve_plain);

static zend_always_inline void matcher_run(zval *result, zval *rules, zval *plan, zval *request)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(rules);
    ZVAL_DEREF(plan);
    ZVAL_DEREF(request);
    if (Z_TYPE_P(rules) != IS_ARRAY || Z_TYPE_P(plan) != IS_ARRAY || Z_TYPE_P(request) != IS_OBJECT) {
        return;
    }
    const zval *frames = symfony_matcher_frames(Z_ARRVAL_P(rules), Z_ARRVAL_P(plan));
    if (!frames) {
        return;
    }
    zend_object *object = http_request(request);
    if (object && (http_slots.preference_layout || preference_layout(http_slots.owner))) {
        const zval *values = matcher_parameters(OBJ_PROP(object, http_slots.attributes));
        if (values) {
            if (zend_hash_num_elements(Z_ARRVAL_P(frames)) == 1) {
                int matched = symfony_matcher_single(Z_ARRVAL_P(frames), Z_ARRVAL_P(values));
                if (matched < 0) {
                    ZVAL_COPY(result, frames);
                } else {
                    ZVAL_BOOL(result, matched);
                }
                return;
            }
            zval snapshot;
            ZVAL_COPY(&snapshot, values);
            bool handled = symfony_matcher_run(Z_ARRVAL_P(frames), Z_ARR(snapshot), result);
            zval_ptr_dtor(&snapshot);
            if (handled) {
                return;
            }
        }
    }
    ZVAL_COPY(result, frames);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(matcher_run_args, 0, 3, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, rules, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, plan, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_matcher_run, matcher_run);

extern int symfony_matcher_compare(const zval *pattern, const zval *subject);
typedef struct {
    size_t length;
    bool reuse;
} symfony_decoded_path;
extern symfony_decoded_path symfony_matcher_decode(char *data, size_t length, size_t offset);

static zend_always_inline void matcher_compare(zval *result, zval *pattern, zval *value)
{
    ZVAL_DEREF(pattern);
    ZVAL_DEREF(value);
    int matched = symfony_matcher_compare(pattern, value);
    if (matched < 0) {
        ZVAL_NULL(result);
    } else {
        ZVAL_BOOL(result, matched);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(matcher_compare_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, pattern, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_matcher_compare, matcher_compare);

/* Only the real matches() call site can publish a reader. A direct
 * call to a public helper must not resolve the adapter's namespace. */
bool symfony_zend_matcher_site(const zval *request)
{
    /* A nested match may have published this class during the reader. */
    for (uint32_t i = 0; i < matcher_known; ++i) {
        if (matcher_types[i].type == Z_OBJCE_P(request)) {
            return false;
        }
    }
    const zend_execute_data *frame = EG(current_execute_data);
    const zend_execute_data *caller = frame ? frame->prev_execute_data : NULL;
    const zend_function *fn = caller ? caller->func : NULL;
    return fn && fn->type == ZEND_USER_FUNCTION && fn->common.scope && fn->common.function_name
        && zend_string_equals_literal(fn->common.function_name, "matches")
        && zend_string_equals_literal(fn->common.scope->name,
            "Symfony\\Component\\HttpFoundation\\RequestMatcher\\ExpressionRequestMatcher");
}

void symfony_zend_matcher_remember(const zval *request, bool direct)
{
    if (matcher_known == sizeof(matcher_types) / sizeof(*matcher_types)) {
        matcher_known = 0;
    }
    matcher_types[matcher_known++] = (symfony_matcher_reader) {Z_OBJCE_P(request), direct};
}

static zend_always_inline void matcher_direct(zval *result, zval *request)
{
    ZVAL_DEREF(request);
    if (EXPECTED(Z_TYPE_P(request) == IS_OBJECT)) {
        const zend_class_entry *entry = Z_OBJCE_P(request);
        for (uint32_t i = matcher_known; i; --i) {
            if (matcher_types[i - 1].type == entry) {
                ZVAL_BOOL(result, matcher_types[i - 1].direct);
                return;
            }
        }
    }
    ZVAL_FALSE(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(matcher_direct_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_matcher_direct)
{
    zval *request;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ZVAL(request)
    ZEND_PARSE_PARAMETERS_END();
    matcher_direct(return_value, request);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_matcher_direct, 1)
{
    matcher_direct(return_value, arg1);
}

static const zend_frameless_function_info matcher_direct_calls[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_matcher_direct, 1), 1}, {0}
};

static zend_always_inline void matcher_decode(zval *result, zval *path)
{
    ZVAL_DEREF(path);
    if (Z_TYPE_P(path) != IS_STRING) {
        ZVAL_NULL(result);
        return;
    }
    zend_string *raw = Z_STR_P(path);
    for (size_t i = 0; i < 2; ++i) {
        const symfony_matcher_path *slot = &matcher_paths[i];
        if (slot->raw && zend_string_equals(slot->raw, raw)) {
            ZVAL_STR_COPY(result, slot->decoded);
            return;
        }
    }
    char *start = memchr(ZSTR_VAL(raw), '%', ZSTR_LEN(raw));
    if (!start) {
        ZVAL_STR_COPY(result, raw);
        return;
    }
    size_t offset = start - ZSTR_VAL(raw);
    zend_string *decoded = zend_string_init(ZSTR_VAL(raw), ZSTR_LEN(raw), 0);
    symfony_decoded_path path_info = symfony_matcher_decode(ZSTR_VAL(decoded), ZSTR_LEN(raw), offset);
    ZSTR_LEN(decoded) = path_info.length;
    ZSTR_VAL(decoded)[path_info.length] = '\0';
    if (path_info.reuse) {
        if (matcher_paths[1].raw) {
            zend_string_release(matcher_paths[1].raw);
            zend_string_release(matcher_paths[1].decoded);
        }
        matcher_paths[1] = matcher_paths[0];
        matcher_paths[0] = (symfony_matcher_path) {zend_string_copy(raw), zend_string_copy(decoded)};
    }
    ZVAL_STR(result, decoded);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(matcher_decode_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_matcher_decode)
{
    zval *path;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ZVAL(path)
    ZEND_PARSE_PARAMETERS_END();
    matcher_decode(return_value, path);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_matcher_decode, 1)
{
    matcher_decode(return_value, arg1);
}

static const zend_frameless_function_info matcher_decode_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_matcher_decode, 1), 1}, {0}
};

bool symfony_zend_path_frame(const zval *source, zval *frame)
{
    for (size_t i = 0; i < 2; ++i) {
        if (path_frames[i].source && zend_string_equals(path_frames[i].source, Z_STR_P(source))) {
            ZVAL_STR_COPY(frame, path_frames[i].pattern);
            return true;
        }
    }
    return false;
}

void symfony_zend_path_remember(const zval *source, const zval *frame)
{
    if (path_frames[1].source) {
        zend_string_release(path_frames[1].source);
        zend_string_release(path_frames[1].pattern);
    }
    path_frames[1] = path_frames[0];
    path_frames[0] = (symfony_path_frame) {zend_string_copy(Z_STR_P(source)), zend_string_copy(Z_STR_P(frame))};
}

extern int symfony_matcher_path_test(const zval *source, const zval *decoded);

/* Keep the decoded string alive until Rust finishes the comparison.
 * PHP compiles missing patterns and owns all user-visible warnings. */
static zend_always_inline void matcher_path(zval *result, zval *pattern, zval *path)
{
    ZVAL_DEREF(pattern);
    if (UNEXPECTED(Z_TYPE_P(pattern) != IS_STRING)) {
        ZVAL_NULL(result);
        return;
    }
    matcher_decode(result, path);
    if (EXPECTED(Z_TYPE_P(result) == IS_STRING)) {
        int matched = symfony_matcher_path_test(pattern, result);
        if (matched >= 0) {
            zend_string_release(Z_STR_P(result));
            ZVAL_BOOL(result, matched);
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(matcher_path_args, 0, 2, MAY_BE_BOOL | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, pattern, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_matcher_path, matcher_path);

extern const zval *symfony_route_format(const HashTable *attributes, const zval *missing);

static zend_always_inline const HashTable *request_format_attributes(zend_object *object)
{
    zval *bag = OBJ_PROP(object, http_slots.attributes);
    ZVAL_DEREF(bag);
    const zval *values = bag_parameters(bag);
    return values && Z_OBJCE_P(bag) == parameter_bag ? Z_ARRVAL_P(values) : NULL;
}

static zend_always_inline const zval *route_format(zend_object *object, const zval *missing)
{
    const HashTable *attributes = request_format_attributes(object);
    return attributes ? symfony_route_format(attributes, missing) : NULL;
}

extern void symfony_request_inherit_format(zval *result, const zval *source, const zval *duplicate);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(inherit_format_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, source, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, duplicate, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_request_inherit_format, symfony_request_inherit_format);

static zend_always_inline void read_route(zval *result, zval *request)
{
    ZVAL_DEREF(request);
    zend_object *object = http_request(request);
    if (object && (http_slots.preference_layout || preference_layout(http_slots.owner))) {
        zval missing;
        ZVAL_NULL(&missing);
        const zval *route = route_format(object, &missing);
        if (route) {
            ZVAL_COPY(result, (zval *) route);
            return;
        }
    }
    ZVAL_FALSE(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(route_format_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_route_format)
{
    zval *request;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ZVAL(request)
    ZEND_PARSE_PARAMETERS_END();
    read_route(return_value, request);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_route_format, 1)
{
    read_route(return_value, arg1);
}

static const zend_frameless_function_info route_format_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_route_format, 1), 1}, {0}
};

static zend_always_inline void preferred_value(zval *result, zend_object *object, zval *fallback, zval *suffixes)
{
    ZVAL_FALSE(result);
    zval *preferred = OBJ_PROP(object, http_slots.preferred);
    zval *format = OBJ_PROP(object, http_slots.format);
    const zval *members = CE_STATIC_MEMBERS(http_slots.owner);
    if (!members || Z_TYPE_P(preferred) != IS_NULL || (Z_TYPE_P(format) != IS_NULL && Z_TYPE_P(format) != IS_STRING)) {
        return;
    }
    const zval *route = Z_TYPE_P(format) == IS_NULL ? route_format(object, format) : format;
    if (!route) {
        return;
    }
    zval selected;
    if (!symfony_preferred_select(&selected, route, OBJ_PROP(object, http_slots.accepted),
            &members[http_slots.formats], suffixes)) {
        return;
    }
    /* Only plain null slots can be filled here. Any reference, warning
     * or virtual call requires the original incremental assignment path. */
    if (Z_TYPE(selected) == IS_NULL) {
        ZVAL_COPY(result, fallback);
        return;
    }
    if (Z_TYPE_P(format) == IS_NULL && Z_TYPE_P(route) == IS_STRING) {
        ZVAL_COPY(format, route);
    }
    ZVAL_COPY(preferred, &selected);
    ZVAL_COPY_VALUE(result, &selected);
}

static zend_always_inline void preferred_read(zval *result, zval *request, zval *fallback, zval *suffixes)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(fallback);
    zend_object *object = http_request(request);
    if (!object || (Z_TYPE_P(fallback) != IS_STRING && Z_TYPE_P(fallback) != IS_NULL)
        || (!http_slots.preference_layout && !preference_layout(http_slots.owner))) {
        ZVAL_FALSE(result);
        return;
    }
    preferred_value(result, object, fallback, suffixes);
}

/* Give PHP fallbacks a snapshot, never a pointer into request-local data. */
uint16_t symfony_zend_accept_sites(void)
{
    return http_slots.accept_sites[0] | ((uint16_t) http_slots.accept_sites[1] << 8);
}

static bool accept_ready(void)
{
    /* Rust needs no PHP class here, so a page can read these headers without
     * loading AcceptHeader. */
    if (!symfony_accept_builtins(0)) {
        return false;
    }
    http_slots.accept_functions = EG(function_table)->nNumUsed;
    return true;
}

bool symfony_zend_accept_ready(void)
{
    return symfony_zend_pcre_defaults() && (http_slots.accept_functions == EG(function_table)->nNumUsed || accept_ready());
}

void symfony_zend_accept_mark(uint8_t used) { http_slots.accept_sites[0] |= used; }

static zend_always_inline void accept_read(zval *result, zval *request, zval *key)
{
    ZVAL_DEREF(request);
    if (!http_request(request) || Z_OBJ_HT_P(request) != zend_get_std_object_handlers()
        || !symfony_zend_pcre_defaults()) {
        ZVAL_NULL(result);
        return;
    }
    /* A direct PHP helper call cannot bind a future Request method. */
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    bool scoped = frame && frame->func && frame->func->common.scope == http_slots.owner
        && (frame->func->common.fn_flags & ZEND_ACC_PRIVATE);
    bool ready = http_slots.accept_functions == EG(function_table)->nNumUsed || accept_ready();
    if (!symfony_accept_read(result, request, key, scoped ? &http_slots.accept_sites : NULL, ready)) {
        ZVAL_NULL(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(preferred_read_args, 0, 3, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, fallback, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, suffixes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(accept_read_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_preferred_read, preferred_read);
BAG_READER_2(symfony_rust_accept_read, accept_read);

extern bool symfony_language_builtins(void);
extern bool symfony_languages(const zval *request, zval *out);
extern void symfony_language_select(const zval *languages, const zval *locales, zval *out);
extern int symfony_no_cache(const HashTable *headers, const HashTable *control);
extern int symfony_prefer_safe(const HashTable *headers);

static bool negotiation_slot(zend_class_entry *ce, const char *name, size_t length, uint32_t mask, uint32_t *offset)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, name, length);
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PROTECTED)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY))
        || ZEND_TYPE_PURE_MASK(info->type) != mask || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    *offset = info->offset;
    return true;
}

extern bool symfony_apply_default_locale(const zval *current);

/* Cache only intl's internal setter for this request. A negative probe
 * must see late aliases and user declarations on the next call. */
int symfony_zend_locale_target(void)
{
    if (locale_slots.setter) {
        return 1;
    }
    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("locale"));
    if (!ce) {
        return 0;
    }
    if (ce->type != ZEND_INTERNAL_CLASS || !zend_string_equals_literal(ce->name, "Locale")
        || !ce->info.internal.module || strcmp(ce->info.internal.module->name, "intl")) {
        return -1;
    }
    zend_function *fn = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("setdefault"));
    if (!fn || fn->type != ZEND_INTERNAL_FUNCTION || fn->common.scope != ce
        || !(fn->common.fn_flags & ZEND_ACC_STATIC) || !(fn->common.fn_flags & ZEND_ACC_PUBLIC)) {
        return -1;
    }
    locale_slots.setter = fn;
    return 1;
}

extern int symfony_locale_update(const zval *current, const zval *fallback);

static bool locale_layout(zend_class_entry *ce)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("locale"));
    if (!info || !zend_string_equals_literal(info->ce->name, "Symfony\\Component\\HttpFoundation\\Request")) {
        return false;
    }
    zend_class_entry *owner = info->ce;
    if (ce != owner && (info != zend_hash_str_find_ptr(&owner->properties_info, ZEND_STRL("locale"))
            || zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("defaultLocale"))
                != zend_hash_str_find_ptr(&owner->properties_info, ZEND_STRL("defaultLocale")))) {
        return false;
    }
    uint32_t current, fallback;
    if (!negotiation_slot(owner, ZEND_STRL("locale"), MAY_BE_STRING | MAY_BE_NULL, &current)
        || !negotiation_slot(owner, ZEND_STRL("defaultLocale"), MAY_BE_STRING, &fallback)) {
        return false;
    }
    locale_slots.owner = ce;
    locale_slots.current = current;
    locale_slots.fallback = fallback;
    return true;
}

static zend_always_inline zend_object *locale_request(zval *request, zval *locale)
{
    if (UNEXPECTED(Z_TYPE_P(request) != IS_OBJECT || Z_TYPE_P(locale) != IS_STRING
        || zend_object_is_lazy(Z_OBJ_P(request)) || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(request);
    if (UNEXPECTED(object->ce != locale_slots.owner) && !locale_layout(object->ce)) {
        return NULL;
    }
    return object;
}

static zend_always_inline void locale_store(zval *field, zval *locale)
{
    if (Z_TYPE_P(field) == IS_NULL) {
        ZVAL_STR_COPY(field, Z_STR_P(locale));
    } else if (Z_STR_P(field) != Z_STR_P(locale)) {
        zend_string *previous = Z_STR_P(field);
        ZVAL_STR_COPY(field, Z_STR_P(locale));
        zend_string_release(previous);
    }
}

static zend_always_inline void locale_default(zval *result, zval *request, zval *locale)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(request);
    ZVAL_DEREF(locale);
    zend_object *object = locale_request(request, locale);
    if (!object) {
        return;
    }
    zval *field = OBJ_PROP(object, locale_slots.fallback);
    const zval *current = OBJ_PROP(object, locale_slots.current);
    if (Z_TYPE_P(field) != IS_STRING || (Z_TYPE_P(current) != IS_NULL && Z_TYPE_P(current) != IS_STRING)) {
        return;
    }
    locale_store(field, locale);
    ZVAL_BOOL(result, symfony_apply_default_locale(current));
}

/* Property hooks, references and lazy objects must execute in Request
 * scope. A child can declare private methods with the same names. */
static ZEND_COLD void locale_scoped(zend_class_entry *scope, zend_object *object, zval *locale, bool is_default)
{
    zend_function *writer = is_default
        ? zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("writedefaultlocalescoped"))
        : zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("writelocalescoped"));
    if (!writer || writer->common.scope != scope || !(writer->common.fn_flags & ZEND_ACC_PRIVATE)
        || (writer->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request")) {
        zend_throw_error(NULL, "RequestLocaleMethods requires a Symfony request.");
        return;
    }
    zend_call_known_instance_method_with_1_params(writer, object, NULL, locale);
}

/* The caller handles nullable arguments before coercion. Preserve userland
 * strictness, extra positional arguments and the original call location. */
static ZEND_COLD void http_argument_error(zend_execute_data *execute_data, zval *value, const char *expected, uint32_t argument)
{
    const zend_execute_data *caller = execute_data->prev_execute_data;
    if (caller && caller->func && ZEND_USER_CODE(caller->func->type)) {
        zend_argument_type_error(argument, "must be of type %s, %s given, called in %s on line %d", expected,
            zend_zval_value_name(value), ZSTR_VAL(caller->func->op_array.filename), caller->opline->lineno);
    } else {
        zend_argument_type_error(argument, "must be of type %s, %s given", expected, zend_zval_value_name(value));
    }
}

ZEND_COLD bool symfony_zend_coerce_scalar(zend_execute_data *execute_data, zval *value, uint32_t mask, const char *expected, uint32_t argument)
{
    if (zend_verify_scalar_type_hint(mask, value, ZEND_ARG_USES_STRICT_TYPES(), false)) {
        return true;
    }
    if (!EG(exception)) {
        http_argument_error(execute_data, value, expected, argument);
    }
    return false;
}

static zend_always_inline bool http_coerce_string(zend_execute_data *execute_data, zval *value, bool nullable, uint32_t argument)
{
    return symfony_zend_coerce_scalar(execute_data, value, MAY_BE_STRING, nullable ? "?string" : "string", argument);
}

extern const zval *symfony_event_snapshot(const HashTable *registry, const zval *name,
    const HashTable *cache, const zval *empty);
extern int symfony_event_present(const HashTable *registry, const zval *name, const HashTable *removed);

static PHP_METHOD(DispatchMethods, dispatchNative);

/* Lazy cache entries stay the closures declared by optimizeListeners().
 * Match their shape, since OPcache may drop the unused PHP branch. */
static ZEND_COLD void event_lambdas(symfony_event_layout *layout)
{
    const zend_function *optimize = zend_hash_str_find_ptr(&layout->owner->function_table, ZEND_STRL("optimizelisteners"));
    if (!optimize || optimize->type != ZEND_USER_FUNCTION || optimize->common.scope != layout->owner) {
        return;
    }
    zend_function *lazy = NULL, *convert = NULL;
    for (uint32_t i = 0; i < optimize->op_array.num_dynamic_func_defs; ++i) {
        zend_op_array *def = optimize->op_array.dynamic_func_defs[i];
        if (!(def->fn_flags & ZEND_ACC_STATIC)) {
            continue;
        }
        if (def->num_args == 1 && !def->static_variables && !def->num_dynamic_func_defs) {
            convert = (zend_function *) def;
        } else if (def->num_args == 2 && def->num_dynamic_func_defs == 1) {
            zend_op_array *wrapper = def->dynamic_func_defs[0];
            const HashTable *vars = wrapper->static_variables;
            if ((wrapper->fn_flags & ZEND_ACC_STATIC) && (wrapper->fn_flags & ZEND_ACC_VARIADIC) && !wrapper->num_args
                && vars && zend_hash_num_elements(vars) == 3 && zend_hash_str_exists(vars, ZEND_STRL("listener"))
                && zend_hash_str_exists(vars, ZEND_STRL("closure")) && zend_hash_str_exists(vars, ZEND_STRL("toClosure"))) {
                lazy = (zend_function *) wrapper;
            }
        }
    }
    if (lazy && convert) {
        layout->lazy = lazy;
        layout->convert = convert;
    }
}

static ZEND_COLD bool event_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\EventDispatcher\\EventDispatcher")) {
        return false;
    }
    symfony_event_layout layout = { .owner = ce };
#define EVENT_SLOT(field, name) do { \
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL(name)); \
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PRIVATE) \
        || (info->flags & ZEND_ACC_STATIC) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) { \
        return false; \
    } \
    layout.field = info->offset; \
} while (0)
    EVENT_SLOT(listeners, "listeners");
    EVENT_SLOT(sorted, "sorted");
    EVENT_SLOT(optimized, "optimized");
    EVENT_SLOT(removed, "removedListeners");
#undef EVENT_SLOT
    zend_function *dispatch = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("dispatchnative"));
    /* Preload and dl() use the private PHP trait adapter. */
    layout.native_dispatch = dispatch && dispatch->common.scope == ce
        && (dispatch->common.fn_flags & ZEND_ACC_PRIVATE) && !(dispatch->common.fn_flags & ZEND_ACC_STATIC)
        && (dispatch->type == ZEND_USER_FUNCTION
            || (dispatch->type == ZEND_INTERNAL_FUNCTION
                && dispatch->internal_function.handler == ZEND_MN(DispatchMethods_dispatchNative)));
    event_lambdas(&layout);
    event_slots = layout;
    return true;
}

extern bool symfony_kernel_event_required(const HashTable *registry, const HashTable *cache, const zval *name);

static zend_always_inline void kernel_event_required(zval *result, zval *dispatcher, zval *name)
{
    ZVAL_DEREF(dispatcher);
    ZVAL_DEREF(name);
    ZVAL_TRUE(result);
    if (UNEXPECTED(Z_TYPE_P(dispatcher) != IS_OBJECT || Z_TYPE_P(name) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *object = Z_OBJ_P(dispatcher);
    if (UNEXPECTED(zend_object_is_lazy(object) || object->handlers != zend_get_std_object_handlers()
        || (object->ce != event_slots.owner && !event_layout(object->ce)) || !event_slots.native_dispatch)) {
        return;
    }
    zval *registry = OBJ_PROP(object, event_slots.listeners);
    zval *cache = OBJ_PROP(object, event_slots.optimized);
    ZVAL_DEREF(registry);
    ZVAL_DEREF(cache);
    if (Z_TYPE_P(registry) == IS_ARRAY && Z_TYPE_P(cache) == IS_ARRAY) {
        ZVAL_BOOL(result, symfony_kernel_event_required(Z_ARRVAL_P(registry), Z_ARRVAL_P(cache), name));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(kernel_event_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, dispatcher, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_kernel_event_required, kernel_event_required);

/* The fallback owns sorting, deferred removal and virtual calls. */
static ZEND_COLD void event_scoped(INTERNAL_FUNCTION_PARAMETERS, zval *name, bool presence)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *read = presence
        ? zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("haslistenersscoped"))
        : zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("getlistenersscoped"));
    if (!read || read->common.scope != scope || !(read->common.fn_flags & ZEND_ACC_PRIVATE)
        || (read->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\EventDispatcher\\EventDispatcher")) {
        zend_throw_error(NULL, "ListenerReads requires a Symfony event dispatcher.");
        return;
    }
    if (name) {
        zend_call_known_instance_method_with_1_params(read, Z_OBJ_P(ZEND_THIS), return_value, name);
    } else {
        zend_call_known_instance_method_with_0_params(read, Z_OBJ_P(ZEND_THIS), return_value);
    }
}

extern bool symfony_event_sort(zval *registry, zval *sorted, const zval *removed, const zval *name);

static zend_always_inline void event_method(INTERNAL_FUNCTION_PARAMETERS, bool presence)
{
    zval *name = EXPECTED(ZEND_NUM_ARGS()) ? ZEND_CALL_ARG(execute_data, 1) : NULL;
    if (name && UNEXPECTED(Z_TYPE_P(name) != IS_STRING)) {
        if (Z_ISREF_P(name)) {
            zend_unwrap_reference(name);
        }
        if (Z_TYPE_P(name) == IS_NULL) {
            name = NULL;
        } else if (Z_TYPE_P(name) != IS_STRING && !http_coerce_string(execute_data, name, true, 1)) {
            return;
        }
    }
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    /* A subclass inherits these private slots at the same offsets. Without a
     * name, hasListeners() calls itself, which a subclass can override. */
    zend_class_entry *scope = execute_data->func->common.scope;
    if (UNEXPECTED(zend_object_is_lazy(object) || ZEND_OBSERVER_ENABLED || zend_execute_internal || (!name && object->ce != scope)
        || (scope != event_slots.owner && !event_layout(scope)))) {
        goto scoped;
    }
    zval *registry = OBJ_PROP(object, event_slots.listeners);
    zval *cache = OBJ_PROP(object, (presence ? event_slots.removed : event_slots.sorted));
    ZVAL_DEREF(registry);
    ZVAL_DEREF(cache);
    if (UNEXPECTED(Z_TYPE_P(registry) != IS_ARRAY || Z_TYPE_P(cache) != IS_ARRAY)) {
        goto scoped;
    }
    if (presence) {
        int present = symfony_event_present(Z_ARRVAL_P(registry), name, Z_ARRVAL_P(cache));
        if (EXPECTED(present >= 0)) {
            RETURN_BOOL(present);
        }
    } else {
        zval empty;
        ZVAL_EMPTY_ARRAY(&empty);
        const zval *value = symfony_event_snapshot(Z_ARRVAL_P(registry), name, Z_ARRVAL_P(cache), &empty);
        if (UNEXPECTED(!value)) {
            zval *removed = OBJ_PROP(object, event_slots.removed);
            ZVAL_DEREF(removed);
            if (Z_TYPE_P(removed) == IS_ARRAY && symfony_event_sort(registry, cache, removed, name)) {
                value = symfony_event_snapshot(Z_ARRVAL_P(registry), name, Z_ARRVAL_P(cache), &empty);
            }
        }
        if (EXPECTED(value)) {
            RETURN_COPY((zval *) value);
        }
    }

scoped:
    event_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, name, presence);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(listeners_args, 0, 0, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, eventName, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(presence_args, 0, 0, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, eventName, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

static PHP_METHOD(ListenerReads, getListeners)
{
    event_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

static PHP_METHOD(ListenerReads, hasListeners)
{
    event_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

extern const zval *symfony_event_ready(const HashTable *registry, const zval *name,
    const HashTable *cache, const zval *empty);

/* Mirrors ListenerRun. The packed snapshot owns all borrowed pointers. */
typedef struct {
    zend_function *handler;
    void *context;
    uint32_t flags;
    uint32_t count;
} symfony_listener_run;

extern bool symfony_event_run(const zval *listeners, symfony_listener_run *runs, uint32_t count,
    zval *arguments, zend_function *check, uint32_t offset);

/* The scope of the call only matters for non-public or shadowed methods.
 * Leave those, magic calls and lazy factories to PHP. */
static zend_always_inline zend_function *event_method_target(const zval *listener)
{
    const HashTable *pair = Z_ARRVAL_P(listener);
    if (!HT_IS_PACKED(pair) || pair->nNumUsed != 2 || pair->nNumOfElements != 2) {
        return NULL;
    }
    const zval *target = &pair->arPacked[0], *name = &pair->arPacked[1];
    ZVAL_DEREF(target);
    ZVAL_DEREF(name);
    if (Z_TYPE_P(target) != IS_OBJECT || Z_TYPE_P(name) != IS_STRING || Z_OBJCE_P(target) == zend_ce_closure
        || Z_OBJ_HT_P(target)->get_method != zend_get_std_object_handlers()->get_method) {
        return NULL;
    }
    zend_function *method = zend_hash_find_ptr_lc(&Z_OBJCE_P(target)->function_table, Z_STR_P(name));
    if (!method || !(method->common.fn_flags & ZEND_ACC_PUBLIC)
        || (method->common.fn_flags & (ZEND_ACC_CHANGED | ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT))) {
        return NULL;
    }
    return method;
}

#define SF_UNSUPPORTED_LISTENER \
    (ZEND_ACC_CALL_VIA_TRAMPOLINE | ZEND_ACC_DEPRECATED | ZEND_ACC_GENERATOR | ZEND_ACC_NODISCARD)

bool symfony_zend_event_callable(const zval *listener, symfony_listener_run *run)
{
    if (Z_TYPE_P(listener) == IS_ARRAY) {
        zend_function *method = event_method_target(listener);
        if (!method || method->type != ZEND_USER_FUNCTION || (method->common.fn_flags & SF_UNSUPPORTED_LISTENER)
            || QUICK_ARG_SHOULD_BE_SENT_BY_REF(method, 1)
            || QUICK_ARG_SHOULD_BE_SENT_BY_REF(method, 2)
            || QUICK_ARG_SHOULD_BE_SENT_BY_REF(method, 3)) {
            return false;
        }
        /* The pinned listener array owns the receiver during the call. */
        const zval *target = &Z_ARRVAL_P(listener)->arPacked[0];
        ZVAL_DEREF(target);
        *run = (symfony_listener_run) {method, Z_OBJ_P(target),
            ZEND_CALL_TOP_FUNCTION | ZEND_CALL_DYNAMIC | ZEND_CALL_HAS_THIS, 1};
        return true;
    }
    if (Z_TYPE_P(listener) != IS_OBJECT || Z_OBJCE_P(listener) != zend_ce_closure) {
        return false;
    }
    zend_object *closure = Z_OBJ_P(listener), *receiver = NULL;
    zend_class_entry *scope = NULL;
    zend_function *handler;
    if (closure->handlers->get_closure(closure, &scope, &handler, &receiver, true) != SUCCESS
        || handler->type != ZEND_USER_FUNCTION || !(handler->common.fn_flags & ZEND_ACC_CLOSURE)
        || (handler->common.fn_flags & SF_UNSUPPORTED_LISTENER)
        || QUICK_ARG_SHOULD_BE_SENT_BY_REF(handler, 1)
        || QUICK_ARG_SHOULD_BE_SENT_BY_REF(handler, 2)
        || QUICK_ARG_SHOULD_BE_SENT_BY_REF(handler, 3)) {
        return false;
    }
    run->handler = handler;
    run->count = 1;
    run->flags = ZEND_CALL_TOP_FUNCTION | ZEND_CALL_DYNAMIC | ZEND_CALL_CLOSURE;
    if (handler->common.fn_flags & ZEND_ACC_FAKE_CLOSURE) {
        run->flags |= ZEND_CALL_FAKE_CLOSURE;
    }
    if (receiver && !(handler->common.fn_flags & ZEND_ACC_STATIC)) {
        run->flags |= ZEND_CALL_HAS_THIS;
        run->context = receiver;
    } else {
        run->context = scope;
    }
    return true;
}

/* The first-class callable of a closure or a public method. Neither
 * conversion runs PHP code. */
bool symfony_zend_event_closure(const zval *listener, zval *result)
{
    if (Z_TYPE_P(listener) == IS_OBJECT && Z_OBJCE_P(listener) == zend_ce_closure) {
        ZVAL_COPY(result, listener);
        return true;
    }
    zend_function *method = Z_TYPE_P(listener) == IS_ARRAY ? event_method_target(listener) : NULL;
    if (!method) {
        return false;
    }
    zval *target = &Z_ARRVAL_P(listener)->arPacked[0];
    ZVAL_DEREF(target);
    zend_create_fake_closure(result, method, method->common.scope, Z_OBJCE_P(target), target);
    return true;
}

/* WrappedListener and other invokable objects stay on the PHP path. */
bool symfony_zend_event_direct(const zval *listener)
{
    return Z_TYPE_P(listener) == IS_OBJECT ? Z_OBJCE_P(listener) == zend_ce_closure
        : Z_TYPE_P(listener) == IS_ARRAY && event_method_target(listener) != NULL;
}

/* Build the converter and the wrapper as optimizeListeners() does. */
bool symfony_zend_event_converter(zval *result)
{
    if (!event_slots.lazy) {
        return false;
    }
    zend_create_closure(result, event_slots.convert, event_slots.owner, event_slots.owner, NULL);
    return true;
}

static zend_always_inline void bind_static(HashTable *vars, const char *name, size_t length, zval *value)
{
    zval *slot = zend_hash_str_find(vars, name, length);
    zval_ptr_dtor(slot);
    ZVAL_COPY(slot, value);
}

void symfony_zend_event_wrapper(zval *listener, zval *closure, zval *convert, zval *result)
{
    zend_create_closure(result, event_slots.lazy, event_slots.owner, event_slots.owner, NULL);
    const zend_function *fn = zend_get_closure_method_def(Z_OBJ_P(result));
    HashTable *vars = ZEND_MAP_PTR_GET(fn->op_array.static_variables_ptr);
    bind_static(vars, ZEND_STRL("listener"), listener);
    bind_static(vars, ZEND_STRL("closure"), closure);
    bind_static(vars, ZEND_STRL("toClosure"), convert);
}

bool symfony_zend_event_wrapped(const symfony_listener_run *run)
{
    return event_slots.lazy && (run->flags & ZEND_CALL_CLOSURE)
        && run->handler->op_array.opcodes == event_slots.lazy->op_array.opcodes;
}

/* Return owned references, since the first call replaces its own wrapper. */
bool symfony_zend_event_unwrap(const symfony_listener_run *run, zval *listener, zval *closure, zval *convert)
{
    if (!symfony_zend_event_wrapped(run)) {
        return false;
    }
    HashTable *vars = ZEND_MAP_PTR_GET(run->handler->op_array.static_variables_ptr);
    zval *item = zend_hash_str_find(vars, ZEND_STRL("listener"));
    zval *slot = zend_hash_str_find(vars, ZEND_STRL("closure"));
    zval *callback = zend_hash_str_find(vars, ZEND_STRL("toClosure"));
    if (!item || !slot || !callback || !Z_ISREF_P(item) || !Z_ISREF_P(slot) || Z_TYPE_P(callback) != IS_OBJECT) {
        return false;
    }
    ZVAL_COPY(listener, item);
    ZVAL_COPY(closure, slot);
    ZVAL_COPY(convert, callback);
    return true;
}

/* A fixed three-argument frame for a checked user closure. The VM owns
 * the argument copies and the additional closure reference until it leaves
 * the frame. The internal dispatcher is always the caller. */
bool symfony_zend_event_invoke(zval *arguments, const symfony_listener_run *run)
{
    if (UNEXPECTED(EG(exception))) {
        return false;
    }
    zend_function *handler = run->handler;
    zend_execute_data *call = zend_vm_stack_push_call_frame(run->flags, handler, 3, run->context);
    if (EXPECTED(run->flags & ZEND_CALL_CLOSURE)) {
        GC_ADDREF(ZEND_CLOSURE_OBJECT(handler));
    }
    ZVAL_COPY(ZEND_CALL_ARG(call, 1), &arguments[0]);
    ZVAL_COPY(ZEND_CALL_ARG(call, 2), &arguments[1]);
    ZVAL_COPY(ZEND_CALL_ARG(call, 3), &arguments[2]);

    zval result;
    ZVAL_UNDEF(&result);
    const zend_class_entry *scope = EG(fake_scope);
    uint32_t trace = EG(jit_trace_num);
    EG(fake_scope) = NULL;
    zend_init_func_execute_data(call, &handler->op_array, &result);
    ZEND_OBSERVER_FCALL_BEGIN(call);
    zend_execute_ex(call);
    EG(jit_trace_num) = trace;
    EG(fake_scope) = scope;
    zend_vm_stack_free_call_frame(call);
    zval_ptr_dtor(&result);
    return !EG(exception);
}

bool symfony_zend_event_stopped(const zval *event, zend_function *check, uint32_t offset)
{
    if (offset && !zend_object_is_lazy(Z_OBJ_P(event))) {
        zval *flag = OBJ_PROP(Z_OBJ_P(event), offset);
        ZVAL_DEREF(flag);
        if (Z_TYPE_P(flag) == IS_TRUE || Z_TYPE_P(flag) == IS_FALSE) {
            return Z_TYPE_P(flag) == IS_TRUE;
        }
    }
    zval result;
    zend_call_known_instance_method_with_0_params(check, Z_OBJ_P(event), &result);
    if (UNEXPECTED(EG(exception))) {
        return true;
    }
    bool stopped = zend_is_true(&result);
    zval_ptr_dtor(&result);
    return stopped;
}

/* Accept only an optimized two-opcode getter for the private boolean.
 * A custom method, property hook or additional instruction stays virtual. */
static uint32_t event_stop_offset(zend_class_entry *ce, zend_function *method)
{
    if (!method || method->type != ZEND_USER_FUNCTION || method->op_array.last != 2
        || (method->common.fn_flags & (ZEND_ACC_DEPRECATED | ZEND_ACC_GENERATOR))
        || !zend_string_equals_literal(method->common.scope->name, "Symfony\\Contracts\\EventDispatcher\\Event")) {
        return 0;
    }
    const zend_op *read = method->op_array.opcodes;
    const zend_op *ret = read + 1;
    if (read->opcode != ZEND_FETCH_OBJ_R || read->op1_type != IS_UNUSED || read->op2_type != IS_CONST
        || ret->opcode != ZEND_RETURN || ret->op1_type != read->result_type || ret->op1.var != read->result.var) {
        return 0;
    }
    const zval *name = RT_CONSTANT(read, read->op2);
    if (Z_TYPE_P(name) != IS_STRING || !zend_string_equals_literal(Z_STR_P(name), "propagationStopped")) {
        return 0;
    }
    const zend_property_info *info = zend_hash_find_ptr(&method->common.scope->properties_info, Z_STR_P(name));
    if (!info || info->ce != method->common.scope || info->hooks || !(info->flags & ZEND_ACC_PRIVATE)
        || (info->flags & ZEND_ACC_STATIC) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_BOOL || !ce->properties_info_table
        || OBJ_PROP_TO_NUM(info->offset) >= (uint32_t) ce->default_properties_count
        || ce->properties_info_table[OBJ_PROP_TO_NUM(info->offset)] != info) {
        return 0;
    }
    return info->offset;
}

static ZEND_COLD const symfony_propagation *inspect_propagation(zend_class_entry *ce)
{
    zend_function *method = NULL;
    if (ce->num_interfaces) {
        zend_class_entry *contract = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("psr\\eventdispatcher\\stoppableeventinterface"));
        if (!contract) {
            return NULL;
        }
        if (instanceof_function(ce, contract)) {
            method = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("ispropagationstopped"));
            if (!method || !(method->common.fn_flags & ZEND_ACC_PUBLIC)
                || (method->common.fn_flags & (ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT))) {
                return NULL;
            }
        }
    }
    symfony_propagation *slot = &event_slots.propagation[event_slots.next];
    event_slots.next = (event_slots.next + 1) % SF_PROPAGATION_SLOTS;
    *slot = (symfony_propagation) {ce, method, event_stop_offset(ce, method)};
    return slot;
}

/* Kernel dispatch alternates between several event classes. Only cache
 * class metadata for this request. The current object's flag stays live. */
static zend_always_inline const symfony_propagation *event_propagation(zend_class_entry *ce)
{
    for (size_t i = 0; i < SF_PROPAGATION_SLOTS; ++i) {
        if (event_slots.propagation[i].type == ce) {
            return &event_slots.propagation[i];
        }
    }
    return inspect_propagation(ce);
}

static ZEND_COLD void dispatch_scoped(INTERNAL_FUNCTION_PARAMETERS, zval *event, zval *name)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *method = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("dispatchscoped"));
    if (!method || method->common.scope != scope || !(method->common.fn_flags & ZEND_ACC_PRIVATE)
        || (method->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\EventDispatcher\\EventDispatcher")) {
        zend_throw_error(NULL, "DispatchMethods requires a Symfony event dispatcher.");
        return;
    }
    zend_call_known_instance_method_with_2_params(method, Z_OBJ_P(ZEND_THIS), return_value, event, name);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(dispatch_args, 0, 2, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, event, IS_OBJECT, 0)
    ZEND_ARG_TYPE_INFO(0, eventName, IS_STRING, 1)
ZEND_END_ARG_INFO()

/* Bound scratch space for a single dispatch, even if callbacks recurse. */
enum { SF_LOCAL_LISTENERS = 32, SF_MAX_LISTENERS = 4096 };

/* Returns false only before the first callback. */
static zend_always_inline bool event_run_list(zval *receiver, zval *event, zval *name, const zval *snapshot)
{
    HashTable *table = Z_ARRVAL_P(snapshot);
    if (!table->nNumOfElements) {
        return true;
    }
    if (UNEXPECTED(!HT_IS_PACKED(table) || table->nNumUsed != table->nNumOfElements
        || table->nNumUsed > SF_MAX_LISTENERS)) {
        return false;
    }
    const symfony_propagation *propagation = event_propagation(Z_OBJCE_P(event));
    if (UNEXPECTED(!propagation)) {
        return false;
    }

    /* An already stopped event needs no callback resolution. Only a
     * verified plain bool can answer before the normal traversal. */
    if (propagation->stopped && !zend_object_is_lazy(Z_OBJ_P(event))) {
        zval *flag = OBJ_PROP(Z_OBJ_P(event), propagation->stopped);
        if (Z_TYPE_P(flag) == IS_TRUE) {
            return true;
        }
    }

    /* Pin the packed list across removal, nested dispatch and suspension. */
    zval args[3], owned;
    ZVAL_COPY_VALUE(&args[0], event);
    ZVAL_COPY_VALUE(&args[1], name);
    ZVAL_COPY_VALUE(&args[2], receiver);
    ZVAL_COPY(&owned, (zval *) snapshot);
    symfony_listener_run local[SF_LOCAL_LISTENERS];
    symfony_listener_run *runs = table->nNumUsed <= SF_LOCAL_LISTENERS
        ? local : safe_emalloc(table->nNumUsed, sizeof(*runs), 0);
    bool called = symfony_event_run(table->arPacked, runs, table->nNumUsed, args, propagation->check, propagation->stopped);
    if (runs != local) {
        efree(runs);
    }
    zval_ptr_dtor(&owned);
    return called;
}

static ZEND_COLD bool event_derive(zend_class_entry *ce)
{
    zend_class_entry *owner = ce->parent;
    while (owner && owner != event_slots.owner && !event_layout(owner)) {
        owner = owner->parent;
    }
    if (!owner) {
        return false;
    }
    zend_function *read = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("getlisteners"));
    zend_function *call = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("calllisteners"));
    if (!read || !call || read->common.scope != owner || (call->common.fn_flags & (ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT))) {
        return false;
    }
    event_slots.derived = ce;
    event_slots.read = read;
    event_slots.call = call;
    return true;
}

static void event_call_method(zend_function *call, zend_object *object, zval *list, zval *event, zval *name)
{
    zval args[3], result;
    ZVAL_COPY_VALUE(&args[0], list);
    ZVAL_COPY_VALUE(&args[1], name);
    ZVAL_COPY_VALUE(&args[2], event);
    zend_call_known_instance_method(call, object, &result, 3, args);
    zval_ptr_dtor(&result);
}

/* A subclass can replace callListeners(). An overridden getListeners()
 * keeps the scoped path. Skip only the inherited implementations. */
static bool event_derived(zval *receiver, zval *event, zval *name)
{
    zend_object *object = Z_OBJ_P(receiver);
    if (UNEXPECTED(object->ce != event_slots.derived && !event_derive(object->ce))) {
        return false;
    }
    if (UNEXPECTED(Z_TYPE_P(OBJ_PROP(object, event_slots.optimized)) != IS_UNDEF || object->ce->__isset)) {
        return false;
    }
    /* User code may dispatch on another class and replace the layout. */
    zend_function *read = event_slots.read, *call = event_slots.call;
    bool inherited = call->common.scope == event_slots.owner;
    zval list;
    ZVAL_UNDEF(&list);
    zval *registry = OBJ_PROP(object, event_slots.listeners);
    zval *sorted = OBJ_PROP(object, event_slots.sorted);
    ZVAL_DEREF(registry);
    ZVAL_DEREF(sorted);
    if (EXPECTED(Z_TYPE_P(registry) == IS_ARRAY && Z_TYPE_P(sorted) == IS_ARRAY)) {
        zval empty;
        ZVAL_EMPTY_ARRAY(&empty);
        const zval *value = symfony_event_snapshot(Z_ARRVAL_P(registry), name, Z_ARRVAL_P(sorted), &empty);
        if (value) {
            ZVAL_COPY(&list, value);
        }
    }
    if (Z_TYPE(list) == IS_UNDEF) {
        zend_call_known_instance_method_with_1_params(read, object, &list, name);
        if (UNEXPECTED(EG(exception))) {
            zval_ptr_dtor(&list);
            return true;
        }
        if (UNEXPECTED(Z_ISREF(list))) {
            zend_unwrap_reference(&list);
        }
    }
    if (zend_is_true(&list) && (!inherited || !event_run_list(receiver, event, name, &list))) {
        event_call_method(call, object, &list, event, name);
    }
    zval_ptr_dtor(&list);
    return true;
}

extern bool symfony_event_optimize(zval *registry, zval *cache, const zval *removed, const zval *name);

/* The native method and the preloaded trait share the same warm list.
 * Leave deferred removals and unusual listeners in the PHP frame. */
static zend_always_inline bool event_cached(zval *receiver, zval *event, zval *name)
{
    zend_object *object = Z_OBJ_P(receiver);
    if (UNEXPECTED(zend_object_is_lazy(object) || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return false;
    }
    if (UNEXPECTED(object->ce != event_slots.owner && !event_layout(object->ce))) {
        return event_derived(receiver, event, name);
    }
    zval *registry = OBJ_PROP(object, event_slots.listeners);
    zval *cache = OBJ_PROP(object, event_slots.optimized);
    ZVAL_DEREF(registry);
    ZVAL_DEREF(cache);
    if (UNEXPECTED(Z_TYPE_P(registry) != IS_ARRAY || Z_TYPE_P(cache) != IS_ARRAY)) {
        return false;
    }
    zval empty;
    ZVAL_EMPTY_ARRAY(&empty);
    const zval *snapshot = symfony_event_ready(Z_ARRVAL_P(registry), name, Z_ARRVAL_P(cache), &empty);
    if (UNEXPECTED(!snapshot)) {
        zval *removed = OBJ_PROP(object, event_slots.removed);
        ZVAL_DEREF(removed);
        if (Z_TYPE_P(removed) != IS_ARRAY || !symfony_event_optimize(registry, cache, removed, name)) {
            return false;
        }
        snapshot = symfony_event_ready(Z_ARRVAL_P(registry), name, Z_ARRVAL_P(cache), &empty);
        zend_function *call = zend_hash_str_find_ptr(&object->ce->function_table, ZEND_STRL("calllisteners"));
        if (!snapshot || !call || (call->common.fn_flags & (ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT))) {
            return false;
        }
        /* The first dispatch keeps the wrapper and callListeners() frames. */
        zval list;
        ZVAL_COPY(&list, snapshot);
        event_call_method(call, object, &list, event, name);
        zval_ptr_dtor(&list);
        return true;
    }
    return event_run_list(receiver, event, name, snapshot);
}

extern bool symfony_event_add(zval *registry, zval *name, const zval *listener, zend_long priority);
extern bool symfony_event_remove(zval *registry, zval *sorted, zval *optimized, zval *name, const zval *needle);

/* getSubscribedEvents() of a subscriber, static or not. */
bool symfony_zend_event_declarations(const zval *subscriber, zval *result)
{
    if (Z_TYPE_P(subscriber) != IS_OBJECT) {
        return false;
    }
    zend_object *object = Z_OBJ_P(subscriber);
    zend_function *method = zend_hash_str_find_ptr(&object->ce->function_table, ZEND_STRL("getsubscribedevents"));
    if (!method || !(method->common.fn_flags & ZEND_ACC_PUBLIC) || (method->common.fn_flags & ZEND_ACC_ABSTRACT)) {
        return false;
    }
    bool fixed = method->common.fn_flags & ZEND_ACC_STATIC;
    zend_call_known_function(method, fixed ? NULL : object, object->ce, result, 0, NULL, NULL);
    return true;
}

/* The slots addListener() and removeListener() write, unless a subclass
 * overrides that method. The names are lowercase literals from Rust. */
bool symfony_zend_event_registry(const zval *receiver, const char *name, size_t length, zval **slots)
{
    if (Z_TYPE_P(receiver) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(receiver))
        || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        return false;
    }
    zend_object *object = Z_OBJ_P(receiver);
    const zend_function *method = zend_hash_str_find_ptr(&object->ce->function_table, name, length);
    if (!method || (method->common.scope != event_slots.owner && !event_layout(method->common.scope))) {
        return false;
    }
    slots[0] = OBJ_PROP(object, event_slots.listeners);
    slots[1] = OBJ_PROP(object, event_slots.sorted);
    slots[2] = OBJ_PROP(object, event_slots.optimized);
    return true;
}

extern zend_long symfony_compiled_resolved(const zval *listeners, zval *arguments, zend_function *check, uint32_t offset);

static zif_handler add_listener_adapter, remove_listener_adapter, compiled_dispatch_adapter, call_listeners_adapter;

static ZEND_NAMED_FUNCTION(add_listener_direct)
{
    if (EXPECTED(ZEND_NUM_ARGS() == 4)) {
        zval *registry = ZEND_CALL_ARG(execute_data, 1), *name = ZEND_CALL_ARG(execute_data, 2);
        zval *listener = ZEND_CALL_ARG(execute_data, 3), *priority = ZEND_CALL_ARG(execute_data, 4);
        ZVAL_DEREF(name);
        ZVAL_DEREF(listener);
        ZVAL_DEREF(priority);
        if (EXPECTED(Z_ISREF_P(registry) && Z_TYPE_P(name) == IS_STRING && Z_TYPE_P(priority) == IS_LONG
            && symfony_event_add(registry, name, listener, Z_LVAL_P(priority)))) {
            return;
        }
        if (UNEXPECTED(EG(exception))) {
            return;
        }
    }
    add_listener_adapter(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

/* The calling method owns the slots behind the adapter's references. A
 * lazy listener or needle needs its factory and keeps the adapter. */
static ZEND_NAMED_FUNCTION(remove_listener_direct)
{
    const zend_execute_data *caller = EX(prev_execute_data);
    if (EXPECTED(ZEND_NUM_ARGS() == 4 && caller && caller->func && caller->func->common.scope
        && Z_TYPE(caller->This) == IS_OBJECT && !zend_object_is_lazy(Z_OBJ(caller->This))
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && (caller->func->common.scope == event_slots.owner || event_layout(caller->func->common.scope)))) {
        zend_object *object = Z_OBJ(caller->This);
        zval *name = ZEND_CALL_ARG(execute_data, 2), *needle = ZEND_CALL_ARG(execute_data, 3);
        ZVAL_DEREF(name);
        ZVAL_DEREF(needle);
        if (EXPECTED(Z_TYPE_P(name) == IS_STRING && instanceof_function(object->ce, event_slots.owner)
            && symfony_event_remove(OBJ_PROP(object, event_slots.listeners), OBJ_PROP(object, event_slots.sorted),
                OBJ_PROP(object, event_slots.optimized), name, needle))) {
            return;
        }
        if (UNEXPECTED(EG(exception))) {
            return;
        }
    }
    remove_listener_adapter(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

/* A by-reference parameter, a rebound entry or an observer keeps the
 * adapter, which passes the live references. Returns false only before
 * the first call. */
static zend_always_inline bool compiled_run(const HashTable *input, const zval *listeners)
{
    if (UNEXPECTED(!HT_IS_PACKED(input) || input->nNumUsed != 3 || input->nNumOfElements != 3
        || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return false;
    }
    zval args[3];
    for (uint32_t i = 0; i < 3; ++i) {
        const zval *value = &input->arPacked[i];
        ZVAL_DEREF(value);
        ZVAL_COPY_VALUE(&args[i], value);
    }
    if (UNEXPECTED(Z_TYPE(args[0]) != IS_OBJECT || Z_TYPE(args[1]) != IS_STRING || Z_TYPE(args[2]) != IS_OBJECT)) {
        return false;
    }
    const HashTable *list = Z_ARRVAL_P(listeners);
    if (!HT_IS_PACKED(list) || !list->nNumUsed || list->nNumUsed != list->nNumOfElements || list->nNumUsed > SF_LOCAL_LISTENERS) {
        return false;
    }
    for (uint32_t i = 0; i < list->nNumUsed; ++i) {
        if (Z_TYPE(list->arPacked[i]) != IS_OBJECT) {
            return false;
        }
    }
    const symfony_propagation *propagation = event_propagation(Z_OBJCE(args[0]));
    if (UNEXPECTED(!propagation)) {
        return false;
    }
    symfony_listener_run runs[SF_LOCAL_LISTENERS];
    return symfony_event_run(list->arPacked, runs, list->nNumUsed, args, propagation->check, propagation->stopped);
}

/* callListeners() has not checked propagation yet. */
static ZEND_NAMED_FUNCTION(call_listeners_direct)
{
    if (EXPECTED(ZEND_NUM_ARGS() == 3)) {
        const zval *listeners = ZEND_CALL_ARG(execute_data, 1), *input = ZEND_CALL_ARG(execute_data, 2);
        ZVAL_DEREF(listeners);
        if (EXPECTED(Z_TYPE_P(listeners) == IS_ARRAY && Z_TYPE_P(input) == IS_ARRAY
            && compiled_run(Z_ARRVAL_P(input), listeners))) {
            return;
        }
    }
    call_listeners_adapter(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

/* Two empty arrays select the frame of dispatch(), whose parameters are the
 * event and its name. Earlier PHP code passes them and keeps the adapter. */
static ZEND_NAMED_FUNCTION(compiled_dispatch_direct)
{
    zend_execute_data *caller = EX(prev_execute_data);
    if (ZEND_NUM_ARGS() != 4 || Z_TYPE_P(ZEND_CALL_ARG(execute_data, 2)) != IS_ARRAY
        || zend_hash_num_elements(Z_ARRVAL_P(ZEND_CALL_ARG(execute_data, 2)))) {
        compiled_dispatch_adapter(INTERNAL_FUNCTION_PARAM_PASSTHRU);
        return;
    }
    if (!caller || !caller->func || caller->func->type != ZEND_USER_FUNCTION || caller->func->common.num_args != 2
        || Z_TYPE(caller->This) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        RETURN_LONG(0);
    }
    zval args[3];
    ZVAL_COPY_VALUE(&args[0], ZEND_CALL_ARG(caller, 1));
    ZVAL_COPY_VALUE(&args[1], ZEND_CALL_ARG(caller, 2));
    ZVAL_OBJ(&args[2], Z_OBJ(caller->This));
    const symfony_propagation *propagation = Z_TYPE(args[0]) == IS_OBJECT && Z_TYPE(args[1]) == IS_STRING
        ? event_propagation(Z_OBJCE(args[0])) : NULL;
    zend_long next = propagation ? symfony_compiled_resolved(ZEND_CALL_ARG(execute_data, 3), args, propagation->check, propagation->stopped) : 0;
    if (next < 0) {
        RETURN_TRUE;
    }
    RETURN_LONG(next);
}

static void event_register_direct(void)
{
    zend_function *compiled = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_compiled_dispatch"));
    if (compiled) {
        compiled_dispatch_adapter = compiled->internal_function.handler;
        compiled->internal_function.handler = compiled_dispatch_direct;
    }
    zend_function *call = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_call_listeners"));
    if (call) {
        call_listeners_adapter = call->internal_function.handler;
        call->internal_function.handler = call_listeners_direct;
    }
    zend_function *add = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_add_listener"));
    zend_function *remove = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_remove_listener"));
    if (add && remove) {
        add_listener_adapter = add->internal_function.handler;
        remove_listener_adapter = remove->internal_function.handler;
        add->internal_function.handler = add_listener_direct;
        remove->internal_function.handler = remove_listener_direct;
    }
}

static PHP_METHOD(DispatchMethods, dispatchNative)
{
    zval *event;
    zend_string *event_name;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_OBJECT(event)
        Z_PARAM_STR_OR_NULL(event_name)
    ZEND_PARSE_PARAMETERS_END();

    zval name;
    ZVAL_STR(&name, event_name ? event_name : Z_OBJCE_P(event)->name);
    if (event_cached(ZEND_THIS, event, &name)) {
        RETURN_COPY(event);
    }
    dispatch_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, event, &name);
}

/* A listener may throw or suspend. A real Zend call frame is required
 * to unwind before the PHP caller evaluates its next conditional jump. */
static PHP_FUNCTION(symfony_rust_dispatch_cached)
{
    zval *receiver, *event, *event_name;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ZVAL(receiver)
        Z_PARAM_ZVAL(event)
        Z_PARAM_ZVAL(event_name)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(receiver);
    ZVAL_DEREF(event);
    ZVAL_DEREF(event_name);
    if (UNEXPECTED(Z_TYPE_P(receiver) != IS_OBJECT || Z_TYPE_P(event) != IS_OBJECT
        || (Z_TYPE_P(event_name) != IS_STRING && Z_TYPE_P(event_name) != IS_NULL))) {
        RETURN_FALSE;
    }
    zval name;
    ZVAL_STR(&name, Z_TYPE_P(event_name) == IS_STRING ? Z_STR_P(event_name) : Z_OBJCE_P(event)->name);
    /* An exception trace copies the arguments. It must not keep a cloned
     * dispatcher alive, since both can share an array during a sort. */
    zval owned;
    ZVAL_COPY(&owned, receiver);
    zval_ptr_dtor(ZEND_CALL_ARG(execute_data, 1));
    ZVAL_NULL(ZEND_CALL_ARG(execute_data, 1));
    bool called = event_cached(&owned, event, &name);
    zval_ptr_dtor(&owned);
    if (UNEXPECTED(EG(exception))) {
        RETURN_THROWS();
    }
    RETURN_BOOL(called);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(dispatch_cached_args, 0, 3, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, dispatcher, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, event, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, eventName, IS_MIXED, 0)
ZEND_END_ARG_INFO()

typedef struct {
    zval *services, *optimized, *dispatcher, *locator;
} symfony_compiled_slots;
extern bool symfony_compiled_layout(zend_object *receiver, zval **slots);
extern bool symfony_compiled_first(const symfony_compiled_slots *slots, const zval *map, zval *arguments,
    zend_function *check, uint32_t offset);

/* Build the wrappers as PHP does and return the current list. */
bool symfony_zend_compiled_wrappers(const zval *receiver, zval *name, zval *result)
{
    zend_object *object = Z_OBJ_P(receiver);
    zend_function *method = zend_hash_str_find_ptr(&object->ce->function_table, ZEND_STRL("optimize"));
    if (!method) {
        return false;
    }
    zend_call_known_instance_method_with_1_params(method, object, result, name);
    return !EG(exception) && Z_TYPE_P(result) == IS_ARRAY;
}

/* Fetch a service in the same native frame as the wrappers of PHP. */
bool symfony_zend_compiled_fetch(zval *locator, zval *id, zval *result)
{
    zend_function *fetch = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("symfony_rust_compiled_service"));
    if (!fetch) {
        return false;
    }
    zval arguments[3];
    ZVAL_EMPTY_ARRAY(&arguments[0]);
    ZVAL_COPY_VALUE(&arguments[1], locator);
    ZVAL_COPY_VALUE(&arguments[2], id);
    zend_call_known_function(fetch, NULL, NULL, result, 3, arguments, NULL);
    return true;
}

static bool compiled_first(zval *receiver, zval *event, zval *name)
{
    zend_object *object = Z_OBJ_P(receiver);
    zend_class_entry *ce = object->ce;
    if (UNEXPECTED(ce->type != ZEND_USER_CLASS || zend_object_is_lazy(object) || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return false;
    }
    zval *slots[5];
    if (UNEXPECTED(!symfony_compiled_layout(object, slots))) {
        return false;
    }
    const symfony_propagation *propagation = event_propagation(Z_OBJCE_P(event));
    if (UNEXPECTED(!propagation)) {
        return false;
    }
    zval arguments[3];
    ZVAL_COPY_VALUE(&arguments[0], event);
    ZVAL_COPY_VALUE(&arguments[1], name);
    ZVAL_COPY_VALUE(&arguments[2], receiver);
    const symfony_compiled_slots state = {slots[0], slots[1], slots[2], slots[3]};
    return symfony_compiled_first(&state, slots[4], arguments, propagation->check, propagation->stopped);
}

static zif_handler compiled_call_adapter;

/* Three arguments select the first dispatch of an event. A wrapper built
 * by PHP passes six and keeps the adapter. */
static ZEND_NAMED_FUNCTION(compiled_call_direct)
{
    if (ZEND_NUM_ARGS() != 3) {
        compiled_call_adapter(INTERNAL_FUNCTION_PARAM_PASSTHRU);
        return;
    }
    zval *receiver, *event, *name;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_OBJECT(receiver)
        Z_PARAM_OBJECT(event)
        Z_PARAM_ZVAL(name)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(name);
    if (Z_TYPE_P(name) != IS_STRING) {
        RETURN_FALSE;
    }
    /* As above, a trace must not keep the dispatcher alive. */
    zval owned;
    ZVAL_COPY(&owned, receiver);
    zval_ptr_dtor(ZEND_CALL_ARG(execute_data, 1));
    ZVAL_NULL(ZEND_CALL_ARG(execute_data, 1));
    bool called = compiled_first(&owned, event, name);
    zval_ptr_dtor(&owned);
    if (UNEXPECTED(EG(exception))) {
        RETURN_THROWS();
    }
    RETURN_BOOL(called);
}

extern const zval *symfony_event_argument(const HashTable *arguments, const zval *key);

static ZEND_COLD bool event_argument_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\EventDispatcher\\GenericEvent")) {
        return false;
    }
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("arguments"));
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PROTECTED)
        || (info->flags & ZEND_ACC_STATIC) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    generic_owner = ce;
    argument_slot = info->offset;
    return true;
}

static ZEND_COLD void event_argument_scoped(INTERNAL_FUNCTION_PARAMETERS, zval *key, bool presence)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *read = presence
        ? zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("hasargumentscoped"))
        : zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("getargumentscoped"));
    if (!read || read->common.scope != scope || !(read->common.fn_flags & ZEND_ACC_PRIVATE)
        || (read->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\EventDispatcher\\GenericEvent")) {
        zend_throw_error(NULL, "ArgumentReads requires a Symfony generic event.");
        return;
    }
    zend_call_known_instance_method_with_1_params(read, Z_OBJ_P(ZEND_THIS), return_value, key);
}

static zend_always_inline void event_argument_read(INTERNAL_FUNCTION_PARAMETERS, bool presence)
{
    if (UNEXPECTED(!ZEND_NUM_ARGS())) {
        zend_missing_arg_error(execute_data);
        return;
    }
    zval *key = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_ISREF_P(key))) {
        zend_unwrap_reference(key);
    }
    if (UNEXPECTED(Z_TYPE_P(key) != IS_STRING) && !http_coerce_string(execute_data, key, false, 1)) {
        return;
    }
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    if (EXPECTED(!zend_object_is_lazy(object) && !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && (object->ce == generic_owner || event_argument_layout(object->ce)))) {
        zval *arguments = OBJ_PROP(object, argument_slot);
        ZVAL_DEREF(arguments);
        if (EXPECTED(Z_TYPE_P(arguments) == IS_ARRAY)) {
            const zval *value = symfony_event_argument(Z_ARRVAL_P(arguments), key);
            if (presence) {
                RETURN_BOOL(value != NULL);
            }
            if (value) {
                RETURN_COPY((zval *) value);
            }
        }
    }
    event_argument_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, key, presence);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(generic_value_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(generic_has_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()

static PHP_METHOD(ArgumentReads, getArgument)
{
    event_argument_read(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

static PHP_METHOD(ArgumentReads, hasArgument)
{
    event_argument_read(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

/* Read the live bucket order without changing the array cursor or
 * acquiring references to the entries. Only numeric keys are eligible. */
const zval *symfony_zend_listener_next(const HashTable *list, uint32_t *position, zend_long *key)
{
    while (*position < list->nNumUsed) {
        uint32_t i = (*position)++;
        if (HT_IS_PACKED(list)) {
            const zval *value = &list->arPacked[i];
            if (Z_TYPE_P(value) != IS_UNDEF) {
                *key = i;
                return value;
            }
        } else {
            const Bucket *entry = &list->arData[i];
            if (Z_TYPE(entry->val) != IS_UNDEF) {
                if (entry->key) {
                    *position = UINT32_MAX;
                    return NULL;
                }
                *key = (zend_long) entry->h;
                return &entry->val;
            }
        }
    }
    return NULL;
}

extern bool symfony_event_priority(const HashTable *registry, const zval *name,
    const HashTable *removed, const zval *listener, zval *result);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(priority_args, 0, 2, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, eventName, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, listener, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_METHOD(ListenerPriority, priorityNative)
{
    zend_string *event_name;
    zval *listener;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_STR(event_name)
        Z_PARAM_ZVAL(listener)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(listener);
    zval name;
    ZVAL_STR(&name, event_name);
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    zend_class_entry *scope = execute_data->func->common.scope;
    if (EXPECTED(!zend_object_is_lazy(object) && !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && (scope == event_slots.owner || event_layout(scope)))) {
        zval *registry = OBJ_PROP(object, event_slots.listeners);
        zval *removed = OBJ_PROP(object, event_slots.removed);
        ZVAL_DEREF(registry);
        ZVAL_DEREF(removed);
        ZVAL_NULL(return_value);
        if (Z_TYPE_P(registry) == IS_ARRAY && Z_TYPE_P(removed) == IS_ARRAY
            && symfony_event_priority(Z_ARRVAL_P(registry), &name, Z_ARRVAL_P(removed), listener, return_value)) {
            return;
        }
    }
    zend_function *read = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("priorityscoped"));
    if (!read || read->common.scope != scope || !(read->common.fn_flags & ZEND_ACC_PRIVATE)
        || (read->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\EventDispatcher\\EventDispatcher")) {
        zend_throw_error(NULL, "ListenerPriority requires a Symfony event dispatcher.");
        return;
    }
    zend_call_known_instance_method_with_2_params(read, object, return_value, &name, listener);
}

/* Keep this class entry out of the module startup stack frame. */
static zend_never_inline void register_native_trait(const char *name, size_t length, const zend_function_entry *entries)
{
    zend_class_entry trait = {
        .name = zend_string_init_interned(name, length, true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

static void register_event_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_ME(ListenerReads, getListeners, listeners_args, ZEND_ACC_PUBLIC)
        ZEND_ME(ListenerReads, hasListeners, presence_args, ZEND_ACC_PUBLIC)
        ZEND_FE_END
    };
    if (!ZEND_DEBUG) {
        register_native_trait(ZEND_STRL("Symfony\\Component\\EventDispatcher\\Internal\\ListenerReads"), entries);
    }
    static const zend_function_entry dispatcher_entries[] = {
        ZEND_ME(DispatchMethods, dispatchNative, dispatch_args, ZEND_ACC_PRIVATE)
        ZEND_FE_END
    };
    register_native_trait(ZEND_STRL("Symfony\\Component\\EventDispatcher\\Internal\\DispatchMethods"), dispatcher_entries);
    static const zend_function_entry arguments[] = {
        ZEND_RAW_FENTRY("getArgument", zim_ArgumentReads_getArgument, generic_value_args, ZEND_ACC_PUBLIC, NULL,
            "/**\n     * Get argument by key.\n     *\n     * @throws \\InvalidArgumentException if key is not found\n     */")
        ZEND_RAW_FENTRY("hasArgument", zim_ArgumentReads_hasArgument, generic_has_args, ZEND_ACC_PUBLIC, NULL,
            "/**\n     * Has argument.\n     */")
        ZEND_FE_END
    };
    if (!ZEND_DEBUG) {
        register_native_trait(ZEND_STRL("Symfony\\Component\\EventDispatcher\\Internal\\ArgumentReads"), arguments);
    }
    static const zend_function_entry priority[] = {
        ZEND_ME(ListenerPriority, priorityNative, priority_args, ZEND_ACC_PRIVATE)
        ZEND_FE_END
    };
    register_native_trait(ZEND_STRL("Symfony\\Component\\EventDispatcher\\Internal\\ListenerPriority"), priority);
}

/* The PHP trait owns its normal method frame during preload and dl().
 * Only remember entries from the linked Request class for this request.
 * Reflection closures can carry copies and must be checked on every call. */
static ZEND_COLD zend_execute_data *request_adapter_bind(zend_execute_data *frame, enum request_adapter slot)
{
    static const char *const names[SF_REQUEST_ADAPTER_COUNT] = {
        "getRequestFormat", "getPreferredFormat", "setDefaultLocale", "setLocale", "getStructuredSuffixFormat",
        "resetRequestFormats", "getSession", "hasSession", "getSession", "setFormat", "getMimeTypes"
    };
    /* A regular internal call contributes one extra frame. */
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (!frame || !frame->func) {
        return NULL;
    }
    const zend_function *fn = frame->func;
    zend_class_entry *scope = fn->common.scope;
    if (fn->type != ZEND_USER_FUNCTION || !scope || !fn->common.function_name
        || !(slot == SF_STACK_RESET || slot == SF_STACK_SESSION
            ? zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\RequestStack")
            : zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request"))
        || !zend_string_equals_cstr(fn->common.function_name, names[slot], strlen(names[slot]))
        || (slot == SF_REQUEST_SUFFIX || slot == SF_GET_MIME_TYPES ? !(fn->common.fn_flags & ZEND_ACC_STATIC)
            : Z_TYPE(frame->This) != IS_OBJECT || !instanceof_function(Z_OBJCE(frame->This), scope))) {
        return NULL;
    }
    if ((slot == SF_REQUEST_SESSION || slot == SF_STACK_SESSION)
        && (!(fn->common.fn_flags & ZEND_ACC_HAS_RETURN_TYPE)
            || !ZEND_TYPE_HAS_NAME(fn->common.arg_info[-1].type)
            || !zend_string_equals_literal(ZEND_TYPE_NAME(fn->common.arg_info[-1].type),
                "Symfony\\Component\\HttpFoundation\\Session\\SessionInterface"))) {
        return NULL;
    }
    if (slot == SF_REQUEST_HAS_SESSION && (fn->common.num_args != 1 || !fn->common.arg_info
        || ZEND_TYPE_PURE_MASK(fn->common.arg_info[0].type) != MAY_BE_BOOL)) {
        return NULL;
    }
    if (!(fn->common.fn_flags & (ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE))) {
        request_adapters[slot] = fn;
    }
    return frame;
}

static zend_always_inline zend_execute_data *request_adapter_frame(enum request_adapter slot)
{
    zend_execute_data *frame = EG(current_execute_data);
    if (EXPECTED(frame && request_adapters[slot] && frame->func == request_adapters[slot]
        && (slot == SF_REQUEST_SUFFIX || slot == SF_GET_MIME_TYPES || Z_TYPE(frame->This) == IS_OBJECT))) {
        return frame;
    }
    return request_adapter_bind(frame, slot);
}

static zend_always_inline void request_locale_write(zend_class_entry *scope, zval *request, zval *locale, bool is_default)
{
    zend_object *object = locale_request(request, locale);
    if (UNEXPECTED(!object)) {
        goto scoped;
    }
    zval *current = OBJ_PROP(object, locale_slots.current);
    zval *field = is_default ? OBJ_PROP(object, locale_slots.fallback) : current;
    int action = symfony_locale_update(current, is_default ? field : NULL);
    if (UNEXPECTED(action < 0)) {
        goto scoped;
    }
    locale_store(field, locale);
    if (action > 0) {
        /* No Rust borrow crosses a PHP call. Publish the string before
         * intl can run a warning handler or throw. */
        zend_call_known_function(locale_slots.setter, NULL, locale_slots.setter->common.scope, NULL, 1, locale, NULL);
        if (EG(exception) && instanceof_function(EG(exception)->ce, zend_ce_exception)) {
            zend_clear_exception();
        }
    }
    return;

scoped:
    locale_scoped(scope, Z_OBJ_P(request), locale, is_default);
}

static zend_always_inline void locale_method(INTERNAL_FUNCTION_PARAMETERS, bool is_default)
{
    ZVAL_NULL(return_value);
    if (UNEXPECTED(!ZEND_NUM_ARGS())) {
        zend_missing_arg_error(execute_data);
        return;
    }
    zval *locale = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_ISREF_P(locale))) {
        zend_unwrap_reference(locale);
    }
    if (UNEXPECTED(Z_TYPE_P(locale) != IS_STRING) && !http_coerce_string(execute_data, locale, false, 1)) {
        return;
    }

    request_locale_write(execute_data->func->common.scope, ZEND_THIS, locale, is_default);
}

static zend_always_inline void locale_adapter(zval *result, bool is_default)
{
    ZVAL_NULL(result);
    zend_execute_data *frame = request_adapter_frame(is_default ? SF_REQUEST_DEFAULT_LOCALE : SF_REQUEST_LOCALE);
    if (UNEXPECTED(!frame || !ZEND_CALL_NUM_ARGS(frame))) {
        return;
    }
    /* The PHP setter has already bound named arguments and enforced
     * the string type. Its first argument stays live for this call. */
    zval *locale = ZEND_CALL_ARG(frame, 1);
    if (EXPECTED(Z_TYPE_P(locale) == IS_STRING)) {
        request_locale_write(frame->func->common.scope, &frame->This, locale, is_default);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(locale_adapter_args, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

#define LOCALE_ADAPTER(name, handler, is_default) \
    static PHP_FUNCTION(name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        locale_adapter(return_value, is_default); \
    } \
    static ZEND_FRAMELESS_FUNCTION(name, 0) { locale_adapter(return_value, is_default); } \
    static const zend_frameless_function_info handler##_direct[] = { \
        {(void *) ZEND_FRAMELESS_FUNCTION_NAME(name, 0), 0}, {0} \
    }

LOCALE_ADAPTER(symfony_rust_locale_write, locale_set, false);
LOCALE_ADAPTER(symfony_rust_locale_write_default, locale_set_default, true);
#undef LOCALE_ADAPTER

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(locale_method_args, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, locale, IS_STRING, 0)
ZEND_END_ARG_INFO()

static PHP_METHOD(RequestLocaleMethods, setDefaultLocale)
{
    locale_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

static PHP_METHOD(RequestLocaleMethods, setLocale)
{
    locale_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

static void register_locale_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("setDefaultLocale", zim_RequestLocaleMethods_setDefaultLocale, locale_method_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Sets the default locale.\n     */")
        ZEND_RAW_FENTRY("setLocale", zim_RequestLocaleMethods_setLocale, locale_method_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Sets the locale.\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\RequestLocaleMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

extern int symfony_format_cache_state(const zval *value, bool preferred);

static ZEND_COLD void format_scoped(zend_class_entry *scope, zend_object *object, zval *return_value, zval *fallback, bool preferred)
{
    zend_function *reader = preferred
        ? zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readpreferredformatscoped"))
        : zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readrequestformatscoped"));
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request")) {
        zend_throw_error(NULL, "RequestFormatMethods requires a Symfony request.");
        return;
    }
    if (fallback) {
        zend_call_known_instance_method_with_1_params(reader, object, return_value, fallback);
    } else {
        zend_call_known_instance_method_with_0_params(reader, object, return_value);
    }
}

static zend_always_inline void request_format_result(zend_class_entry *scope, zend_object *object,
    zval *return_value, zval *fallback, bool preferred)
{
    if (UNEXPECTED(zend_object_is_lazy(object) || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || (http_slots.owner != scope && !http_layout(scope))
        || (!http_slots.preference_layout && !preference_layout(scope)))) {
        goto scoped;
    }
    /* Request owns its private preferredFormat even when a child shadows it.
     * The protected format and public attributes may have overridden hooks. */
    if (UNEXPECTED(object->ce != scope) && !preferred && object->ce != http_slots.format_inheritor) {
        if (zend_hash_str_find_ptr(&object->ce->properties_info, ZEND_STRL("format"))
                != zend_hash_str_find_ptr(&scope->properties_info, ZEND_STRL("format"))
            || zend_hash_str_find_ptr(&object->ce->properties_info, ZEND_STRL("attributes"))
                != zend_hash_str_find_ptr(&scope->properties_info, ZEND_STRL("attributes"))) {
            goto scoped;
        }
        http_slots.format_inheritor = object->ce;
    }
    zval *value = OBJ_PROP(object, (preferred ? http_slots.preferred : http_slots.format));
    int action = symfony_format_cache_state(value, preferred);
    if (action > 0) {
        RETURN_COPY(value);
    }
    if (action < 0) {
        goto scoped;
    }
    if (preferred) {
        if (object->ce != scope || !http_slots.structured_suffixes) {
            goto scoped;
        }
        zval missing;
        ZVAL_NULL(&missing);
        preferred_value(return_value, object, fallback ? fallback : &missing, http_slots.structured_suffixes);
        if (Z_TYPE_P(return_value) == IS_FALSE) {
            goto scoped;
        }
        if (fallback || Z_TYPE_P(return_value) != IS_NULL) {
            return;
        }
        RETURN_STRINGL("html", 4);
    }
    const zval *route = route_format(object, value);
    if (!route) {
        goto scoped;
    }
    if (Z_TYPE_P(route) == IS_STRING) {
        ZVAL_COPY(value, route);
        RETURN_COPY(value);
    }
    if (fallback) {
        RETURN_COPY(fallback);
    }
    RETURN_STRINGL("html", 4);

scoped:
    format_scoped(scope, object, return_value, fallback, preferred);
}

static zend_always_inline void request_format_method(INTERNAL_FUNCTION_PARAMETERS, bool preferred)
{
    zval *fallback = NULL;
    if (ZEND_NUM_ARGS()) {
        fallback = ZEND_CALL_ARG(execute_data, 1);
        if (UNEXPECTED(Z_ISREF_P(fallback))) {
            zend_unwrap_reference(fallback);
        }
        if (UNEXPECTED(Z_TYPE_P(fallback) != IS_STRING && Z_TYPE_P(fallback) != IS_NULL)
            && !http_coerce_string(execute_data, fallback, true, 1)) {
            return;
        }
    }

    request_format_result(execute_data->func->common.scope, Z_OBJ_P(ZEND_THIS), return_value, fallback, preferred);
}

static zend_always_inline void format_adapter(zval *result, zval *fallback, bool preferred)
{
    ZVAL_DEREF(fallback);
    zend_execute_data *frame = request_adapter_frame(preferred ? SF_REQUEST_PREFERRED : SF_REQUEST_FORMAT);
    if (UNEXPECTED(!frame || (Z_TYPE_P(fallback) != IS_NULL && Z_TYPE_P(fallback) != IS_STRING))) {
        ZVAL_NULL(result);
        return;
    }
    request_format_result(frame->func->common.scope, Z_OBJ(frame->This), result, fallback, preferred);
}

static zend_always_inline void route_adapter(zval *result, zval *fallback)
{
    format_adapter(result, fallback, false);
}

static zend_always_inline void preferred_adapter(zval *result, zval *fallback)
{
    format_adapter(result, fallback, true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(format_adapter_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, fallback, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_route_resolve, route_adapter);
SINGLE_READER(symfony_rust_preferred_resolve, preferred_adapter);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(format_method_args, 0, 0, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, default, IS_STRING, 1, "'html'")
ZEND_END_ARG_INFO()

static PHP_METHOD(RequestFormatMethods, getRequestFormat)
{
    request_format_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

static PHP_METHOD(RequestFormatMethods, getPreferredFormat)
{
    request_format_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

extern bool symfony_suffix_builtins(void);
extern bool symfony_request_suffix_read(zval *result, const zend_string *mime, const HashTable *formats, uint8_t *sites);

static ZEND_COLD void suffix_scoped(zend_class_entry *scope, zval *result, zval *mime, uint8_t bound)
{
    zend_function *reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readstructuredsuffixscoped"));
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || !(reader->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request")) {
        zend_throw_error(NULL, "RequestFormatMethods requires a Symfony request.");
        return;
    }
    zval args[2];
    ZVAL_COPY_VALUE(&args[0], mime);
    ZVAL_LONG(&args[1], bound);
    zend_call_known_function(reader, NULL, scope, result, 2, args, NULL);
}

static zend_always_inline void request_suffix_result(zend_class_entry *scope, zval *result, zval *mime)
{
    if (UNEXPECTED(!Z_STRLEN_P(mime) || (Z_STRLEN_P(mime) == 1 && Z_STRVAL_P(mime)[0] == '0'))) {
        ZVAL_NULL(result);
        return;
    }
    if (UNEXPECTED(http_slots.owner != scope && !http_layout(scope))) {
        suffix_scoped(scope, result, mime, 0);
        return;
    }
    if (UNEXPECTED((!http_slots.preference_layout && !preference_layout(scope))
        || !http_slots.structured_suffixes || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        goto scoped;
    }
    if (UNEXPECTED(http_slots.suffix_functions != EG(function_table)->nNumUsed)) {
        if (!symfony_suffix_builtins()) {
            goto scoped;
        }
        http_slots.suffix_functions = EG(function_table)->nNumUsed;
    }
    uint8_t before = http_slots.suffix_sites;
    if (UNEXPECTED(!symfony_request_suffix_read(result, Z_STR_P(mime), Z_ARRVAL_P(http_slots.structured_suffixes), &http_slots.suffix_sites))) {
        suffix_scoped(scope, result, mime, before);
    }
    return;
scoped:
    suffix_scoped(scope, result, mime, http_slots.suffix_sites);
}

static zend_always_inline void suffix_adapter(zval *result, zval *mime)
{
    ZVAL_DEREF(mime);
    zend_execute_data *frame = request_adapter_frame(SF_REQUEST_SUFFIX);
    if (UNEXPECTED(!frame || Z_TYPE_P(mime) != IS_STRING)) {
        ZVAL_NULL(result);
        return;
    }
    request_suffix_result(frame->func->common.scope, result, mime);
}

SINGLE_READER(symfony_rust_suffix_resolve, suffix_adapter);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(suffix_adapter_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, mime, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(suffix_method_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, mimeType, IS_STRING, 1)
ZEND_END_ARG_INFO()

static PHP_METHOD(RequestFormatMethods, getStructuredSuffixFormat)
{
    if (UNEXPECTED(!ZEND_NUM_ARGS())) {
        zend_missing_arg_error(execute_data);
        return;
    }
    zval *mime = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_ISREF_P(mime))) {
        zend_unwrap_reference(mime);
    }
    if (UNEXPECTED(Z_TYPE_P(mime) != IS_STRING)) {
        if (Z_TYPE_P(mime) == IS_NULL) {
            RETURN_NULL();
        }
        if (!http_coerce_string(execute_data, mime, true, 1)) {
            return;
        }
    }
    request_suffix_result(execute_data->func->common.scope, return_value, mime);
}

static void register_format_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("getStructuredSuffixFormat", zim_RequestFormatMethods_getStructuredSuffixFormat, suffix_method_args,
            ZEND_ACC_PUBLIC | ZEND_ACC_STATIC, NULL, "/**\n     * Gets the format associated with the structured syntax suffix of the mime type.\n     *\n     * Unlike getFormat(), registered formats take no part in the resolution: only\n     * the \"+suffix\" of an \"application/*\" mime type is considered, e.g.\n     * \"application/vnd.api+json\" -> \"json\". Use it when the underlying\n     * serialization format matters more than the registered alias.\n     *\n     * @see https://datatracker.ietf.org/doc/html/rfc6839\n     */")
        ZEND_RAW_FENTRY("getRequestFormat", zim_RequestFormatMethods_getRequestFormat, format_method_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets the request format.\n     *\n     * Here is the process to determine the format:\n     *\n     *  * format defined by the user (with setRequestFormat())\n     *  * _format request attribute\n     *  * $default\n     *\n     * @see getPreferredFormat\n     */")
        ZEND_RAW_FENTRY("getPreferredFormat", zim_RequestFormatMethods_getPreferredFormat, format_method_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets the preferred format for the response by inspecting, in the following order:\n     *   * the request format set using setRequestFormat;\n     *   * the values of the Accept HTTP header.\n     *\n     * Note that if you use this method, you should send the \"Vary: Accept\" header\n     * in the response to prevent any issues with intermediary HTTP caches.\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\RequestFormatMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

static zend_always_inline bool original_slot(zend_class_entry *ce, const zend_property_info *info)
{
    uint32_t index = OBJ_PROP_TO_NUM(info->offset);
    return index < (uint32_t) ce->default_properties_count && ce->properties_info_table[index] == info;
}

static zend_always_inline bool request_slot(zend_class_entry *ce, uint32_t offset)
{
    return ce == http_slots.owner || original_slot(ce, http_slots.owner->properties_info_table[OBJ_PROP_TO_NUM(offset)]);
}

/* A dispatched method that reads a single slot and calls no other method
 * stays native on every child. The caller checks the slot. */
static zend_always_inline zend_object *request_receiver(zend_execute_data *execute_data)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    return UNEXPECTED(zend_object_is_lazy(object) || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || (scope != http_slots.owner && !http_layout(scope))) ? NULL : object;
}

/* Only already-dispatched methods may inspect an inherited slot. The stack
 * and previous-session readers must still call overrides on subclasses. */
static ZEND_COLD bool session_method_layout(zend_class_entry *scope)
{
    if (!zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request")
        || scope->type != ZEND_USER_CLASS) {
        return false;
    }
    const zend_property_info *info = zend_hash_str_find_ptr(&scope->properties_info, ZEND_STRL("session"));
    if (!info || info->ce != scope || info->hooks || !(info->flags & ZEND_ACC_PROTECTED)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || !ZEND_TYPE_HAS_LIST(info->type) || !ZEND_TYPE_IS_UNION(info->type)
        || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_NULL) {
        return false;
    }
    const zend_type_list *types = ZEND_TYPE_LIST(info->type);
    if (types->num_types != 2 || !ZEND_TYPE_HAS_NAME(types->types[0]) || !ZEND_TYPE_HAS_NAME(types->types[1])
        || !zend_string_equals_literal(ZEND_TYPE_NAME(types->types[0]), "Symfony\\Component\\HttpFoundation\\Session\\SessionInterface")
        || !zend_string_equals_literal(ZEND_TYPE_NAME(types->types[1]), "Closure")) {
        return false;
    }
    zend_function *setter = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("setsession"));
    if (!setter || setter->type != ZEND_USER_FUNCTION || setter->common.scope != scope
        || !(setter->common.fn_flags & ZEND_ACC_PUBLIC) || (setter->common.fn_flags & ZEND_ACC_STATIC)
        || setter->common.num_args != 1 || ARG_SHOULD_BE_SENT_BY_REF(setter, 1)
        || !ZEND_TYPE_HAS_NAME(setter->common.arg_info[0].type)
        || ZEND_TYPE_PURE_MASK(setter->common.arg_info[0].type)
        || !zend_string_equals(ZEND_TYPE_NAME(setter->common.arg_info[0].type), ZEND_TYPE_NAME(types->types[0]))) {
        return false;
    }
    session_setter = setter;
    session_method_owner = scope;
    session_method_offset = info->offset;
    session_property = info;
    return true;
}

static zend_always_inline const zval *session_method_field(zend_object *object, zend_class_entry *scope)
{
    if (UNEXPECTED(zend_object_is_lazy(object) || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return NULL;
    }
    if (UNEXPECTED(scope != session_method_owner) && !session_method_layout(scope)) {
        return NULL;
    }
    if (object->ce != scope && (object->ce->type != ZEND_USER_CLASS
        || !object->ce->properties_info_table || !original_slot(object->ce, session_property))) {
        return NULL;
    }
    const zval *field = OBJ_PROP(object, session_method_offset);
    return Z_TYPE_P(field) == IS_UNDEF ? NULL : field;
}

/* Method identity is stable across a suspended or reentrant factory.
 * This lookup cannot autoload a class or call user code. */
bool symfony_zend_inherits_session_setter(const zval *child)
{
    return zend_hash_str_find_ptr(&Z_OBJCE_P(child)->function_table, ZEND_STRL("setsession")) == session_setter;
}

static ZEND_COLD void session_scoped(INTERNAL_FUNCTION_PARAMETERS, zval *skip)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *reader = skip
        ? zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readsessionpresencescoped"))
        : zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readsessionscoped"));
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request")) {
        zend_throw_error(NULL, "RequestSessionMethods requires a Symfony request.");
        return;
    }
    if (skip) {
        zend_call_known_instance_method_with_1_params(reader, Z_OBJ_P(ZEND_THIS), return_value, skip);
    } else {
        zend_call_known_instance_method_with_0_params(reader, Z_OBJ_P(ZEND_THIS), return_value);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(request_has_session_args, 0, 0, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, skipIfUninitialized, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(request_get_session_args, 0, 0, Symfony\\Component\\HttpFoundation\\Session\\SessionInterface, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void request_session_presence(INTERNAL_FUNCTION_PARAMETERS, bool skip)
{
    const zval *field = session_method_field(Z_OBJ_P(ZEND_THIS), execute_data->func->common.scope);
    if (EXPECTED(field)) {
        RETURN_BOOL(symfony_session_present(field, skip));
    }
    zval option;
    ZVAL_BOOL(&option, skip);
    session_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, &option);
}

static PHP_METHOD(RequestSessionMethods, hasSession)
{
    bool skip = false;
    if (ZEND_NUM_ARGS()) {
        zval *flag = ZEND_CALL_ARG(execute_data, 1);
        if (UNEXPECTED(Z_ISREF_P(flag))) {
            zend_unwrap_reference(flag);
        }
        if (UNEXPECTED(Z_TYPE_P(flag) != IS_TRUE && Z_TYPE_P(flag) != IS_FALSE)
            && !symfony_zend_coerce_scalar(execute_data, flag, MAY_BE_BOOL, "bool", 1)) {
            return;
        }
        skip = Z_TYPE_P(flag) == IS_TRUE;
    }
    request_session_presence(INTERNAL_FUNCTION_PARAM_PASSTHRU, skip);
}

static zend_always_inline void session_has_adapter(INTERNAL_FUNCTION_PARAMETERS)
{
    /* PHP already applied the public bool declaration, including named
     * and weakly typed arguments. Leave its argument slot untouched. */
    bool skip = ZEND_NUM_ARGS() && Z_TYPE_P(ZEND_CALL_ARG(execute_data, 1)) == IS_TRUE;
    request_session_presence(INTERNAL_FUNCTION_PARAM_PASSTHRU, skip);
}

/* Keep the actual PHP constructor and argument count. Observers,
 * aliases and unusual signatures use the generic call API. */
static zend_always_inline void session_construct(zend_object *object, bool stack)
{
    zend_function *ctor = session_constructor;
    if (EXPECTED(ctor && !ZEND_OBSERVER_ENABLED && zend_execute_ex == execute_ex
        && !EG(fake_scope) && !EG(exception))) {
        zend_execute_data *call = zend_vm_stack_push_call_frame(
            ZEND_CALL_TOP_FUNCTION | ZEND_CALL_HAS_THIS, ctor, stack ? 0 : 1, object);
        if (!stack) {
            ZVAL_STR(ZEND_CALL_ARG(call, 1), session_missing_message);
        }
        uint32_t trace = EG(jit_trace_num);
        zend_init_func_execute_data(call, &ctor->op_array, NULL);
        zend_execute_ex(call);
        EG(jit_trace_num) = trace;
        zend_vm_stack_free_call_frame(call);
    } else if (stack) {
        zend_call_known_instance_method_with_0_params(object->ce->constructor, object, NULL);
    } else {
        zval message;
        ZVAL_STR(&message, session_missing_message);
        zend_call_known_instance_method_with_1_params(object->ce->constructor, object, NULL, &message);
    }
}

/* Let Zend autoload in getSession() itself on the first miss, just as
 * a PHP new expression does. Only retain metadata for this request. */
static ZEND_COLD bool session_missing(INTERNAL_FUNCTION_PARAMETERS, bool stack)
{
    /* A borrowed PHP frame throws in its own scope. Only native traits
     * need to construct the exception here. */
    if (execute_data->func->type == ZEND_USER_FUNCTION) {
        ZVAL_NULL(return_value);
        return true;
    }
    if (!session_exception) {
        zend_class_entry *ce = zend_fetch_class(session_exception_name,
            ZEND_FETCH_CLASS_DEFAULT | ZEND_FETCH_CLASS_EXCEPTION);
        if (!ce) {
            return true;
        }
        if (!(ce->ce_flags & ZEND_ACC_LINKED) || (ce->ce_flags & ZEND_ACC_UNINSTANTIABLE)
            || !instanceof_function(ce, zend_ce_exception) || !ce->constructor
            || !(ce->constructor->common.fn_flags & ZEND_ACC_PUBLIC) || ARG_SHOULD_BE_SENT_BY_REF(ce->constructor, 1)) {
            return false;
        }
        session_exception = ce;
        zend_function *ctor = ce->constructor;
        if (ctor->type == ZEND_USER_FUNCTION && ctor->common.scope == ce
            && !ctor->common.required_num_args && ctor->common.num_args == 3
            && !(ctor->common.fn_flags & (ZEND_ACC_DEPRECATED | ZEND_ACC_VARIADIC | ZEND_ACC_CALL_VIA_TRAMPOLINE))
            && zend_string_equals(ce->name, session_exception_name)) {
            session_constructor = ctor;
        }
    }
    zval exception;
    if (object_init_ex(&exception, session_exception) == SUCCESS) {
        session_construct(Z_OBJ(exception), stack);
        if (EG(exception)) {
            zend_object_store_ctor_failed(Z_OBJ(exception));
            zval_ptr_dtor(&exception);
        } else {
            /* The cached class extends Exception and object_init_ex
             * succeeded. Move the fresh object into the executor. */
            zend_throw_exception_internal(Z_OBJ(exception));
        }
    }
    return true;
}

static zend_always_inline bool session_instance(const zval *value, zend_execute_data *execute_data)
{
    if (UNEXPECTED(!session_interface)) {
        zend_string *name = ZEND_TYPE_NAME(execute_data->func->common.arg_info[-1].type);
        session_interface = zend_lookup_class_ex(name, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    }
    return session_interface && Z_TYPE_P(value) == IS_OBJECT && instanceof_function(Z_OBJCE_P(value), session_interface);
}

/* Re-read the slot after any user code. The original Request setter only
 * assigns the checked object. Keep the PHP call for references, failures
 * and any release that could run a destructor in the setter's scope. */
static zend_always_inline void session_publish(zend_execute_data *execute_data, zval *value)
{
    zend_object *request = Z_OBJ_P(ZEND_THIS);
    zval *slot = OBJ_PROP(request, session_method_offset);
    if (!zend_object_is_lazy(request)
        && Z_TYPE_P(slot) == IS_OBJECT && Z_OBJCE_P(slot) == zend_ce_closure && Z_REFCOUNT_P(slot) > 1
        && session_instance(value, execute_data)) {
        zval_ptr_dtor(slot);
        ZVAL_COPY(slot, value);
        return;
    }
    zend_call_known_instance_method_with_1_params(session_setter, request, NULL, value);
}

static PHP_METHOD(RequestSessionMethods, getSession)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    const zval *field = session_method_field(Z_OBJ_P(ZEND_THIS), scope);
    if (field) {
        symfony_session_target_t target = symfony_session_target(field, Z_OBJCE_P(ZEND_THIS) == scope ? NULL : ZEND_THIS);
        if (target.kind == SF_SESSION_READY) {
            RETURN_COPY((zval *) target.value);
        }
        if (target.kind == SF_SESSION_DEFERRED) {
            /* A factory may suspend or replace the property. Capture it by
             * value and release it before running the typed PHP setter. */
            zval factory;
            ZVAL_COPY_DEREF(&factory, (zval *) field);
            bool called = symfony_zend_call_closure(&factory, 0, NULL, return_value);
            /* Destruction can mutate a reference returned by the call. */
            if (called && !EG(exception) && UNEXPECTED(Z_ISREF_P(return_value))) {
                zend_unwrap_reference(return_value);
            }
            zval_ptr_dtor(&factory);
            if (UNEXPECTED(EG(exception))) {
                return;
            }
            if (called) {
                session_publish(execute_data, return_value);
                return;
            }
        }
        if (target.kind == SF_SESSION_MISSING && session_missing(execute_data, return_value, false)) {
            return;
        }
    }
    session_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, NULL);
}

static void register_session_methods(void)
{
    session_exception_name = zend_string_init_interned(
        ZEND_STRL("Symfony\\Component\\HttpFoundation\\Exception\\SessionNotFoundException"), true);
    session_missing_message = zend_string_init_interned(ZEND_STRL("Session has not been set."), true);
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("getSession", zim_RequestSessionMethods_getSession, request_get_session_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets the Session.\n     *\n     * @throws SessionNotFoundException When session is not set properly\n     */")
        ZEND_RAW_FENTRY("hasSession", zim_RequestSessionMethods_hasSession, request_has_session_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Whether the request contains a Session object.\n     *\n     * This method does not give any information about the state of the session object,\n     * like whether the session is started or not. It is just a way to check if this Request\n     * is associated with a Session instance.\n     *\n     * @param bool $skipIfUninitialized When true, ignores factories injected by `setSessionFactory`\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\RequestSessionMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

typedef enum {
    SF_PARAMETER_STRING,
    SF_PARAMETER_INPUT,
    SF_PARAMETER_GET,
    SF_PARAMETER_HAS,
    SF_PARAMETER_ALL
} symfony_parameter_method;

extern bool symfony_parameter_read(int method, const zval *bag, zend_class_entry *scope, const zval *key, const zval *fallback, zval *result);
static ZEND_COLD void parameter_scoped(INTERNAL_FUNCTION_PARAMETERS, symfony_parameter_method method, zval *key, zval *fallback)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    bool input = method == SF_PARAMETER_INPUT || method == SF_PARAMETER_STRING;
    zend_function *reader = NULL;
    switch (method) {
        case SF_PARAMETER_STRING:
            reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readstringscoped"));
            break;
        case SF_PARAMETER_INPUT:
            reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readinputscoped"));
            break;
        case SF_PARAMETER_GET:
            reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readvaluescoped"));
            break;
        case SF_PARAMETER_HAS:
            reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readpresencescoped"));
            break;
        case SF_PARAMETER_ALL:
            reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readarrayscoped"));
            break;
    }
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || !(input
            ? zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\InputBag")
            : zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\ParameterBag"))) {
        zend_throw_error(NULL, "ParameterBagMethods requires a Symfony parameter bag.");
        return;
    }
    if (method == SF_PARAMETER_GET || input) {
        zend_call_known_instance_method_with_2_params(reader, Z_OBJ_P(ZEND_THIS), return_value, key, fallback);
        /* InputBag declares a weak scalar return. The public method must own
         * a Stringable conversion error even for callers using strict types. */
        if (method == SF_PARAMETER_INPUT && !EG(exception) && Z_TYPE_P(return_value) > IS_STRING
            && !zend_verify_scalar_type_hint(MAY_BE_STRING | MAY_BE_LONG | MAY_BE_DOUBLE | MAY_BE_BOOL,
                return_value, false, false)) {
            zend_verify_return_error(execute_data->func, return_value);
        }
    } else {
        zend_call_known_instance_method_with_1_params(reader, Z_OBJ_P(ZEND_THIS), return_value, key);
    }
}

static zend_always_inline void parameter_method(INTERNAL_FUNCTION_PARAMETERS, symfony_parameter_method method)
{
    zval missing;
    ZVAL_NULL(&missing);
    zval *key = &missing;
    if (ZEND_NUM_ARGS()) {
        key = ZEND_CALL_ARG(execute_data, 1);
        if (UNEXPECTED(Z_ISREF_P(key))) {
            zend_unwrap_reference(key);
        }
        if (UNEXPECTED(Z_TYPE_P(key) != IS_STRING) && (method != SF_PARAMETER_ALL || Z_TYPE_P(key) != IS_NULL)
            && !http_coerce_string(execute_data, key, method == SF_PARAMETER_ALL, 1)) {
            return;
        }
    } else if (method != SF_PARAMETER_ALL) {
        zend_missing_arg_error(execute_data);
        return;
    }
    bool input = method == SF_PARAMETER_INPUT || method == SF_PARAMETER_STRING;
    zval *fallback = (method == SF_PARAMETER_GET || input) && ZEND_NUM_ARGS() > 1
        ? ZEND_CALL_ARG(execute_data, 2) : &missing;
    if (method == SF_PARAMETER_STRING) {
        if (fallback == &missing) {
            ZVAL_EMPTY_STRING(fallback);
        } else {
            if (UNEXPECTED(Z_ISREF_P(fallback))) {
                zend_unwrap_reference(fallback);
            }
            if (UNEXPECTED(Z_TYPE_P(fallback) != IS_STRING) && !http_coerce_string(execute_data, fallback, false, 2)) {
                return;
            }
        }
    }
    const zval *values = bag_slot(ZEND_THIS, true);
    if (!values || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        goto scoped;
    }
    const HashTable *parameters = Z_ARRVAL_P(values);
    if (input) {
        const zval *value = symfony_input_scalar(parameters, key, fallback);
        if (!value) {
            goto scoped;
        }
        /* A NaN cast may invoke a PHP warning handler that replaces the map. */
        RETVAL_COPY((zval *) value);
        if (method == SF_PARAMETER_STRING) {
            convert_to_string(return_value);
        }
        return;
    }
    if (method == SF_PARAMETER_GET) {
        const zval *value = symfony_parameter_value(parameters, key, fallback);
        RETURN_COPY((zval *) value);
    }
    if (method == SF_PARAMETER_HAS) {
        RETURN_BOOL(symfony_parameter_contains(parameters, key));
    }
    if (read_parameter_array(return_value, values, key)) {
        return;
    }

scoped:
    if (input || !symfony_parameter_read(method, ZEND_THIS, execute_data->func->common.scope, key, fallback, return_value)) {
        parameter_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, method, key, fallback);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parameter_get_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, default, IS_MIXED, 0, "NULL")
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parameter_has_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parameter_all_args, 0, 0, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, key, IS_STRING, 1, "NULL")
ZEND_END_ARG_INFO()

static PHP_METHOD(ParameterBagMethods, get)
{
    parameter_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, SF_PARAMETER_GET);
}

static PHP_METHOD(ParameterBagMethods, has)
{
    parameter_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, SF_PARAMETER_HAS);
}

static PHP_METHOD(ParameterBagMethods, all)
{
    parameter_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, SF_PARAMETER_ALL);
}

ZEND_BEGIN_ARG_INFO_EX(header_constructor_args, 0, 0, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, headers, IS_ARRAY, 0, "[]")
ZEND_END_ARG_INFO()

static PHP_METHOD(HeaderBagConstructor, __construct)
{
    (void) return_value;
    if (!ZEND_NUM_ARGS()) {
        return;
    }
    zval *headers = ZEND_CALL_ARG(execute_data, 1);
    ZVAL_DEREF(headers);
    if (UNEXPECTED(Z_TYPE_P(headers) != IS_ARRAY)) {
        http_argument_error(execute_data, headers, "array", 1);
        return;
    }
    if (!zend_hash_num_elements(Z_ARRVAL_P(headers))) {
        return;
    }

    zend_object *object = Z_OBJ_P(ZEND_THIS);
    zend_class_entry *scope = execute_data->func->common.scope;
    zval normalized;
    ZVAL_NULL(&normalized);
    if (EXPECTED(!zend_object_is_lazy(object) && header_base(object->ce, SF_WRITES) == scope)) {
        zval *field = OBJ_PROP(object, header_offset);
        if (Z_TYPE_P(field) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(field))
            && symfony_initial_headers(&normalized, ZEND_THIS, Z_ARRVAL_P(headers))) {
            /* The plain empty array has no elements to destroy. Rust has
             * finished borrowing the input and prepared a private map. */
            zval_ptr_dtor(field);
            ZVAL_COPY_VALUE(field, &normalized);
            return;
        }
    }

    /* A cache line is parsed after publication. A null map requests the
     * original ordered set() calls, including any subclass overrides. */
    zend_function *apply = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("initializeheadersscoped"));
    if (!apply || apply->common.scope != scope || !(apply->common.fn_flags & ZEND_ACC_PRIVATE)
        || (apply->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\HeaderBag")) {
        zend_throw_error(NULL, "HeaderBagConstructor requires a Symfony header bag.");
    } else {
        zend_call_known_instance_method_with_2_params(apply, object, NULL, headers, &normalized);
    }
    zval_ptr_dtor(&normalized);
}

static void register_header_constructor(void)
{
    static const zend_function_entry entries[] = {
        ZEND_ME(HeaderBagConstructor, __construct, header_constructor_args, ZEND_ACC_PUBLIC)
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\HeaderBagConstructor"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

extern void symfony_parameter_initialize(const zval *parameters, zval *field);

static bool initialize_parameters(zend_object *object, const zval *parameters)
{
    zend_class_entry *ce = object->ce;
    if (EXPECTED(!zend_object_is_lazy(object) && !ce->create_object && object->handlers == ce->default_object_handlers
        && (ce == input_bag || ce == parameter_bag || ce == server_bag
            || ce == inherited_bag || verify_bag_layout(ce, true)))) {
        zval *field = OBJ_PROP_NUM(object, 0);
        if (EXPECTED(Z_TYPE_P(field) == IS_UNDEF && Z_PROP_FLAG_P(field) == IS_PROP_UNINIT)) {
            symfony_parameter_initialize(parameters, field);
            Z_PROP_FLAG_P(field) = 0;
            return true;
        }
    }
    return false;
}

/* Promotion is visible through both ReflectionParameter and ReflectionProperty. */
ZEND_BEGIN_ARG_INFO_EX(parameter_constructor_args, 0, 0, 0)
    {"parameters", ZEND_TYPE_INIT_CODE(IS_ARRAY, 0, _ZEND_IS_PROMOTED_BIT), "[]"},
ZEND_END_ARG_INFO()

static PHP_METHOD(ParameterBagConstructor, __construct)
{
    (void) return_value;
    zval empty;
    zval *parameters;
    if (ZEND_NUM_ARGS()) {
        parameters = ZEND_CALL_ARG(execute_data, 1);
        ZVAL_DEREF(parameters);
        if (UNEXPECTED(Z_TYPE_P(parameters) != IS_ARRAY)) {
            http_argument_error(execute_data, parameters, "array", 1);
            return;
        }
    } else {
        ZVAL_EMPTY_ARRAY(&empty);
        parameters = &empty;
    }
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    if (initialize_parameters(object, parameters)) {
        return;
    }
    /* Let Zend honor hooks, typed references, lazy initialization and
     * destruction of a previous value when __construct is called again. */
    zend_update_property(execute_data->func->common.scope, object, ZEND_STRL("parameters"), parameters);
}

static void register_parameter_constructor(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("__construct", zim_ParameterBagConstructor___construct, parameter_constructor_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * @param array<mixed> $parameters\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\ParameterBagConstructor"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_class_entry *ce = zend_register_internal_class_ex(&trait, NULL);
    zend_string *name = zend_string_init_interned(ZEND_STRL("parameters"), true);
    zval value;
    ZVAL_UNDEF(&value);
    zend_declare_typed_property(ce, name, &value, ZEND_ACC_PROTECTED | ZEND_ACC_PROMOTED, NULL,
        (zend_type) ZEND_TYPE_INIT_CODE(IS_ARRAY, 0, 0));
    zend_string_release(name);
}

static void register_parameter_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("all", zim_ParameterBagMethods_all, parameter_all_args, ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns the parameters.\n     *\n     * @param string|null $key The name of the parameter to return or null to get them all\n     *\n     * @return array<mixed>\n     *\n     * @throws BadRequestException if the value is not an array\n     */")
        ZEND_RAW_FENTRY("get", zim_ParameterBagMethods_get, parameter_get_args, ZEND_ACC_PUBLIC, NULL, NULL)
        ZEND_RAW_FENTRY("has", zim_ParameterBagMethods_has, parameter_has_args, ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns true if the parameter is defined.\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\ParameterBagMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(input_get_args, 0, 1, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_DOUBLE | MAY_BE_BOOL | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, default, IS_MIXED, 0, "NULL")
ZEND_END_ARG_INFO()

static PHP_METHOD(InputBagMethods, get)
{
    parameter_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, SF_PARAMETER_INPUT);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(input_string_args, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, default, IS_STRING, 0, "''")
ZEND_END_ARG_INFO()

static PHP_METHOD(InputBagMethods, getString)
{
    parameter_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, SF_PARAMETER_STRING);
}

static void register_input_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("get", zim_InputBagMethods_get, input_get_args, ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns a scalar input value by name.\n     *\n     * @template TDefault\n     *\n     * @param TDefault $default The default value if the input key does not exist\n     *\n     * @return TInput|(TDefault is \\Stringable ? string : (TDefault is scalar|null ? TDefault : never))\n     *\n     * @throws \\InvalidArgumentException if the default is an array, a resource or an object without a string representation\n     * @throws BadRequestException       if the input contains a non-scalar value\n     */")
        ZEND_RAW_FENTRY("getString", zim_InputBagMethods_getString, input_string_args, ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns the input value converted to string.\n     *\n     * @throws BadRequestException if the input contains a non-scalar value\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\InputBagMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(locale_default_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, locale, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_locale_default, locale_default);

bool symfony_zend_initial_cache(zval *bag)
{
    ZVAL_DEREF(bag);
    bool response;
    const zval *headers = header_source(bag, false, &response);
    if (!headers || response || zend_hash_num_elements(Z_ARRVAL_P(headers))
        || Z_TYPE_P(OBJ_PROP(Z_OBJ_P(bag), header_offset)) != IS_ARRAY
        || !symfony_zend_pcre_defaults()
        || (!http_slots.cache_control && !negotiation_slot(header_bag, ZEND_STRL("cacheControl"),
            MAY_BE_ARRAY, &http_slots.cache_control))) {
        return false;
    }
    const zval *control = OBJ_PROP(Z_OBJ_P(bag), http_slots.cache_control);
    return Z_TYPE_P(control) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(control));
}

static bool language_ready(void)
{
    if ((http_slots.accept_functions != EG(function_table)->nNumUsed && !accept_ready())
        || !symfony_language_builtins()) {
        return false;
    }
    http_slots.language_functions = EG(function_table)->nNumUsed;
    return true;
}

/* true selects the full list. An array or null requests the best locale.
 * false is the fallback sentinel because null is a valid language choice. */
static zend_always_inline void language_read(zval *result, zval *request, zval *locales)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(locales);
    ZVAL_FALSE(result);
    zend_object *object = http_request(request);
    const bool list = Z_TYPE_P(locales) == IS_TRUE;
    if (!object || (!list && Z_TYPE_P(locales) != IS_ARRAY && Z_TYPE_P(locales) != IS_NULL)
        || (!http_slots.languages && !negotiation_slot(http_slots.owner, ZEND_STRL("languages"),
            MAY_BE_ARRAY | MAY_BE_NULL, &http_slots.languages))) {
        return;
    }
    zval *languages = OBJ_PROP(object, http_slots.languages);
    if (Z_TYPE_P(languages) != IS_ARRAY && Z_TYPE_P(languages) != IS_NULL) {
        return;
    }
    if (Z_TYPE_P(languages) == IS_NULL || (Z_TYPE_P(locales) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(locales)))) {
        if (!symfony_zend_pcre_defaults()
            || (http_slots.language_functions != EG(function_table)->nNumUsed && !language_ready())) {
            return;
        }
    }
    if (Z_TYPE_P(languages) == IS_NULL) {
        zval parsed;
        if (!symfony_languages(request, &parsed)) {
            return;
        }
        /* Publish only into a plain null slot, before locale coercion. */
        ZVAL_COPY_VALUE(languages, &parsed);
    }
    if (list) {
        ZVAL_COPY(result, languages);
    } else {
        symfony_language_select(languages, locales, result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(language_read_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, locales, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_language_read, language_read);

static zend_always_inline void preference_read(zval *result, zval *request, zval *key)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(key);
    ZVAL_NULL(result);
    zend_object *object = http_request(request);
    if (!object || Z_TYPE_P(key) != IS_STRING) {
        return;
    }
    zval *bag = OBJ_PROP(object, http_slots.headers);
    ZVAL_DEREF(bag);
    bool response;
    const zval *headers = header_source(bag, false, &response);
    if (!headers || response) {
        return;
    }
    int selected;
    if (zend_string_equals_literal(Z_STR_P(key), "no-cache")) {
        if (!http_slots.cache_control && !negotiation_slot(header_bag, ZEND_STRL("cacheControl"),
                MAY_BE_ARRAY, &http_slots.cache_control)) {
            return;
        }
        zval *control = OBJ_PROP(Z_OBJ_P(bag), http_slots.cache_control);
        ZVAL_DEREF(control);
        if (Z_TYPE_P(control) != IS_ARRAY) {
            return;
        }
        selected = symfony_no_cache(Z_ARRVAL_P(headers), Z_ARRVAL_P(control));
    } else if (zend_string_equals_literal(Z_STR_P(key), "safe") && symfony_zend_pcre_defaults()
        && (http_slots.accept_functions == EG(function_table)->nNumUsed || accept_ready())) {
        selected = symfony_prefer_safe(Z_ARRVAL_P(headers));
    } else {
        return;
    }
    if (selected >= 0) {
        ZVAL_BOOL(result, selected);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(preference_read_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_preference_read, preference_read);

extern bool symfony_query_builtins(void);
extern bool symfony_query_read(const zval *raw, size_t limit, bool nullable, zval *result);
extern bool symfony_path_builtins(void);
extern void symfony_path_relative(const zval *path, const zval *target, zval *result);
extern void symfony_path_read(const HashTable *server, const zval *operation, const zval *value,
    const zval *cached, zval *result);

/* mbstring may wrap treat_data even when translation is disabled. Compare
 * the registered callback, leaving other input handlers with parse_str. */
static bool query_handler(void)
{
    if (sapi_module.treat_data == php_default_treat_data) {
        return true;
    }
#if defined(RTLD_DEFAULT) && defined(DL_FETCH_SYMBOL)
    const zend_module_entry *mbstring = zend_hash_str_find_ptr(&module_registry, ZEND_STRL("mbstring"));
    if (mbstring && !INI_BOOL("mbstring.encoding_translation") && sapi_module.treat_data) {
        void *handle = mbstring->handle ? mbstring->handle : RTLD_DEFAULT;
        return DL_FETCH_SYMBOL(handle, "mbstr_treat_data") == (void *) sapi_module.treat_data;
    }
#endif
    return false;
}

/* Do not skip HeaderUtils autoload or ignore nonstandard PHP input settings. */
static bool query_defaults(void)
{
    const zend_class_entry *utils = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\httpfoundation\\headerutils"));
    const char *filter = INI_STR("filter.default");
    const char *flags = INI_STR("filter.default_flags");
    const char *separator = INI_STR("arg_separator.input");
    return separator && !strcmp(separator, "&")
        && PG(max_input_vars) > 0 && PG(max_input_nesting_level) > 0
        && query_handler()
        && (sapi_module.input_filter == php_default_input_filter
            || (filter && !strcmp(filter, "unsafe_raw") && (!flags || !*flags)
                && zend_hash_str_exists(&module_registry, ZEND_STRL("filter"))))
        && utils && utils->type == ZEND_USER_CLASS
        && zend_string_equals_literal(utils->name, "Symfony\\Component\\HttpFoundation\\HeaderUtils")
        && symfony_query_builtins();
}

static zend_always_inline void query_normalize(zval *result, zval *source, zval *nullable)
{
    ZVAL_DEREF(source);
    ZVAL_DEREF(nullable);
    ZVAL_FALSE(result);
    if (ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        return;
    }
    const bool request = Z_TYPE_P(nullable) == IS_TRUE;
    if (request) {
        zend_object *object = http_request(source);
        const HashTable *server = object ? http_server(object) : NULL;
        if (!server) {
            return;
        }
        source = zend_hash_str_find(server, ZEND_STRL("QUERY_STRING"));
        if (source) {
            ZVAL_DEREF(source);
        }
    } else if (Z_TYPE_P(nullable) != IS_FALSE) {
        return;
    }
    if (!source || Z_TYPE_P(source) == IS_NULL || (Z_TYPE_P(source) == IS_STRING && !Z_STRLEN_P(source))) {
        if (request) {
            ZVAL_NULL(result);
        } else {
            ZVAL_EMPTY_STRING(result);
        }
        return;
    }
    if (Z_TYPE_P(source) != IS_STRING) {
        return;
    }
    if (UNEXPECTED(http_slots.query_functions != EG(function_table)->nNumUsed)) {
        if (!query_defaults()) {
            return;
        }
        http_slots.query_functions = EG(function_table)->nNumUsed;
    }
    symfony_query_read(source, (size_t) PG(max_input_vars), request, result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(query_normalize_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, source, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, nullable, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_query_normalize, query_normalize);

static bool path_layout(zend_class_entry *ce)
{
    const zend_property_info *info;
#define PATH_FIELD(slot, name, visibility, mask) \
    info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL(name)); \
    if (!info || info->ce != ce || info->hooks || !(info->flags & (visibility)) \
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) \
        || ZEND_TYPE_PURE_MASK(info->type) != (mask) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) { \
        return false; \
    } \
    http_slots.slot = info->offset
    PATH_FIELD(request_uri, "requestUri", ZEND_ACC_PROTECTED, MAY_BE_STRING | MAY_BE_NULL);
    PATH_FIELD(path_info, "pathInfo", ZEND_ACC_PROTECTED, MAY_BE_STRING | MAY_BE_NULL);
    PATH_FIELD(iis_rewrite, "isIisRewrite", ZEND_ACC_PRIVATE, MAY_BE_BOOL);
#undef PATH_FIELD
    if (!symfony_path_builtins()) {
        return false;
    }
    http_slots.path_functions = EG(function_table)->nNumUsed;
    return true;
}

static zend_always_inline void path_read(zval *result, zval *request, zval *operation, zval *value)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(operation);
    ZVAL_DEREF(value);
    zend_object *object = http_request(request);
    if (object && Z_TYPE_P(operation) == IS_STRING
        && (EXPECTED(http_slots.path_functions == EG(function_table)->nNumUsed) || path_layout(http_slots.owner))
        && Z_TYPE_P(OBJ_PROP(object, http_slots.iis_rewrite)) == IS_FALSE) {
        /* A cached path needs no server access. Reuse Zend's empty string
         * when the absolute target is the current resource. */
        if (zend_string_equals_literal(Z_STR_P(operation), "relative")) {
            zval *path = OBJ_PROP(object, http_slots.path_info);
            if (Z_TYPE_P(path) == IS_STRING && Z_TYPE_P(value) == IS_STRING
                && Z_STRLEN_P(value) && Z_STRVAL_P(value)[0] == '/') {
                if (zend_string_equals(Z_STR_P(path), Z_STR_P(value))) {
                    ZVAL_EMPTY_STRING(result);
                } else {
                    symfony_path_relative(path, value, result);
                }
                return;
            }
            ZVAL_NULL(result);
            return;
        }
        const HashTable *server = http_server(object);
        zval *cached = OBJ_PROP(object, http_slots.request_uri);
        if (server && (Z_TYPE_P(cached) == IS_NULL || Z_TYPE_P(cached) == IS_STRING)) {
            symfony_path_read(server, operation, value, cached, result);
            return;
        }
    }
    ZVAL_NULL(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(path_read_args, 0, 3, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, operation, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_path_read, path_read);

extern bool symfony_body_builtins(void);
extern void symfony_body_read(const zval *content, bool resource, zval *result);
extern void symfony_body_decode(const zval *form, const zval *content, bool payload, zval *result);

static bool body_layout(zend_class_entry *ce)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("content"));
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PROTECTED)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) || ZEND_TYPE_IS_SET(info->type)
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    http_slots.content = info->offset;
    return true;
}

static zend_always_inline zval *body_content(zend_object *object, const zval *flag)
{
    if (!object || (Z_TYPE_P(flag) != IS_TRUE && Z_TYPE_P(flag) != IS_FALSE)
        || (!http_slots.content && !body_layout(http_slots.owner)) || !request_slot(object->ce, http_slots.content)) {
        return NULL;
    }
    if (UNEXPECTED(http_slots.body_functions != EG(function_table)->nNumUsed)) {
        if (!symfony_body_builtins()) {
            return NULL;
        }
        http_slots.body_functions = EG(function_table)->nNumUsed;
    }
    zval *content = OBJ_PROP(object, http_slots.content);
    ZVAL_DEREF(content);
    return content;
}

extern bool symfony_render_builtins(void);
extern void symfony_render_fields(const HashTable *values, bool cookie, zval *result);
extern void symfony_render_request(const zval *method, const zval *uri, const HashTable *server,
    const HashTable *headers, const HashTable *cookies, const zval *body, zval *result);

static bool render_layout(zend_class_entry *ce)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("cookies"));
    if (!info || info->ce != ce || (info->flags & ZEND_ACC_STATIC)
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || (info->hooks && info->hooks[ZEND_PROPERTY_HOOK_GET])
        || (!http_slots.content && !body_layout(ce)) || (!http_slots.request_uri && !path_layout(ce))) {
        return false;
    }
    http_slots.cookies = info->offset;
    return true;
}

static zend_always_inline const HashTable *render_cookies(zval *bag)
{
    ZVAL_DEREF(bag);
    const zval *values = bag_parameters(bag);
    return values && Z_OBJCE_P(bag) == input_bag ? Z_ARRVAL_P(values) : NULL;
}

/* Only lend an ordinary InputBag. Lazy objects and property hooks need
 * the scoped PHP calls, including any initialization they trigger. */
const HashTable *symfony_zend_session_cookies(const zval *request)
{
    zend_object *object = http_request((zval *) request);
    if (!object || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex
        || (!http_slots.cookies && !render_layout(http_slots.owner))) {
        return NULL;
    }
    return render_cookies(OBJ_PROP(object, http_slots.cookies));
}

/* The order matches the field list in cookie/session.rs. Read the
 * instance on each use, retaining only verified offsets until RSHUTDOWN. */
bool symfony_zend_cookie_fields(const zval *cookie, const zval **fields)
{
    if (Z_TYPE_P(cookie) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(cookie))) {
        return false;
    }
    zend_class_entry *ce = Z_OBJCE_P(cookie);
    if (UNEXPECTED(ce != response_slots.cookie)) {
        static const char *names[] = {"name", "value", "expire", "path", "domain", "secure",
            "secureDefault", "httpOnly", "raw", "sameSite", "partitioned"};
        if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpFoundation\\Cookie")) {
            return false;
        }
        for (size_t i = 0; i < 11; ++i) {
            const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, names[i], strlen(names[i]));
            if (!info || info->ce != ce || info->hooks || (info->flags & ZEND_ACC_STATIC)
                || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
                return false;
            }
            response_slots.cookie_fields[i] = info->offset;
        }
        response_slots.cookie = ce;
    }
    for (size_t i = 0; i < 11; ++i) {
        fields[i] = OBJ_PROP(Z_OBJ_P(cookie), response_slots.cookie_fields[i]);
    }
    return true;
}

extern void symfony_render_cookie(const zval *cookie, zval *result);
extern void symfony_render_cookie_headers(const HashTable *headers, const HashTable *cookies, zval *result);

extern int symfony_response_test(int64_t status, const zend_string *operation);
extern const zval *symfony_response_reason(int64_t status, const zval *text, const HashTable *table);
extern void symfony_response_render(const zend_string *version, int64_t status, const zend_string *text,
    const HashTable *headers, const HashTable *cookies, const zend_string *content, zval *result);

/* JsonResponse inherits the same backing fields and getters. Never reuse
 * offsets for anonymous subclasses, virtual properties or a lazy proxy. */
static bool response_layout(zend_class_entry *ce)
{
    bool json = zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpFoundation\\JsonResponse");
    zend_class_entry *owner = json ? ce->parent : ce;
    if (!owner || owner->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(owner->name, "Symfony\\Component\\HttpFoundation\\Response")) {
        return false;
    }
    const zend_property_info *info = zend_hash_str_find_ptr(&owner->properties_info, ZEND_STRL("headers"));
    if (!info || info->ce != owner || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || (info->flags & ZEND_ACC_STATIC) || (info->hooks && info->hooks[ZEND_PROPERTY_HOOK_GET])
        || !negotiation_slot(owner, ZEND_STRL("statusCode"), MAY_BE_LONG, &response_slots.status)
        || !http_static_offset(owner, ZEND_STRL("statusTexts"), &response_slots.texts)
        || !negotiation_slot(owner, ZEND_STRL("statusText"), MAY_BE_STRING, &response_slots.text)
        || !negotiation_slot(owner, ZEND_STRL("version"), MAY_BE_STRING, &response_slots.version)
        || !negotiation_slot(owner, ZEND_STRL("charset"), MAY_BE_STRING | MAY_BE_NULL, &response_slots.charset)
        || !negotiation_slot(owner, ZEND_STRL("content"), MAY_BE_STRING, &response_slots.content)) {
        return false;
    }
    response_slots.headers = info->offset;
    response_slots.owner = owner;
    if (json) {
        response_slots.json = ce;
    }
    return true;
}

static zend_always_inline zend_object *http_response(zval *source)
{
    ZVAL_DEREF(source);
    if (Z_TYPE_P(source) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(source))) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(source);
    if (UNEXPECTED(object->ce != response_slots.owner && object->ce != response_slots.json)
        && !response_layout(object->ce)) {
        return NULL;
    }
    return object;
}

/* Accept inherited properties only when Zend retained the original
 * declaration. The offset alone cannot distinguish a getter override. */
static bool response_status_layout(zend_class_entry *ce)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("statusCode"));
    if (!info || !info->ce || info->ce->type != ZEND_USER_CLASS || info->hooks
        || !zend_string_equals_literal(info->ce->name, "Symfony\\Component\\HttpFoundation\\Response")
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || (info->flags & ZEND_ACC_STATIC)
        || !(info->flags & ZEND_ACC_PROTECTED) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_LONG) {
        return false;
    }
    const zend_property_info *headers = zend_hash_str_find_ptr(&info->ce->properties_info, ZEND_STRL("headers"));
    if (!headers || headers->ce != info->ce || headers->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || (headers->flags & ZEND_ACC_STATIC) || (headers->hooks && headers->hooks[ZEND_PROPERTY_HOOK_GET])) {
        return false;
    }
    response_status_info = info;
    response_headers_info = headers;
    return true;
}

/* Rust selects the predicate and header, Zend owns the live property slots.
 * Keep these discriminants in sync with MethodCheck and AcceptList. */
enum { SF_METHOD_EXACT, SF_METHOD_SAFE, SF_METHOD_IDEMPOTENT, SF_METHOD_CACHEABLE };
static zend_string *request_checks[4];
enum { SF_CHARSETS, SF_ENCODINGS, SF_CONTENT_TYPES, SF_LANGUAGES, SF_PATH };

extern const zval *symfony_request_cached(const zval *field, bool list);
extern zend_string *symfony_request_cached_path(const zval *field);
extern int symfony_request_method_check(const zval *method, uint8_t check, const zval *expected);
extern bool symfony_request_accept(const zval *request, uint8_t list, zval *result, uint8_t (*sites)[2], bool ready);

void symfony_zend_path_string(zval *result, const char *bytes, size_t len)
{
    ZVAL_STR(result, zend_string_init_existing_interned(bytes, len, false));
}

void symfony_zend_accept_append(HashTable *list, const char *bytes, size_t len)
{
    /* Reuse PHP literals. A miss creates a request string without
     * adding client-supplied values to the interned string table. */
    zval value;
    ZVAL_STR(&value, zend_string_init_existing_interned(bytes, len, false));
    zend_hash_next_index_insert_new(list, &value);
}

static ZEND_COLD void request_read_scoped(INTERNAL_FUNCTION_PARAMETERS, const char *name, size_t length,
    zval *argument, int type)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *reader = zend_hash_str_find_ptr(&scope->function_table, name, length);
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request")) {
        zend_throw_error(NULL, "RequestReadMethods requires a Symfony request.");
        return;
    }
    zend_call_known_instance_method(reader, Z_OBJ_P(ZEND_THIS), return_value, argument ? 1 : 0, argument);
    /* A hook may change a nullable field between the test and the return.
     * Report that failure on the public getter, including for parent:: calls. */
    if ((type == IS_STRING || type == IS_ARRAY) && !EG(exception) && Z_TYPE_P(return_value) != type) {
        zend_verify_return_error(execute_data->func, return_value);
    }
}

static PHP_METHOD(RequestReadMethods, getMethod);

/* The public predicate must dispatch getMethod virtually. Cache a class
 * only when both the getter and its backing property are inherited intact.
 * A miss still needs the actual receiver's server, bags and policy. */
static ZEND_COLD bool inherits_request_method(zend_class_entry *scope, zend_class_entry *child)
{
    /* Zend can copy the function entry when inheriting an internal method. */
    zend_function *get = zend_hash_str_find_ptr(&child->function_table, ZEND_STRL("getmethod"));
    if ((scope != http_slots.owner && !http_layout(scope))
        || !get || get->common.scope != scope
        || (get->type == ZEND_INTERNAL_FUNCTION ? get->internal_function.handler != zim_RequestReadMethods_getMethod
            : get->type != ZEND_USER_FUNCTION || !zend_string_equals_literal(get->common.function_name, "getMethod"))
        || !child->properties_info_table
        || !original_slot(child, scope->properties_info_table[OBJ_PROP_TO_NUM(http_slots.method)])) {
        http_slots.method_dispatcher = child;
        http_slots.method_matches = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("symfony_rust_request_method_matches"));
        return false;
    }
    http_slots.method_inheritor = child;
    return true;
}

static zend_always_inline const zval *request_intended(zend_execute_data *execute_data, bool exact)
{
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    zend_class_entry *scope = execute_data->func->common.scope;
    if (EXPECTED(object->ce == scope)) {
        /* http_read publishes a successful result into the request slot. */
        zval temporary;
        return http_read(ZEND_THIS, false, &temporary);
    }
    if (UNEXPECTED(zend_object_is_lazy(object) || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || (object->ce != http_slots.method_inheritor
            && (object->ce == http_slots.method_dispatcher || !inherits_request_method(scope, object->ce))))) {
        return NULL;
    }
    if (exact && http_slots.functions != EG(function_table)->nNumUsed) {
        if (!symfony_http_builtins()) {
            return NULL;
        }
        http_slots.functions = EG(function_table)->nNumUsed;
    }
    return symfony_request_cached(OBJ_PROP(object, http_slots.method), false);
}

/* A child that calls parent::getMethod() still owns the original slot. */
static ZEND_COLD zend_never_inline const zval *request_parent_method(zend_execute_data *execute_data)
{
    zend_object *object = request_receiver(execute_data);
    return object && object->ce != http_slots.owner && request_slot(object->ce, http_slots.method)
        ? symfony_request_cached(OBJ_PROP(object, http_slots.method), false) : NULL;
}

static PHP_METHOD(RequestReadMethods, getMethod)
{
    const zval *method = request_intended(execute_data, false);
    if (EXPECTED(method || (method = request_parent_method(execute_data)))) {
        RETURN_COPY((zval *) method);
    }
    request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, ZEND_STRL("readmethodscoped"), NULL, IS_STRING);
}

static PHP_METHOD(RequestReadMethods, getRealMethod)
{
    zend_object *object = request_receiver(execute_data);
    if (!object || !request_slot(object->ce, http_slots.server) || !http_read_object(object, ZEND_THIS, true, return_value)) {
        request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, ZEND_STRL("readrealmethodscoped"), NULL, IS_STRING);
    }
}

/* If the child overrides getMethod(), dispatch the only virtual call. */
static ZEND_COLD zend_never_inline void request_dispatch_check(INTERNAL_FUNCTION_PARAMETERS, uint8_t check,
    const char *fallback, size_t length, zval *expected)
{
    if (Z_OBJCE_P(ZEND_THIS) != http_slots.method_dispatcher || !http_slots.method_matches || (check == SF_METHOD_EXACT
        && http_slots.functions != EG(function_table)->nNumUsed && !symfony_http_builtins())) {
        request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, fallback, length, expected, _IS_BOOL);
        return;
    }
    zval args[3];
    ZVAL_COPY_VALUE(&args[0], ZEND_THIS);
    ZVAL_INTERNED_STR(&args[1], request_checks[check]);
    ZVAL_COPY_VALUE(&args[2], expected ? expected : &EG(uninitialized_zval));
    zend_call_known_function(http_slots.method_matches, NULL, NULL, return_value, 3, args, NULL);
}

static zend_always_inline void request_check_method(INTERNAL_FUNCTION_PARAMETERS, uint8_t check, const char *fallback, size_t length)
{
    zval *expected = NULL;
    if (check == SF_METHOD_EXACT) {
        if (UNEXPECTED(!ZEND_NUM_ARGS())) {
            zend_missing_arg_error(execute_data);
            return;
        }
        expected = ZEND_CALL_ARG(execute_data, 1);
        if (UNEXPECTED(Z_ISREF_P(expected))) {
            zend_unwrap_reference(expected);
        }
        if (UNEXPECTED(Z_TYPE_P(expected) != IS_STRING) && !http_coerce_string(execute_data, expected, false, 1)) {
            return;
        }
    }

    const zval *method = request_intended(execute_data, check == SF_METHOD_EXACT);
    if (EXPECTED(method)) {
        int result = symfony_request_method_check(method, check, expected);
        if (EXPECTED(result >= 0)) {
            RETURN_BOOL(result);
        }
    }
    request_dispatch_check(INTERNAL_FUNCTION_PARAM_PASSTHRU, check, fallback, length, expected);
}

#define REQUEST_CHECK(method, check, fallback) static PHP_METHOD(RequestReadMethods, method) \
    { \
        request_check_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, check, ZEND_STRL(fallback)); \
    }
REQUEST_CHECK(isMethod, SF_METHOD_EXACT, "checkmethodscoped")
REQUEST_CHECK(isMethodSafe, SF_METHOD_SAFE, "checkmethodsafescoped")
REQUEST_CHECK(isMethodIdempotent, SF_METHOD_IDEMPOTENT, "checkmethodidempotentscoped")
REQUEST_CHECK(isMethodCacheable, SF_METHOD_CACHEABLE, "checkmethodcacheablescoped")
#undef REQUEST_CHECK

static zend_always_inline symfony_read_binding *request_reader_entry(const zend_function *fn)
{
    size_t count = sizeof(request_readers) / sizeof(*request_readers);
    return &request_readers[((uintptr_t) fn >> 4) % count];
}

static zend_always_inline bool copy_request_slot(zval *result, zval *slot, bool list)
{
    if (!list) {
        zend_string *path = symfony_request_cached_path(slot);
        if (!path) {
            return false;
        }
        ZVAL_STR_COPY(result, path);
    } else {
        const zval *cached = symfony_request_cached(slot, true);
        if (!cached) {
            return false;
        }
        ZVAL_COPY(result, (zval *) cached);
    }
    return true;
}

static zend_always_inline void request_cached_read(INTERNAL_FUNCTION_PARAMETERS, uint32_t *offset,
    const char *property, size_t property_len, const char *fallback, size_t length, uint8_t kind)
{
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    zend_class_entry *scope = execute_data->func->common.scope;
    const bool list = kind != SF_PATH;
    if (UNEXPECTED(zend_object_is_lazy(object) || object->handlers != zend_get_std_object_handlers()
        || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || (scope != http_slots.owner && !http_layout(scope))
        || (!*offset && !negotiation_slot(scope, property, property_len,
            (list ? MAY_BE_ARRAY : MAY_BE_STRING) | MAY_BE_NULL, offset)))) {
        goto scoped;
    }
    if (UNEXPECTED(object->ce != scope) && (!object->ce->properties_info_table
        || !original_slot(object->ce, scope->properties_info_table[OBJ_PROP_TO_NUM(*offset)]))) {
        goto scoped;
    }
    zval *slot = OBJ_PROP(object, *offset);
    if (execute_data->func->type == ZEND_USER_FUNCTION) {
        /* Publish only the validated layout, never a request or its value. */
        symfony_read_binding *entry = request_reader_entry(execute_data->func);
        if (entry->method == execute_data->func) {
            entry->layout = object->ce;
            entry->offset = *offset;
        }
    }
    if (copy_request_slot(return_value, slot, list)) {
        return;
    }
    /* Only plain null slots may be populated without invoking PHP. Path
     * preparation and the ??= write can each dispatch to user code. */
    if (!list || object->ce != scope || Z_TYPE_P(slot) != IS_NULL || !symfony_zend_pcre_defaults()) {
        goto scoped;
    }
    zval values;
    if (kind == SF_LANGUAGES) {
        if ((http_slots.language_functions != EG(function_table)->nNumUsed && !language_ready())
            || !symfony_languages(ZEND_THIS, &values)) {
            goto scoped;
        }
    } else {
        bool ready = http_slots.accept_functions == EG(function_table)->nNumUsed || accept_ready();
        if (!symfony_request_accept(ZEND_THIS, kind, &values, &http_slots.accept_sites, ready)) {
            goto scoped;
        }
    }
    ZVAL_COPY_VALUE(slot, &values);
    RETURN_COPY(slot);

scoped:
    request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, fallback, length, NULL, list ? IS_ARRAY : IS_STRING);
}

#define REQUEST_GETTER(method, offset, property, reader, kind) \
    static PHP_METHOD(RequestReadMethods, method) \
    { \
        request_cached_read(INTERNAL_FUNCTION_PARAM_PASSTHRU, &http_slots.offset, \
            ZEND_STRL(property), ZEND_STRL(reader), kind); \
    }

REQUEST_GETTER(getPathInfo, path_info, "pathInfo", "readpathinfoscoped", SF_PATH)
REQUEST_GETTER(getBasePath, base_path, "basePath", "readbasepathscoped", SF_PATH)
REQUEST_GETTER(getRequestUri, request_uri, "requestUri", "readrequesturiscoped", SF_PATH)
REQUEST_GETTER(getLanguages, languages, "languages", "readlanguagesscoped", SF_LANGUAGES)
REQUEST_GETTER(getCharsets, charsets, "charsets", "readcharsetsscoped", SF_CHARSETS)
REQUEST_GETTER(getEncodings, encodings, "encodings", "readencodingsscoped", SF_ENCODINGS)
REQUEST_GETTER(getAcceptableContentTypes, accepted, "acceptableContentTypes", "readacceptablecontenttypesscoped", SF_CONTENT_TYPES)
#undef REQUEST_GETTER

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(request_string_args, 0, 0, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(request_array_args, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(request_bool_args, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(request_check_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, method, IS_STRING, 0)
ZEND_END_ARG_INFO()

extern const zval *symfony_request_cached_preference(const zval *field);
static zend_string *request_clients_key;

static ZEND_COLD bool safe_content_layout(zend_class_entry *ce)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("isSafeContentPreferred"));
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PRIVATE)
        || (info->flags & ZEND_ACC_STATIC) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_BOOL) {
        return false;
    }
    http_slots.safe_content = info->offset;
    return true;
}

static PHP_METHOD(RequestDataMethods, preferSafeContent)
{
    zend_object *object = request_receiver(execute_data);
    if (EXPECTED(object && (http_slots.safe_content || safe_content_layout(http_slots.owner)))) {
        const zval *cached = symfony_request_cached_preference(OBJ_PROP(object, http_slots.safe_content));
        if (cached) {
            RETURN_BOOL(Z_TYPE_P(cached) == IS_TRUE);
        }
    }
    request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, ZEND_STRL("readsafecontentscoped"), NULL, _IS_BOOL);
}

static PHP_METHOD(RequestDataMethods, getClientIps)
{
    zval key;
    ZVAL_STR(&key, request_clients_key);
    if (UNEXPECTED(!try_network_read(return_value, ZEND_THIS, &key))) {
        request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, ZEND_STRL("readclientipsscoped"), NULL, IS_ARRAY);
    }
}

ZEND_BEGIN_ARG_INFO_EX(request_content_args, 0, 0, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, asResource, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

static PHP_METHOD(RequestDataMethods, getContent)
{
    zval default_flag;
    ZVAL_FALSE(&default_flag);
    zval *flag = ZEND_NUM_ARGS() ? ZEND_CALL_ARG(execute_data, 1) : &default_flag;
    if (UNEXPECTED(Z_ISREF_P(flag))) {
        zend_unwrap_reference(flag);
    }
    if (UNEXPECTED(Z_TYPE_P(flag) != IS_FALSE && Z_TYPE_P(flag) != IS_TRUE)
        && !symfony_zend_coerce_scalar(execute_data, flag, MAY_BE_BOOL, "bool", 1)) {
        return;
    }
    /* The PHP fallback owns all stream operations on a miss. Never
     * repeat a handled stream read, even when it produced an exception. */
    zval *content = body_content(request_receiver(execute_data), flag);
    if (content) {
        symfony_body_read(content, Z_TYPE_P(flag) == IS_TRUE, return_value);
        if (UNEXPECTED(EG(exception))) {
            return;
        }
        if (Z_TYPE_P(return_value) == IS_TRUE) {
            /* PHP owns the replaceable input wrapper and typed assignment. */
            request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, ZEND_STRL("readinputcontent"), NULL, IS_MIXED);
            return;
        }
        if (Z_TYPE_P(return_value) != IS_NULL) {
            return;
        }
    }
    request_read_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, ZEND_STRL("readcontentscoped"), flag, IS_MIXED);
}

static void register_request_data_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("getClientIps", zim_RequestDataMethods_getClientIps, request_array_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns the client IP addresses.\n     *\n     * In the returned array the most trusted IP address is first, and the\n     * least trusted one last. The \"real\" client IP address is the last one,\n     * but this is also the least trusted one. Trusted proxies are stripped.\n     *\n     * Use this method carefully; you should use getClientIp() instead.\n     *\n     * @see getClientIp()\n     */")
        ZEND_RAW_FENTRY("getContent", zim_RequestDataMethods_getContent, request_content_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns the request body content.\n     *\n     * @param bool $asResource If true, a resource will be returned\n     *\n     * @return string|resource\n     *\n     * @psalm-return ($asResource is true ? resource : string)\n     */")
        ZEND_RAW_FENTRY("preferSafeContent", zim_RequestDataMethods_preferSafeContent, request_bool_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Checks whether the client browser prefers safe content or not according to RFC8674.\n     *\n     * @see https://tools.ietf.org/html/rfc8674\n     */")
        ZEND_FE_END
    };
    request_clients_key = zend_string_init_interned(ZEND_STRL("clients"), true);
    register_native_trait(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\RequestDataMethods"), entries);
}

static const zend_function_entry *request_read_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("getMethod", zim_RequestReadMethods_getMethod, request_string_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets the request \"intended\" method.\n     *\n     * If the X-HTTP-Method-Override header is set, and if the method is a POST,\n     * then it is used to determine the \"real\" intended HTTP method.\n     *\n     * The _method request parameter can also be used to determine the HTTP method,\n     * but only if enableHttpMethodParameterOverride() has been called.\n     *\n     * The method is always an uppercased string.\n     *\n     * @see getRealMethod()\n     */")
        ZEND_RAW_FENTRY("getRealMethod", zim_RequestReadMethods_getRealMethod, request_string_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets the \"real\" request method.\n     *\n     * @see getMethod()\n     */")
        ZEND_RAW_FENTRY("isMethod", zim_RequestReadMethods_isMethod, request_check_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Checks if the request method is of specified type.\n     *\n     * @param string $method Uppercase request method (GET, POST etc)\n     */")
        ZEND_RAW_FENTRY("isMethodSafe", zim_RequestReadMethods_isMethodSafe, request_bool_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Checks whether or not the method is safe.\n     *\n     * @see https://tools.ietf.org/html/rfc7231#section-4.2.1\n     */")
        ZEND_RAW_FENTRY("isMethodIdempotent", zim_RequestReadMethods_isMethodIdempotent, request_bool_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Checks whether or not the method is idempotent.\n     */")
        ZEND_RAW_FENTRY("isMethodCacheable", zim_RequestReadMethods_isMethodCacheable, request_bool_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Checks whether the method is cacheable or not.\n     *\n     * @see https://tools.ietf.org/html/rfc7231#section-4.2.3\n     */")
        ZEND_RAW_FENTRY("getPathInfo", zim_RequestReadMethods_getPathInfo, request_string_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns the path being requested relative to the executed script.\n     *\n     * The path info always starts with a /.\n     *\n     * Suppose this request is instantiated from /mysite on localhost:\n     *\n     *  * http://localhost/mysite              returns '/'\n     *  * http://localhost/mysite/about        returns '/about'\n     *  * http://localhost/mysite/enco%20ded   returns '/enco%20ded'\n     *  * http://localhost/mysite/about?var=1  returns '/about'\n     *\n     * @return string The raw path (i.e. not urldecoded)\n     */")
        ZEND_RAW_FENTRY("getBasePath", zim_RequestReadMethods_getBasePath, request_string_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns the root path from which this request is executed.\n     *\n     * Suppose that an index.php file instantiates this request object:\n     *\n     *  * http://localhost/index.php         returns an empty string\n     *  * http://localhost/index.php/page    returns an empty string\n     *  * http://localhost/web/index.php     returns '/web'\n     *  * http://localhost/we%20b/index.php  returns '/we%20b'\n     *\n     * @return string The raw path (i.e. not urldecoded)\n     */")
        ZEND_RAW_FENTRY("getRequestUri", zim_RequestReadMethods_getRequestUri, request_string_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns the requested URI (path and query string).\n     *\n     * @return string The raw URI (i.e. not URI decoded)\n     */")
        ZEND_RAW_FENTRY("getLanguages", zim_RequestReadMethods_getLanguages, request_array_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets a list of languages acceptable by the client browser ordered in the user browser preferences.\n     *\n     * @return string[]\n     */")
        ZEND_RAW_FENTRY("getCharsets", zim_RequestReadMethods_getCharsets, request_array_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets a list of charsets acceptable by the client browser in preferable order.\n     *\n     * @return string[]\n     */")
        ZEND_RAW_FENTRY("getEncodings", zim_RequestReadMethods_getEncodings, request_array_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets a list of encodings acceptable by the client browser in preferable order.\n     *\n     * @return string[]\n     */")
        ZEND_RAW_FENTRY("getAcceptableContentTypes", zim_RequestReadMethods_getAcceptableContentTypes, request_array_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets a list of content types acceptable by the client browser in preferable order.\n     *\n     * @return string[]\n     */")
        ZEND_FE_END
    };
    return entries;
}

static void register_request_read_methods(void)
{
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\RequestReadMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = request_read_methods(),
    };
    zend_register_internal_class_ex(&trait, NULL);
}

/* A preloaded PHP method already owns the receiver and its arguments.
 * Dispatch only names in the same table used to register native methods.
 * Collisions require another lookup. A closure copy is never retained. */
static ZEND_COLD zif_handler request_reader_bind(symfony_read_binding *entry, zend_execute_data *frame, int type)
{
    const zend_function *method = frame->func;
    zend_class_entry *scope = method->common.scope;
    if (method->type != ZEND_USER_FUNCTION || !scope || !method->common.function_name
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Request")
        || !instanceof_function(Z_OBJCE(frame->This), scope)) {
        return NULL;
    }
    for (const zend_function_entry *p = request_read_methods(); p->fname; ++p) {
        if (zend_string_equals_cstr(method->common.function_name, p->fname, strlen(p->fname))) {
            int returns = p->arg_info == request_string_args ? IS_STRING : (p->arg_info == request_array_args ? IS_ARRAY : _IS_BOOL);
            if (returns != type) {
                return NULL;
            }
            if (!(method->common.fn_flags & (ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE))) {
                *entry = (symfony_read_binding) { .method = method, .handler = p->handler, .type = type };
            }
            return p->handler;
        }
    }
    return NULL;
}

static zend_always_inline void request_reader(zval *result, zend_execute_data *frame, int type)
{
    if (UNEXPECTED(!frame || !frame->func || Z_TYPE(frame->This) != IS_OBJECT)) {
        zend_throw_error(NULL, "Expected a request reader.");
        return;
    }
    symfony_read_binding *entry = request_reader_entry(frame->func);
    zif_handler handler;
    if (EXPECTED(entry->method == frame->func && entry->type == type)) {
        zend_object *object = Z_OBJ(frame->This);
        if (type != _IS_BOOL && object->ce == entry->layout && !zend_object_is_lazy(object)
            && object->handlers == zend_get_std_object_handlers() && !ZEND_OBSERVER_ENABLED && !zend_execute_internal
            && copy_request_slot(result, OBJ_PROP(object, entry->offset), type == IS_ARRAY)) {
            return;
        }
        handler = entry->handler;
    } else {
        handler = request_reader_bind(entry, frame, type);
    }
    if (EXPECTED(handler)) {
        handler(frame, result);
    } else {
        zend_throw_error(NULL, "Expected a request reader.");
    }
}

#define REQUEST_READ_ADAPTER(name, handler, type) \
    static PHP_FUNCTION(name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        request_reader(return_value, execute_data->prev_execute_data, type); \
    } \
    static ZEND_FRAMELESS_FUNCTION(name, 0) { request_reader(return_value, EG(current_execute_data), type); } \
    static const zend_frameless_function_info handler##_direct[] = { \
        {(void *) ZEND_FRAMELESS_FUNCTION_NAME(name, 0), 0}, {0} \
    }

REQUEST_READ_ADAPTER(symfony_rust_request_string, request_string, IS_STRING);
REQUEST_READ_ADAPTER(symfony_rust_request_list, request_list, IS_ARRAY);
REQUEST_READ_ADAPTER(symfony_rust_request_predicate, request_predicate, _IS_BOOL);
#undef REQUEST_READ_ADAPTER

static zend_always_inline const zval *response_status(zval *source)
{
    ZVAL_DEREF(source);
    if (UNEXPECTED(Z_TYPE_P(source) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(source)))) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(source);
    zend_class_entry *ce = object->ce;
    if (ce != status_class) {
        if (ce->type != ZEND_USER_CLASS || !ce->properties_info_table
            || (!response_status_info && !response_status_layout(ce))
            || !original_slot(ce, response_status_info)) {
            return NULL;
        }
        status_class = ce;
    }
    const zval *code = OBJ_PROP(object, response_status_info->offset);
    ZVAL_DEREF(code);
    return Z_TYPE_P(code) == IS_LONG ? code : NULL;
}

extern const zval *symfony_zend_service_entry(const HashTable *table, const zval *id);

extern bool symfony_container_layout(zend_class_entry *ce, symfony_container_fields *slots);

static ZEND_COLD bool container_layout(zend_class_entry *ce)
{
    return symfony_container_layout(ce, &container_slots);
}

extern PHP_METHOD(ContainerAvailability, get);
extern PHP_METHOD(ContainerAvailability, has);
extern PHP_METHOD(ContainerAvailability, initialized);
extern void symfony_container_available(zval *result, zend_execute_data *frame);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(container_available_args, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_container_available)
{
    ZEND_PARSE_PARAMETERS_NONE();
    symfony_container_available(return_value, execute_data->prev_execute_data);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_container_available, 0)
{
    symfony_container_available(return_value, EG(current_execute_data));
}

static const zend_frameless_function_info container_available_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_container_available, 0), 0}, {0}
};

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(container_check_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_STRING, 0)
ZEND_END_ARG_INFO()

const zval *symfony_zend_service_maker(zend_class_entry *scope, uint32_t offset)
{
    const zval *members = CE_STATIC_MEMBERS(scope);
    return members ? &members[offset] : NULL;
}

extern void symfony_container_service(zval *result, zend_execute_data *frame);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(container_service_args, 0, 0, MAY_BE_OBJECT | MAY_BE_STRING | MAY_BE_NULL)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_container_service)
{
    ZEND_PARSE_PARAMETERS_NONE();
    symfony_container_service(return_value, execute_data->prev_execute_data);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_container_service, 0)
{
    symfony_container_service(return_value, EG(current_execute_data));
}

static const zend_frameless_function_info container_service_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_container_service, 0), 0}, {0}
};

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(container_get_args, 0, 1, IS_OBJECT, 1)
    ZEND_ARG_TYPE_INFO(0, id, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, invalidBehavior, IS_LONG, 0, "self::EXCEPTION_ON_INVALID_REFERENCE")
ZEND_END_ARG_INFO()

extern int32_t symfony_service_reset(bool dedicated, bool custom_proxy, bool initialized,
    bool shutdown, bool accepts_shutdown);

/* Resolve contracts without autoloading. A reset callback can declare
 * another interface or alias. Never cache an instance or its lazy state. */
static ZEND_COLD void container_reset_contracts(void)
{
    HashTable *classes = EG(class_table);
    reset_contracts.classes = zend_hash_num_elements(classes);
    reset_contracts.lazy = zend_hash_str_find_ptr(classes, ZEND_STRL("symfony\\component\\varexporter\\lazyobjectinterface"));
    reset_contracts.proxy = zend_hash_str_find_ptr(classes, ZEND_STRL("proxymanager\\proxy\\lazyloadinginterface"));
    reset_contracts.shutdown = zend_hash_str_find_ptr(classes, ZEND_STRL("symfony\\contracts\\service\\shutdowninterface"));
    reset_contracts.container = zend_hash_str_find_ptr(classes, ZEND_STRL("symfony\\component\\dependencyinjection\\container"));
}

static zend_always_inline bool container_contract(zend_class_entry *ce, zend_class_entry *contract)
{
    return contract && instanceof_function(ce, contract);
}

static zend_always_inline void container_reset(zval *result, zval *service, zval *shutdown, zval *resetter)
{
    ZVAL_DEREF(service);
    ZVAL_DEREF(shutdown);
    ZVAL_DEREF(resetter);
    if (UNEXPECTED(Z_TYPE_P(service) != IS_OBJECT || (Z_TYPE_P(shutdown) != IS_FALSE && Z_TYPE_P(shutdown) != IS_TRUE))) {
        ZVAL_NULL(result);
        return;
    }
    zend_object *object = Z_OBJ_P(service);
    zend_class_entry *ce = object->ce;
    if (UNEXPECTED(reset_contracts.classes != zend_hash_num_elements(EG(class_table)))) {
        container_reset_contracts();
    }
    bool dedicated = Z_TYPE_P(resetter) == IS_OBJECT && Z_OBJ_P(resetter) == object;
    bool custom = container_contract(ce, reset_contracts.lazy) || container_contract(ce, reset_contracts.proxy);
    bool accepts = container_contract(ce, reset_contracts.shutdown) || container_contract(ce, reset_contracts.container);
    int32_t action = symfony_service_reset(dedicated, custom, zend_lazy_object_initialized(object),
        Z_TYPE_P(shutdown) == IS_TRUE, accepts);
    if (UNEXPECTED(action == -2)) {
        ZVAL_NULL(result);
    } else {
        ZVAL_LONG(result, action);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(container_reset_args, 0, 3, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, service, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, shutdown, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, resetter, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_container_reset, container_reset);

void symfony_zend_reset_method(HashTable *methods, zend_string *name, bool strip, bool optional,
    zend_string *mode)
{
    zend_array *tuple = zend_new_array(3);
    zend_hash_real_init_packed(tuple);
    zval flag;
    ZVAL_BOOL(&flag, optional);
    ZEND_HASH_FILL_PACKED(tuple) {
        if (strip) {
            ZEND_HASH_FILL_SET_STR(zend_string_init_fast(ZSTR_VAL(name) + 1, ZSTR_LEN(name) - 1));
        } else {
            ZEND_HASH_FILL_SET_STR_COPY(name);
        }
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET(&flag);
        ZEND_HASH_FILL_NEXT();
        if (mode) {
            ZEND_HASH_FILL_SET_STR_COPY(mode);
        } else {
            ZEND_HASH_FILL_SET_NULL();
        }
        ZEND_HASH_FILL_NEXT();
    } ZEND_HASH_FILL_END();

    zval method;
    ZVAL_ARR(&method, tuple);
    zend_hash_next_index_insert_new(methods, &method);
}

extern void symfony_reset_methods(zval *out, const HashTable *tags, bool substring);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reset_methods_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, tags, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, substring, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void reset_methods(zval *out, zval *tags, zval *substring)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(tags) != IS_ARRAY || (Z_TYPE_P(substring) != IS_TRUE && Z_TYPE_P(substring) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    symfony_reset_methods(out, Z_ARRVAL_P(tags), Z_TYPE_P(substring) == IS_TRUE);
}
BAG_READER_2(symfony_rust_reset_methods, reset_methods);

extern bool symfony_tagged_reset(zval *result, const zval *methods, bool shutdown);

static zend_always_inline void tagged_reset(zval *result, zval *service, zval *methods, zval *shutdown)
{
    ZVAL_DEREF(service);
    ZVAL_DEREF(methods);
    ZVAL_DEREF(shutdown);
    if (UNEXPECTED(Z_TYPE_P(service) != IS_OBJECT || Z_TYPE_P(methods) != IS_ARRAY
        || (Z_TYPE_P(shutdown) != IS_TRUE && Z_TYPE_P(shutdown) != IS_FALSE))) {
        ZVAL_NULL(result);
        return;
    }
    ZVAL_NULL(result);
    zend_object *object = Z_OBJ_P(service);
    if (UNEXPECTED(reset_contracts.classes != zend_hash_num_elements(EG(class_table)))) {
        container_reset_contracts();
    }
    if (UNEXPECTED(container_contract(object->ce, reset_contracts.lazy)
        || container_contract(object->ce, reset_contracts.proxy))) {
        ZVAL_NULL(result);
    } else if (!zend_lazy_object_initialized(object)) {
        ZVAL_EMPTY_ARRAY(result);
    } else if (!symfony_tagged_reset(result, methods, Z_TYPE_P(shutdown) == IS_TRUE)) {
        ZVAL_FALSE(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(tagged_reset_args, 0, 3, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, service, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, methods, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, shutdown, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_tagged_reset, tagged_reset);

enum { EXPORT_DEFINITION, EXPORT_REFERENCE, EXPORT_ALIAS, EXPORT_ARGUMENT };

extern bool symfony_export_builtins(bool argument);
extern bool symfony_export_fields(zval *result, const HashTable *properties, uint8_t kind);

int symfony_zend_export_false(const zval *value)
{
    if (UNEXPECTED((Z_TYPE_P(value) == IS_OBJECT && Z_OBJ_HT_P(value)->cast_object != zend_get_std_object_handlers()->cast_object)
        || (Z_TYPE_P(value) == IS_DOUBLE && zend_isnan(Z_DVAL_P(value))))) {
        return -1;
    }
    return !zend_is_true(value);
}

void symfony_zend_export_insert(HashTable *output, const unsigned char *name, size_t length, const zval *value)
{
    zval copy;
    ZVAL_COPY(&copy, value);
    zend_symtable_str_update(output, (const char *) name, length, &copy);
}

/* Let PHP bind strrpos and substr at the original call sites. Alias and
 * argument filters can skip every field, in which case neither is bound. */
static zend_never_inline bool export_warm(zval *result, const HashTable *properties, uint8_t kind)
{
    zend_string *key;
    zval *value;
    ZEND_HASH_FOREACH_STR_KEY_VAL(properties, key, value) {
        ZVAL_DEREF(value);
        if (kind == EXPORT_ALIAS) {
            if (Z_TYPE_P(value) == IS_FALSE || Z_TYPE_P(value) == IS_NULL
                || (Z_TYPE_P(value) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(value)))) {
                continue;
            }
            int omit = symfony_zend_export_false(value);
            if (omit < 0) {
                return false;
            }
            if (omit) {
                continue;
            }
        } else if (kind == EXPORT_ARGUMENT && Z_TYPE_P(value) == IS_NULL) {
            continue;
        }
        return key && ZSTR_LEN(key) && !ZSTR_VAL(key)[0] && symfony_export_builtins(kind == EXPORT_ARGUMENT);
    } ZEND_HASH_FOREACH_END();
    ZVAL_EMPTY_ARRAY(result);
    return false;
}

static zend_always_inline void export_properties(zval *result, zval *properties, uint8_t kind)
{
    ZVAL_NULL(result);
    if (Z_TYPE_P(properties) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex) {
        return;
    }
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (frame && frame->func && frame->func->common.scope) {
        /* Each class importing ArgumentTrait gets its own binding. Cache only
         * function identities for this request, never an object or a value. */
        size_t index = kind;
        if (kind == EXPORT_ARGUMENT) {
            while (export_readers[index] && export_readers[index] != frame->func) {
                if (++index == sizeof(export_readers) / sizeof(export_readers[0])) {
                    return;
                }
            }
        }
        if (UNEXPECTED(export_readers[index] != frame->func)) {
            if (export_warm(result, Z_ARRVAL_P(properties), kind)) {
                export_readers[index] = frame->func;
            }
            return;
        }
    }
    if (symfony_export_fields(result, Z_ARRVAL_P(properties), kind) && Z_TYPE_P(result) == IS_NULL) {
        ZVAL_EMPTY_ARRAY(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(export_properties_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, properties, IS_MIXED, 0)
ZEND_END_ARG_INFO()

#define EXPORT_READER(name, kind) \
    static zend_always_inline void name##_export(zval *result, zval *properties) \
    { \
        export_properties(result, properties, kind); \
    } \
    SINGLE_READER(symfony_rust_##name##_export, name##_export)

EXPORT_READER(definition, EXPORT_DEFINITION);
EXPORT_READER(reference, EXPORT_REFERENCE);
EXPORT_READER(alias, EXPORT_ALIAS);
EXPORT_READER(argument, EXPORT_ARGUMENT);
#undef EXPORT_READER

extern int symfony_inherit_fields(HashTable *output, const HashTable *child, const zval *packed, const Bucket *mixed, bool properties);
extern bool symfony_inherit_builtins(int bound, int needed);

bool symfony_zend_inherit_append(HashTable *output, const zval *value)
{
    zval copy;
    ZVAL_COPY(&copy, value);
    if (!zend_hash_next_index_insert(output, &copy)) {
        zval_ptr_dtor(&copy);
        return false;
    }
    return true;
}

bool symfony_zend_inherit_write(HashTable *output, const zend_string *key, zend_ulong index, bool replace, const zval *value)
{
    zval *old = key ? zend_hash_find(output, (zend_string *) key) : zend_hash_index_find(output, index);
    if ((!old && replace) || (old && Z_ISREF_P(old))) {
        return false;
    }
    zval copy;
    ZVAL_COPY(&copy, value);
    if (key) {
        zend_hash_update(output, (zend_string *) key, &copy);
    } else {
        zend_hash_index_update(output, index, &copy);
    }
    return true;
}

static zend_never_inline bool inherit_layout(zend_class_entry *target, zend_class_entry *child)
{
    if (child->parent != target
        || !zend_string_equals_literal(target->name, "Symfony\\Component\\DependencyInjection\\Definition")
        || !zend_string_equals_literal(child->name, "Symfony\\Component\\DependencyInjection\\ChildDefinition")) {
        return false;
    }
    zend_property_info *fields[] = {
        zend_hash_str_find_ptr(&target->properties_info, ZEND_STRL("arguments")),
        zend_hash_str_find_ptr(&target->properties_info, ZEND_STRL("properties")),
    };
    for (int i = 0; i < 2; ++i) {
        const zend_property_info *info = fields[i];
        if (!info || info->ce != target || info->hooks || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
            || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY) {
            return false;
        }
    }
    inheritance_layout.target = target;
    inheritance_layout.child = child;
    inheritance_layout.offsets[0] = fields[0]->offset;
    inheritance_layout.offsets[1] = fields[1]->offset;
    return true;
}

static zend_never_inline bool inherit_bind(int needed)
{
    if (!symfony_inherit_builtins(inheritance_layout.bound, needed)) {
        return false;
    }
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (frame && frame->func && frame->func->common.scope
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\Compiler\\ResolveChildDefinitionsPass")
        && zend_string_equals_literal(frame->func->common.function_name, "doResolveDefinition")) {
        /* Bind at the original PHP sites on first use. A numeric child must
         * not pre-bind the two string functions for a future named child. */
        inheritance_layout.bound = needed;
        return false;
    }
    return true;
}

static zend_always_inline void definition_inherit(zval *result, zval *definition, zval *source)
{
    ZVAL_FALSE(result);
    if (Z_TYPE_P(definition) != IS_OBJECT || Z_TYPE_P(source) != IS_OBJECT
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *target = Z_OBJ_P(definition);
    zend_object *child = Z_OBJ_P(source);
    if (UNEXPECTED(zend_object_is_lazy(target) || zend_object_is_lazy(child))) {
        return;
    }
    if (UNEXPECTED(inheritance_layout.target != target->ce || inheritance_layout.child != child->ce)
        && !inherit_layout(target->ce, child->ce)) {
        return;
    }

    /* Publish both arrays together. When a custom parent has transferred
     * its last copy, PHP must run destructors at the original write sites. */
    HashTable *copies[2] = {NULL, NULL};
    for (int i = 0; i < 2; ++i) {
        zval *input = OBJ_PROP(child, inheritance_layout.offsets[i]);
        zval *base = OBJ_PROP(target, inheritance_layout.offsets[i]);
        if (Z_TYPE_P(input) != IS_ARRAY || Z_TYPE_P(base) != IS_ARRAY) {
            goto fallback;
        }
        if (!zend_hash_num_elements(Z_ARRVAL_P(input))) {
            continue;
        }
        if (Z_REFCOUNTED_P(base) && Z_REFCOUNT_P(base) == 1) {
            goto fallback;
        }
        copies[i] = zend_array_dup(Z_ARRVAL_P(base));
        const HashTable *fields = Z_ARRVAL_P(input);
        bool packed = HT_IS_PACKED(fields);
        int needed = symfony_inherit_fields(copies[i], fields,
            packed ? fields->arPacked : NULL, packed ? NULL : fields->arData, i != 0);
        if (needed < 0 || (needed > inheritance_layout.bound && !inherit_bind(needed))) {
            goto fallback;
        }
    }
    for (int i = 0; i < 2; ++i) {
        if (copies[i]) {
            zval *field = OBJ_PROP(target, inheritance_layout.offsets[i]);
            zval_ptr_dtor(field);
            ZVAL_ARR(field, copies[i]);
        }
    }
    ZVAL_TRUE(result);
    return;

fallback:
    for (int i = 0; i < 2; ++i) {
        if (copies[i]) {
            zend_array_release(copies[i]);
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(definition_inherit_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, child, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_definition_inherit, definition_inherit);

extern bool symfony_rule_functions(uint8_t operation);
extern bool symfony_select_rules(zval *out, const HashTable *rules, const HashTable *candidates,
    const HashTable *types, const void *ce);

uint32_t symfony_zend_rule_position(const HashTable *rules, zend_string *name)
{
    const zval *rule = zend_hash_find(rules, name);
    if (!rule) {
        return UINT32_MAX;
    }
    /* A string key can only reside in a mixed table. val is the first field. */
    return (uint32_t) ((const Bucket *) rule - rules->arData);
}

const zend_string *symfony_zend_rule_type(const void **cursor, uint32_t *index)
{
    const zend_class_entry *ce = *cursor;
    if (*index < ce->num_interfaces) {
        return ce->interfaces[(*index)++]->name;
    }
    if (!ce->parent) {
        return NULL;
    }
    *cursor = ce->parent;
    /* class_implements already included interfaces inherited from the parent. */
    *index = UINT32_MAX;
    return ce->parent->name;
}

bool symfony_zend_rule_result(zval *out, const HashTable *rules, const uint32_t *order, size_t length, bool wrap)
{
    if (!length) {
        ZVAL_EMPTY_ARRAY(out);
        return true;
    }
    if (HT_IS_PACKED(rules)) {
        return false;
    }
    array_init_size(out, length);
    for (size_t i = 0; i < length; ++i) {
        uint32_t index = wrap ? i : order[i];
        if (UNEXPECTED(index >= rules->nNumUsed)) {
            goto fallback;
        }
        const Bucket *slot = &rules->arData[index];
        if (UNEXPECTED(Z_TYPE(slot->val) != IS_OBJECT || !slot->key)) {
            goto fallback;
        }
        zval value;
        ZVAL_COPY(&value, &slot->val);
        if (wrap) {
            zval row;
            array_init_size(&row, 1);
            zend_hash_next_index_insert_new(Z_ARRVAL(row), &value);
            zend_hash_add_new(Z_ARRVAL_P(out), slot->key, &row);
        } else {
            zend_hash_add_new(Z_ARRVAL_P(out), slot->key, &value);
        }
    }
    return true;
fallback:
    zval_ptr_dtor(out);
    ZVAL_NULL(out);
    return false;
}

enum autoconfigure_operation { RULE_SELECT, RULE_WRAP, RULE_TAGS };
enum rule_site { RULE_SHARED = 1, RULE_INTERFACES = 2, RULE_PARENTS = 4 };
static ZEND_COLD bool rule_sites_ready(zend_execute_data *frame, enum autoconfigure_operation operation, uint8_t sites)
{
    if (!symfony_rule_functions(operation)) {
        return false;
    }
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (!frame || !frame->func || !frame->func->common.scope || !frame->func->common.function_name
        || !zend_string_equals_literal(frame->func->common.scope->name,
            "Symfony\\Component\\DependencyInjection\\Compiler\\ResolveInstanceofConditionalsPass")) {
        return true;
    }
    zend_string *method = frame->func->common.function_name;
    if ((operation == RULE_WRAP && zend_string_equals_literal(method, "mergeConditionals"))
        || (operation == RULE_SELECT && zend_string_equals_literal(method, "filterAutoconfigured"))
        || (operation == RULE_TAGS && zend_string_equals_literal(method, "processDefinition"))) {
        /* The two strtolower() call sites can bind at different times. */
        rule_bound[operation] |= sites;
        return false;
    }
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(autoconfigure_args, 0, 4, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, class, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, rules, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, candidates, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, types, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_autoconfigure)
{
    zval *class_name, *rules, *candidates, *types;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(class_name)
        Z_PARAM_ZVAL(rules)
        Z_PARAM_ZVAL(candidates)
        Z_PARAM_ZVAL(types)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_NULL(return_value);
    if (Z_TYPE_P(class_name) != IS_STRING || Z_TYPE_P(rules) != IS_ARRAY
        || Z_TYPE_P(candidates) != IS_ARRAY || Z_TYPE_P(types) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(class_name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED)) {
        return;
    }
    uint8_t sites = RULE_SHARED | (ce->num_interfaces ? RULE_INTERFACES : 0) | (ce->parent ? RULE_PARENTS : 0);
    if ((rule_bound[RULE_SELECT] & sites) != sites && !rule_sites_ready(execute_data, RULE_SELECT, sites)) {
        return;
    }
    symfony_select_rules(return_value, Z_ARRVAL_P(rules), Z_ARRVAL_P(candidates), Z_ARRVAL_P(types), ce);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(autoconfigure_wrap_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, rules, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void rule_lists(zval *out, zval *rules)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(rules) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || (!rule_bound[RULE_WRAP] && !rule_sites_ready(EG(current_execute_data), RULE_WRAP, RULE_SHARED))) {
        return;
    }
    symfony_zend_rule_result(out, Z_ARRVAL_P(rules), NULL, Z_ARRVAL_P(rules)->nNumOfElements, true);
}
SINGLE_READER(symfony_rust_rule_lists, rule_lists);


extern bool symfony_sort_rule_tags(zval *out, const HashTable *tags);

uint32_t symfony_zend_rule_depth(zend_string *name)
{
    zend_class_entry *ce = zend_lookup_class_ex(name, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED)) {
        return UINT32_MAX;
    }
    uint32_t depth = ce->num_interfaces;
    while ((ce = ce->parent)) {
        ++depth;
    }
    return depth;
}

void symfony_zend_ordered_rule_tags(zval *out, const HashTable *tags, const uint64_t *ranks, size_t length)
{
    array_init_size(out, length);
    for (size_t i = 0; i < length; ++i) {
        zval row;
        ZVAL_COPY(&row, &tags->arPacked[(uint32_t) ranks[i]]);
        zend_hash_next_index_insert_new(Z_ARRVAL_P(out), &row);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(autoconfigure_tags_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, tags, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void rule_tags(zval *out, zval *tags)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(tags) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || (!rule_bound[RULE_TAGS] && !rule_sites_ready(EG(current_execute_data), RULE_TAGS, RULE_SHARED))) {
        return;
    }
    symfony_sort_rule_tags(out, Z_ARRVAL_P(tags));
}
SINGLE_READER(symfony_rust_rule_tags, rule_tags);

extern bool symfony_autowire_builtins(uint8_t kind);
extern bool symfony_autowire_name(zval *out, const zend_string *input, bool target);
extern bool symfony_autowire_alias(const zend_string *input, size_t *type_length, size_t *name_length);

enum autowire_operation { WIRE_TYPE, WIRE_TARGET, WIRE_ALIAS, WIRE_SUBSCRIBER_TYPE, WIRE_SUBSCRIBER_NAME };

static ZEND_COLD bool bind_autowire_functions(enum autowire_operation operation)
{
    if (!symfony_autowire_builtins(operation)) {
        return false;
    }
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (!frame || !frame->func || !frame->func->common.scope || !frame->func->common.function_name) {
        return true;
    }
    zend_string *scope = frame->func->common.scope->name, *method = frame->func->common.function_name;
    bool site;
    if (operation == WIRE_SUBSCRIBER_TYPE || operation == WIRE_SUBSCRIBER_NAME) {
        site = zend_string_equals_literal(scope, "Symfony\\Component\\DependencyInjection\\Compiler\\RegisterServiceSubscribersPass")
            && zend_string_equals_literal(method, "processValue");
    } else if (operation == WIRE_TARGET) {
        site = zend_string_equals_literal(scope, "Symfony\\Component\\DependencyInjection\\Attribute\\Target")
            && zend_string_equals_literal(method, "getParsedName");
    } else {
        site = zend_string_equals_literal(scope, "Symfony\\Component\\DependencyInjection\\Compiler\\AutowirePass")
            && (operation == WIRE_TYPE ? zend_string_equals_literal(method, "getAutowiredReference")
                : zend_string_equals_literal(method, "populateAutowiringAlias"));
    }
    if (site) {
        /* The PHP call sites must bind their builtins before a later override. */
        autowire_bound[operation] = true;
        return false;
    }
    return true;
}

static zend_always_inline bool autowire_ready(zval *value, enum autowire_operation operation)
{
    return Z_TYPE_P(value) == IS_STRING && zend_execute_ex == execute_ex
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && (operation == WIRE_TYPE || symfony_zend_pcre_defaults())
        && (autowire_bound[operation] || bind_autowire_functions(operation));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(autowire_name_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void autowire_type(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (autowire_ready(value, WIRE_TYPE) && symfony_autowire_name(out, Z_STR_P(value), false)) {
        ZVAL_COPY(out, value);
    }
}
SINGLE_READER(symfony_rust_autowire_type, autowire_type);

static zend_always_inline void autowire_target(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (autowire_ready(value, WIRE_TARGET) && symfony_autowire_name(out, Z_STR_P(value), true)) {
        ZVAL_COPY(out, value);
    }
}
SINGLE_READER(symfony_rust_autowire_target, autowire_target);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(autowire_alias_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void autowire_alias(zval *out, zval *id)
{
    if (!autowire_ready(id, WIRE_ALIAS)) {
        ZVAL_NULL(out);
        return;
    }
    size_t type_length = 0, name_length = 0;
    if (!symfony_autowire_alias(Z_STR_P(id), &type_length, &name_length)) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    /* Keep the two capture indices consumed by the original method. */
    array_init_size(out, 4);
    if (type_length == Z_STRLEN_P(id)) {
        add_index_str(out, 2, zend_string_copy(Z_STR_P(id)));
    } else {
        add_index_stringl(out, 2, Z_STRVAL_P(id), type_length);
    }
    if (name_length) {
        add_index_stringl(out, 3, Z_STRVAL_P(id) + type_length + 2, name_length);
    }
}
SINGLE_READER(symfony_rust_autowire_alias, autowire_alias);

extern const zval *symfony_resolve_definition(const HashTable *aliases, const zval *id, bool compiler);

static bool alias_field(zend_class_entry *ce, const char *key, size_t len, uint32_t type, uint32_t *offset)
{
    const zend_property_info *field = zend_hash_str_find_ptr(&ce->properties_info, key, len);
    if (!field || field->ce != ce || !(field->flags & ZEND_ACC_PRIVATE)
        || field->hooks || (field->flags & ZEND_ACC_STATIC) || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || ZEND_TYPE_PURE_MASK(field->type) != type) {
        return false;
    }
    *offset = field->offset;
    return true;
}

static ZEND_COLD bool bind_cycle_node(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Compiler\\ServiceReferenceGraphNode")
        || !alias_field(ce, ZEND_STRL("id"), MAY_BE_STRING, &cycle_layout.id)
        || !alias_field(ce, ZEND_STRL("value"), MAY_BE_ANY, &cycle_layout.value)
        || !alias_field(ce, ZEND_STRL("inEdges"), MAY_BE_ARRAY, &cycle_layout.incoming)
        || !alias_field(ce, ZEND_STRL("outEdges"), MAY_BE_ARRAY, &cycle_layout.edges)) {
        return false;
    }
    cycle_layout.node = ce;
    return true;
}

static ZEND_COLD bool bind_cycle_edge(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Compiler\\ServiceReferenceGraphEdge")
        || !alias_field(ce, ZEND_STRL("sourceNode"), 0, &cycle_layout.source)
        || !alias_field(ce, ZEND_STRL("destNode"), 0, &cycle_layout.target)
        || !alias_field(ce, ZEND_STRL("lazy"), MAY_BE_BOOL, &cycle_layout.lazy)
        || !alias_field(ce, ZEND_STRL("weak"), MAY_BE_BOOL, &cycle_layout.weak)) {
        return false;
    }
    cycle_layout.edge = ce;
    return true;
}

static zend_always_inline const zval *service_slot_at(const HashTable *nodes, size_t index)
{
    return HT_IS_PACKED(nodes) ? &nodes->arPacked[index] : &nodes->arData[index].val;
}

const HashTable *symfony_zend_cycle_node(const HashTable *nodes, size_t index, const HashTable *lazy,
    bool *leaf, bool *deferred)
{
    const zval *slot = service_slot_at(nodes, index);
    if (UNEXPECTED(Z_TYPE_P(slot) != IS_OBJECT)) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(slot);
    if (UNEXPECTED((object->ce != cycle_layout.node && !bind_cycle_node(object->ce)) || zend_object_is_lazy(object))) {
        return NULL;
    }
    const zval *id = OBJ_PROP(object, cycle_layout.id);
    const zval *edges = OBJ_PROP(object, cycle_layout.edges);
    const zval *value = OBJ_PROP(object, cycle_layout.value);
    if (UNEXPECTED(Z_TYPE_P(id) != IS_STRING || Z_TYPE_P(edges) != IS_ARRAY
        || zend_symtable_find(nodes, Z_STR_P(id)) != slot || Z_TYPE_P(value) == IS_UNDEF
        || Z_ISREF_P(value) || (Z_TYPE_P(value) == IS_OBJECT
            && Z_OBJ_HT_P(value)->cast_object != zend_get_std_object_handlers()->cast_object))) {
        return NULL;
    }
    *leaf = zend_is_true(value);
    *deferred = lazy && zend_symtable_exists(lazy, Z_STR_P(id));
    return Z_ARRVAL_P(edges);
}

size_t symfony_zend_cycle_edge(const HashTable *nodes, const zval *edge, bool *concrete)
{
    if (UNEXPECTED(Z_TYPE_P(edge) != IS_OBJECT)) {
        return SIZE_MAX;
    }
    zend_object *object = Z_OBJ_P(edge);
    if (UNEXPECTED((object->ce != cycle_layout.edge && !bind_cycle_edge(object->ce)) || zend_object_is_lazy(object))) {
        return SIZE_MAX;
    }
    const zval *target = OBJ_PROP(object, cycle_layout.target);
    int lazy = Z_TYPE_P(OBJ_PROP(object, cycle_layout.lazy));
    int weak = Z_TYPE_P(OBJ_PROP(object, cycle_layout.weak));
    if (UNEXPECTED(Z_TYPE_P(target) != IS_OBJECT || Z_OBJCE_P(target) != cycle_layout.node
        || zend_object_is_lazy(Z_OBJ_P(target)) || (lazy != IS_TRUE && lazy != IS_FALSE)
        || (weak != IS_TRUE && weak != IS_FALSE))) {
        return SIZE_MAX;
    }
    /* Connecting the same ID with a new value can leave edges pointing at
     * the old object. Let PHP traverse those nodes through their getters. */
    const zval *id = OBJ_PROP(Z_OBJ_P(target), cycle_layout.id);
    const zval *slot = Z_TYPE_P(id) == IS_STRING ? zend_symtable_find(nodes, Z_STR_P(id)) : NULL;
    if (UNEXPECTED(!slot || Z_TYPE_P(slot) != IS_OBJECT || Z_OBJ_P(slot) != Z_OBJ_P(target))) {
        return SIZE_MAX;
    }
    *concrete = lazy == IS_FALSE && weak == IS_FALSE;
    return HT_IS_PACKED(nodes) ? (size_t) (slot - nodes->arPacked) : (size_t) ((const Bucket *) slot - nodes->arData);
}

static zend_always_inline zend_string *cycle_id(const HashTable *nodes, size_t index)
{
    return Z_STR_P(OBJ_PROP(Z_OBJ_P(service_slot_at(nodes, index)), cycle_layout.id));
}

void symfony_zend_cycle_result(zval *result, const HashTable *nodes, const HashTable *lazy,
    const size_t *checked, size_t checked_count, const size_t *deferred, size_t deferred_count,
    const size_t *path, size_t path_count, size_t cycle, int64_t bound)
{
    zend_array *done = checked_count ? zend_new_array(checked_count) : NULL;
    zend_array *pending = NULL;
    if (lazy && !checked_count && !deferred_count) {
        /* Repeated lazy edges leave both sets untouched. Share the
         * existing PHP array until either owner writes to it. */
        pending = (HashTable *) lazy;
        GC_TRY_ADDREF(pending);
    } else if (lazy) {
        pending = zend_array_dup((HashTable *) lazy);
    } else if (deferred_count) {
        pending = zend_new_array(deferred_count);
    }
    zval flag;
    ZVAL_TRUE(&flag);
    for (size_t i = 0; i < deferred_count; ++i) {
        zend_symtable_update(pending, cycle_id(nodes, deferred[i]), &flag);
    }
    for (size_t i = 0; i < checked_count; ++i) {
        zend_string *id = cycle_id(nodes, checked[i]);
        zend_symtable_update(done, id, &flag);
        if (pending) {
            zend_symtable_del(pending, id);
        }
    }
    zval current;
    array_init_size(&current, path_count);
    for (size_t i = 0; i < path_count; ++i) {
        add_next_index_str(&current, zend_string_copy(cycle_id(nodes, path[i])));
    }
    array_init_size(result, 5);
    if (done) {
        add_next_index_array(result, done);
    } else {
        zval empty;
        ZVAL_EMPTY_ARRAY(&empty);
        add_next_index_zval(result, &empty);
    }
    add_next_index_zval(result, &current);
    if (pending) {
        add_next_index_array(result, pending);
    } else {
        add_next_index_null(result);
    }
    add_next_index_long(result, bound);
    if (cycle == SIZE_MAX) {
        add_next_index_null(result);
    } else {
        add_next_index_long(result, (zend_long) cycle);
    }
}

extern void symfony_reference_cycles(zval *out, const HashTable *nodes, const HashTable *lazy, int64_t bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reference_cycles_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, nodes, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, deferred, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void reference_cycles(zval *out, zval *nodes, zval *deferred, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(nodes) != IS_ARRAY || Z_TYPE_P(bound) != IS_LONG
        || Z_LVAL_P(bound) < 0 || Z_LVAL_P(bound) > 3 || ZEND_OBSERVER_ENABLED
        || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const HashTable *table = Z_ARRVAL_P(nodes);
    if (!zend_hash_num_elements(table)) {
        return;
    }
    const HashTable *lazy = NULL;
    if (Z_TYPE_P(deferred) == IS_ARRAY) {
        lazy = Z_ARRVAL_P(deferred);
        const zval *value;
        ZEND_HASH_FOREACH_VAL(lazy, value) {
            if (Z_TYPE_P(value) != IS_TRUE) {
                return;
            }
        } ZEND_HASH_FOREACH_END();
    } else if (Z_TYPE_P(deferred) != IS_NULL) {
        return;
    }
    if (EXPECTED(table->nNumUsed == zend_hash_num_elements(table))) {
        symfony_reference_cycles(out, table, lazy, Z_LVAL_P(bound));

        return;
    }

    /* Integer service IDs can leave holes in a packed graph. Compact
     * the index only, keeping the original keys, order and node objects. */
    zend_array *dense = zend_new_array(zend_hash_num_elements(table));
    zend_hash_real_init_mixed(dense);
    zend_string *key;
    zend_ulong index;
    zval *node;
    ZEND_HASH_FOREACH_KEY_VAL(table, index, key, node) {
        Z_TRY_ADDREF_P(node);
        if (key) {
            zend_hash_add_new(dense, key, node);
        } else {
            zend_hash_index_add_new(dense, index, node);
        }
    } ZEND_HASH_FOREACH_END();
    symfony_reference_cycles(out, dense, lazy, Z_LVAL_P(bound));
    zend_array_destroy(dense);
}
BAG_READER_3(symfony_rust_reference_cycles, reference_cycles);

extern bool symfony_attribute_builtins(bool lookup);
extern int symfony_attribute_targets(const HashTable *names);
extern bool symfony_accept_attribute(bool automatic, bool recursive, bool abstract_service, const HashTable *tags);
extern int symfony_attribute_path(const HashTable *table, const zend_string *requested, const void *ce,
    const zend_string **pending, size_t capacity, const zval **hit);

static ZEND_COLD bool attribute_site_ready(bool lookup, bool complete)
{
    if (!symfony_attribute_builtins(lookup)) {
        return false;
    }
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (!frame || !frame->func || !frame->func->common.scope || !frame->func->common.function_name
        || !zend_string_equals_literal(frame->func->common.scope->name,
            "Symfony\\Component\\DependencyInjection\\Compiler\\AttributeAutoconfigurationPass")) {
        return true;
    }
    zend_string *method = frame->func->common.function_name;
    if (lookup && zend_string_equals_literal(method, "findConfigurators")) {
        /* An alias can resolve from the map without calling get_parent_class(). */
        attribute_layout.lookup_bound = complete;
        return false;
    }
    if (!lookup && zend_string_equals_literal(method, "process")) {
        attribute_layout.targets_bound = true;
        return false;
    }
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(attribute_targets_args, 0, 1, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, names, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void attribute_targets(zval *out, zval *names)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(names) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    int mask = symfony_attribute_targets(Z_ARRVAL_P(names));
    if (mask < 0 || (mask && !attribute_layout.targets_bound && !attribute_site_ready(false, true))) {
        return;
    }
    ZVAL_LONG(out, mask);
}
SINGLE_READER(symfony_rust_attribute_targets, attribute_targets);

static ZEND_COLD bool bind_attribute_definition(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Definition")
        || !alias_field(ce, ZEND_STRL("autoconfigured"), MAY_BE_BOOL, &attribute_layout.automatic)
        || !alias_field(ce, ZEND_STRL("abstract"), MAY_BE_BOOL, &attribute_layout.abstract_service)
        || !alias_field(ce, ZEND_STRL("tags"), MAY_BE_ARRAY, &attribute_layout.tags)) {
        return false;
    }
    attribute_layout.owner = ce;
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(attribute_definition_args, 0, 1, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void attribute_definition(zval *out, const zval *definition, bool recursive)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definition) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *object = Z_OBJ_P(definition);
    if ((object->ce != attribute_layout.owner && !bind_attribute_definition(object->ce)) || zend_object_is_lazy(object)) {
        return;
    }
    const zval *automatic = OBJ_PROP(object, attribute_layout.automatic);
    const zval *abstract_service = OBJ_PROP(object, attribute_layout.abstract_service);
    const zval *tags = OBJ_PROP(object, attribute_layout.tags);
    if ((Z_TYPE_P(automatic) != IS_TRUE && Z_TYPE_P(automatic) != IS_FALSE)
        || (Z_TYPE_P(abstract_service) != IS_TRUE && Z_TYPE_P(abstract_service) != IS_FALSE)
        || Z_TYPE_P(tags) != IS_ARRAY) {
        return;
    }
    ZVAL_BOOL(out, symfony_accept_attribute(Z_TYPE_P(automatic) == IS_TRUE, recursive,
        Z_TYPE_P(abstract_service) == IS_TRUE, Z_ARRVAL_P(tags)));
}

static zend_always_inline void attribute_registration(zval *out, zval *definition)
{
    attribute_definition(out, definition, false);
}
SINGLE_READER(symfony_rust_attribute_registration, attribute_registration);

static zend_always_inline void attribute_recursive(zval *out, zval *definition)
{
    attribute_definition(out, definition, true);
}
SINGLE_READER(symfony_rust_attribute_recursive, attribute_recursive);

const zend_string *symfony_zend_attribute_ancestor(const void **cursor)
{
    const zend_class_entry *ce = *cursor;
    if (!ce) {
        return NULL;
    }
    *cursor = ce->parent;
    return ce->name;
}

const zval *symfony_zend_attribute_entry(const HashTable *table, zend_string *name)
{
    /* PHP converts integer-string class aliases to integer array keys. */
    return zend_symtable_find(table, name);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(attribute_lookup_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(1, configurators, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_attribute_lookup)
{
    zval *configurators, *name;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ZVAL(configurators)
        Z_PARAM_ZVAL(name)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_DEREF(configurators);
    if (Z_TYPE_P(configurators) != IS_ARRAY || Z_TYPE_P(name) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        RETURN_NULL();
    }
    zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED) || (ce->ce_flags & (ZEND_ACC_INTERFACE | ZEND_ACC_TRAIT))
        || (!attribute_layout.lookup_bound && !attribute_site_ready(true, zend_string_equals(ce->name, Z_STR_P(name))))) {
        RETURN_NULL();
    }
    const zend_string *pending[32] = {0};
    const zval *hit = NULL;
    int length = symfony_attribute_path(Z_ARRVAL_P(configurators), Z_STR_P(name), ce, pending, 32, &hit);
    if (length < 0 || (hit && Z_TYPE_P(hit) != IS_ARRAY)) {
        RETURN_NULL();
    }
    if (hit) {
        ZVAL_COPY(return_value, hit);
    } else {
        ZVAL_EMPTY_ARRAY(return_value);
    }
    if (length) {
        SEPARATE_ARRAY(configurators);
        while (length) {
            zval entry;
            ZVAL_COPY(&entry, return_value);
            zend_symtable_update(Z_ARRVAL_P(configurators), (zend_string *) pending[--length], &entry);
        }
    }
}

extern int symfony_definition_visibility(bool has_errors, bool synthetic, bool is_public,
    bool abstract_service, const zval *class_name, const zval *tags);

static ZEND_COLD bool bind_validity_definition(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Definition")
        || !alias_field(ce, ZEND_STRL("errors"), MAY_BE_ARRAY, &validity_layout.errors)
        || !alias_field(ce, ZEND_STRL("synthetic"), MAY_BE_BOOL, &validity_layout.synthetic)
        || !alias_field(ce, ZEND_STRL("public"), MAY_BE_BOOL, &validity_layout.is_public)
        || !alias_field(ce, ZEND_STRL("abstract"), MAY_BE_BOOL, &validity_layout.abstract_service)
        || !alias_field(ce, ZEND_STRL("class"), MAY_BE_STRING | MAY_BE_NULL, &validity_layout.class_name)
        || !alias_field(ce, ZEND_STRL("deprecation"), MAY_BE_ARRAY, &validity_layout.deprecation)
        || !alias_field(ce, ZEND_STRL("tags"), MAY_BE_ARRAY, &validity_layout.tags)) {
        return false;
    }
    validity_layout.owner = ce;
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(definition_visibility_args, 0, 1, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void definition_visibility(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(value) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *object = Z_OBJ_P(value);
    if ((object->ce != validity_layout.owner && !bind_validity_definition(object->ce)) || zend_object_is_lazy(object)) {
        return;
    }
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    const zval *class_name = OBJ_PROP(object, validity_layout.class_name);
    const zval *tags = OBJ_PROP(object, validity_layout.tags);
    int synthetic = Z_TYPE_P(OBJ_PROP(object, validity_layout.synthetic));
    int is_public = Z_TYPE_P(OBJ_PROP(object, validity_layout.is_public));
    int abstract_service = Z_TYPE_P(OBJ_PROP(object, validity_layout.abstract_service));
    if (Z_TYPE_P(errors) != IS_ARRAY || Z_TYPE_P(tags) != IS_ARRAY
        || (Z_TYPE_P(class_name) != IS_NULL && Z_TYPE_P(class_name) != IS_STRING)
        || (synthetic != IS_FALSE && synthetic != IS_TRUE)
        || (is_public != IS_FALSE && is_public != IS_TRUE)
        || (abstract_service != IS_FALSE && abstract_service != IS_TRUE)) {
        return;
    }
    int result = symfony_definition_visibility(zend_hash_num_elements(Z_ARRVAL_P(errors)) != 0,
        synthetic == IS_TRUE, is_public == IS_TRUE, abstract_service == IS_TRUE, class_name, tags);
    if (result >= 0) {
        ZVAL_BOOL(out, result);
    }
}
SINGLE_READER(symfony_rust_definition_visibility, definition_visibility);

extern bool symfony_class_resolution(bool synthetic, bool has_errors, const zval *class_name);

/* Private storage belongs to Definition. Subclasses may override any of the
 * three methods independently, including one of the short-circuited reads. */
static ZEND_COLD bool bind_resolution_reader(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS) {
        return false;
    }
    const zend_function *synthetic = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("issynthetic"));
    const zend_function *errors = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("haserrors"));
    const zend_function *name = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("getclass"));
    zend_class_entry *base = synthetic ? synthetic->common.scope : NULL;
    validity_layout.reader = ce;
    validity_layout.inherited = base && errors && name && errors->common.scope == base && name->common.scope == base
        && (base == validity_layout.owner || bind_validity_definition(base))
        && instanceof_function(ce, base);
    return validity_layout.inherited;
}

static zend_always_inline bool resolution_reader(zend_class_entry *ce)
{
    if (ce == validity_layout.owner) {
        return true;
    }
    if (ce == validity_layout.reader) {
        return validity_layout.inherited;
    }
    return bind_resolution_reader(ce);
}

static zend_always_inline void class_resolution(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(!resolution_reader(object->ce) || zend_object_is_lazy(object))) {
        return;
    }
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    const zval *class_name = OBJ_PROP(object, validity_layout.class_name);
    int synthetic = Z_TYPE_P(OBJ_PROP(object, validity_layout.synthetic));
    if (UNEXPECTED((synthetic != IS_FALSE && synthetic != IS_TRUE) || Z_TYPE_P(errors) != IS_ARRAY
        || (Z_TYPE_P(class_name) != IS_NULL && Z_TYPE_P(class_name) != IS_STRING))) {
        return;
    }
    ZVAL_BOOL(out, symfony_class_resolution(synthetic == IS_TRUE,
        zend_hash_num_elements(Z_ARRVAL_P(errors)) != 0, class_name));
}
SINGLE_READER(symfony_rust_class_resolution, class_resolution);


static ZEND_COLD bool bind_builder_aliases(zend_class_entry *ce)
{
    if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\ContainerBuilder")
        || !alias_field(ce, ZEND_STRL("aliasDefinitions"), MAY_BE_ARRAY, &alias_layout.aliases)
        || !alias_field(ce, ZEND_STRL("definitions"), MAY_BE_ARRAY, &alias_layout.definitions)) {
        return false;
    }
    alias_layout.removed = 0;
    alias_layout.bag = 0;
    alias_layout.builder = ce;
    return true;
}

/* Intern only fixed API names during module startup. The selected
 * functions and property values always belong to the current request. */
enum listing_builtin { LIST_KEYS, LIST_MERGE, LIST_UNIQUE, LIST_MAP, LIST_DIFF, LIST_VALUES, LIST_COUNT };
static zend_string *listing_globals[LIST_COUNT], *listing_locals[LIST_COUNT], *listing_root, *listing_strval;

static void prepare_listing_names(void)
{
#define LIST_NAME(slot, name) \
    listing_globals[slot] = zend_string_init_interned(ZEND_STRL(name), true); \
    listing_locals[slot] = zend_string_init_interned(ZEND_STRL("symfony\\component\\dependencyinjection\\" name), true)
    LIST_NAME(LIST_KEYS, "array_keys");
    LIST_NAME(LIST_MERGE, "array_merge");
    LIST_NAME(LIST_UNIQUE, "array_unique");
    LIST_NAME(LIST_MAP, "array_map");
    LIST_NAME(LIST_DIFF, "array_diff");
    LIST_NAME(LIST_VALUES, "array_values");
#undef LIST_NAME
    listing_strval = zend_string_init_interned(ZEND_STRL("strval"), true);
    listing_root = zend_string_init_interned(ZEND_STRL("service_container"), true);
}

extern void symfony_listed_service_ids(HashTable *result, const HashTable *const maps[6]);

void symfony_zend_list_id(HashTable *result, uint32_t position, const zend_string *key, zend_ulong index)
{
    zval name;
    ZVAL_STR(&name, key ? zend_string_copy((zend_string *) key) : zend_long_to_str((zend_long) index));
    zend_hash_index_add_new(result, position, &name);
}

void symfony_zend_list_root(HashTable *result, uint32_t position)
{
    zval name;
    ZVAL_STR_COPY(&name, listing_root);
    zend_hash_index_add_new(result, position, &name);
}

static bool listing_builtin(enum listing_builtin slot)
{
    const zend_function *fn = zend_hash_find_ptr(EG(function_table), listing_globals[slot]);
    return fn && fn->type == ZEND_INTERNAL_FUNCTION && !zend_hash_exists(EG(function_table), listing_locals[slot]);
}

static ZEND_COLD bool listing_keys_ready(void)
{
    return listing_builtin(LIST_KEYS) && listing_builtin(LIST_MERGE) && listing_builtin(LIST_UNIQUE);
}

static ZEND_COLD bool listing_builtins(void)
{
    const zend_function *fn = zend_hash_find_ptr(EG(function_table), listing_strval);
    return fn && fn->type == ZEND_INTERNAL_FUNCTION && listing_keys_ready() && listing_builtin(LIST_MAP);
}

/* Only an actual method invocation can establish a namespace binding.
 * Probes of the public helper must never change a later PHP call. */
static ZEND_COLD bool listing_site(const zend_object *obj, bool builder, const char *method, size_t length)
{
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (!frame || !frame->func || frame->func->type != ZEND_USER_FUNCTION
        || !frame->func->common.scope || !frame->func->common.function_name
        || Z_TYPE(frame->This) != IS_OBJECT || Z_OBJ(frame->This) != obj
        || !zend_string_equals_cstr(frame->func->common.function_name, method, length)) {
        return false;
    }
    const zend_string *name = frame->func->common.scope->name;
    return builder ? zend_string_equals_literal(name, "Symfony\\Component\\DependencyInjection\\ContainerBuilder")
        : zend_string_equals_literal(name, "Symfony\\Component\\DependencyInjection\\Container");
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(listed_service_ids_args, 0, 2, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, container, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void listed_service_ids(zval *out, zval *container, zval *builder)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(!listing_root || Z_TYPE_P(container) != IS_OBJECT || (Z_TYPE_P(builder) != IS_TRUE && Z_TYPE_P(builder) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *obj = Z_OBJ_P(container);
    bool full = Z_TYPE_P(builder) == IS_TRUE;
    bool bound = full ? alias_layout.builder_listed : alias_layout.parent_listed;
    if (UNEXPECTED(zend_object_is_lazy(obj)
        || (obj->ce != container_slots.owner && !container_layout(obj->ce))
        || (full && obj->ce != alias_layout.builder && !bind_builder_aliases(obj->ce)))) {
        goto fallback;
    }

    const uint32_t offsets[] = {alias_layout.definitions, alias_layout.aliases, container_slots.files,
        container_slots.methods, container_slots.aliases, container_slots.services};
    const HashTable *maps[6] = {0};
    uint64_t capacity = 1;
    for (size_t i = full ? 0 : 2; i < 6; ++i) {
        const zval *field = OBJ_PROP(obj, offsets[i]);
        if (UNEXPECTED(Z_TYPE_P(field) != IS_ARRAY)) {
            goto fallback;
        }
        maps[i] = Z_ARRVAL_P(field);
        capacity += zend_hash_num_elements(maps[i]);
    }
    if (UNEXPECTED(capacity > HT_MAX_SIZE)) {
        goto fallback;
    }
    if (UNEXPECTED(!bound)) {
        if (!listing_builtins()) {
            return;
        }
        if (listing_site(obj, full, ZEND_STRL("getServiceIds"))) {
            /* The builder also reaches the parent method in PHP. */
            alias_layout.parent_listed = true;
            alias_layout.builder_listed |= full;
        }
    }
    array_init_size(out, (uint32_t) capacity);
    symfony_listed_service_ids(Z_ARRVAL_P(out), maps);
    return;

fallback:
    /* A hook or override needs PHP, but a late namespace declaration
     * cannot redirect a call site that already selected the builtins. */
    if (bound && listing_site(obj, full, ZEND_STRL("getServiceIds"))) {
        ZVAL_FALSE(out);
    }
}
BAG_READER_2(symfony_rust_listed_service_ids, listed_service_ids);

extern bool symfony_service_tag_names(zval *out, const HashTable *definitions,
    const HashTable *used, HashTable *seen, uint32_t remaining);

void symfony_zend_exclude_tag(HashTable *seen, const zend_string *name)
{
    zend_ulong index;
    if (ZEND_HANDLE_NUMERIC(name, index)) {
        zend_hash_index_add_empty_element(seen, index);
    } else {
        zend_hash_add_empty_element(seen, (zend_string *) name);
    }
}

bool symfony_zend_mark_tag(HashTable *seen, const zend_string *key, zend_ulong index)
{
    return key ? zend_hash_add_empty_element(seen, (zend_string *) key) != NULL
        : zend_hash_index_add_empty_element(seen, index) != NULL;
}

void symfony_zend_append_tag(zval *out, uint32_t position, const zend_string *key, zend_ulong index)
{
    if (Z_TYPE_P(out) == IS_NULL) {
        array_init(out);
    }
    zval value;
    if (key) {
        ZVAL_STR_COPY(&value, (zend_string *) key);
    } else {
        ZVAL_LONG(&value, (zend_long) index);
    }
    zend_hash_index_add_new(Z_ARRVAL_P(out), position, &value);
}

/* The result is new and sized for both lists. Initialize only gaps
 * before a retained name, so a trailing duplicate cannot move the cursor. */
void symfony_zend_store_behavior_tag(HashTable *out, uint32_t position, const zend_string *name)
{
    ZEND_ASSERT(HT_IS_PACKED(out) && position >= out->nNumUsed && position < out->nTableSize);
    for (uint32_t i = out->nNumUsed; i < position; ++i) {
        ZVAL_UNDEF(&out->arPacked[i]);
    }
    ZVAL_STR_COPY(&out->arPacked[position], (zend_string *) name);
    out->nNumUsed = out->nNextFreeElement = position + 1;
    ++out->nNumOfElements;
}

extern bool symfony_behavior_functions(void);
extern bool symfony_behavior_tags(HashTable *out, const HashTable *existing, const HashTable *added, HashTable *seen);

static zend_always_inline bool behavior_functions_ready(void)
{
    if (!symfony_behavior_functions()) {
        return false;
    }

    /* A direct call to the helper cannot bind the pass's namespace functions. */
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (frame && frame->func && frame->func->common.scope && frame->func->common.function_name
        && zend_string_equals_literal(frame->func->common.scope->name,
            "Symfony\\Component\\DependencyInjection\\Compiler\\AddBehaviorDescribingTagsPass")
        && zend_string_equals_literal(frame->func->common.function_name, "process")) {
        alias_layout.behavior_bound = true;
    }
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(behavior_tags_args, 0, 2, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, existing, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, added, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void behavior_tags(zval *out, zval *existing, zval *added)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || (!alias_layout.behavior_bound && !behavior_functions_ready()))) {
        return;
    }
    if (UNEXPECTED(Z_TYPE_P(existing) != IS_ARRAY || Z_TYPE_P(added) != IS_ARRAY)) {
        goto fallback;
    }
    uint32_t left = zend_hash_num_elements(Z_ARRVAL_P(existing));
    uint32_t right = zend_hash_num_elements(Z_ARRVAL_P(added));
    if (UNEXPECTED((uint64_t) left + right >= HT_MAX_SIZE)) {
        goto fallback;
    }
    uint32_t count = left + right;
    if (count <= 1) {
        /* With an empty operand PHP shares a dense list. array_unique
         * also shares zero or one entry, including its cursor and next
         * offset. The right operand wins when both are empty. */
        zval *source = left ? existing : added;
        HashTable *tags = Z_ARRVAL_P(source);
        if (!count || (HT_IS_PACKED(tags) && HT_IS_WITHOUT_HOLES(tags) && Z_TYPE(tags->arPacked[0]) == IS_STRING)) {
            ZVAL_COPY(out, source);
            return;
        }
    }
    HashTable seen;
    zend_hash_init(&seen, count, NULL, NULL, false);
    array_init_size(out, count);
    zend_hash_real_init_packed(Z_ARRVAL_P(out));
    bool complete = symfony_behavior_tags(Z_ARRVAL_P(out), Z_ARRVAL_P(existing), Z_ARRVAL_P(added), &seen);
    zend_hash_destroy(&seen);
    if (complete) {
        return;
    }
    zval_ptr_dtor(out);

fallback:
    if (alias_layout.behavior_bound) {
        ZVAL_FALSE(out);
    } else {
        ZVAL_NULL(out);
    }
}
BAG_READER_2(symfony_rust_behavior_tags, behavior_tags);

static ZEND_COLD bool tag_listing_site(const zend_object *obj, bool unused)
{
    return unused ? listing_site(obj, true, ZEND_STRL("findUnusedTags")) : listing_site(obj, true, ZEND_STRL("findTags"));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_tag_names_args, 0, 2, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, unused, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void service_tag_names(zval *out, zval *builder, zval *unused)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(!listing_root || Z_TYPE_P(builder) != IS_OBJECT || (Z_TYPE_P(unused) != IS_TRUE && Z_TYPE_P(unused) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *obj = Z_OBJ_P(builder);
    bool filter = Z_TYPE_P(unused) == IS_TRUE;
    bool bound = filter ? alias_layout.unused_listed : alias_layout.tags_listed;
    if (UNEXPECTED(zend_object_is_lazy(obj) || (obj->ce != alias_layout.builder && !bind_builder_aliases(obj->ce)))) {
        goto fallback;
    }
    const zval *definitions = OBJ_PROP(obj, alias_layout.definitions);
    if (UNEXPECTED(Z_TYPE_P(definitions) != IS_ARRAY)) {
        goto fallback;
    }
    const HashTable *used = NULL;
    if (filter) {
        if (UNEXPECTED(!alias_layout.used_tags && !alias_field(obj->ce, ZEND_STRL("usedTags"), MAY_BE_ARRAY, &alias_layout.used_tags))) {
            goto fallback;
        }
        const zval *queries = OBJ_PROP(obj, alias_layout.used_tags);
        if (UNEXPECTED(Z_TYPE_P(queries) != IS_ARRAY)) {
            goto fallback;
        }
        used = Z_ARRVAL_P(queries);
    }
    if (UNEXPECTED(!bound)) {
        /* An empty loop does not bind array_keys. Let PHP resolve only
         * the functions it actually reaches on this first call. */
        if ((!alias_layout.tags_listed && (!zend_hash_num_elements(Z_ARRVAL_P(definitions)) || !listing_keys_ready()))
            || (filter && (!listing_builtin(LIST_DIFF) || !listing_builtin(LIST_VALUES)))) {
            return;
        }
    }
    HashTable seen;
    uint32_t count = zend_hash_num_elements(Z_ARRVAL_P(definitions));
    zend_hash_init(&seen, count < 256 ? count : 256, NULL, NULL, false);
    bool complete = symfony_service_tag_names(out, Z_ARRVAL_P(definitions), used, &seen, HT_MAX_SIZE);
    zend_hash_destroy(&seen);
    if (UNEXPECTED(!complete)) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
        goto fallback;
    }
    if (UNEXPECTED(!bound) && tag_listing_site(obj, filter)) {
        alias_layout.tags_listed = true;
        alias_layout.unused_listed |= filter;
    }
    if (Z_TYPE_P(out) == IS_NULL) {
        ZVAL_EMPTY_ARRAY(out);
    }
    return;

fallback:
    if (bound && tag_listing_site(obj, filter)) {
        ZVAL_FALSE(out);
    }
}
BAG_READER_2(symfony_rust_service_tag_names, service_tag_names);

static ZEND_COLD bool bind_alias(zend_class_entry *ce)
{
    if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Alias")
        || !alias_field(ce, ZEND_STRL("id"), MAY_BE_STRING, &alias_layout.id)
        || !alias_field(ce, ZEND_STRL("deprecation"), MAY_BE_ARRAY, &alias_layout.deprecation)) {
        return false;
    }
    alias_layout.alias = ce;
    return true;
}

const zval *symfony_zend_alias_id(const zval *value, bool check_deprecation)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT)) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(object)
        || (object->ce != alias_layout.alias && !bind_alias(object->ce)))) {
        return NULL;
    }
    if (check_deprecation) {
        const zval *info = OBJ_PROP(object, alias_layout.deprecation);
        if (UNEXPECTED(Z_TYPE_P(info) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(info)))) {
            return NULL;
        }
    }
    const zval *id = OBJ_PROP(object, alias_layout.id);
    return Z_TYPE_P(id) == IS_STRING ? id : NULL;
}

static ZEND_COLD bool definition_result(zend_class_entry *ce)
{
    zend_class_entry *base = ce;
    while (base && !zend_string_equals_literal(base->name, "Symfony\\Component\\DependencyInjection\\Definition")) {
        base = base->parent;
    }
    if (!base) {
        return false;
    }
    alias_layout.definition = ce;
    return true;
}

extern const zval *symfony_autowire_common(const HashTable *aliases, const HashTable *types,
    const zend_string *prefix, const zend_string *suffix);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(autowire_common_args, 0, 4, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, types, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, prefix, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, suffix, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_autowire_common)
{
    zval *builder, *types, *prefix, *suffix;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(builder)
        Z_PARAM_ZVAL(types)
        Z_PARAM_ZVAL(prefix)
        Z_PARAM_ZVAL(suffix)
    ZEND_PARSE_PARAMETERS_END();

    if (Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(types) != IS_ARRAY
        || Z_TYPE_P(prefix) != IS_STRING || Z_TYPE_P(suffix) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        RETURN_NULL();
    }
    zend_object *object = Z_OBJ_P(builder);
    if (zend_object_is_lazy(object)
        || (object->ce != alias_layout.builder && !bind_builder_aliases(object->ce))) {
        RETURN_NULL();
    }
    const zval *aliases = OBJ_PROP(object, alias_layout.aliases);
    if (Z_TYPE_P(aliases) == IS_ARRAY) {
        const zval *target = symfony_autowire_common(Z_ARRVAL_P(aliases), Z_ARRVAL_P(types),
            Z_STR_P(prefix), Z_STR_P(suffix));
        if (target) {
            RETURN_COPY(target);
        }
    }
    RETURN_NULL();
}

static zend_always_inline void builder_lookup(zval *result, zval *builder, zval *id, bool compiler)
{
    ZVAL_NULL(result);
    if (UNEXPECTED(Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *object = Z_OBJ_P(builder);
    if (UNEXPECTED(zend_object_is_lazy(object)
        || (object->ce != alias_layout.builder && !bind_builder_aliases(object->ce)))) {
        return;
    }
    const zval *map = OBJ_PROP(object, alias_layout.aliases);
    if (UNEXPECTED(Z_TYPE_P(map) != IS_ARRAY)) {
        return;
    }
    const zval *target = symfony_resolve_definition(Z_ARRVAL_P(map), id, compiler);
    if (!target) {
        return;
    }
    if (compiler) {
        ZVAL_COPY(result, target);
        return;
    }
    const zval *definitions = OBJ_PROP(object, alias_layout.definitions);
    if (Z_TYPE_P(definitions) == IS_ARRAY) {
        const zval *entry = symfony_zend_service_entry(Z_ARRVAL_P(definitions), target);
        if (UNEXPECTED(!entry)) {
            /* Let getDefinition() raise the normal exception without walking
             * the same alias chain a second time. */
            ZVAL_COPY(result, target);
        } else if (Z_TYPE_P(entry) == IS_OBJECT
            && (Z_OBJCE_P(entry) == alias_layout.definition || definition_result(Z_OBJCE_P(entry)))) {
            ZVAL_COPY(result, entry);
        }
    }
}

static zend_always_inline void definition_id(zval *result, zval *builder, zval *id)
{
    builder_lookup(result, builder, id, true);
}

static zend_always_inline void find_definition(zval *result, zval *builder, zval *id)
{
    builder_lookup(result, builder, id, false);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(definition_id_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(find_definition_args, 0, 2, MAY_BE_OBJECT | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_definition_id, definition_id);
BAG_READER_2(symfony_rust_find_definition, find_definition);

extern bool symfony_config_key_builtin(void);
extern bool symfony_config_xml(zval *out, const HashTable *source, const HashTable *pairs, bool *used_key);
extern bool symfony_config_merge(zval *out, const HashTable *left, const HashTable *right, const HashTable *children,
    bool allow_new, bool keep_extra, bool enable);

void symfony_zend_config_enable(HashTable *table)
{
    zval flag;
    ZVAL_TRUE(&flag);
    zend_hash_str_add_new(table, ZEND_STRL("enabled"), &flag);
}

bool symfony_zend_xml_numeric(const HashTable *value)
{
    return zend_hash_get_current_key_type(value) == HASH_KEY_IS_LONG;
}

HashTable *symfony_zend_config_copy(zval *out, const HashTable *source)
{
    HashTable *copy = zend_array_dup((HashTable *) source);
    ZVAL_ARR(out, copy);
    return copy;
}

void symfony_zend_xml_write(zval *out, const HashTable *source, const zval *singular, const zval *plural, uint8_t action)
{
    HashTable *values = Z_TYPE_P(out) == IS_ARRAY ? Z_ARRVAL_P(out) : symfony_zend_config_copy(out, source);
    if (action) {
        zval item;
        ZVAL_COPY(&item, zend_symtable_find(values, Z_STR_P(singular)));
        if (action == 2) {
            zval list;
            array_init_size(&list, 1);
            zend_hash_next_index_insert_new(Z_ARRVAL(list), &item);
            ZVAL_COPY_VALUE(&item, &list);
        }
        zend_symtable_update(values, Z_STR_P(plural), &item);
    }
    zend_symtable_del(values, Z_STR_P(singular));
}

static ZEND_COLD bool config_processor_loaded(void)
{
    /* The first actual Processor call must still trigger PHP autoloading. */
    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("symfony\\component\\config\\definition\\processor"));
    if (!ce || ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\Config\\Definition\\Processor")) {
        return false;
    }
    zend_function *fn = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("normalizeconfig"));
    if (!fn || fn->type != ZEND_USER_FUNCTION || fn->common.scope != ce
        || !(fn->common.fn_flags & ZEND_ACC_STATIC) || !(fn->common.fn_flags & ZEND_ACC_PUBLIC)
        || fn->common.num_args != 3 || !fn->op_array.filename) {
        return false;
    }
    const char suffix[] = "/Config/Definition/Processor.php";
    size_t length = ZSTR_LEN(fn->op_array.filename);
    if (length < sizeof(suffix) - 1 || memcmp(ZSTR_VAL(fn->op_array.filename) + length - (sizeof(suffix) - 1),
        suffix, sizeof(suffix) - 1) != 0) {
        return false;
    }
    config_arrays.processor = true;
    return true;
}

static ZEND_COLD bool config_xml_frame(void)
{
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    return frame && frame->func && frame->func->common.scope && frame->func->common.function_name
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\Config\\Definition\\ArrayNode")
        && zend_string_equals_literal(frame->func->common.function_name, "remapXml");
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_xml_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, mappings, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void config_xml(zval *out, zval *value, zval *mappings)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(value) != IS_ARRAY || Z_TYPE_P(mappings) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    bool used_key = false;
    bool ok = symfony_config_xml(out, Z_ARRVAL_P(value), Z_ARRVAL_P(mappings), &used_key);
    if (ok && Z_TYPE_P(out) == IS_NULL) {
        ZVAL_COPY(out, value);
        return;
    }
    if (ok && UNEXPECTED(!config_arrays.processor)) {
        ok = config_processor_loaded();
    }
    if (ok && UNEXPECTED(used_key && !config_arrays.key_bound) && config_xml_frame()) {
        /* Bind the namespaced key() at the original site before reusing it. */
        config_arrays.key_bound = symfony_config_key_builtin();
        ok = false;
    }
    if (UNEXPECTED(!ok)) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
    }
}
BAG_READER_2(symfony_rust_config_xml, config_xml);

const zval *symfony_zend_config_find(const HashTable *table, const zend_string *name, zend_ulong index)
{
    return name ? zend_hash_find(table, (zend_string *) name) : zend_hash_index_find(table, index);
}

static ZEND_COLD bool config_merge_layout(zend_class_entry *ce)
{
    const char *names[] = {"children", "allowNewKeys", "ignoreExtraKeys", "removeExtraKeys", "attributes"};
    const zend_function *getter = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("getattribute"));
    if (!getter || !getter->common.scope
        || !zend_string_equals_literal(getter->common.scope->name, "Symfony\\Component\\Config\\Definition\\BaseNode")) {
        return false;
    }
    uint32_t offsets[5];
    for (size_t i = 0; i < 5; ++i) {
        const zend_property_info *field = zend_hash_str_find_ptr(&ce->properties_info, names[i], strlen(names[i]));
        if (!field || field->hooks || (field->flags & ZEND_ACC_STATIC) || !(field->flags & ZEND_ACC_PROTECTED)
            || (i == 4 ? field->ce != getter->common.scope
                : !zend_string_equals_literal(field->ce->name, "Symfony\\Component\\Config\\Definition\\ArrayNode"))
            || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
            || ZEND_TYPE_PURE_MASK(field->type) != (i && i < 4 ? MAY_BE_BOOL : MAY_BE_ARRAY)) {
            return false;
        }
        offsets[i] = field->offset;
    }
    memcpy(config_arrays.offsets, offsets, sizeof(offsets));
    config_arrays.node = ce;
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_merge_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, node, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, left, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, right, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void config_merge(zval *out, zval *node, zval *left, zval *right)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(node) != IS_OBJECT || Z_TYPE_P(left) != IS_ARRAY || Z_TYPE_P(right) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *obj = Z_OBJ_P(node);
    if (UNEXPECTED(zend_object_is_lazy(obj) || (obj->ce != config_arrays.node && !config_merge_layout(obj->ce)))) {
        return;
    }
    const zval *children = OBJ_PROP(obj, config_arrays.offsets[0]);
    if (Z_TYPE_P(children) != IS_ARRAY) {
        return;
    }
    bool flags[3];
    for (size_t i = 0; i < 3; ++i) {
        int type = Z_TYPE_P(OBJ_PROP(obj, config_arrays.offsets[1 + i]));
        if (type != IS_FALSE && type != IS_TRUE) {
            return;
        }
        flags[i] = type == IS_TRUE;
    }
    const zval *attributes = OBJ_PROP(obj, config_arrays.offsets[4]);
    if (Z_TYPE_P(attributes) != IS_ARRAY) {
        return;
    }
    const zval *auto_enable = zend_hash_str_find(Z_ARRVAL_P(attributes), ZEND_STRL("auto_enable"));
    if (auto_enable && Z_TYPE_P(auto_enable) != IS_TRUE && Z_TYPE_P(auto_enable) != IS_FALSE) {
        return;
    }
    bool enable = auto_enable && Z_TYPE_P(auto_enable) == IS_TRUE
        && !zend_hash_str_exists(Z_ARRVAL_P(left), ZEND_STRL("enabled"))
        && !zend_hash_str_exists(Z_ARRVAL_P(right), ZEND_STRL("enabled"));
    if (!symfony_config_merge(out, Z_ARRVAL_P(left), Z_ARRVAL_P(right), Z_ARRVAL_P(children), flags[0],
        flags[1] && !flags[2], enable)) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
    } else if (Z_TYPE_P(out) == IS_NULL) {
        ZVAL_COPY(out, left);
    }
}
BAG_READER_3(symfony_rust_config_merge, config_merge);

/* Cache offsets, never nodes or configuration values. Only exact Symfony
 * classes are eligible. Subclasses may override any of the child methods. */
enum config_child_type {
    CONFIG_VARIABLE = 1, CONFIG_SCALAR, CONFIG_BOOL, CONFIG_INT, CONFIG_FLOAT, CONFIG_ENUM, CONFIG_ARRAY
};

static bool config_child_file(const zend_string *file, const char *suffix, size_t length)
{
    return ZSTR_LEN(file) >= length && !memcmp(ZSTR_VAL(file) + ZSTR_LEN(file) - length, suffix, length);
}

static ZEND_COLD uint8_t config_child_class(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !ce->info.user.filename) {
        return 0;
    }
    uint8_t kind;
#define CONFIG_CLASS(stem, id) \
    if (zend_string_equals_literal(ce->name, "Symfony\\Component\\Config\\Definition\\" stem "Node") \
        && config_child_file(ce->info.user.filename, ZEND_STRL("/Definition/" stem "Node.php"))) { kind = id; }
    CONFIG_CLASS("Variable", CONFIG_VARIABLE)
    else CONFIG_CLASS("Scalar", CONFIG_SCALAR)
    else CONFIG_CLASS("Boolean", CONFIG_BOOL)
    else CONFIG_CLASS("Integer", CONFIG_INT)
    else CONFIG_CLASS("Float", CONFIG_FLOAT)
    else CONFIG_CLASS("Enum", CONFIG_ENUM)
    else CONFIG_CLASS("Array", CONFIG_ARRAY)
    else { return 0; }
#undef CONFIG_CLASS
    zend_class_entry *base = ce;
    while (base->parent) {
        base = base->parent;
    }
    if (!zend_string_equals_literal(base->name, "Symfony\\Component\\Config\\Definition\\BaseNode")
        || (config_nodes.base && config_nodes.base != base)) {
        return 0;
    }
    config_child_layout layout = { .ce = ce };
#define CONFIG_FIELD(owner, name, dest, is_static) do { \
        const zend_property_info *field = zend_hash_str_find_ptr(&(owner)->properties_info, ZEND_STRL(name)); \
        if (!field || field->hooks || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET \
            || ((field->flags & ZEND_ACC_STATIC) != 0) != (is_static)) { return 0; } \
        (dest) = field->offset; \
    } while (0)
    CONFIG_FIELD(base, "placeholders", config_nodes.placeholders, true);
    CONFIG_FIELD(base, "placeholderUniquePrefixes", config_nodes.prefixes, true);
    CONFIG_FIELD(base, "handlingPlaceholder", layout.handling, false);
    CONFIG_FIELD(ce, "required", layout.required, false);
    CONFIG_FIELD(ce, "deprecation", layout.deprecation, false);
    CONFIG_FIELD(ce, "finalValidationClosures", layout.validators, false);
    CONFIG_FIELD(ce, "attributes", layout.attributes, false);
    CONFIG_FIELD(ce, "normalizationClosures", layout.normalizers, false);
    CONFIG_FIELD(ce, "equivalentValues", layout.equivalents, false);
    CONFIG_FIELD(ce, "name", layout.name, false);
    if (kind == CONFIG_ARRAY) {
        CONFIG_FIELD(ce, "addIfNotSet", layout.declared, false);
        CONFIG_FIELD(ce, "children", layout.value, false);
    } else {
        CONFIG_FIELD(ce, "defaultValueSet", layout.declared, false);
        CONFIG_FIELD(ce, "defaultValue", layout.value, false);
        CONFIG_FIELD(ce, "allowEmptyValue", layout.allow_empty, false);
        if (kind == CONFIG_BOOL) {
            CONFIG_FIELD(ce, "nullable", layout.nullable, false);
        } else if (kind == CONFIG_INT || kind == CONFIG_FLOAT) {
            CONFIG_FIELD(ce, "min", layout.min, false);
            CONFIG_FIELD(ce, "max", layout.max, false);
        }
    }
#undef CONFIG_FIELD
    config_nodes.layouts[kind - 1] = layout;
    config_nodes.base = base;
    return kind;
}

bool symfony_zend_config_plain_strings(void)
{
    const zval *members = CE_STATIC_MEMBERS(config_nodes.base);
    if (!members) {
        /* Before the first static access the declared defaults apply. */
        members = config_nodes.base->default_static_members_table;
        if (!members) {
            return false;
        }
    }
    const zval *placeholders = &members[config_nodes.placeholders];
    const zval *prefixes = &members[config_nodes.prefixes];
    return Z_TYPE_P(placeholders) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(placeholders))
        && Z_TYPE_P(prefixes) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(prefixes));
}

typedef struct {
    const zval *value;
    bool declared, required, allow_empty, nullable;
} config_child;

static zend_always_inline bool config_flag(zend_object *object, uint32_t offset, bool *flag)
{
    int type = Z_TYPE_P(OBJ_PROP(object, offset));
    *flag = type == IS_TRUE;
    return type == IS_TRUE || type == IS_FALSE;
}

static zend_always_inline uint8_t config_child_kind(const zval *entry)
{
    if (UNEXPECTED(Z_TYPE_P(entry) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(entry)))) {
        return 0;
    }
    zend_object *object = Z_OBJ_P(entry);
    uint8_t kind = 1;
    while (kind <= CONFIG_ARRAY && config_nodes.layouts[kind - 1].ce != object->ce) {
        ++kind;
    }
    if (UNEXPECTED(kind > CONFIG_ARRAY)) {
        kind = config_child_class(object->ce);
        if (!kind) {
            return 0;
        }
    }
    return kind;
}

uint8_t symfony_zend_config_child(const zval *entry, bool finalizing, bool present, config_child *child)
{
    uint8_t kind = config_child_kind(entry);
    if (!kind) {
        return 0;
    }
    zend_object *object = Z_OBJ_P(entry);
    const config_child_layout *fields = &config_nodes.layouts[kind - 1];
    child->value = OBJ_PROP(object, fields->value);
    if (!present) {
        if (!config_flag(object, fields->declared, &child->declared)
            || (finalizing && !config_flag(object, fields->required, &child->required))) {
            return 0;
        }
        return kind;
    }

    /* No method, callback or property hook may run during a borrowed walk. */
    const zval *deprecation = OBJ_PROP(object, fields->deprecation);
    const zval *validators = OBJ_PROP(object, fields->validators);
    const zval *attributes = OBJ_PROP(object, fields->attributes);
    if (Z_TYPE_P(deprecation) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(deprecation))
        || Z_TYPE_P(validators) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(validators))
        || Z_TYPE_P(attributes) != IS_ARRAY
        || (zend_hash_num_elements(Z_ARRVAL_P(attributes))
            && zend_hash_str_exists(Z_ARRVAL_P(attributes), ZEND_STRL("resolves_at_compile_time")))
        || Z_TYPE_P(OBJ_PROP(object, fields->handling)) != IS_NULL) {
        return 0;
    }
    if (kind != CONFIG_ARRAY && !config_flag(object, fields->allow_empty, &child->allow_empty)) {
        return 0;
    }
    if (kind == CONFIG_BOOL && !config_flag(object, fields->nullable, &child->nullable)) {
        return 0;
    }
    if ((kind == CONFIG_INT || kind == CONFIG_FLOAT)
        && (Z_TYPE_P(OBJ_PROP(object, fields->min)) != IS_NULL || Z_TYPE_P(OBJ_PROP(object, fields->max)) != IS_NULL)) {
        return 0;
    }
    return kind;
}

HashTable *symfony_zend_config_output(zval *out, const HashTable *input, uint32_t size)
{
    if (input) {
        return symfony_zend_config_copy(out, input);
    }
    array_init_size(out, size);
    return Z_ARRVAL_P(out);
}

extern bool symfony_config_complete(zval *out, const HashTable *children, const HashTable *input);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_defaults_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, children, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_finalize_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, children, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, input, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void config_complete(zval *out, zval *children, zval *input)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(children) != IS_ARRAY || (input && Z_TYPE_P(input) != IS_ARRAY)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    if (!symfony_config_complete(out, Z_ARRVAL_P(children), input ? Z_ARRVAL_P(input) : NULL)) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
    } else if (Z_TYPE_P(out) == IS_NULL) {
        if (input) {
            ZVAL_COPY(out, input);
        } else {
            ZVAL_EMPTY_ARRAY(out);
        }
    }
}

static zend_always_inline void config_defaults(zval *out, zval *children)
{
    config_complete(out, children, NULL);
}
SINGLE_READER(symfony_rust_config_defaults, config_defaults);
BAG_READER_2(symfony_rust_config_finalize, config_complete);

uint8_t symfony_zend_config_normalizer(const zval *entry, const HashTable **pairs, bool *nullable)
{
    uint8_t kind = config_child_kind(entry);
    if (!kind || kind > CONFIG_FLOAT) {
        return 0;
    }
    zend_object *object = Z_OBJ_P(entry);
    const config_child_layout *fields = &config_nodes.layouts[kind - 1];
    const zval *closures = OBJ_PROP(object, fields->normalizers);
    const zval *equivalents = OBJ_PROP(object, fields->equivalents);
    const zval *attributes = OBJ_PROP(object, fields->attributes);
    if (Z_TYPE_P(closures) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(closures))
        || Z_TYPE_P(equivalents) != IS_ARRAY || Z_TYPE_P(attributes) != IS_ARRAY
        || (zend_hash_num_elements(Z_ARRVAL_P(attributes))
            && zend_hash_str_exists(Z_ARRVAL_P(attributes), ZEND_STRL("resolves_at_compile_time")))
        || Z_TYPE_P(OBJ_PROP(object, fields->handling)) != IS_NULL
        || (kind == CONFIG_BOOL && !config_flag(object, fields->nullable, nullable))) {
        return 0;
    }
    *pairs = Z_ARRVAL_P(equivalents);
    return kind;
}

extern bool symfony_config_values(HashTable *out, const HashTable *source, const HashTable *children, bool ignore, bool remove);
extern bool symfony_config_prototype_defaults(HashTable *out, const HashTable *names, const zval *value, bool keyed);
extern bool symfony_config_append(zval *out, const HashTable *left, const HashTable *right);
extern bool symfony_config_prototype_final(const zval *prototype, const HashTable *source);
extern bool symfony_config_array_keys_builtin(void);
extern bool symfony_config_prototype(HashTable *out, const HashTable *source, const zval *prototype,
    const zval *key, bool list, bool remove, bool *used_keys);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_values_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, node, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, input, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_prototype_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, node, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, input, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, list, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_prototype_defaults_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, node, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, names, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline bool config_array_input(const zval *node, const zval *input)
{
    return Z_TYPE_P(node) == IS_OBJECT && Z_TYPE_P(input) == IS_ARRAY && !zend_object_is_lazy(Z_OBJ_P(node))
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex;
}

static zend_always_inline void config_values(zval *out, zval *node, zval *input)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(!config_array_input(node, input))) {
        return;
    }
    zend_object *obj = Z_OBJ_P(node);
    if (UNEXPECTED(obj->ce != config_arrays.node && !config_merge_layout(obj->ce))) {
        return;
    }
    const zval *children = OBJ_PROP(obj, config_arrays.offsets[0]);
    bool ignore, remove;
    if (Z_TYPE_P(children) != IS_ARRAY || !config_flag(obj, config_arrays.offsets[2], &ignore)
        || !config_flag(obj, config_arrays.offsets[3], &remove)) {
        return;
    }
    array_init_size(out, zend_hash_num_elements(Z_ARRVAL_P(input)));
    if (!symfony_config_values(Z_ARRVAL_P(out), Z_ARRVAL_P(input), Z_ARRVAL_P(children), ignore, remove)) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
    }
}
BAG_READER_2(symfony_rust_config_values, config_values);

static ZEND_COLD bool config_prototype_layout(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !ce->info.user.filename
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\Config\\Definition\\PrototypedArrayNode")
        || !config_child_file(ce->info.user.filename, ZEND_STRL("/Definition/PrototypedArrayNode.php"))) {
        return false;
    }
#define PROTOTYPE_FIELD(name, dest) do { \
        const zend_property_info *field = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL(name)); \
        if (!field || field->ce != ce || field->hooks || (field->flags & ZEND_ACC_STATIC) \
            || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) { return false; } \
        config_prototypes.dest = field->offset; \
    } while (0)
    PROTOTYPE_FIELD("prototype", prototype);
    PROTOTYPE_FIELD("keyAttribute", key);
    PROTOTYPE_FIELD("removeKeyAttribute", remove);
    PROTOTYPE_FIELD("valuePrototypes", overrides);
#undef PROTOTYPE_FIELD
    config_prototypes.ce = ce;
    return true;
}

static zend_always_inline const zval *config_prototype_key(zval *node, zval *input)
{
    if (UNEXPECTED(!config_array_input(node, input)
        || (Z_OBJCE_P(node) != config_prototypes.ce && !config_prototype_layout(Z_OBJCE_P(node))))) {
        return NULL;
    }
    const zval *key = OBJ_PROP(Z_OBJ_P(node), config_prototypes.key);
    return Z_TYPE_P(key) == IS_NULL || Z_TYPE_P(key) == IS_STRING ? key : NULL;
}

static zend_always_inline void config_prototype_defaults(zval *out, zval *node, zval *names, zval *value)
{
    ZVAL_NULL(out);
    const zval *key = config_prototype_key(node, names);
    if (!key) {
        return;
    }
    array_init_size(out, zend_hash_num_elements(Z_ARRVAL_P(names)));
    if (!symfony_config_prototype_defaults(Z_ARRVAL_P(out), Z_ARRVAL_P(names), value, Z_TYPE_P(key) == IS_STRING)) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
    }
}
BAG_READER_3(symfony_rust_config_prototype_defaults, config_prototype_defaults);

static zend_always_inline void config_append(zval *out, zval *node, zval *left, zval *right)
{
    ZVAL_NULL(out);
    const zval *key = config_prototype_key(node, left);
    if (key && Z_TYPE_P(key) == IS_NULL && Z_TYPE_P(right) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(right))) {
        ZVAL_COPY(out, left);
        return;
    }
    if (key && Z_TYPE_P(key) == IS_NULL && Z_TYPE_P(right) == IS_ARRAY
        && !symfony_config_append(out, Z_ARRVAL_P(left), Z_ARRVAL_P(right))) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
    }
}
BAG_READER_3(symfony_rust_config_append, config_append);

static ZEND_COLD bool config_prototype_frame(void)
{
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    return frame && frame->func && frame->func->common.scope == config_prototypes.ce
        && frame->func->common.function_name && zend_string_equals_literal(frame->func->common.function_name, "normalizeValue");
}

static zend_always_inline void config_prototype(zval *out, zval *node, zval *input, zval *list)
{
    ZVAL_NULL(out);
    const zval *key = config_prototype_key(node, input);
    if (!key || (list && Z_TYPE_P(list) != IS_TRUE && Z_TYPE_P(list) != IS_FALSE)) {
        return;
    }
    zend_object *obj = Z_OBJ_P(node);
    const zval *overrides = OBJ_PROP(obj, config_prototypes.overrides);
    const zval *prototype = OBJ_PROP(obj, config_prototypes.prototype);
    uint8_t kind = config_child_kind(prototype);
    if (!kind || kind > CONFIG_FLOAT || Z_TYPE_P(overrides) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(overrides))) {
        return;
    }
    zval *name = OBJ_PROP(Z_OBJ_P(prototype), config_nodes.layouts[kind - 1].name);
    if (Z_TYPE_P(name) != IS_STRING) {
        return;
    }
    if (list) {
        bool remove, used_keys = false;
        if (!config_flag(obj, config_prototypes.remove, &remove)
            || (Z_TYPE_P(list) == IS_TRUE && !zend_array_is_list(Z_ARRVAL_P(input)))) {
            return;
        }
        array_init_size(out, zend_hash_num_elements(Z_ARRVAL_P(input)));
        bool ok = symfony_config_prototype(Z_ARRVAL_P(out), Z_ARRVAL_P(input), prototype, key,
            Z_TYPE_P(list) == IS_TRUE, remove, &used_keys);
        if (ok && UNEXPECTED(used_keys && !config_prototypes.keys_bound)) {
            /* Let the original call site bind array_keys() before reusing it. */
            config_prototypes.keys_bound = config_prototype_frame() && symfony_config_array_keys_builtin();
            ok = false;
        }
        if (!ok) {
            zval_ptr_dtor(out);
            ZVAL_NULL(out);
            return;
        }
    } else {
        if (!symfony_config_prototype_final(prototype, Z_ARRVAL_P(input))) {
            return;
        }
        /* The first PHP assignment separates the array. Duplication
         * resets an exhausted cursor, even when every value is unchanged. */
        HashTable *source = Z_ARRVAL_P(input);
        if (UNEXPECTED(zend_hash_num_elements(source) && source->nInternalPointer >= source->nNumUsed)) {
            symfony_zend_config_copy(out, source);
        } else {
            ZVAL_COPY(out, input);
        }
    }
    /* setName() is the only observable write. Commit it after all rows
     * succeed, when Rust has released every borrow of the prototype. */
    zend_ulong index;
    zend_string *last;
    ZEND_HASH_REVERSE_FOREACH_KEY(Z_ARRVAL_P(out), index, last) {
        zend_string *next = last ? zend_string_copy(last) : zend_long_to_str((zend_long) index);
        zend_string_release(Z_STR_P(name));
        ZVAL_STR(name, next);
        break;
    } ZEND_HASH_FOREACH_END();
}
BAG_READER_3(symfony_rust_config_prototype, config_prototype);

static zend_always_inline void config_prototype_final(zval *out, zval *node, zval *input)
{
    config_prototype(out, node, input, NULL);
}
BAG_READER_2(symfony_rust_config_prototype_final, config_prototype_final);

extern bool symfony_config_tracking_builtin(void);
extern uint8_t symfony_config_tracking(zval *out, const zend_string *input);
extern uint8_t symfony_config_fresh(const HashTable *resources, const HashTable *skip,
    bool check, const HashTable *cache, zend_long timestamp);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_tracking_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, serialized, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void config_tracking(zval *out, zval *serialized)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(serialized) != IS_STRING || zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults()) {
        return;
    }
    if (UNEXPECTED(!config_resources.tracking_bound)) {
        if (!symfony_config_tracking_builtin()) {
            return;
        }
        zend_execute_data *frame = EG(current_execute_data);
        if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
            frame = frame->prev_execute_data;
        }
        if (frame && frame->func && frame->func->common.scope && frame->func->common.function_name
            && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\Config\\ResourceCheckerConfigCache")
            && zend_string_equals_literal(frame->func->common.function_name, "write")) {
            /* Bind both namespaced calls in the original method on first use. */
            config_resources.tracking_bound = true;
            return;
        }
    }
    if (symfony_config_tracking(out, Z_STR_P(serialized)) == 1) {
        ZVAL_COPY(out, serialized);
    }
}
SINGLE_READER(symfony_rust_config_tracking, config_tracking);

extern bool symfony_directory_builtins(void);
extern bool symfony_directory_times(zval *out, const zend_string *root, const zval *pattern, const zend_long *since);
extern bool symfony_directory_files(zval *out, const zend_string *root, const zval *pattern, size_t skip, const HashTable *excluded);

/* 1 for a match, 0 without one, -1 when PHP must compile the pattern. */
int symfony_zend_cached_match(const zval *pattern, const char *data, size_t length)
{
    zval subject, result;
    ZVAL_STRINGL(&subject, data, length);
    int matched = match_cached(pattern, &subject, &result, NULL) && !EG(exception)
        ? Z_TYPE(result) == IS_LONG && Z_LVAL(result) > 0 : -1;
    zval_ptr_dtor_str(&subject);
    return matched;
}

bool symfony_zend_isset_path(const HashTable *table, const char *data, size_t length)
{
    const zval *value = zend_hash_str_find(table, data, length);
    if (value) {
        ZVAL_DEREF(value);
    }
    return value && Z_TYPE_P(value) != IS_NULL;
}

void symfony_zend_add_path(zval *out, const char *data, size_t length, const zend_long *time)
{
    zval value;
    if (time) {
        ZVAL_LONG(&value, *time);
        zend_hash_str_update(Z_ARRVAL_P(out), data, length, &value);
    } else {
        ZVAL_STRINGL(&value, data, length);
        zend_hash_next_index_insert_new(Z_ARRVAL_P(out), &value);
    }
}

/* PHP keeps other stream wrappers, restricted paths and observed calls. */
static bool directory_access(const zval *root, const zval *pattern)
{
    return Z_TYPE_P(root) == IS_STRING && (Z_TYPE_P(pattern) == IS_STRING || Z_TYPE_P(pattern) == IS_NULL)
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
        && !(PG(open_basedir) && *PG(open_basedir))
        && php_stream_get_url_stream_wrappers_hash() == php_stream_get_url_stream_wrappers_hash_global()
        && symfony_directory_builtins();
}

extern void symfony_cached_entry(zval *out, const zend_string *data, const HashTable *headers);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(cached_entry_args, 0, 2, MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, entries, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, headers, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void cached_entry(zval *out, zval *entries, zval *headers)
{
    ZVAL_NULL(out);
    ZVAL_DEREF(entries);
    ZVAL_DEREF(headers);
    if (Z_TYPE_P(entries) == IS_STRING && Z_TYPE_P(headers) == IS_ARRAY) {
        symfony_cached_entry(out, Z_STR_P(entries), Z_ARRVAL_P(headers));
    }
}
BAG_READER_2(symfony_rust_cached_entry, cached_entry);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(directory_times_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, directory, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, pattern, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, since, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void directory_times(zval *out, zval *root, zval *pattern, zval *since)
{
    ZVAL_NULL(out);
    ZVAL_DEREF(root);
    ZVAL_DEREF(pattern);
    ZVAL_DEREF(since);
    if (!directory_access(root, pattern) || (Z_TYPE_P(since) != IS_LONG && Z_TYPE_P(since) != IS_NULL)) {
        return;
    }
    zval found;
    array_init(&found);
    if (symfony_directory_times(&found, Z_STR_P(root), pattern, Z_TYPE_P(since) == IS_LONG ? &Z_LVAL_P(since) : NULL)) {
        ZVAL_COPY_VALUE(out, &found);
    } else {
        zval_ptr_dtor(&found);
    }
}
BAG_READER_3(symfony_rust_directory_times, directory_times);

extern bool symfony_class_files(zval *out, const zend_class_entry *ce, const HashTable *vendors);

const zend_string *symfony_zend_class_file(const zend_class_entry *ce)
{
    return ce->type == ZEND_USER_CLASS ? ce->info.user.filename : NULL;
}

const zend_class_entry *symfony_zend_class_parent(const zend_class_entry *ce)
{
    return ce->parent;
}

const zend_class_entry *symfony_zend_class_interface(const zend_class_entry *ce, uint32_t index)
{
    return index < ce->num_interfaces ? ce->interfaces[index] : NULL;
}

int symfony_zend_class_trait(const zend_class_entry *ce, uint32_t index, const zend_class_entry **found)
{
    if (index >= ce->num_traits) {
        return 0;
    }
    *found = zend_hash_find_ptr(EG(class_table), ce->trait_names[index].lc_name);
    return *found ? 1 : -1;
}

bool symfony_zend_add_file(zval *files, zend_string *file)
{
    zval value;
    ZVAL_NULL(&value);
    return zend_hash_add(Z_ARRVAL_P(files), file, &value) != NULL;
}

void symfony_zend_remove_file(zval *files, zend_string *file)
{
    zend_hash_del(Z_ARRVAL_P(files), file);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(class_files_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, class, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, vendors, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void class_files(zval *out, zval *name, zval *vendors)
{
    ZVAL_NULL(out);
    ZVAL_DEREF(name);
    ZVAL_DEREF(vendors);
    zval none, found;
    ZVAL_NULL(&none);
    if (Z_TYPE_P(vendors) != IS_ARRAY || !directory_access(name, &none)) {
        return;
    }
    const zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED)) {
        return;
    }
    array_init(&found);
    if (symfony_class_files(&found, ce, Z_ARRVAL_P(vendors))) {
        ZVAL_COPY_VALUE(out, &found);
    } else {
        zval_ptr_dtor(&found);
    }
}
BAG_READER_2(symfony_rust_class_files, class_files);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(directory_files_args, 0, 4, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, directory, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, pattern, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, skip, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, excluded, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_directory_files)
{
    zval *root, *pattern, *excluded, found;
    zend_long skip;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(root)
        Z_PARAM_ZVAL(pattern)
        Z_PARAM_LONG(skip)
        Z_PARAM_ARRAY(excluded)
    ZEND_PARSE_PARAMETERS_END();
    if (skip < 0 || !directory_access(root, pattern)) {
        RETURN_NULL();
    }
    array_init(&found);
    if (symfony_directory_files(&found, Z_STR_P(root), pattern, (size_t) skip, Z_ARRVAL_P(excluded))) {
        RETURN_COPY_VALUE(&found);
    }
    zval_ptr_dtor(&found);
    RETURN_NULL();
}

extern void symfony_composer_candidates(zval *out, const HashTable *classes);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(composer_candidates_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, classes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void composer_candidates(zval *out, zval *classes)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(classes) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_composer_candidates(out, Z_ARRVAL_P(classes));
    }
}
SINGLE_READER(symfony_rust_composer_candidates, composer_candidates);

#define CONFIG_RESOURCE_CLASS(ce, stem) \
    (zend_string_equals_literal((ce)->name, "Symfony\\Component\\Config\\Resource\\" stem) \
        && (ce)->type == ZEND_USER_CLASS && (ce)->info.user.filename \
        && config_child_file((ce)->info.user.filename, ZEND_STRL("/Resource/" stem ".php")))

static bool config_resource_field(zend_class_entry *ce, const char *name, bool is_static, uint32_t *offset)
{
    const zend_property_info *field = zend_hash_str_find_ptr(&ce->properties_info, name, strlen(name));
    if (!field || field->ce != ce || field->hooks || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || !(field->flags & ZEND_ACC_PRIVATE) || ((field->flags & ZEND_ACC_STATIC) != 0) != is_static) {
        return false;
    }
    *offset = field->offset;
    return true;
}

static ZEND_COLD bool config_checker_layout(zend_class_entry *ce)
{
    if (CONFIG_RESOURCE_CLASS(ce, "SkippingResourceChecker")
        && config_resource_field(ce, "skippedResourceTypes", false, &config_resources.skipped_types)) {
        config_resources.skipping = ce;
        return true;
    }
    if (CONFIG_RESOURCE_CLASS(ce, "SelfCheckingResourceChecker")
        && config_resource_field(ce, "cache", true, &config_resources.cache)) {
        config_resources.checker = ce;
        return true;
    }
    return false;
}

enum config_resource_type {
    CONFIG_SKIP = 1, CONFIG_FILE, CONFIG_EXISTS, CONFIG_REFLECTION, CONFIG_CLASS, CONFIG_COMPOSER
};

static ZEND_COLD uint8_t config_resource_layout(zend_class_entry *ce)
{
    uint8_t kind;
    if (CONFIG_RESOURCE_CLASS(ce, "FileResource")) { kind = CONFIG_FILE; }
    else if (CONFIG_RESOURCE_CLASS(ce, "FileExistenceResource")) { kind = CONFIG_EXISTS; }
    else if (CONFIG_RESOURCE_CLASS(ce, "ReflectionClassResource")) { kind = CONFIG_REFLECTION; }
    else if (CONFIG_RESOURCE_CLASS(ce, "ClassExistenceResource")) { kind = CONFIG_CLASS; }
    else if (CONFIG_RESOURCE_CLASS(ce, "ComposerResource")) { kind = CONFIG_COMPOSER; }
    else { return 0; }

    if (kind != CONFIG_COMPOSER && !config_resource_field(ce, kind == CONFIG_REFLECTION ? "className" : "resource",
        false, &config_resources.offsets[kind - CONFIG_FILE])) {
        return 0;
    }
    config_resources.classes[kind - CONFIG_FILE] = ce;
    return kind;
}
#undef CONFIG_RESOURCE_CLASS

uint8_t symfony_zend_config_resource(const zval *entry, const HashTable *skip, bool check, const zend_string **name)
{
    if (UNEXPECTED(Z_TYPE_P(entry) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(entry)))) {
        return 0;
    }
    zend_class_entry *ce = Z_OBJCE_P(entry);
    if (!instanceof_function(ce, config_resources.resource)) {
        return 0;
    }
    if (skip) {
        if (!check || !zend_hash_num_elements(skip)) {
            return CONFIG_SKIP;
        }
        const zval *match = zend_hash_find(skip, ce->name);
        if (match && Z_ISREF_P(match)) {
            return 0;
        }
        if (match && Z_TYPE_P(match) > IS_NULL) {
            return CONFIG_SKIP;
        }
    }
    if (!config_resources.self_checking) {
        return 0;
    }
    if (!instanceof_function(ce, config_resources.self_checking)) {
        return CONFIG_SKIP;
    }
    uint8_t kind = CONFIG_FILE;
    while (kind <= CONFIG_COMPOSER && config_resources.classes[kind - CONFIG_FILE] != ce) {
        ++kind;
    }
    if (UNEXPECTED(kind > CONFIG_COMPOSER)) {
        kind = config_resource_layout(ce);
        if (!kind) {
            return 0;
        }
    }
    if (kind == CONFIG_COMPOSER) {
        *name = ce->name;
    } else {
        const zval *field = OBJ_PROP(Z_OBJ_P(entry), config_resources.offsets[kind - CONFIG_FILE]);
        if (Z_TYPE_P(field) != IS_STRING) {
            return 0;
        }
        *name = Z_STR_P(field);
    }
    return kind;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_fresh_args, 0, 3, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, resources, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, checkers, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, timestamp, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void config_fresh(zval *out, zval *resources, zval *checkers, zval *timestamp)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(resources) != IS_ARRAY || Z_TYPE_P(checkers) != IS_ARRAY || Z_TYPE_P(timestamp) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || !zend_hash_num_elements(Z_ARRVAL_P(checkers)) || zend_hash_num_elements(Z_ARRVAL_P(checkers)) > 2) {
        return;
    }
    /* Accept the two ConfigCache arrangements in order. Traversables and
     * user checkers must retain all supports() and isFresh() calls in PHP. */
    const HashTable *skip = NULL, *cache = NULL;
    bool check = false;
    zval *checker;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(checkers), checker) {
        if (Z_TYPE_P(checker) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(checker)) || check) {
            return;
        }
        zend_class_entry *ce = Z_OBJCE_P(checker);
        if (UNEXPECTED(ce != config_resources.checker && ce != config_resources.skipping && !config_checker_layout(ce))) {
            return;
        }
        if (ce == config_resources.skipping && !skip) {
            const zval *types = OBJ_PROP(Z_OBJ_P(checker), config_resources.skipped_types);
            if (Z_TYPE_P(types) != IS_ARRAY) {
                return;
            }
            skip = Z_ARRVAL_P(types);
        } else if (ce == config_resources.checker) {
            check = true;
            const zval *members = CE_STATIC_MEMBERS(ce);
            if (members && Z_TYPE(members[config_resources.cache]) == IS_ARRAY) {
                cache = Z_ARRVAL(members[config_resources.cache]);
            }
        } else {
            return;
        }
    } ZEND_HASH_FOREACH_END();
    if (UNEXPECTED(!config_resources.resource)) {
        config_resources.resource = zend_hash_str_find_ptr(EG(class_table),
            ZEND_STRL("symfony\\component\\config\\resource\\resourceinterface"));
        if (!config_resources.resource) {
            return;
        }
    }
    if (check && UNEXPECTED(!config_resources.self_checking)) {
        config_resources.self_checking = zend_hash_str_find_ptr(EG(class_table),
            ZEND_STRL("symfony\\component\\config\\resource\\selfcheckingresourceinterface"));
    }
    uint8_t result = symfony_config_fresh(Z_ARRVAL_P(resources), skip, check, cache, Z_LVAL_P(timestamp));
    if (result) {
        ZVAL_BOOL(out, result == 1);
    }
}
BAG_READER_3(symfony_rust_config_fresh, config_fresh);

extern bool symfony_config_builtin(bool group);
extern uint8_t symfony_config_key_site(const zend_string *name);
extern uint8_t symfony_config_keys(HashTable *out, const HashTable *source);
extern bool symfony_config_group(HashTable *out, HashTable *group, const HashTable *source, const HashTable *children);

void symfony_zend_config_add(HashTable *out, const zend_string *name, zend_ulong index, const zval *value)
{
    zval copy;
    ZVAL_COPY(&copy, value);
    if (name) {
        zend_symtable_update(out, (zend_string *) name, &copy);
    } else {
        zend_hash_index_update(out, index, &copy);
    }
}

bool symfony_zend_config_has(const HashTable *children, const zend_string *name, zend_ulong index)
{
    return name ? zend_hash_exists(children, (zend_string *) name) : zend_hash_index_exists(children, index);
}

static ZEND_COLD bool config_normalizer_frame(void)
{
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    return frame && frame->func && frame->func->common.scope && frame->func->common.function_name
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\Config\\Definition\\ArrayNode")
        && zend_string_equals_literal(frame->func->common.function_name, "preNormalize");
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_keys_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void config_keys(zval *result, zval *value)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        ZVAL_NULL(result);
        return;
    }
    const HashTable *source = Z_ARRVAL_P(value);
    if (!zend_hash_num_elements(source)) {
        ZVAL_EMPTY_ARRAY(result);
        return;
    }

    /* PHP rebuilds the array by value, dropping references and resetting both
     * the cursor and append index. Share only when those effects are inert. */
    if (config_key_sites && !source->nInternalPointer && HT_IS_WITHOUT_HOLES(source)) {
        if (HT_IS_PACKED(source) && source->nNextFreeElement == source->nNumUsed) {
            uint32_t i = 0;
            while (i < source->nNumUsed && Z_TYPE(source->arPacked[i]) != IS_REFERENCE) {
                ++i;
            }
            if (i == source->nNumUsed) {
                ZVAL_COPY(result, value);
                return;
            }
        } else if (source->nNumUsed == 1 && !HT_IS_PACKED(source) && source->nNextFreeElement == ZEND_LONG_MIN) {
            const Bucket *one = source->arData;
            if (one->key && Z_TYPE(one->val) != IS_REFERENCE && symfony_config_key_site(one->key) == 1) {
                ZVAL_COPY(result, value);
                return;
            }
        }
    }
    array_init_size(result, zend_hash_num_elements(source));
    uint8_t used = symfony_config_keys(Z_ARRVAL_P(result), source);
    if (UNEXPECTED(used > config_key_sites) && config_normalizer_frame()) {
        /* Each str_contains and str_replace site binds on its own first use. */
        if (symfony_config_builtin(false)) {
            config_key_sites = used;
        }
        zval_ptr_dtor(result);
        ZVAL_NULL(result);
    }
}
SINGLE_READER(symfony_rust_config_keys, config_keys);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(config_group_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, siblings, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_config_group)
{
    zval *value, *key, *siblings;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ZVAL(value)
        Z_PARAM_ZVAL(key)
        Z_PARAM_ZVAL(siblings)
    ZEND_PARSE_PARAMETERS_END();
    if (UNEXPECTED(Z_TYPE_P(value) != IS_ARRAY || Z_TYPE_P(key) != IS_STRING || Z_TYPE_P(siblings) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || zend_symtable_exists(Z_ARRVAL_P(value), Z_STR_P(key)))) {
        RETURN_NULL();
    }
    if (UNEXPECTED(!config_group_ready) && config_normalizer_frame()) {
        config_group_ready = symfony_config_builtin(true);
        RETURN_NULL();
    }
    HashTable *source = Z_ARRVAL_P(value), *children = Z_ARRVAL_P(siblings);
    zval group;
    array_init_size(&group, zend_hash_num_elements(source));
    array_init_size(return_value, 1 + MIN(zend_hash_num_elements(children), zend_hash_num_elements(source)));
    /* Reserve the first position without lending the group to the outer table. */
    zval placeholder;
    ZVAL_NULL(&placeholder);
    zend_symtable_update(Z_ARRVAL_P(return_value), Z_STR_P(key), &placeholder);
    if (!symfony_config_group(Z_ARRVAL_P(return_value), Z_ARRVAL(group), source, children)) {
        zval_ptr_dtor(&group);
        zval_ptr_dtor(return_value);
        RETURN_NULL();
    }
    zend_symtable_update(Z_ARRVAL_P(return_value), Z_STR_P(key), &group);
}

extern bool symfony_invalid_references(zval *result, const HashTable *definitions, const HashTable *aliases,
    const zval *current, const HashTable *values, uint8_t root, uint8_t depth, bool *used_list);
extern bool symfony_invalid_lists_builtin(void);

static ZEND_COLD bool bind_reference(zend_class_entry *ce)
{
    bool typed = zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\TypedReference");
    zend_class_entry *base = typed ? ce->parent : ce;
    if (!base || !zend_string_equals_literal(base->name, "Symfony\\Component\\DependencyInjection\\Reference")
        || !alias_field(base, ZEND_STRL("id"), MAY_BE_STRING, &reference_layout.id)
        || !alias_field(base, ZEND_STRL("invalidBehavior"), MAY_BE_LONG, &reference_layout.behavior)) {
        return false;
    }
    reference_layout.reference = base;
    if (typed) {
        reference_layout.typed = ce;
    }
    return true;
}

const zval *symfony_zend_reference_id(const zval *value, zend_long *behavior, bool *typed)
{
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(object)
        || (object->ce != reference_layout.reference && object->ce != reference_layout.typed && !bind_reference(object->ce)))) {
        return NULL;
    }
    const zval *mode = OBJ_PROP(object, reference_layout.behavior);
    const zval *id = OBJ_PROP(object, reference_layout.id);
    /* A deserialized reference can restore its default in getInvalidBehavior(). */
    if (Z_TYPE_P(mode) != IS_LONG || Z_TYPE_P(id) != IS_STRING) {
        return NULL;
    }
    *behavior = Z_LVAL_P(mode);
    *typed = object->ce == reference_layout.typed;
    return id;
}

static ZEND_COLD bool bind_reference_definition(zend_class_entry *ce)
{
    bool child = zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\ChildDefinition");
    zend_class_entry *base = child ? ce->parent : ce;
    const zend_property_info *arguments = base ? zend_hash_str_find_ptr(&base->properties_info, ZEND_STRL("arguments")) : NULL;
    if (!arguments || arguments->ce != base || arguments->hooks || !(arguments->flags & ZEND_ACC_PROTECTED)
        || (arguments->flags & ZEND_ACC_STATIC) || arguments->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || ZEND_TYPE_PURE_MASK(arguments->type) != MAY_BE_ARRAY
        || !zend_string_equals_literal(base->name, "Symfony\\Component\\DependencyInjection\\Definition")
        || !alias_field(base, ZEND_STRL("synthetic"), MAY_BE_BOOL, &reference_layout.synthetic)
        || !alias_field(base, ZEND_STRL("decoratedService"), MAY_BE_ARRAY | MAY_BE_NULL, &reference_layout.decorated)
        || !alias_field(base, ZEND_STRL("abstract"), MAY_BE_BOOL, &reference_layout.abstract_flag)
        || !alias_field(base, ZEND_STRL("properties"), MAY_BE_ARRAY, &reference_layout.properties)
        || !alias_field(base, ZEND_STRL("calls"), MAY_BE_ARRAY, &reference_layout.calls)
        || !alias_field(base, ZEND_STRL("changes"), MAY_BE_ARRAY, &reference_layout.changes)
        || !alias_field(base, ZEND_STRL("tags"), MAY_BE_ARRAY, &reference_layout.tags)) {
        return false;
    }
    const zend_property_info *fields[] = {
        zend_hash_str_find_ptr(&base->properties_info, ZEND_STRL("innerServiceId")),
        zend_hash_str_find_ptr(&base->properties_info, ZEND_STRL("decorationOnInvalid")),
    };
    for (int i = 0; i < 2; ++i) {
        const zend_property_info *field = fields[i];
        if (!field || field->ce != base || field->hooks || (field->flags & ZEND_ACC_STATIC)
            || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || !(field->flags & ZEND_ACC_PUBLIC)) {
            return false;
        }
    }
    reference_layout.arguments = arguments->offset;
    reference_layout.inner = fields[0]->offset;
    reference_layout.decoration = fields[1]->offset;
    reference_layout.definition = base;
    if (child) {
        reference_layout.child = ce;
    }
    return true;
}

static zend_always_inline zend_object *reference_definition(const zval *value)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT)) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(object)
        || (object->ce != reference_layout.definition && object->ce != reference_layout.child
            && !bind_reference_definition(object->ce)))) {
        return NULL;
    }
    return object;
}

int symfony_zend_reference_available(const zval *value)
{
    zend_object *object = reference_definition(value);
    if (!object) {
        return -1;
    }
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    if (Z_TYPE_P(tags) != IS_ARRAY) {
        return -1;
    }
    const zval *tag = zend_hash_str_find(Z_ARRVAL_P(tags), ZEND_STRL("container.excluded"));
    return !tag || Z_TYPE_P(tag) == IS_NULL ? 1 : Z_ISREF_P(tag) ? -1 : 0;
}

extern bool symfony_reference_skip(bool synthetic, bool abstract_flag, bool excluded, bool pristine);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reference_skip_args, 0, 1, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline bool pristine_reference_array(const zval *value)
{
    if (Z_TYPE_P(value) != IS_ARRAY) {
        return false;
    }
    const HashTable *array = Z_ARRVAL_P(value);
    /* An emptied array can still remember the next integer key. */
    return array == &zend_empty_array
        || (!array->nNumUsed && !array->nInternalPointer && array->nNextFreeElement == ZEND_LONG_MIN);
}

typedef struct {
    int64_t priority;
    const HashTable *entries;
} symfony_pass_group;

extern void symfony_build_parameter_names(zval *out, const HashTable *input);
extern bool symfony_plain_log(const zval *message);
extern bool symfony_log_builtin(void);

void symfony_zend_build_name(zval *out, const Bucket *entry)
{
    if (Z_TYPE_P(out) != IS_ARRAY) {
        array_init_size(out, 4);
    }
    add_next_index_str(out, zend_string_copy(entry->key));
}

static ZEND_COLD bool bind_build_bag(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS) {
        return false;
    }
    zend_class_entry *base = ce;
    if (zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\EnvPlaceholderParameterBag")) {
        base = ce->parent;
    }
    if (!base || !zend_string_equals_literal(base->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\ParameterBag")) {
        return false;
    }
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("parameters"));
    const zend_function *all = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("all"));
    if (!all || all->common.scope != base || !info || info->ce != base || info->hooks
        || !(info->flags & ZEND_ACC_PROTECTED) || (info->flags & ZEND_ACC_STATIC)
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY) {
        return false;
    }
    build_bag.base = base;
    build_bag.child = ce;
    build_bag.parameters = info->offset;
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(build_parameters_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void build_parameters(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *bag = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(bag)
        || (bag->ce != build_bag.base && bag->ce != build_bag.child && !bind_build_bag(bag->ce)))) {
        return;
    }
    const zval *field = OBJ_PROP(bag, build_bag.parameters);
    if (Z_TYPE_P(field) != IS_ARRAY) {
        return;
    }
    const HashTable *input = Z_ARRVAL_P(field);
    if (HT_IS_PACKED(input) || !zend_hash_num_elements(input)) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    if (input->nNumUsed != input->nNumOfElements) {
        return;
    }
    symfony_build_parameter_names(out, input);
    if (Z_TYPE_P(out) == IS_NULL) {
        ZVAL_EMPTY_ARRAY(out);
    }
}
SINGLE_READER(symfony_rust_build_parameters, build_parameters);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(plain_log_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, message, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static ZEND_COLD void bind_log_lookup(void)
{
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (frame && frame->func && frame->func->common.scope && frame->func->common.function_name
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\ContainerBuilder")
        && zend_string_equals_literal(frame->func->common.function_name, "log") && symfony_log_builtin()) {
        build_bag.log_bound = true;
    }
}

static zend_always_inline void plain_log(zval *out, zval *value)
{
    ZVAL_FALSE(out);
    if (UNEXPECTED(Z_TYPE_P(value) != IS_STRING || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    if (Z_STRLEN_P(value) < 38) {
        ZVAL_TRUE(out);
    } else if (UNEXPECTED(!build_bag.log_bound)) {
        /* Let PHP bind the namespaced stripos call for the first long message. */
        bind_log_lookup();
    } else {
        ZVAL_BOOL(out, symfony_plain_log(value));
    }
}
SINGLE_READER(symfony_rust_plain_log, plain_log);

extern bool symfony_pass_builtins(void);
extern void symfony_order_passes(zval *out, const zval *merge, const HashTable **phases, size_t count, const HashTable *extensions);

void symfony_zend_emit_passes(zval *out, const zval *merge, const symfony_pass_group *groups, size_t count, uint32_t size)
{
    if (!size) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    if (!merge && count == 1) {
        const HashTable *only = groups[0].entries;
        if (only->nInternalPointer == 0 && only->nNextFreeElement == size) {
            ZVAL_ARR(out, (HashTable *) only);
            Z_TRY_ADDREF_P(out);
            return;
        }
    }
    zend_array *list = zend_new_array(size);
    zend_hash_real_init_packed(list);
    ZEND_HASH_FILL_PACKED(list) {
        if (merge) {
            GC_ADDREF(Z_OBJ_P(merge));
            ZEND_HASH_FILL_SET(merge);
            ZEND_HASH_FILL_NEXT();
        }
        for (size_t i = 0; i < count; ++i) {
            const HashTable *entries = groups[i].entries;
            for (uint32_t j = 0; j < entries->nNumUsed; ++j) {
                zval *pass = &entries->arPacked[j];
                Z_ADDREF_P(pass);
                ZEND_HASH_FILL_SET(pass);
                ZEND_HASH_FILL_NEXT();
            }
        }
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(out, list);
}

void symfony_zend_extension_plan(zval *out, const uint8_t *mask, size_t len)
{
    zval passes;
    ZVAL_COPY_VALUE(&passes, out);
    array_init_size(out, 2);
    add_next_index_zval(out, &passes);
    add_next_index_str(out, len == 1 ? ZSTR_CHAR(mask[0]) : zend_string_init((const char *) mask, len, false));
}

static bool bind_pass_config(zend_class_entry *ce)
{
    if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Compiler\\PassConfig")
        || !alias_field(ce, ZEND_STRL("mergePass"), 0, &pass_config.merge)
        || !alias_field(ce, ZEND_STRL("beforeOptimizationPasses"), MAY_BE_ARRAY, &pass_config.phase[0])
        || !alias_field(ce, ZEND_STRL("optimizationPasses"), MAY_BE_ARRAY, &pass_config.phase[1])
        || !alias_field(ce, ZEND_STRL("beforeRemovingPasses"), MAY_BE_ARRAY, &pass_config.phase[2])
        || !alias_field(ce, ZEND_STRL("removingPasses"), MAY_BE_ARRAY, &pass_config.phase[3])
        || !alias_field(ce, ZEND_STRL("afterRemovingPasses"), MAY_BE_ARRAY, &pass_config.phase[4])) {
        return false;
    }
    pass_config.owner = ce;
    return true;
}

static ZEND_COLD bool bind_pass_builtins(bool full)
{
    if (!symfony_pass_builtins()) {
        return false;
    }
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (frame && frame->func && frame->func->common.scope && frame->func->common.function_name
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\Compiler\\PassConfig")) {
        /* PHP must bind array_merge at both sites and krsort on the first nonempty phase. */
        if (full && zend_string_equals_literal(frame->func->common.function_name, "getPasses")) {
            pass_config.merged = true;
            return false;
        }
        if (!full && zend_string_equals_literal(frame->func->common.function_name, "sortPasses")) {
            pass_config.sorted = true;
            return false;
        }
    }
    return true;
}

static zend_always_inline void ordered_config(zval *out, zend_object *config, const HashTable *extensions)
{
    const HashTable *phases[5];
    const zval *merge = OBJ_PROP(config, pass_config.merge);
    if (Z_TYPE_P(merge) != IS_OBJECT) {
        return;
    }
    for (size_t i = 0; i < 5; ++i) {
        const zval *phase = OBJ_PROP(config, pass_config.phase[i]);
        // addPass() aliases the phase property while appending a pass.
        ZVAL_DEREF(phase);
        if (Z_TYPE_P(phase) != IS_ARRAY) {
            return;
        }
        phases[i] = Z_ARRVAL_P(phase);
    }
    symfony_order_passes(out, merge, phases, 5, extensions);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(compiler_passes_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, passes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void compiler_passes(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    if (Z_TYPE_P(value) == IS_ARRAY) {
        if (pass_config.sorted || bind_pass_builtins(false)) {
            const HashTable *phase = Z_ARRVAL_P(value);
            symfony_order_passes(out, NULL, &phase, 1, NULL);
        }
        return;
    }
    if (Z_TYPE_P(value) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(value))) {
        return;
    }
    zend_object *config = Z_OBJ_P(value);
    if ((config->ce != pass_config.owner && !bind_pass_config(config->ce))
        || ((!pass_config.merged || !pass_config.sorted) && !bind_pass_builtins(true))) {
        return;
    }
    ordered_config(out, config, NULL);
}
SINGLE_READER(symfony_rust_compiler_passes, compiler_passes);

static ZEND_COLD bool bind_extension_builder(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\ContainerBuilder")
        || !alias_field(ce, ZEND_STRL("extensions"), MAY_BE_ARRAY, &pass_config.extensions)
        || !alias_field(ce, ZEND_STRL("compiler"), 0, &pass_config.compiler_slot)) {
        return false;
    }
    pass_config.builder = ce;
    return true;
}

static ZEND_COLD bool bind_extension_compiler(zend_class_entry *ce)
{
    const zend_function *search = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("in_array"));
    if (!search || search->type != ZEND_INTERNAL_FUNCTION) {
        return false;
    }
    if (ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Compiler\\Compiler")
        || !alias_field(ce, ZEND_STRL("passConfig"), 0, &pass_config.config_slot)) {
        return false;
    }
    zend_class_entry *contract = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\compiler\\compilerpassinterface"));
    if (!contract || !(contract->ce_flags & ZEND_ACC_LINKED) || !(contract->ce_flags & ZEND_ACC_INTERFACE)) {
        return false;
    }
    pass_config.contract = contract;
    pass_config.compiler = ce;
    return true;
}

bool symfony_zend_compiler_extension(const zval *value)
{
    return instanceof_function(Z_OBJCE_P(value), pass_config.contract);
}

extern uint8_t symfony_runtime_resolution(zval *out, const zend_object *builder, const HashTable *arguments, const HashTable *local,
    const HashTable *privates, const HashTable *shared);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(runtime_resolution_args, 0, 3, MAY_BE_ARRAY | MAY_BE_TRUE | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, arguments, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, inlineServices, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void runtime_resolution(zval *out, zval *container, zval *arguments, zval *local)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT || Z_TYPE_P(arguments) != IS_ARRAY || Z_TYPE_P(local) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *builder = Z_OBJ_P(container);
    if (UNEXPECTED(zend_object_is_lazy(builder)
        || (builder->ce != alias_layout.builder && !bind_builder_aliases(builder->ce))
        || (builder->ce != container_slots.owner && !container_layout(builder->ce))
        || container_slots.privates == ZEND_VIRTUAL_PROPERTY_OFFSET)) {
        return;
    }
    const zval *privates = OBJ_PROP(builder, container_slots.privates);
    const zval *shared = OBJ_PROP(builder, container_slots.services);
    if (UNEXPECTED(Z_TYPE_P(privates) != IS_ARRAY || Z_TYPE_P(shared) != IS_ARRAY)) {
        return;
    }
    zval values;
    ZVAL_NULL(&values);
    uint8_t action = symfony_runtime_resolution(&values, builder, Z_ARRVAL_P(arguments), Z_ARRVAL_P(local),
        Z_ARRVAL_P(privates), Z_ARRVAL_P(shared));
    if (action == 1) {
        ZVAL_TRUE(out);
    } else if (action == 2 || action == 3) {
        array_init_size(out, 2);
        add_index_zval(out, action - 2, &values);
    } else if (action == 4) {
        const HashTable *table = Z_ARRVAL_P(arguments);
        uint32_t last = table->nNumUsed - 1;
        if (HT_IS_PACKED(table)) {
            ZVAL_LONG(out, last);
        } else if (table->arData[last].key) {
            ZVAL_STR_COPY(out, table->arData[last].key);
        } else {
            ZVAL_LONG(out, (zend_long) table->arData[last].h);
        }
    }
}
BAG_READER_3(symfony_rust_runtime_resolution, runtime_resolution);

extern void symfony_extension_overrides(zval *out, const HashTable *current,
    const HashTable *definitions, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(extension_overrides_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, current, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void extension_overrides(zval *out, zval *current, zval *definitions, zval *aliases)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(current) == IS_ARRAY && Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(aliases) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_extension_overrides(out, Z_ARRVAL_P(current), Z_ARRVAL_P(definitions), Z_ARRVAL_P(aliases));
    }
}
BAG_READER_3(symfony_rust_extension_overrides, extension_overrides);

extern void symfony_extension_merge(zval *out, const HashTable *definitions, const HashTable *aliases,
    const HashTable *current, const HashTable *targets, const HashTable *removed);

bool symfony_zend_merge_definition(const zval *value)
{
    return Z_TYPE_P(value) == IS_OBJECT
        && (Z_OBJCE_P(value) == alias_layout.definition || definition_result(Z_OBJCE_P(value)));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(extension_merge_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, container, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline bool merge_maps(zval *container, const HashTable **current,
    const HashTable **targets, const HashTable **removed)
{
    if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return false;
    }
    zend_object *builder = Z_OBJ_P(container);
    if (zend_object_is_lazy(builder)
        || (builder->ce != alias_layout.builder && !bind_builder_aliases(builder->ce))) {
        return false;
    }
    if (UNEXPECTED(!alias_layout.removed)) {
        if (!builder->ce->parent || !alias_field(builder->ce->parent, ZEND_STRL("compiled"), MAY_BE_BOOL, &alias_layout.compiled)
            || !alias_field(builder->ce, ZEND_STRL("removedIds"), MAY_BE_ARRAY, &alias_layout.removed)) {
            return false;
        }
    }
    const zval *definitions = OBJ_PROP(builder, alias_layout.definitions);
    const zval *aliases = OBJ_PROP(builder, alias_layout.aliases);
    const zval *ids = OBJ_PROP(builder, alias_layout.removed);
    if (Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(aliases) != IS_ARRAY || Z_TYPE_P(ids) != IS_ARRAY
        || Z_TYPE_P(OBJ_PROP(builder, alias_layout.compiled)) != IS_FALSE) {
        return false;
    }
    *current = Z_ARRVAL_P(definitions);
    *targets = Z_ARRVAL_P(aliases);
    *removed = Z_ARRVAL_P(ids);
    return true;
}

/* Releasing an object with nested values, dynamic properties or a WeakMap
 * entry can call back into the builder before the next definition. */
bool symfony_zend_plain_displacement(const zval *value)
{
    if (Z_TYPE_P(value) != IS_OBJECT) {
        return false;
    }
    zend_object *obj = Z_OBJ_P(value);
    if (zend_object_is_lazy(obj) || obj->properties || obj->ce->destructor || (GC_FLAGS(obj) & IS_OBJ_WEAKLY_REFERENCED)
        || (obj->ce != reference_layout.definition && obj->ce != validity_layout.owner && obj->ce != alias_layout.alias
            && !bind_alias(obj->ce) && !bind_validity_definition(obj->ce))) {
        return false;
    }
    for (int i = 0; i < obj->ce->default_properties_count; ++i) {
        const zval *slot = &obj->properties_table[i];
        if (Z_TYPE_P(slot) == IS_ARRAY) {
            if (zend_hash_num_elements(Z_ARRVAL_P(slot))) {
                zval *member;
                ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(slot), member) {
                    if (Z_TYPE_P(member) > IS_STRING) {
                        return false;
                    }
                } ZEND_HASH_FOREACH_END();
            }
        } else if (Z_TYPE_P(slot) > IS_STRING) {
            return false;
        }
    }
    return true;
}

static zend_always_inline bool empty_parent_services(zend_object *builder)
{
    if (builder->ce != container_slots.owner && !container_layout(builder->ce)) {
        return false;
    }
    const uint32_t maps[] = {container_slots.aliases, container_slots.services, container_slots.files, container_slots.methods};
    for (size_t i = 0; i < sizeof(maps) / sizeof(*maps); ++i) {
        const zval *slot = OBJ_PROP(builder, maps[i]);
        if (Z_TYPE_P(slot) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(slot))) {
            return false;
        }
    }
    return true;
}

bool symfony_zend_alias_loaded(void)
{
    if (alias_layout.alias) {
        return true;
    }
    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("symfony\\component\\dependencyinjection\\alias"));
    return ce && (ce->ce_flags & ZEND_ACC_LINKED) && bind_alias(ce);
}

static zend_always_inline bool import_setter_builtins(void)
{
    /* Recheck after a bundle declares functions, including a namespaced
     * strcspn. Missing or replaced builtins must run the original setter. */
    if (UNEXPECTED(alias_layout.setter_functions != EG(function_table)->nNumUsed)) {
        const zend_function *type = zend_fetch_function_str(ZEND_STRL("is_string"));
        const zend_function *length = zend_fetch_function_str(ZEND_STRL("strlen"));
        const zend_function *check = zend_fetch_function_str(ZEND_STRL("strcspn"));
        if (!type || type->type != ZEND_INTERNAL_FUNCTION || !length || length->type != ZEND_INTERNAL_FUNCTION
            || !check || check->type != ZEND_INTERNAL_FUNCTION
            || zend_fetch_function_str(ZEND_STRL("symfony\\component\\dependencyinjection\\strcspn"))) {
            return false;
        }
        alias_layout.setter_functions = EG(function_table)->nNumUsed;
    }
    return true;
}

extern uint8_t symfony_bulk_definitions(const HashTable *incoming, const HashTable *definitions,
    const HashTable *aliases, const HashTable *removed);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(bulk_definitions_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, container, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void bulk_definitions(zval *out, zval *container, zval *definitions)
{
    const HashTable *current, *targets, *removed;
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && merge_maps(container, &current, &targets, &removed) && import_setter_builtins()) {
        uint8_t mode = symfony_bulk_definitions(Z_ARRVAL_P(definitions), current, targets, removed);
        if (mode) {
            ZVAL_BOOL(out, mode == 1);
        }
    }
}
BAG_READER_2(symfony_rust_bulk_definitions, bulk_definitions);

extern uint8_t symfony_alias_imports(const HashTable *incoming, const HashTable *definitions,
    const HashTable *aliases, const HashTable *removed);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(alias_imports_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, container, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void alias_imports(zval *out, zval *container, zval *aliases)
{
    const HashTable *current, *targets, *removed;
    ZVAL_NULL(out);
    if (Z_TYPE_P(aliases) == IS_ARRAY && merge_maps(container, &current, &targets, &removed) && import_setter_builtins()) {
        uint8_t mode = symfony_alias_imports(Z_ARRVAL_P(aliases), current, targets, removed);
        if (mode) {
            ZVAL_BOOL(out, mode == 1);
        }
    }
}
BAG_READER_2(symfony_rust_alias_imports, alias_imports);

extern uint8_t symfony_definition_imports(const HashTable *incoming, const HashTable *current,
    const HashTable *aliases, const HashTable *removed, bool empty_parent);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(definition_imports_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, container, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void definition_imports(zval *out, zval *container, zval *definitions)
{
    const HashTable *current, *targets, *removed;
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && merge_maps(container, &current, &targets, &removed)) {
        uint8_t mode = symfony_definition_imports(Z_ARRVAL_P(definitions), current, targets, removed,
            empty_parent_services(Z_OBJ_P(container)));
        if (mode) {
            ZVAL_BOOL(out, mode == 1);
        }
    }
}
BAG_READER_2(symfony_rust_definition_imports, definition_imports);

static zend_always_inline void extension_merge(zval *out, zval *container, zval *definitions, zval *aliases)
{
    const HashTable *current, *targets, *removed;
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(aliases) == IS_ARRAY && merge_maps(container, &current, &targets, &removed)) {
        symfony_extension_merge(out, Z_ARRVAL_P(definitions), Z_ARRVAL_P(aliases), current, targets, removed);
    }
}
BAG_READER_3(symfony_rust_extension_merge, extension_merge);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(extension_passes_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, container, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void extension_passes(zval *out, zval *container)
{
    ZVAL_NULL(out);
    /* Let getCompiler() initialize the compiler and getPasses() bind PHP
       functions before borrowing the builder's ordinary private fields. */
    if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT || !pass_config.sorted || !pass_config.merged
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *builder = Z_OBJ_P(container);
    if (zend_object_is_lazy(builder)
        || (builder->ce != pass_config.builder && !bind_extension_builder(builder->ce))) {
        return;
    }
    const zval *compiler = OBJ_PROP(builder, pass_config.compiler_slot);
    const zval *extensions = OBJ_PROP(builder, pass_config.extensions);
    if (Z_TYPE_P(extensions) != IS_ARRAY || Z_TYPE_P(compiler) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(compiler))
        || (Z_OBJCE_P(compiler) != pass_config.compiler && !bind_extension_compiler(Z_OBJCE_P(compiler)))) {
        return;
    }
    const zval *config = OBJ_PROP(Z_OBJ_P(compiler), pass_config.config_slot);
    if (Z_TYPE_P(config) != IS_OBJECT || Z_OBJCE_P(config) != pass_config.owner || zend_object_is_lazy(Z_OBJ_P(config))) {
        return;
    }
    ordered_config(out, Z_OBJ_P(config), Z_ARRVAL_P(extensions));
}
SINGLE_READER(symfony_rust_extension_passes, extension_passes);

extern void symfony_pass_resource_plan(zval *out, const HashTable *list);
extern bool symfony_pass_resource_builtins(void);

bool symfony_zend_ordinary_pass(const zval *value)
{
    const zend_class_entry *ce = Z_OBJCE_P(value);
    return !zend_object_is_lazy(Z_OBJ_P(value)) && ce->type == ZEND_USER_CLASS
        && ce->num_interfaces == 1 && zend_string_equals_literal(ce->interfaces[0]->name,
            "Symfony\\Component\\DependencyInjection\\Compiler\\CompilerPassInterface");
}

static zend_always_inline void pass_resource_plan(zval *out, zval *passes)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(passes) == IS_ARRAY && !ZEND_OBSERVER_ENABLED
        && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_pass_resource_plan(out, Z_ARRVAL_P(passes));
    }
}
SINGLE_READER(symfony_rust_pass_resource_plan, pass_resource_plan);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reusable_pass_resource_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, resource, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void reusable_pass_resource(zval *out, zval *resource)
{
    ZVAL_BOOL(out, Z_TYPE_P(resource) == IS_OBJECT && !zend_object_is_lazy(Z_OBJ_P(resource))
        && zend_string_equals_literal(Z_OBJCE_P(resource)->name, "Symfony\\Component\\Config\\Resource\\FileResource")
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
        && !(PG(open_basedir) && *PG(open_basedir))
        && php_stream_get_url_stream_wrappers_hash() == php_stream_get_url_stream_wrappers_hash_global()
        && symfony_pass_resource_builtins());
}
SINGLE_READER(symfony_rust_reusable_pass_resource, reusable_pass_resource);

extern bool symfony_argument_match_builtin(void);
extern int symfony_checked_arguments(const zval *arguments, const zval *calls);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(checked_arguments_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void checked_arguments(zval *out, zval *value)
{
    ZVAL_FALSE(out);
    if (UNEXPECTED(zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults())) {
        return;
    }
    zend_object *definition = reference_definition(value);
    if (!definition) {
        return;
    }
    const zval *arguments = OBJ_PROP(definition, reference_layout.arguments);
    const zval *calls = OBJ_PROP(definition, reference_layout.calls);
    if (Z_TYPE_P(arguments) != IS_ARRAY || Z_TYPE_P(calls) != IS_ARRAY) {
        return;
    }
    int sites = symfony_checked_arguments(arguments, calls);
    if (sites < 0) {
        return;
    }
    if (UNEXPECTED(sites & ~reference_layout.argument_sites)) {
        if (!symfony_argument_match_builtin()) {
            return;
        }
        const zend_execute_data *frame = EG(current_execute_data);
        if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
            frame = frame->prev_execute_data;
        }
        if (frame && frame->func && frame->func->common.scope && frame->func->common.function_name
            && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\Compiler\\CheckArgumentsValidityPass")
            && zend_string_equals_literal(frame->func->common.function_name, "processValue")) {
            /* Bind each namespaced preg_match at its original PHP site on first use. */
            reference_layout.argument_sites |= sites;
            return;
        }
    }
    ZVAL_TRUE(out);
}
SINGLE_READER(symfony_rust_checked_arguments, checked_arguments);

extern void symfony_resolve_factory_class(zval *out, const zval *factory, const zval *class_name,
    const zval *arguments, const zval *properties, const zval *calls, const zval *configurator);

static ZEND_COLD bool bind_factory_fields(void)
{
    zend_class_entry *ce = reference_layout.definition;
    if (!alias_field(ce, ZEND_STRL("factory"), MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL, &reference_layout.factory)
        || !alias_field(ce, ZEND_STRL("bindings"), MAY_BE_ARRAY, &reference_layout.bindings)
        || !alias_field(ce, ZEND_STRL("class"), MAY_BE_STRING | MAY_BE_NULL, &reference_layout.class_name)
        || !alias_field(ce, ZEND_STRL("configurator"), MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL, &reference_layout.configurator)) {
        return false;
    }
    reference_layout.factory_bound = true;
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(factory_class_args, 0, 1, MAY_BE_ARRAY | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

extern bool symfony_positional_definition(const zval *arguments, const zval *properties,
    const zval *calls, const zval *factory, const zval *configurator);

extern void symfony_definition_arguments(zval *out, const zend_arg_info *parameters,
    uint32_t count, bool variadic, const HashTable *arguments);

static zend_always_inline void definition_arguments(zval *out, zval *signature, zval *arguments)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(signature) != IS_OBJECT || Z_TYPE_P(arguments) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex || zend_execute_internal
        || zend_object_is_lazy(Z_OBJ_P(signature)) || Z_OBJCE_P(signature) == zend_ce_closure) {
        return;
    }
    const zend_function *fn = named_signature(Z_OBJ_P(signature));
    if (!fn || fn->type != ZEND_USER_FUNCTION || !fn->common.arg_info
        || (fn->common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE)) {
        return;
    }
    symfony_definition_arguments(out, fn->common.arg_info, fn->common.num_args,
        (fn->common.fn_flags & ZEND_ACC_VARIADIC) != 0, Z_ARRVAL_P(arguments));
}
BAG_READER_2(symfony_rust_definition_arguments, definition_arguments);

extern bool symfony_definition_children_unchanged(const zval *arguments, const zval *properties,
    const zval *calls, const zval *factory, const zval *configurator, bool allow_typed);
typedef struct {
    const zend_string *key, *name;
    uint8_t flags;
} symfony_reflected_method;

extern bool symfony_inherited_methods(symfony_reflected_method *rows, size_t count, bool first);

static zend_always_inline bool reserve_methods(zval *out, symfony_reflected_method *rows, size_t count, bool first)
{
    if (!symfony_inherited_methods(rows, count, first)) {
        return false;
    }
    zval used;
    ZVAL_TRUE(&used);
    for (size_t i = 0; i < count; ++i) {
        if (rows[i].key) {
            zend_hash_add_new(Z_ARRVAL_P(out), (zend_string *) rows[i].key, &used);
        }
    }
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(inherited_methods_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, class, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void inherited_methods(zval *out, zval *class_name)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(class_name) != IS_STRING || ZEND_OBSERVER_ENABLED
        || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(class_name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    /* Reflection adds a synthetic __invoke method to Closure. */
    if (!ce || ce == zend_ce_closure || !(ce->ce_flags & ZEND_ACC_LINKED)) {
        return;
    }

    if (!zend_hash_num_elements(&ce->function_table)) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }

    /* Bound the scratch space even for very large application containers. */
    symfony_reflected_method rows[64];
    size_t count = 0;
    bool first = true;
    zend_string *key;
    zend_function *fn;
    array_init_size(out, zend_hash_num_elements(&ce->function_table));
    ZEND_HASH_MAP_FOREACH_STR_KEY_PTR(&ce->function_table, key, fn) {
        if (UNEXPECTED(!key || !fn || !fn->common.function_name)) {
            goto fallback;
        }
        uint32_t flags = fn->common.fn_flags;
        rows[count++] = (symfony_reflected_method) {
            key, fn->common.function_name,
            ((flags & (ZEND_ACC_PPP_MASK | ZEND_ACC_ABSTRACT | ZEND_ACC_FINAL | ZEND_ACC_STATIC)) ? 1 : 0)
                | ((flags & ZEND_ACC_PRIVATE) ? 2 : 0) | (fn->common.scope == ce ? 4 : 0)
        };
        if (count == sizeof(rows) / sizeof(*rows)) {
            if (!reserve_methods(out, rows, count, first)) {
                goto fallback;
            }
            first = false;
            count = 0;
        }
    } ZEND_HASH_FOREACH_END();
    if (!count || reserve_methods(out, rows, count, first)) {
        return;
    }

fallback:
    zval_ptr_dtor(out);
    ZVAL_NULL(out);
}
SINGLE_READER(symfony_rust_inherited_methods, inherited_methods);

/* The caller has checked that this table is dense and mixed. A zval
 * returned by the lookup is the first field of a bucket in arData. */
uint32_t symfony_zend_alias_position(const HashTable *aliases, const zval *id)
{
    const zval *target = symfony_zend_service_entry(aliases, id);
    return target ? (uint32_t) ((const Bucket *) target - aliases->arData) : aliases->nNumUsed;
}

const zval *symfony_zend_dump_alias(const zval *value, bool *deprecated)
{
    const zval *id = symfony_zend_alias_id(value, false);
    if (!id) {
        return NULL;
    }
    const zval *info = OBJ_PROP(Z_OBJ_P(value), alias_layout.deprecation);
    if (UNEXPECTED(Z_TYPE_P(info) != IS_ARRAY)) {
        return NULL;
    }
    *deprecated = zend_hash_num_elements(Z_ARRVAL_P(info)) != 0;
    return id;
}

extern void symfony_alias_entries(zval *result, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(alias_entries_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void alias_entries(zval *out, zval *aliases)
{
    ZVAL_NULL(out);
    if (EXPECTED(Z_TYPE_P(aliases) == IS_ARRAY && !ZEND_OBSERVER_ENABLED
        && !zend_execute_internal && zend_execute_ex == execute_ex)) {
        symfony_alias_entries(out, Z_ARRVAL_P(aliases));
    }
}
SINGLE_READER(symfony_rust_alias_entries, alias_entries);

extern void symfony_inline_graph(zval *out, const HashTable *aliases, const zval *definition, bool min_bound);

const zval *symfony_zend_proxy_fields(const zval *value, bool *lazy);

bool symfony_zend_inline_fields(const zval *value, const zval **fields)
{
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.definition
        || (!reference_layout.factory_bound && !bind_factory_fields())) {
        return false;
    }
    fields[0] = OBJ_PROP(object, reference_layout.arguments);
    fields[1] = OBJ_PROP(object, reference_layout.factory);
    fields[2] = OBJ_PROP(object, reference_layout.properties);
    fields[3] = OBJ_PROP(object, reference_layout.calls);
    fields[4] = OBJ_PROP(object, reference_layout.configurator);
    // PHP may skip the arguments of a lazy Closure::fromCallable factory.
    if (Z_TYPE_P(fields[1]) == IS_ARRAY) {
        const zval *target = zend_hash_index_find(Z_ARRVAL_P(fields[1]), 0);
        if (target && Z_ISREF_P(target)) {
            return false;
        }
        if (target && Z_TYPE_P(target) == IS_STRING && zend_string_equals_literal(Z_STR_P(target), "Closure")) {
            /* A non-lazy Closure always visits its arguments. Other classes
             * may defer the service lookup until the callable is invoked. */
            const zval *name = OBJ_PROP(object, reference_layout.class_name);
            bool lazy;
            if (Z_TYPE_P(name) != IS_STRING || !zend_string_equals_literal(Z_STR_P(name), "Closure")
                || !symfony_zend_proxy_fields(value, &lazy) || lazy) {
                return false;
            }
        }
    }
    return true;
}

typedef struct {
    const zval *value;
    uintptr_t identity;
    int64_t count;
} symfony_inline_definition;

typedef struct {
    const zval *id;
    int64_t count, behavior;
    bool constructor;
} symfony_inline_call;

void symfony_zend_inline_result(zval *out, const symfony_inline_definition *definitions, size_t count,
    const symfony_inline_call *calls, size_t call_count)
{
    zval objects, services;
    array_init_size(&objects, count);
    for (size_t i = 0; i < count; ++i) {
        zval item, copy;
        array_init_size(&item, 2);
        ZVAL_COPY(&copy, definitions[i].value);
        add_next_index_zval(&item, &copy);
        add_next_index_long(&item, definitions[i].count);
        add_next_index_zval(&objects, &item);
    }
    array_init_size(&services, call_count);
    for (size_t i = 0; i < call_count; ++i) {
        zval item;
        array_init_size(&item, 3);
        add_next_index_long(&item, calls[i].count);
        add_next_index_long(&item, calls[i].behavior);
        add_next_index_bool(&item, calls[i].constructor);
        zend_symtable_update(Z_ARRVAL(services), Z_STR_P(calls[i].id), &item);
    }
    array_init_size(out, 2);
    add_next_index_zval(out, &objects);
    add_next_index_zval(out, &services);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(inline_graph_args, 0, 3, MAY_BE_TRUE | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, minBound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void inline_graph(zval *out, zval *builder, zval *definition, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(definition) != IS_OBJECT
        || (Z_TYPE_P(bound) != IS_TRUE && Z_TYPE_P(bound) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *owner = Z_OBJ_P(builder);
    if (zend_object_is_lazy(owner) || (owner->ce != alias_layout.builder && !bind_builder_aliases(owner->ce))) {
        return;
    }
    const zval *map = OBJ_PROP(owner, alias_layout.aliases);
    if (Z_TYPE_P(map) == IS_ARRAY) {
        symfony_inline_graph(out, Z_ARRVAL_P(map), definition, Z_TYPE_P(bound) == IS_TRUE);
    }
}
BAG_READER_3(symfony_rust_inline_graph, inline_graph);

static ZEND_COLD bool bind_inline_dumper(zend_class_entry *ce)
{
    if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Dumper\\PhpDumper")
        || !ce->parent || !zend_string_equals_literal(ce->parent->name, "Symfony\\Component\\DependencyInjection\\Dumper\\Dumper")
        || !alias_field(ce, ZEND_STRL("singleUsePrivateIds"), MAY_BE_ARRAY, &inline_slots.single)
        || !alias_field(ce, ZEND_STRL("serviceIdToMethodNameMap"), MAY_BE_ARRAY, &inline_slots.methods)
        || !alias_field(ce, ZEND_STRL("asFiles"), MAY_BE_BOOL, &inline_slots.files)
        || !alias_field(ce, ZEND_STRL("inlineFactories"), MAY_BE_BOOL, &inline_slots.factories)
        || !alias_field(ce, ZEND_STRL("hotPathTag"), MAY_BE_STRING, &inline_slots.tag)
        || !alias_field(ce, ZEND_STRL("locatedIds"), MAY_BE_ARRAY, &inline_slots.located)
        || !alias_field(ce, ZEND_STRL("exportedVariables"), MAY_BE_ARRAY, &inline_slots.exported)
        || !alias_field(ce, ZEND_STRL("targetDirRegex"), MAY_BE_STRING | MAY_BE_NULL, &inline_slots.directory)
        || !alias_field(ce, ZEND_STRL("referenceVariables"), MAY_BE_ARRAY | MAY_BE_NULL, &inline_slots.reserved)
        || !alias_field(ce, ZEND_STRL("serviceCalls"), MAY_BE_ARRAY | MAY_BE_NULL, &inline_slots.calls)
        || !alias_field(ce, ZEND_STRL("circularReferences"), MAY_BE_ARRAY, &inline_slots.circular)) {
        return false;
    }
    const zend_property_info *field = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("container"));
    if (!field || field->ce != ce->parent || field->hooks || !(field->flags & ZEND_ACC_PROTECTED)
        || (field->flags & ZEND_ACC_STATIC) || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    inline_slots.container = field->offset;
    field = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("definitionVariables"));
    if (!field || field->ce != ce || field->hooks || !(field->flags & ZEND_ACC_PRIVATE)
        || (field->flags & ZEND_ACC_STATIC) || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    inline_slots.locals = field->offset;
    /* A dumper from a release without directory plans still supports the other readers. */
    if (!alias_field(ce, ZEND_STRL("targetDirPlan"), MAY_BE_ARRAY | MAY_BE_NULL, &inline_slots.plan)
        || !alias_field(ce, ZEND_STRL("targetDirMaxMatches"), MAY_BE_LONG, &inline_slots.depth)) {
        inline_slots.plan = 0;
    }
    inline_slots.dumper = ce;
    return true;
}

int symfony_zend_inline_shared(const zval *value)
{
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.definition) {
        return -1;
    }
    if (!inline_slots.shared
        && !alias_field(object->ce, ZEND_STRL("shared"), MAY_BE_BOOL, &inline_slots.shared)) {
        return -1;
    }
    const zval *flag = OBJ_PROP(object, inline_slots.shared);
    return Z_TYPE_P(flag) == IS_TRUE ? 1 : Z_TYPE_P(flag) == IS_FALSE ? 0 : -1;
}

typedef struct {
    const HashTable *aliases, *definitions, *calls, *reserved, *circular;
    const zval *id;
} symfony_inline_tables;

extern void symfony_inline_variables(zval *out, const symfony_inline_tables *tables, const zval *input);

void symfony_zend_inline_leaves(zval *out, const zval *const *values, size_t count)
{
    array_init_size(out, count);
    for (size_t i = 0; i < count; ++i) {
        zval item;
        ZVAL_COPY(&item, values[i]);
        add_next_index_zval(out, &item);
    }
}

void symfony_zend_inline_assignment(zval *out, const zval *target, int64_t behavior)
{
    array_init_size(out, 2);
    add_next_index_str(out, zend_string_copy(Z_STR_P(target)));
    add_next_index_long(out, behavior);
}

static zend_always_inline zend_object *inline_builder(zend_object *object)
{
    if (zend_object_is_lazy(object) || (object->ce != inline_slots.dumper && !bind_inline_dumper(object->ce))) {
        return NULL;
    }
    const zval *value = OBJ_PROP(object, inline_slots.container);
    if (Z_TYPE_P(value) != IS_OBJECT) {
        return NULL;
    }
    zend_object *builder = Z_OBJ_P(value);
    if (zend_object_is_lazy(builder) || (builder->ce != alias_layout.builder && !bind_builder_aliases(builder->ce))) {
        return NULL;
    }
    return builder;
}

static zend_always_inline bool read_inline_tables(symfony_inline_tables *tables, zend_object *object,
    zend_object *builder, const zval *id)
{
    const zval *aliases = OBJ_PROP(builder, alias_layout.aliases);
    const zval *definitions = OBJ_PROP(builder, alias_layout.definitions);
    const zval *calls = OBJ_PROP(object, inline_slots.calls);
    // getDefinitionsFromArguments takes the call map by reference. Borrow
    // its current array only for this callback-free pass.
    ZVAL_DEREF(calls);
    const zval *reserved = OBJ_PROP(object, inline_slots.reserved);
    const zval *circular = OBJ_PROP(object, inline_slots.circular);
    if (Z_TYPE_P(aliases) != IS_ARRAY || Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(circular) != IS_ARRAY
        || (Z_TYPE_P(calls) != IS_ARRAY && Z_TYPE_P(calls) != IS_NULL)
        || (Z_TYPE_P(reserved) != IS_ARRAY && Z_TYPE_P(reserved) != IS_NULL)) {
        return false;
    }
    *tables = (symfony_inline_tables) {
        Z_ARRVAL_P(aliases), Z_ARRVAL_P(definitions),
        Z_TYPE_P(calls) == IS_ARRAY ? Z_ARRVAL_P(calls) : &zend_empty_array,
        Z_TYPE_P(reserved) == IS_ARRAY ? Z_ARRVAL_P(reserved) : &zend_empty_array,
        Z_ARRVAL_P(circular), id,
    };
    return true;
}

static zend_always_inline void inline_variables(zval *out, zval *dumper, zval *id, zval *input)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || (Z_TYPE_P(input) != IS_ARRAY && Z_TYPE_P(input) != IS_STRING)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *object = Z_OBJ_P(dumper);
    zend_object *builder = inline_builder(object);
    if (UNEXPECTED(!builder)) {
        return;
    }
    symfony_inline_tables tables;
    if (!read_inline_tables(&tables, object, builder, id)) {
        return;
    }
    symfony_inline_variables(out, &tables, input);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(inline_variables_args, 0, 3, MAY_BE_TRUE | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, input, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_inline_variables, inline_variables);

extern bool symfony_literal_builtins(void);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(literal_builtins_args, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_literal_builtins)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(symfony_literal_builtins());
}

extern void symfony_literal_class(zval *out, const zend_string *class_name);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(literal_class_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, literal, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void literal_class(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(value) == IS_STRING && zend_execute_ex == execute_ex && symfony_zend_pcre_defaults()) {
        symfony_literal_class(out, Z_STR_P(value));
    }
}
SINGLE_READER(symfony_rust_literal_class, literal_class);

extern void symfony_trivial_instance(zval *out, uint16_t fields, const HashTable *arguments);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(trivial_instance_args, 0, 1, MAY_BE_BOOL | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static ZEND_COLD bool bind_trivial_fields(zend_class_entry *ce)
{
    if (!alias_field(ce, ZEND_STRL("lazy"), MAY_BE_BOOL, &validity_layout.lazy)
        || !alias_field(ce, ZEND_STRL("file"), MAY_BE_STRING | MAY_BE_NULL, &validity_layout.file)) {
        return false;
    }
    validity_layout.trivial_bound = true;
    return true;
}

static zend_always_inline void trivial_instance(zval *out, zval *value)
{
    ZVAL_NULL(out);
    zend_object *object = reference_definition(value);
    if (UNEXPECTED(!object || object->ce != reference_layout.definition
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || (object->ce != validity_layout.owner && !bind_validity_definition(object->ce))
        || (!reference_layout.factory_bound && !bind_factory_fields())
        || (!validity_layout.trivial_bound && !bind_trivial_fields(object->ce)))) {
        return;
    }

    const zval *arguments = OBJ_PROP(object, reference_layout.arguments);
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    if (UNEXPECTED(Z_TYPE_P(arguments) != IS_ARRAY || Z_TYPE_P(errors) != IS_ARRAY)) {
        return;
    }
    if (zend_hash_num_elements(Z_ARRVAL_P(errors))) {
        symfony_trivial_instance(out, 1, Z_ARRVAL_P(arguments));
        return;
    }

    // The bound fields only permit arrays, strings, booleans or null.
    // Preserve PHP truthiness (including file "0") without running callbacks.
    const zval *fields[] = {
        OBJ_PROP(object, reference_layout.synthetic),
        OBJ_PROP(object, validity_layout.file),
        OBJ_PROP(object, reference_layout.calls),
        OBJ_PROP(object, reference_layout.properties),
        OBJ_PROP(object, reference_layout.configurator),
        OBJ_PROP(object, validity_layout.deprecation),
        OBJ_PROP(object, validity_layout.lazy),
        OBJ_PROP(object, reference_layout.factory),
    };
    uint16_t present = 0;
    for (unsigned i = 0; i < sizeof(fields) / sizeof(*fields); ++i) {
        const zval *field = fields[i];
        bool set;
        switch (Z_TYPE_P(field)) {
            case IS_FALSE:
            case IS_NULL:
                continue;
            case IS_TRUE:
                set = true;
                break;
            case IS_ARRAY:
                set = zend_hash_num_elements(Z_ARRVAL_P(field)) != 0;
                break;
            case IS_STRING:
                set = Z_STRLEN_P(field) > 1 || (Z_STRLEN_P(field) && Z_STRVAL_P(field)[0] != '0');
                break;
            default:
                return;
        }
        present |= (uint16_t) set << (i + 1);
    }
    symfony_trivial_instance(out, present, Z_ARRVAL_P(arguments));
}
SINGLE_READER(symfony_rust_trivial_instance, trivial_instance);

const zval *symfony_zend_proxy_fields(const zval *value, bool *lazy)
{
    zend_object *object = reference_definition(value);
    if (UNEXPECTED(!object || object->ce != reference_layout.definition
        || (object->ce != validity_layout.owner && !bind_validity_definition(object->ce))
        || (!reference_layout.factory_bound && !bind_factory_fields())
        || (!validity_layout.trivial_bound && !bind_trivial_fields(object->ce)))) {
        return NULL;
    }
    const zval *factory = OBJ_PROP(object, reference_layout.factory);
    int type = Z_TYPE_P(OBJ_PROP(object, validity_layout.lazy));
    if (UNEXPECTED((type != IS_TRUE && type != IS_FALSE)
        || (Z_TYPE_P(factory) != IS_NULL && Z_TYPE_P(factory) != IS_STRING && Z_TYPE_P(factory) != IS_ARRAY))) {
        return NULL;
    }
    *lazy = type == IS_TRUE;
    return factory;
}

/* The pass snapshots aliases and definitions but resolves each target on
 * the live builder. Decline a detached map before planning any edges. */
static ZEND_COLD bool bind_analysis_pass(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Compiler\\AnalyzeServiceReferencesPass")
        || !alias_field(ce, ZEND_STRL("definitions"), MAY_BE_ARRAY, &analysis_layout.definitions)
        || !alias_field(ce, ZEND_STRL("aliases"), MAY_BE_ARRAY, &analysis_layout.aliases)
        || !alias_field(ce, ZEND_STRL("onlyConstructorArguments"), MAY_BE_BOOL, &analysis_layout.only)
        || !alias_field(ce, ZEND_STRL("hasProxyDumper"), MAY_BE_BOOL, &analysis_layout.proxy)) {
        return false;
    }
    analysis_layout.pass = ce;
    return true;
}

bool symfony_zend_analysis_fields(const zval *value, const zval **fields, bool *lazy)
{
    const zval *factory = symfony_zend_proxy_fields(value, lazy);
    if (!factory || Z_TYPE_P(factory) == IS_STRING) {
        /* Keep expression factories and the namespaced str_starts_with call in PHP. */
        return false;
    }
    zend_object *object = Z_OBJ_P(value);
    fields[0] = factory;
    fields[1] = OBJ_PROP(object, reference_layout.arguments);
    fields[2] = OBJ_PROP(object, reference_layout.properties);
    fields[3] = OBJ_PROP(object, reference_layout.calls);
    fields[4] = OBJ_PROP(object, reference_layout.configurator);
    fields[5] = OBJ_PROP(object, reference_layout.class_name);
    return Z_TYPE_P(fields[1]) == IS_ARRAY && Z_TYPE_P(fields[2]) == IS_ARRAY && Z_TYPE_P(fields[3]) == IS_ARRAY
        && (Z_TYPE_P(fields[4]) == IS_NULL || Z_TYPE_P(fields[4]) == IS_STRING || Z_TYPE_P(fields[4]) == IS_ARRAY)
        && (Z_TYPE_P(fields[5]) == IS_NULL || Z_TYPE_P(fields[5]) == IS_STRING);
}

const zval *symfony_zend_analysis_argument(const zval *value, bool *iterator)
{
    zend_object *object = Z_OBJ_P(value);
    zend_class_entry *ce = object->ce;
    if (zend_object_is_lazy(object)) {
        return NULL;
    }
    uint32_t index;
    if (ce == analysis_layout.arguments[0]) {
        index = 0;
    } else if (ce == analysis_layout.arguments[1]) {
        index = 1;
    } else if (ce == analysis_layout.arguments[2]) {
        index = 2;
    } else {
        if (zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Argument\\IteratorArgument")) {
            index = 0;
        } else if (zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Argument\\ServiceClosureArgument")) {
            index = 1;
        } else if (zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Argument\\ServiceLocatorArgument")) {
            index = 2;
        } else {
            return NULL;
        }
        if (!alias_field(ce, ZEND_STRL("values"), MAY_BE_ARRAY, &analysis_layout.values[index])) {
            return NULL;
        }
        analysis_layout.arguments[index] = ce;
    }
    *iterator = index == 0;
    const zval *values = OBJ_PROP(object, analysis_layout.values[index]);
    return Z_TYPE_P(values) == IS_ARRAY ? values : NULL;
}

typedef struct {
    const zval *id, *definition, *reference;
    struct { bool lazy, weak, constructor, multi; } flags;
} symfony_analysis_edge;

void symfony_zend_analysis_result(zval *out, const symfony_analysis_edge *edges, size_t count)
{
    if (!count) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    array_init_size(out, count);
    for (size_t i = 0; i < count; ++i) {
        const symfony_analysis_edge *edge = &edges[i];
        zval row, copy;
        array_init_size(&row, 7);
        ZVAL_COPY(&copy, edge->id);
        add_next_index_zval(&row, &copy);
        ZVAL_COPY(&copy, edge->definition);
        add_next_index_zval(&row, &copy);
        ZVAL_COPY(&copy, edge->reference);
        add_next_index_zval(&row, &copy);
        add_next_index_bool(&row, edge->flags.lazy);
        add_next_index_bool(&row, edge->flags.weak);
        add_next_index_bool(&row, edge->flags.constructor);
        add_next_index_bool(&row, edge->flags.multi);
        add_next_index_zval(out, &row);
    }
}

static const HashTable *inline_graph_nodes(const zval *graph);

/* Only already linked records with ordinary properties can be
 * initialized without entering the VM. Never trigger the first autoload. */
static bool record_layout(zend_class_entry *ce, zend_class_entry *parent, const char *file, size_t length,
    int fields, uint32_t arguments)
{
    if (!ce || ce->type != ZEND_USER_CLASS || !(ce->ce_flags & ZEND_ACC_LINKED)
        || (ce->ce_flags & (ZEND_ACC_ABSTRACT | ZEND_ACC_READONLY_CLASS))
        || !ce->info.user.filename || !config_child_file(ce->info.user.filename, file, length)
        || ce->parent != parent || ce->create_object || ce->destructor || ce->default_properties_count != fields
        || !ce->properties_info_table || !ce->constructor || ce->constructor->common.scope != ce
        || !(ce->constructor->common.fn_flags & ZEND_ACC_PUBLIC) || ce->constructor->common.num_args != arguments) {
        return false;
    }

    return true;
}

static bool promoted_record(zend_class_entry *ce, const char *file, size_t length, int fields, uint32_t arguments)
{
    if (!record_layout(ce, NULL, file, length, fields, arguments)) {
        return false;
    }

    /* The node starts with two empty lists. Every other slot must be
     * uninitialized and promoted, so assigning it cannot release a value. */
    for (int i = 0; i < fields; ++i) {
        const zend_property_info *prop = ce->properties_info_table[i];
        const zval *initial = &ce->default_properties_table[i];
        if (!prop || prop->ce != ce || prop->hooks || (prop->flags & ZEND_ACC_READONLY)) {
            return false;
        }
        if (i < fields - (int) arguments) {
            if (Z_TYPE_P(initial) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(initial))) {
                return false;
            }
        } else if (!(prop->flags & ZEND_ACC_PROMOTED) || Z_TYPE_P(initial) != IS_UNDEF) {
            return false;
        }
    }
    return true;
}

static ZEND_COLD bool bind_graph_writer(zend_class_entry *pass)
{
    const zend_property_info *id = zend_hash_str_find_ptr(&pass->properties_info, ZEND_STRL("currentId"));
    zend_class_entry *node = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\compiler\\servicereferencegraphnode"));
    zend_class_entry *edge = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\compiler\\servicereferencegraphedge"));
    if (!id || id->ce != pass->parent || id->hooks || !(id->flags & ZEND_ACC_PROTECTED)
        || (id->flags & ZEND_ACC_STATIC) || id->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || !alias_field(pass, ZEND_STRL("graph"), 0, &analysis_layout.graph)
        || !promoted_record(node, ZEND_STRL("/Compiler/ServiceReferenceGraphNode.php"), 4, 2)
        || !promoted_record(edge, ZEND_STRL("/Compiler/ServiceReferenceGraphEdge.php"), 8, 8)
        || !bind_cycle_node(node) || !bind_cycle_edge(edge)
        || !alias_field(edge, ZEND_STRL("value"), MAY_BE_ANY, &analysis_layout.value)
        || !alias_field(edge, ZEND_STRL("byConstructor"), MAY_BE_BOOL, &analysis_layout.constructor)
        || !alias_field(edge, ZEND_STRL("byMultiUseArgument"), MAY_BE_BOOL, &analysis_layout.multi)
        || !alias_field(edge, ZEND_STRL("fromExpression"), MAY_BE_BOOL, &analysis_layout.expression)) {
        return false;
    }
    analysis_layout.current = id->offset;
    analysis_layout.writer = true;
    return true;
}

zval *symfony_zend_analysis_graph(const zval *pass, const zval **source)
{
    zend_object *state = Z_OBJ_P(pass);
    if (UNEXPECTED(!analysis_layout.writer && !bind_graph_writer(state->ce))) {
        return NULL;
    }
    const zval *graph = OBJ_PROP(state, analysis_layout.graph);
    if (UNEXPECTED(!inline_graph_nodes(graph))) {
        return NULL;
    }
    if (source) {
        const zval *id = OBJ_PROP(state, analysis_layout.current);
        if (UNEXPECTED(Z_TYPE_P(id) != IS_STRING)) {
            return NULL;
        }
        *source = id;
    }
    return OBJ_PROP(Z_OBJ_P(graph), cycle_layout.nodes);
}

static zend_always_inline bool graph_edge_list(const zval *list)
{
    if (Z_TYPE_P(list) != IS_ARRAY) {
        return false;
    }
    const HashTable *edges = Z_ARRVAL_P(list);
    return !HT_IS_INITIALIZED(edges) || (HT_IS_PACKED(edges) && HT_IS_WITHOUT_HOLES(edges)
        && edges->nNextFreeElement == edges->nNumUsed);
}

bool symfony_zend_graph_accepts(const zval *node, const zval *id, const zval *value)
{
    if (UNEXPECTED(Z_TYPE_P(node) != IS_OBJECT || Z_OBJCE_P(node) != cycle_layout.node
        || zend_object_is_lazy(Z_OBJ_P(node)))) {
        return false;
    }
    zend_object *object = Z_OBJ_P(node);
    const zval *key = OBJ_PROP(object, cycle_layout.id);
    const zval *stored = OBJ_PROP(object, cycle_layout.value);
    return Z_TYPE_P(key) == IS_STRING && zend_string_equals(Z_STR_P(key), Z_STR_P(id))
        && Z_TYPE_P(stored) == IS_OBJECT && Z_OBJ_P(stored) == Z_OBJ_P(value)
        && graph_edge_list(OBJ_PROP(object, cycle_layout.incoming))
        && graph_edge_list(OBJ_PROP(object, cycle_layout.edges));
}

static zend_always_inline zval *record_property(zend_object *object, uint32_t offset)
{
    zval *slot = OBJ_PROP(object, offset);
    Z_PROP_FLAG_P(slot) = 0;
    return slot;
}

zend_object *symfony_zend_graph_node(zval *nodes, const zval *id, const zval *value)
{
    /* A previous insertion in this batch can supply a self or repeated edge. */
    const zval *slot = symfony_zend_service_entry(Z_ARRVAL_P(nodes), id);
    if (slot) {
        return Z_OBJ_P(slot);
    }

    SEPARATE_ARRAY(nodes);
    zend_object *node = zend_objects_new(cycle_layout.node);
    object_properties_init(node, cycle_layout.node);
    ZVAL_COPY(record_property(node, cycle_layout.id), id);
    ZVAL_COPY(record_property(node, cycle_layout.value), value);
    zval entry;
    ZVAL_OBJ(&entry, node);
    zend_symtable_add_new(Z_ARRVAL_P(nodes), Z_STR_P(id), &entry);
    return node;
}

void symfony_zend_graph_append(zend_object *source, zend_object *target, const symfony_analysis_edge *link)
{
    zend_object *edge = zend_objects_new(cycle_layout.edge);
    object_properties_init(edge, cycle_layout.edge);
    ZVAL_OBJ_COPY(record_property(edge, cycle_layout.source), source);
    ZVAL_OBJ_COPY(record_property(edge, cycle_layout.target), target);
    ZVAL_COPY(record_property(edge, analysis_layout.value), link->reference);
    ZVAL_BOOL(record_property(edge, cycle_layout.lazy), link->flags.lazy);
    ZVAL_BOOL(record_property(edge, cycle_layout.weak), link->flags.weak);
    ZVAL_BOOL(record_property(edge, analysis_layout.constructor), link->flags.constructor);
    ZVAL_BOOL(record_property(edge, analysis_layout.multi), link->flags.multi);
    ZVAL_FALSE(record_property(edge, analysis_layout.expression));

    /* A pass may still hold either list. Publish the very same edge twice. */
    zval *out = OBJ_PROP(source, cycle_layout.edges);
    zval *in = OBJ_PROP(target, cycle_layout.incoming);
    zval entry;
    ZVAL_OBJ_COPY(&entry, edge);
    SEPARATE_ARRAY(out);
    zend_hash_next_index_insert_new(Z_ARRVAL_P(out), &entry);
    SEPARATE_ARRAY(in);
    zend_hash_next_index_insert_new(Z_ARRVAL_P(in), &entry);
}

extern void symfony_reference_analysis(zval *out, const zval *definition, const HashTable *definitions,
    const HashTable *aliases, bool only, bool proxy, const zval *pass);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reference_analysis_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, pass, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(connect_references_args, 0, 3, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, pass, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

/* Rust has validated every live alias and resolved the whole table.
 * Convert integer keys exactly as the weakly typed connect() call does. */
zend_object *symfony_zend_graph_alias_source(zval *nodes, const HashTable *aliases, size_t index)
{
    const Bucket *bucket = HT_IS_PACKED(aliases) ? NULL : &aliases->arData[index];
    zval id;
    if (bucket && bucket->key) {
        ZVAL_STR(&id, bucket->key);
        return symfony_zend_graph_node(nodes, &id, &bucket->val);
    }
    ZVAL_STR(&id, zend_long_to_str((zend_long) (bucket ? bucket->h : index)));
    zend_object *node = symfony_zend_graph_node(nodes, &id, service_slot_at(aliases, index));
    zend_string_release(Z_STR(id));
    return node;
}

/* Alias edges carry the original object and never read its lazy flag. */
bool symfony_zend_graph_definition(const zval *value)
{
    return Z_TYPE_P(value) == IS_OBJECT && !zend_object_is_lazy(Z_OBJ_P(value))
        && (Z_OBJCE_P(value) == reference_layout.definition
            || zend_string_equals_literal(Z_OBJCE_P(value)->name, "Symfony\\Component\\DependencyInjection\\Definition"));
}

extern bool symfony_graph_aliases(zval *nodes, const HashTable *definitions, const HashTable *aliases, const zval *after);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(connect_aliases_args, 0, 3, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, pass, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, after, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline bool analysis_snapshot(zval *pass, zval *builder, const HashTable **definitions, const HashTable **aliases)
{
    if (UNEXPECTED(Z_TYPE_P(pass) != IS_OBJECT || Z_TYPE_P(builder) != IS_OBJECT
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return false;
    }
    zend_object *owner = Z_OBJ_P(builder), *state = Z_OBJ_P(pass);
    if (UNEXPECTED(zend_object_is_lazy(owner) || zend_object_is_lazy(state)
        || (owner->ce != alias_layout.builder && !bind_builder_aliases(owner->ce))
        || (state->ce != analysis_layout.pass && !bind_analysis_pass(state->ce)))) {
        return false;
    }
    const zval *map = OBJ_PROP(owner, alias_layout.definitions);
    const zval *snapshot = OBJ_PROP(state, analysis_layout.definitions);
    const zval *links = OBJ_PROP(state, analysis_layout.aliases);
    if (UNEXPECTED(Z_TYPE_P(map) != IS_ARRAY || Z_TYPE_P(snapshot) != IS_ARRAY
        || Z_ARRVAL_P(map) != Z_ARRVAL_P(snapshot) || Z_TYPE_P(links) != IS_ARRAY)) {
        return false;
    }
    *definitions = Z_ARRVAL_P(map);
    *aliases = Z_ARRVAL_P(links);
    return true;
}

static zend_always_inline void connect_aliases(zval *out, zval *pass, zval *builder, zval *after)
{
    ZVAL_FALSE(out);
    const HashTable *definitions, *aliases;
    if (UNEXPECTED(!analysis_snapshot(pass, builder, &definitions, &aliases))) {
        return;
    }
    const zval *live = OBJ_PROP(Z_OBJ_P(builder), alias_layout.aliases);
    if (UNEXPECTED(Z_TYPE_P(live) != IS_ARRAY || Z_ARRVAL_P(live) != aliases)) {
        return;
    }
    zval *nodes = symfony_zend_analysis_graph(pass, NULL);
    if (!nodes) {
        /* Only one retry, after PHP has constructed the first pair. For
         * small maps a second binding attempt costs more than the walk. */
        if (Z_TYPE_P(after) == IS_NULL && !analysis_layout.writer && zend_hash_num_elements(aliases) > 8) {
            ZVAL_NULL(out);
        }
        return;
    }
    uint32_t count = zend_hash_num_elements(Z_ARRVAL_P(nodes));
    if ((!count && Z_TYPE_P(after) == IS_NULL) || (count == 2 && Z_TYPE_P(after) == IS_STRING)) {
        ZVAL_BOOL(out, symfony_graph_aliases(nodes, definitions, aliases, after));
    }
}
BAG_READER_3(symfony_rust_connect_aliases, connect_aliases);

static zend_always_inline void analyze_references(zval *out, zval *pass, zval *builder, zval *definition, bool connect)
{
    const HashTable *definitions, *aliases;
    if (UNEXPECTED(Z_TYPE_P(definition) != IS_OBJECT || !analysis_snapshot(pass, builder, &definitions, &aliases))) {
        return;
    }
    zend_object *state = Z_OBJ_P(pass);
    int only = Z_TYPE_P(OBJ_PROP(state, analysis_layout.only));
    int proxy = Z_TYPE_P(OBJ_PROP(state, analysis_layout.proxy));
    if (EXPECTED((only == IS_TRUE || only == IS_FALSE) && (proxy == IS_TRUE || proxy == IS_FALSE))) {
        symfony_reference_analysis(out, definition, definitions, aliases, only == IS_TRUE, proxy == IS_TRUE, connect ? pass : NULL);
    }
}

static zend_always_inline void reference_analysis(zval *out, zval *pass, zval *builder, zval *definition)
{
    ZVAL_NULL(out);
    analyze_references(out, pass, builder, definition, false);
}
BAG_READER_3(symfony_rust_reference_analysis, reference_analysis);

static zend_always_inline void connect_references(zval *out, zval *pass, zval *builder, zval *definition)
{
    ZVAL_FALSE(out);
    analyze_references(out, pass, builder, definition, true);
}
BAG_READER_3(symfony_rust_connect_references, connect_references);

/* Read only live slots. A removed key has no valid object or string. */
const zval *symfony_zend_retention_slot(const HashTable *table, size_t index)
{
    if (UNEXPECTED(index >= table->nNumUsed)) {
        return NULL;
    }
    return service_slot_at(table, index);
}

int symfony_zend_retention_public(const zval *value, bool alias)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(value)))) {
        return -1;
    }
    zend_object *object = Z_OBJ_P(value);
    uint32_t offset;
    if (alias) {
        if ((object->ce != alias_layout.alias && !bind_alias(object->ce))
            || (!alias_layout.visibility && !alias_field(object->ce, ZEND_STRL("public"), MAY_BE_BOOL, &alias_layout.visibility))) {
            return -1;
        }
        offset = alias_layout.visibility;
    } else {
        if (object->ce != validity_layout.owner && !bind_validity_definition(object->ce)) {
            return -1;
        }
        offset = validity_layout.is_public;
    }
    int type = Z_TYPE_P(OBJ_PROP(object, offset));
    return type == IS_TRUE ? 1 : (type == IS_FALSE ? 0 : -1);
}

size_t symfony_zend_retention_target(const HashTable *table, const zval *id)
{
    const zval *slot = symfony_zend_service_entry(table, id);
    if (!slot) {
        return SIZE_MAX;
    }
    return HT_IS_PACKED(table) ? (size_t) (slot - table->arPacked) : (size_t) ((const Bucket *) slot - table->arData);
}

/* AbstractRecursivePass only revisits changed factories and configurators.
 * A noncanonical change flag or a string callable needs the actual setter. */
static inline bool retention_callable(const HashTable *changes, const char *key, size_t length, const zval **field)
{
    const zval *changed = zend_hash_str_find(changes, key, length);
    if (!changed || Z_TYPE_P(changed) == IS_NULL) {
        *field = NULL;
        return true;
    }
    return Z_TYPE_P(changed) == IS_TRUE && (Z_TYPE_P(*field) == IS_NULL || Z_TYPE_P(*field) == IS_ARRAY);
}

bool symfony_zend_retention_fields(const zval *value, const zval **fields)
{
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.definition
        || (!reference_layout.factory_bound && !bind_factory_fields())) {
        return false;
    }
    const zval *changes = OBJ_PROP(object, reference_layout.changes);
    fields[0] = OBJ_PROP(object, reference_layout.arguments);
    fields[1] = OBJ_PROP(object, reference_layout.properties);
    fields[2] = OBJ_PROP(object, reference_layout.calls);
    fields[3] = OBJ_PROP(object, reference_layout.factory);
    fields[4] = OBJ_PROP(object, reference_layout.configurator);
    return Z_TYPE_P(fields[0]) == IS_ARRAY && Z_TYPE_P(fields[1]) == IS_ARRAY
        && Z_TYPE_P(fields[2]) == IS_ARRAY && Z_TYPE_P(changes) == IS_ARRAY
        && retention_callable(Z_ARRVAL_P(changes), ZEND_STRL("factory"), &fields[3])
        && retention_callable(Z_ARRVAL_P(changes), ZEND_STRL("configurator"), &fields[4]);
}

const zval *symfony_zend_retention_argument(const zval *value)
{
    bool iterator;
    const zval *values = symfony_zend_analysis_argument(value, &iterator);
    /* ServiceClosureArgument::setValues calls a namespaced array_keys. */
    return values && Z_OBJCE_P(value) != analysis_layout.arguments[1] ? values : NULL;
}

void symfony_zend_connected_result(zval *out, const HashTable *table, const uint8_t *seen, size_t count)
{
    if (count == table->nNumOfElements) {
        ZVAL_TRUE(out);
        return;
    }
    array_init_size(out, count);
    zval flag;
    ZVAL_TRUE(&flag);
    for (uint32_t i = 0; i < table->nNumUsed; ++i) {
        if (!seen[i]) {
            continue;
        }
        if (HT_IS_PACKED(table)) {
            zend_hash_index_add_new(Z_ARRVAL_P(out), i, &flag);
        } else {
            const Bucket *slot = &table->arData[i];
            if (slot->key) {
                zend_hash_add_new(Z_ARRVAL_P(out), slot->key, &flag);
            } else {
                zend_hash_index_add_new(Z_ARRVAL_P(out), slot->h, &flag);
            }
        }
    }
}

extern void symfony_connected_definitions(zval *out, const HashTable *definitions, const HashTable *aliases);
extern void symfony_definition_references(zval *out, const zval *definition);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(connected_definitions_args, 0, 1, MAY_BE_TRUE | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void inspect_definition_tables(zval *out, zval *value,
    void (*select_definitions)(zval *, const HashTable *, const HashTable *))
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(owner) || (owner->ce != alias_layout.builder && !bind_builder_aliases(owner->ce)))) {
        return;
    }
    const zval *definitions = OBJ_PROP(owner, alias_layout.definitions);
    const zval *aliases = OBJ_PROP(owner, alias_layout.aliases);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(aliases) == IS_ARRAY) {
        select_definitions(out, Z_ARRVAL_P(definitions), Z_ARRVAL_P(aliases));
    }
}

static zend_always_inline void connected_definitions(zval *out, zval *value)
{
    inspect_definition_tables(out, value, symfony_connected_definitions);
}
SINGLE_READER(symfony_rust_connected_definitions, connected_definitions);

extern void symfony_no_preload(zval *out, const HashTable *definitions, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(no_preload_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void no_preload(zval *out, zval *value)
{
    inspect_definition_tables(out, value, symfony_no_preload);
}
SINGLE_READER(symfony_rust_no_preload, no_preload);


ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(definition_references_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void definition_references(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(value) == IS_OBJECT && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_definition_references(out, value);
    }
}
SINGLE_READER(symfony_rust_definition_references, definition_references);

/* Keep PHP keys, including negative and noncanonical numeric strings. */
static void alias_slot_key(zval *out, const HashTable *table, size_t index)
{
    if (HT_IS_PACKED(table)) {
        ZVAL_LONG(out, index);
    } else if (table->arData[index].key) {
        ZVAL_STR_COPY(out, table->arData[index].key);
    } else {
        ZVAL_LONG(out, (zend_long) table->arData[index].h);
    }
}

bool symfony_zend_eager_definition(const zval *value)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(value)))) {
        return false;
    }
    zend_object *object = Z_OBJ_P(value);
    return (object->ce == validity_layout.owner || bind_validity_definition(object->ce))
        && (validity_layout.trivial_bound || bind_trivial_fields(object->ce))
        && Z_TYPE_P(OBJ_PROP(object, validity_layout.lazy)) == IS_FALSE;
}

extern bool symfony_next_resource(const HashTable *definitions, size_t start, bool force, size_t *result);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(next_resource_args, 0, 2, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, after, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void next_resource(zval *out, zval *definitions, zval *after)
{
    ZVAL_FALSE(out);
    if (UNEXPECTED(Z_TYPE_P(definitions) != IS_ARRAY)) {
        return;
    }
    const HashTable *table = Z_ARRVAL_P(definitions);
    bool force = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex;
    size_t start = 0;
    if (Z_TYPE_P(after) != IS_NULL) {
        const zval *slot = Z_TYPE_P(after) == IS_LONG ? zend_hash_index_find(table, Z_LVAL_P(after))
            : Z_TYPE_P(after) == IS_STRING ? zend_hash_find(table, Z_STR_P(after)) : NULL;
        if (UNEXPECTED(!slot)) {
            return;
        }
        start = 1 + (HT_IS_PACKED(table) ? (size_t) (slot - table->arPacked) : (size_t) ((const Bucket *) slot - table->arData));
        /* Rebinding a referenced element can leave the loop variable as its
         * last owner. Its destructor must run on the very next assignment. */
        force |= Z_ISREF_P(slot);
    } else if (UNEXPECTED(force)) {
        return;
    }
    size_t index = SIZE_MAX;
    if (!symfony_next_resource(table, start, force, &index)) {
        return;
    }
    if (index == SIZE_MAX) {
        ZVAL_NULL(out);
    } else {
        alias_slot_key(out, table, index);
    }
}
BAG_READER_2(symfony_rust_next_resource, next_resource);

void symfony_zend_alias_order(zval *out, const HashTable *table, const size_t *slots, size_t count)
{
    if (!count) {
        /* ZVAL_ARR marks the result as refcounted, even for PHP's
           immutable empty array. Keep immutable storage read-only. */
        if (UNEXPECTED(GC_FLAGS(table) & IS_ARRAY_IMMUTABLE)) {
            if (table == &zend_empty_array) {
                ZVAL_EMPTY_ARRAY(out);
            } else {
                ZVAL_ARR(out, zend_array_dup((zend_array *) table));
            }
        } else {
            GC_ADDREF((zend_array *) table);
            ZVAL_ARR(out, (zend_array *) table);
        }
        return;
    }
    array_init_size(out, count);
    for (size_t i = 0; i < count; ++i) {
        size_t index = slots[i];
        zval copy;
        ZVAL_COPY(&copy, service_slot_at(table, index));
        if (HT_IS_PACKED(table)) {
            zend_hash_index_add_new(Z_ARRVAL_P(out), index, &copy);
        } else {
            const Bucket *slot = &table->arData[index];
            if (slot->key) {
                zend_hash_add_new(Z_ARRVAL_P(out), slot->key, &copy);
            } else {
                zend_hash_index_add_new(Z_ARRVAL_P(out), slot->h, &copy);
            }
        }
    }
}

void symfony_zend_last_root(zval *out, const HashTable *definitions, size_t index)
{
    if (index == SIZE_MAX) {
        ZVAL_TRUE(out);
    } else {
        alias_slot_key(out, definitions, index);
    }
}

void symfony_zend_alias_change(zval *out, const HashTable *values, size_t index, size_t next,
    const zval *source, const zval *target, int64_t behavior)
{
    zval key, copy;
    array_init_size(out, 5);
    add_next_index_long(out, next);
    alias_slot_key(&key, values, index);
    add_next_index_zval(out, &key);
    ZVAL_COPY(&copy, source);
    add_next_index_zval(out, &copy);
    ZVAL_COPY(&copy, target);
    add_next_index_zval(out, &copy);
    add_next_index_long(out, behavior);
}

extern void symfony_alias_order(zval *out, const HashTable *aliases);
extern void symfony_alias_replacement(zval *out, const zval *value, const HashTable *replacements, size_t offset);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(alias_order_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void alias_order(zval *out, zval *aliases)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(aliases) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_alias_order(out, Z_ARRVAL_P(aliases));
    }
}
SINGLE_READER(symfony_rust_alias_order, alias_order);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(alias_replacement_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, replacements, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, offset, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void alias_replacement(zval *out, zval *value, zval *replacements, zval *offset)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(replacements) != IS_ARRAY || ZEND_OBSERVER_ENABLED
        || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    if (Z_TYPE_P(offset) == IS_NULL) {
        symfony_alias_replacement(out, value, Z_ARRVAL_P(replacements), SIZE_MAX);
    } else if (Z_TYPE_P(offset) == IS_LONG && Z_LVAL_P(offset) >= 0 && Z_TYPE_P(value) == IS_ARRAY) {
        symfony_alias_replacement(out, value, Z_ARRVAL_P(replacements), (size_t) Z_LVAL_P(offset));
    }
}
BAG_READER_3(symfony_rust_alias_replacement, alias_replacement);

/* Replacing a TypedReference can release arbitrary attribute objects.
 * Dynamic properties and WeakMap values can run destructors too. In all
 * three cases PHP must inspect later fields after the preceding write. */
const zval *symfony_zend_plain_reference_id(const zval *item, bool allow_typed)
{
    zend_object *object = Z_OBJ_P(item);
    if (object->properties || (GC_FLAGS(object) & IS_OBJ_WEAKLY_REFERENCED)) {
        return NULL;
    }
    zend_long behavior;
    bool typed;
    const zval *id = symfony_zend_reference_id(item, &behavior, &typed);
    if (!id || !typed) {
        return id;
    }
    const zval *attributes = allow_typed ? declared_field(item, ZEND_STRL("attributes"), true) : NULL;
    return attributes && Z_TYPE_P(attributes) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(attributes)) ? id : NULL;
}

const zval *symfony_zend_hot_proxy(const zval *value)
{
    if (!zend_string_equals_literal(Z_OBJCE_P(value)->name, "Symfony\\Component\\DependencyInjection\\Argument\\LazyProxyArgument")
        || !declared_field(value, ZEND_STRL("service"), true) || !declared_field(value, ZEND_STRL("interfaces"), true)) {
        return NULL;
    }
    return declared_field(value, ZEND_STRL("resolvedReference"), true);
}

int symfony_zend_hot_flags(const zval *value)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(value)))) {
        return -1;
    }
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(object->ce != validity_layout.owner && !bind_validity_definition(object->ce))) {
        return -1;
    }
    const zval *tags = OBJ_PROP(object, validity_layout.tags);
    const zval *deprecated = OBJ_PROP(object, validity_layout.deprecation);
    if (UNEXPECTED(Z_TYPE_P(tags) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY)) {
        return -1;
    }
    int flags = zend_hash_num_elements(Z_ARRVAL_P(deprecated)) ? 2 : 0;
    if (!zend_hash_num_elements(Z_ARRVAL_P(tags))) {
        return flags;
    }
    const zval *excluded = zend_hash_str_find(Z_ARRVAL_P(tags), ZEND_STRL("container.excluded"));
    const zval *hot = zend_hash_str_find(Z_ARRVAL_P(tags), ZEND_STRL("container.hot_path"));
    if ((excluded && Z_TYPE_P(excluded) != IS_ARRAY) || (hot && Z_TYPE_P(hot) != IS_ARRAY)) {
        return -1;
    }
    if (flags && hot && !excluded) {
        /* Clearing attributes can run a destructor before the next root. */
        const zval *entry = zend_hash_index_find(Z_ARRVAL_P(hot), 0);
        if (zend_hash_num_elements(Z_ARRVAL_P(hot)) != 1 || !entry || Z_TYPE_P(entry) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(entry))) {
            return -1;
        }
    }
    return flags | (excluded ? 1 : 0) | (hot ? 4 : 0);
}

int symfony_zend_no_preload_flags(const zval *value)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(value)))) {
        return -1;
    }
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(object->ce != validity_layout.owner && !bind_validity_definition(object->ce))) {
        return -1;
    }
    const zval *tags = OBJ_PROP(object, validity_layout.tags);
    const zval *deprecated = OBJ_PROP(object, validity_layout.deprecation);
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    int visible = Z_TYPE_P(OBJ_PROP(object, validity_layout.is_public));
    if (UNEXPECTED(Z_TYPE_P(tags) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY || Z_TYPE_P(errors) != IS_ARRAY
        || (visible != IS_FALSE && visible != IS_TRUE))) {
        return -1;
    }
    int flags = (visible == IS_TRUE ? 1 : 0) | (GC_REFCOUNT(object) > 1 ? 8 : 0);
    if (zend_hash_num_elements(Z_ARRVAL_P(deprecated)) || zend_hash_num_elements(Z_ARRVAL_P(errors))) {
        flags |= 4;
    }
    const HashTable *map = Z_ARRVAL_P(tags);
    if (zend_hash_num_elements(map)) {
        /* PHP must release an existing marker at the original position. */
        if (map->nInternalPointer || !HT_IS_WITHOUT_HOLES(map) || zend_hash_str_exists(map, ZEND_STRL(".container.do_preload"))) {
            return -1;
        }
        const zval *blocked = zend_hash_str_find(map, ZEND_STRL("container.no_preload"));
        if (blocked) {
            if (Z_TYPE_P(blocked) != IS_ARRAY || Z_ARRVAL_P(blocked)->nNextFreeElement == ZEND_LONG_MAX) {
                return -1;
            }
            flags |= 2;
        }
    }
    return flags;
}


void symfony_zend_definition_list(zval *out, const HashTable *definitions, const size_t *slots, size_t count)
{
    if (!count) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    array_init_size(out, count);
    for (size_t i = 0; i < count; ++i) {
        zval copy;
        ZVAL_COPY(&copy, service_slot_at(definitions, slots[i]));
        add_next_index_zval(out, &copy);
    }
}

void symfony_zend_hot_changes(zval *out, const HashTable *definitions, size_t last,
    const size_t *additions, size_t count, const size_t *removals, size_t cleared)
{
    if (!count && !cleared) {
        symfony_zend_last_root(out, definitions, last);
        return;
    }
    zval key, add, remove;
    symfony_zend_last_root(&key, definitions, last);
    symfony_zend_definition_list(&add, definitions, additions, count);
    symfony_zend_definition_list(&remove, definitions, removals, cleared);
    array_init_size(out, 3);
    add_next_index_zval(out, &key);
    add_next_index_zval(out, &add);
    add_next_index_zval(out, &remove);
}

extern void symfony_hot_path(zval *out, const HashTable *definitions);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(hot_path_args, 0, 1, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void hot_path(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(value) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_hot_path(out, Z_ARRVAL_P(value));
    }
}
SINGLE_READER(symfony_rust_hot_path, hot_path);

extern int symfony_subscriber_type(const zend_string *value);
void symfony_zend_iterator_root(zval *out, const HashTable *definitions, size_t slot, size_t next,
    bool custom, size_t previous)
{
    zval key;
    array_init_size(out, custom ? 3 : 2);
    add_next_index_long(out, (zend_long) next);
    alias_slot_key(&key, definitions, slot);
    add_next_index_zval(out, &key);
    if (custom) {
        symfony_zend_last_root(&key, definitions, previous);
        add_next_index_zval(out, &key);
    }
}

extern void symfony_tagged_iterator_walk(zval *out, const HashTable *definitions, size_t start, bool observed);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(tagged_iterator_walk_args, 0, 2, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, offset, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void tagged_iterator_walk(zval *out, zval *definitions, zval *offset)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(offset) == IS_LONG
        && Z_LVAL_P(offset) >= 0 && Z_LVAL_P(offset) <= Z_ARRVAL_P(definitions)->nNumUsed) {
        bool observed = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex;
        symfony_tagged_iterator_walk(out, Z_ARRVAL_P(definitions), (size_t) Z_LVAL_P(offset), observed);
    }
}
BAG_READER_2(symfony_rust_tagged_iterator_walk, tagged_iterator_walk);

/* Read only the linked class that PHP has already reflected. Attribute
 * construction, autoloading and resource tracking stay in the PHP passes. */
extern void symfony_required_walk(zval *out, const HashTable *definitions, size_t start, bool observed);
extern void symfony_required_members(zval *out, const HashTable *table, bool methods);

static zend_always_inline void required_walk(zval *out, zval *definitions, zval *offset)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(offset) == IS_LONG
        && Z_LVAL_P(offset) >= 0 && Z_LVAL_P(offset) <= Z_ARRVAL_P(definitions)->nNumUsed) {
        bool observed = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex;
        symfony_required_walk(out, Z_ARRVAL_P(definitions), (size_t) Z_LVAL_P(offset), observed);
    }
}
BAG_READER_2(symfony_rust_required_walk, required_walk);

extern void symfony_autowire_inline_walk(zval *out, const HashTable *definitions, size_t start, bool observed);
extern bool symfony_autowire_inline(zval *out, const zend_arg_info *params, uint32_t count, uint64_t attributes,
    const HashTable *arguments, bool child, const zend_class_entry *attribute);

static zend_always_inline void autowire_inline_walk(zval *out, zval *definitions, zval *offset)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(offset) == IS_LONG
        && Z_LVAL_P(offset) >= 0 && Z_LVAL_P(offset) <= Z_ARRVAL_P(definitions)->nNumUsed) {
        bool observed = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex;
        symfony_autowire_inline_walk(out, Z_ARRVAL_P(definitions), (size_t) Z_LVAL_P(offset), observed);
    }
}
BAG_READER_2(symfony_rust_autowire_inline_walk, autowire_inline_walk);

const zval *symfony_zend_autowire_class(const zval *value, bool *autowired)
{
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.definition || !reference_layout.factory_bound
        || (!inline_slots.autowired && !alias_field(object->ce, ZEND_STRL("autowired"), MAY_BE_BOOL, &inline_slots.autowired))) {
        return NULL;
    }
    int wired = Z_TYPE_P(OBJ_PROP(object, inline_slots.autowired));
    *autowired = wired == IS_TRUE;
    return wired == IS_FALSE || wired == IS_TRUE ? OBJ_PROP(object, reference_layout.class_name) : NULL;
}

bool symfony_zend_inline_attribute(const zval *value, const zend_class_entry *attribute)
{
    return attribute && Z_TYPE_P(value) == IS_OBJECT && instanceof_function(Z_OBJCE_P(value), attribute);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(autowire_inline_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, method, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, arguments, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, child, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void autowire_inline(zval *out, zval *method, zval *arguments, zval *child)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(method) != IS_OBJECT || Z_TYPE_P(arguments) != IS_ARRAY
        || (Z_TYPE_P(child) != IS_TRUE && Z_TYPE_P(child) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || Z_OBJCE_P(method) == zend_ce_closure || zend_object_is_lazy(Z_OBJ_P(method))) {
        return;
    }
    const zend_function *fn = named_signature(Z_OBJ_P(method));
    if (!fn || fn->type != ZEND_USER_FUNCTION || (fn->common.fn_flags & (ZEND_ACC_CALL_VIA_TRAMPOLINE | ZEND_ACC_VARIADIC))
        || fn->common.num_args > 64 || (fn->common.num_args && !fn->common.arg_info)) {
        return;
    }
    /* The temporary ContainerBuilder can autoload ResourceInterface.
     * ReflectionParameter::getAttributes(IS_INSTANCEOF) can also autoload
     * the filter class, even on parameters without any attributes. */
    const zend_class_entry *resource = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\config\\resource\\resourceinterface"));
    const zend_class_entry *attribute = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\attribute\\autowireinline"));
    if (!resource || !(resource->ce_flags & ZEND_ACC_LINKED) || !(resource->ce_flags & ZEND_ACC_INTERFACE)
        || (attribute && !(attribute->ce_flags & ZEND_ACC_LINKED))) {
        return;
    }

    uint64_t mask = 0;
    if (fn->common.attributes) {
        zend_attribute *item;
        ZEND_HASH_FOREACH_PTR(fn->common.attributes, item) {
            if (item->offset && item->offset <= 64) {
                mask |= UINT64_C(1) << (item->offset - 1);
            }
        } ZEND_HASH_FOREACH_END();
    }
    if (symfony_autowire_inline(out, fn->common.arg_info, fn->common.num_args, mask, Z_ARRVAL_P(arguments),
        Z_TYPE_P(child) == IS_TRUE, attribute) && Z_TYPE_P(out) == IS_NULL) {
        ZVAL_EMPTY_ARRAY(out);
    }
}
BAG_READER_3(symfony_rust_autowire_inline, autowire_inline);

bool symfony_zend_required_inactive(const zval *value)
{
    /* The definition scanner has already bound the factory layout. */
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.definition || !reference_layout.factory_bound
        || (!inline_slots.autowired && !alias_field(object->ce, ZEND_STRL("autowired"), MAY_BE_BOOL, &inline_slots.autowired))) {
        return false;
    }
    int wired = Z_TYPE_P(OBJ_PROP(object, inline_slots.autowired));
    if (wired != IS_TRUE) {
        return wired == IS_FALSE;
    }
    int abstract = Z_TYPE_P(OBJ_PROP(object, reference_layout.abstract_flag));
    const zval *name = OBJ_PROP(object, reference_layout.class_name);
    return abstract == IS_TRUE || (abstract == IS_FALSE && (Z_TYPE_P(name) == IS_NULL
        || (Z_TYPE_P(name) == IS_STRING && (!Z_STRLEN_P(name) || zend_string_equals_literal(Z_STR_P(name), "0")))));
}

#define SYMFONY_REQUIRED_ATTRIBUTE "symfony\\contracts\\service\\attribute\\required"
static zend_always_inline bool has_required_attribute(HashTable *attributes)
{
    return attributes && zend_get_attribute_str(attributes, ZEND_STRL(SYMFONY_REQUIRED_ATTRIBUTE));
}
#undef SYMFONY_REQUIRED_ATTRIBUTE

int symfony_zend_required_prototype(const zend_function *method, const zend_function **next)
{
    if (has_required_attribute(method->common.attributes)) {
        return 1;
    }
    *next = method->common.prototype;
    return *next ? 2 : 0;
}

int symfony_zend_required_slot(const HashTable *table, uint32_t slot, bool methods, const zend_function **next)
{
    const Bucket *bucket = &table->arData[slot];
    if (Z_TYPE(bucket->val) == IS_UNDEF) {
        return 0;
    }
    if (Z_TYPE(bucket->val) != IS_PTR || !bucket->key) {
        return -1;
    }
    if (methods) {
        const zend_function *method = Z_PTR(bucket->val);
        if (method->common.fn_flags & ZEND_ACC_CTOR) {
            return 0;
        }
        if (!method->common.function_name || !zend_string_equals_ci(method->common.function_name, bucket->key)) {
            return -1;
        }
        return symfony_zend_required_prototype(method, next);
    }
    const zend_property_info *info = Z_PTR(bucket->val);
    if (!has_required_attribute(info->attributes)) {
        return 0;
    }
    /* Reflection filters inherited private properties. Keep its visibility
     * checks and exception order for non-public or mangled names. */
    return (info->flags & ZEND_ACC_PUBLIC) && zend_string_equals(info->name, bucket->key) ? 1 : -1;
}

void symfony_zend_required_names(zval *out, const HashTable *table, bool methods, const uint32_t *slots, size_t count)
{
    if (!count) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    array_init_size(out, count);
    for (size_t i = 0; i < count; ++i) {
        const Bucket *bucket = &table->arData[slots[i]];
        const zend_function *method = methods ? Z_PTR(bucket->val) : NULL;
        add_next_index_str(out, zend_string_copy(method ? method->common.function_name : bucket->key));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(required_members_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, className, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, methods, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void required_members(zval *out, zval *name, zval *kind)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(name) != IS_STRING || !Z_STRLEN_P(name) || (Z_TYPE_P(kind) != IS_TRUE && Z_TYPE_P(kind) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || ce->type != ZEND_USER_CLASS || !(ce->ce_flags & ZEND_ACC_LINKED)) {
        return;
    }
    bool methods = Z_TYPE_P(kind) == IS_TRUE;
    const HashTable *table = methods ? &ce->function_table : &ce->properties_info;
    if (!HT_IS_PACKED(table)) {
        symfony_required_members(out, table, methods);
    }
}
BAG_READER_2(symfony_rust_required_members, required_members);


extern void symfony_subscriber_walk(zval *out, const zval *value);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(subscriber_type_args, 0, 1, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void subscriber_type(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (autowire_ready(value, WIRE_SUBSCRIBER_TYPE)) {
        int result = symfony_subscriber_type(Z_STR_P(value));
        if (result >= 0) {
            ZVAL_BOOL(out, result);
        }
    }
}
SINGLE_READER(symfony_rust_subscriber_type, subscriber_type);

static zend_always_inline void subscriber_name(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (autowire_ready(value, WIRE_SUBSCRIBER_NAME) && Z_STRLEN_P(value) <= 4096
        && symfony_autowire_name(out, Z_STR_P(value), true)) {
        ZVAL_COPY(out, value);
    }
}
SINGLE_READER(symfony_rust_subscriber_name, subscriber_name);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(subscriber_walk_args, 0, 1, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void subscriber_walk(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if ((Z_TYPE_P(value) == IS_OBJECT || Z_TYPE_P(value) == IS_ARRAY)
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_subscriber_walk(out, value);
    }
}
SINGLE_READER(symfony_rust_subscriber_walk, subscriber_walk);

/* DefinitionScan has already checked the class and initialized fields. */
int symfony_zend_definition_issue(const zval *value)
{
    zend_object *object = Z_OBJ_P(value);
    if (object->ce != validity_layout.owner && !bind_validity_definition(object->ce)) {
        return -1;
    }
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    if (Z_TYPE_P(errors) != IS_ARRAY) {
        return -1;
    }
    if (!zend_hash_num_elements(Z_ARRVAL_P(errors))) {
        return 0;
    }
    const zval *tags = OBJ_PROP(object, validity_layout.tags);
    if (Z_TYPE_P(tags) != IS_ARRAY) {
        return -1;
    }
    const zval *tag = zend_hash_str_find(Z_ARRVAL_P(tags), ZEND_STRL("container.error"));
    return !tag || Z_TYPE_P(tag) == IS_NULL ? 1 : Z_ISREF_P(tag) ? -1 : 0;
}

bool symfony_zend_simple_errors(const zval *value)
{
    const zval *errors = OBJ_PROP(Z_OBJ_P(value), validity_layout.errors);
    const zval *error;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(errors), error) {
        if (Z_TYPE_P(error) != IS_STRING) {
            return false;
        }
    } ZEND_HASH_FOREACH_END();
    return true;
}

extern void symfony_definition_errors(zval *out, const HashTable *definitions);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(definition_errors_args, 0, 1, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void definition_errors(zval *out, zval *definitions)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_definition_errors(out, Z_ARRVAL_P(definitions));
    }
}
SINGLE_READER(symfony_rust_definition_errors, definition_errors);

extern void symfony_private_references(zval *out, const zval *value, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(private_references_args, 0, 2, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void private_references(zval *out, zval *value, zval *aliases)
{
    ZVAL_NULL(out);
    if ((Z_TYPE_P(value) == IS_OBJECT || Z_TYPE_P(value) == IS_ARRAY) && Z_TYPE_P(aliases) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_private_references(out, value, Z_ARRVAL_P(aliases));
    }
}
BAG_READER_2(symfony_rust_private_references, private_references);

extern void symfony_subscriber_plan(zval *out, const zval *value, const zval *locator);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(subscriber_plan_args, 0, 2, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, locator, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void subscriber_plan(zval *out, zval *value, zval *locator)
{
    ZVAL_NULL(out);
    if ((Z_TYPE_P(value) == IS_OBJECT || (Z_TYPE_P(value) == IS_ARRAY && Z_TYPE_P(locator) == IS_NULL))
        && (Z_TYPE_P(locator) == IS_NULL || Z_TYPE_P(locator) == IS_STRING)
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_subscriber_plan(out, value, locator);
    }
}
BAG_READER_2(symfony_rust_subscriber_plan, subscriber_plan);

extern void symfony_lazy_proxy_target(zval *out, const zval *id, const HashTable *definitions, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(lazy_proxy_target_args, 0, 2, MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void lazy_proxy_target(zval *out, zval *builder, zval *id)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *object = Z_OBJ_P(builder);
    if (UNEXPECTED(zend_object_is_lazy(object) || (object->ce != alias_layout.builder && !bind_builder_aliases(object->ce)))) {
        return;
    }
    const zval *definitions = OBJ_PROP(object, alias_layout.definitions);
    const zval *aliases = OBJ_PROP(object, alias_layout.aliases);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(aliases) == IS_ARRAY) {
        symfony_lazy_proxy_target(out, id, Z_ARRVAL_P(definitions), Z_ARRVAL_P(aliases));
    }
}
BAG_READER_2(symfony_rust_lazy_proxy_target, lazy_proxy_target);

extern void symfony_required_references(zval *out, const zval *value, const HashTable *definitions, const HashTable *aliases);
extern void symfony_service_alternatives(zval *out, const zval *id, const zval *current, const HashTable *names);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(required_references_args, 0, 2, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void required_references(zval *out, zval *builder, zval *value)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(builder) != IS_OBJECT || (Z_TYPE_P(value) != IS_ARRAY && Z_TYPE_P(value) != IS_OBJECT)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *object = Z_OBJ_P(builder);
    if (zend_object_is_lazy(object) || (object->ce != alias_layout.builder && !bind_builder_aliases(object->ce))) {
        return;
    }
    const zval *definitions = OBJ_PROP(object, alias_layout.definitions);
    const zval *aliases = OBJ_PROP(object, alias_layout.aliases);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(aliases) == IS_ARRAY) {
        symfony_required_references(out, value, Z_ARRVAL_P(definitions), Z_ARRVAL_P(aliases));
    }
}
BAG_READER_2(symfony_rust_required_references, required_references);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(service_alternatives_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, current, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, names, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void service_alternatives(zval *out, zval *id, zval *current, zval *names)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(id) == IS_STRING && Z_TYPE_P(current) == IS_STRING && Z_TYPE_P(names) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_service_alternatives(out, id, current, Z_ARRVAL_P(names));
    }
}
BAG_READER_3(symfony_rust_service_alternatives, service_alternatives);

static const HashTable *inline_graph_nodes(const zval *graph)
{
    if (Z_TYPE_P(graph) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(graph))) {
        return NULL;
    }
    zend_class_entry *ce = Z_OBJCE_P(graph);
    if (ce != cycle_layout.graph) {
        if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Compiler\\ServiceReferenceGraph")
            || !alias_field(ce, ZEND_STRL("nodes"), MAY_BE_ARRAY, &cycle_layout.nodes)) {
            return NULL;
        }
        cycle_layout.graph = ce;
    }
    const zval *nodes = OBJ_PROP(Z_OBJ_P(graph), cycle_layout.nodes);
    return Z_TYPE_P(nodes) == IS_ARRAY ? Z_ARRVAL_P(nodes) : NULL;
}

/* The snapshot roots the original nodes while destructors run. Validate
 * the complete batch before detaching the first list. */
zend_object *symfony_zend_clearable_node(const zval *value)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT || Z_OBJCE_P(value) != cycle_layout.node)) {
        return NULL;
    }
    zend_object *node = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(node)
        || Z_TYPE_P(OBJ_PROP(node, cycle_layout.edges)) != IS_ARRAY
        || Z_TYPE_P(OBJ_PROP(node, cycle_layout.incoming)) != IS_ARRAY)) {
        return NULL;
    }
    return node;
}

static ZEND_COLD bool bind_graph_cleanup(void)
{
    zend_class_entry *node = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\compiler\\servicereferencegraphnode"));
    if (!promoted_record(node, ZEND_STRL("/Compiler/ServiceReferenceGraphNode.php"), 4, 2)
        || !bind_cycle_node(node)) {
        return false;
    }
    zend_function *clear = zend_hash_str_find_ptr(&node->function_table, ZEND_STRL("clear"));
    if (!clear || clear->type != ZEND_USER_FUNCTION || clear->common.scope != node
        || !(clear->common.fn_flags & ZEND_ACC_PUBLIC) || (clear->common.fn_flags & ZEND_ACC_STATIC)
        || clear->common.num_args) {
        return false;
    }
    analysis_layout.clear = clear;
    return true;
}

static zend_always_inline void reset_edge_list(zval *slot)
{
    zend_array *list = Z_ARRVAL_P(slot);
    if (list != &zend_empty_array) {
        ZVAL_EMPTY_ARRAY(slot);
        if (EXPECTED(!(GC_FLAGS(list) & IS_ARRAY_IMMUTABLE))) {
            if (EXPECTED(!GC_DELREF(list))) {
                zend_array_destroy(list);
            } else {
                /* A shared list may still belong to a collectable cycle. */
                gc_check_possible_root_no_ref((zend_refcounted *) list);
            }
        }
    }
}

extern bool symfony_graph_cleanup(const zval *packed, const Bucket *mixed, size_t count, zend_object **handles);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(clear_graph_args, 0, 1, IS_OBJECT, 1)
    ZEND_ARG_TYPE_INFO(0, graph, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void clear_graph(zval *out, zval *graph)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_array *nodes = (zend_array *) inline_graph_nodes(graph);
    uint32_t count = nodes ? zend_hash_num_elements(nodes) : 0;
    if (!count || !HT_IS_WITHOUT_HOLES(nodes)
        || (!analysis_layout.clear && !bind_graph_cleanup())) {
        return;
    }

    zend_object *small[64];
    zend_object **handles = count <= 64 ? small : safe_emalloc(count, sizeof(zend_object *), 0);
    bool packed = HT_IS_PACKED(nodes);
    if (symfony_graph_cleanup(packed ? nodes->arPacked : NULL, packed ? NULL : nodes->arData, count, handles)) {
        GC_TRY_ADDREF(nodes);
        zend_object *node;
        for (uint32_t i = 0; i < count; ++i) {
            node = handles[i];
            zval *outgoing = OBJ_PROP(node, cycle_layout.edges);
            zval *incoming = OBJ_PROP(node, cycle_layout.incoming);
            /* An earlier destructor may have rebound a property, unset it
             * or reset a later node to a lazy ghost. */
            if (UNEXPECTED(zend_object_is_lazy(node) || Z_TYPE_P(outgoing) != IS_ARRAY || Z_TYPE_P(incoming) != IS_ARRAY)) {
                zend_call_known_instance_method_with_0_params(analysis_layout.clear, node, NULL);
            } else {
                /* In the chained assignment outEdges is written first.
                 * Never hold an old list across the other assignment. */
                reset_edge_list(outgoing);
                if (UNEXPECTED(EG(exception))) {
                    break;
                }
                if (EXPECTED(Z_TYPE_P(incoming) == IS_ARRAY && !zend_object_is_lazy(node))) {
                    reset_edge_list(incoming);
                } else {
                    zval empty;
                    ZVAL_EMPTY_ARRAY(&empty);
                    zend_update_property(node->ce, node, ZEND_STRL("inEdges"), &empty);
                }
            }
            if (UNEXPECTED(EG(exception))) {
                break;
            }
        }
        /* The foreach variable outlives the iteration snapshot even when
         * a destructor recursively cleared the graph and then threw. */
        GC_ADDREF(node);
        zend_array_release(nodes);
        if (UNEXPECTED(EG(exception))) {
            OBJ_RELEASE(node);
        } else {
            ZVAL_OBJ(out, node);
        }
    }
    if (handles != small) {
        efree(handles);
    }
}
SINGLE_READER(symfony_rust_clear_graph, clear_graph);

/* Flag bits describe the original Definition getters. Custom or lazy
 * objects must keep their PHP calls in the original short-circuit order. */
int symfony_zend_inline_flags(const zval *definition)
{
    bool lazy;
    if (!symfony_zend_proxy_fields(definition, &lazy)) {
        return -1;
    }
    zend_object *object = Z_OBJ_P(definition);
    int shared = symfony_zend_inline_shared(definition);
    int visible = Z_TYPE_P(OBJ_PROP(object, validity_layout.is_public));
    int synthetic = Z_TYPE_P(OBJ_PROP(object, validity_layout.synthetic));
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    const zval *deprecated = OBJ_PROP(object, validity_layout.deprecation);
    const zval *tags = OBJ_PROP(object, validity_layout.tags);
    if (shared < 0 || (visible != IS_TRUE && visible != IS_FALSE) || (synthetic != IS_TRUE && synthetic != IS_FALSE)
        || Z_TYPE_P(errors) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY || Z_TYPE_P(tags) != IS_ARRAY) {
        return -1;
    }
    const zval *stop = zend_hash_str_find(Z_ARRVAL_P(tags), ZEND_STRL("container.do_not_inline"));
    if (stop && Z_ISREF_P(stop)) {
        return -1;
    }
    bool blocked = lazy || synthetic == IS_TRUE || zend_hash_num_elements(Z_ARRVAL_P(errors))
        || zend_hash_num_elements(Z_ARRVAL_P(deprecated)) || (stop && Z_TYPE_P(stop) != IS_NULL);
    return blocked | (shared << 1) | ((visible == IS_TRUE) << 2);
}

int symfony_zend_inline_factory_owner(const zval *definition)
{
    bool lazy;
    const zval *factory = symfony_zend_proxy_fields(definition, &lazy);
    if (!factory) {
        return -1;
    }
    if (Z_TYPE_P(factory) != IS_ARRAY) {
        return 0;
    }
    const zval *owner = zend_hash_index_find(Z_ARRVAL_P(factory), 0);
    if (!owner || Z_ISREF_P(owner)) {
        return -1;
    }
    if (Z_TYPE_P(owner) != IS_OBJECT) {
        return 0;
    }
    zend_long behavior;
    bool typed;
    return reference_definition(owner) || symfony_zend_reference_id(owner, &behavior, &typed) ? 1 : -1;
}

const HashTable *symfony_zend_inline_edges(const zval *node, bool incoming)
{
    if (Z_TYPE_P(node) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(node))
        || (Z_OBJCE_P(node) != cycle_layout.node && !bind_cycle_node(Z_OBJCE_P(node)))) {
        return NULL;
    }
    uint32_t offset = incoming ? cycle_layout.incoming : cycle_layout.edges;
    const zval *edges = OBJ_PROP(Z_OBJ_P(node), offset);
    return Z_TYPE_P(edges) == IS_ARRAY ? Z_ARRVAL_P(edges) : NULL;
}

const zval *symfony_zend_inline_source(const zval *edge, bool *deferred)
{
    if (Z_TYPE_P(edge) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(edge))
        || (Z_OBJCE_P(edge) != cycle_layout.edge && !bind_cycle_edge(Z_OBJCE_P(edge)))) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(edge);
    const zval *source = OBJ_PROP(object, cycle_layout.source);
    int weak = Z_TYPE_P(OBJ_PROP(object, cycle_layout.weak));
    int lazy = Z_TYPE_P(OBJ_PROP(object, cycle_layout.lazy));
    if (Z_TYPE_P(source) != IS_OBJECT || Z_OBJCE_P(source) != cycle_layout.node || zend_object_is_lazy(Z_OBJ_P(source))
        || (weak != IS_TRUE && weak != IS_FALSE) || (lazy != IS_TRUE && lazy != IS_FALSE)) {
        return NULL;
    }
    *deferred = weak == IS_TRUE || lazy == IS_TRUE;
    const zval *id = OBJ_PROP(Z_OBJ_P(source), cycle_layout.id);
    return Z_TYPE_P(id) == IS_STRING ? id : NULL;
}

const zval *symfony_zend_inline_node(const HashTable *nodes, const HashTable *roots, size_t index)
{
    if (HT_IS_PACKED(roots)) {
        return zend_hash_index_find(nodes, index);
    }
    const Bucket *b = &roots->arData[index];
    return b->key ? zend_hash_find(nodes, b->key) : zend_hash_index_find(nodes, b->h);
}

void symfony_zend_inline_idle(zval *out, const HashTable *roots, size_t last, const zval *first)
{
    zval key, id;
    array_init_size(out, 2);
    if (last == SIZE_MAX) {
        ZVAL_NULL(&key);
    } else {
        alias_slot_key(&key, roots, last);
    }
    if (first) {
        ZVAL_COPY(&id, first);
    } else {
        ZVAL_NULL(&id);
    }
    add_next_index_zval(out, &key);
    add_next_index_zval(out, &id);
}

extern void symfony_inline_service(zval *out, const HashTable *nodes, const zval *id, const zval *definition, bool same);
extern void symfony_inline_roots(zval *out, const HashTable *definitions, const HashTable *nodes,
    const HashTable *roots, const HashTable *selected);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(inline_service_args, 0, 4, MAY_BE_ARRAY | MAY_BE_BOOL | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, graph, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, current, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_inline_service)
{
    zval *graph, *id, *definition, *current;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(graph)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(definition)
        Z_PARAM_ZVAL(current)
    ZEND_PARSE_PARAMETERS_END();
    if (Z_TYPE_P(id) != IS_STRING || Z_TYPE_P(current) != IS_STRING || Z_TYPE_P(definition) != IS_OBJECT
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        RETURN_NULL();
    }
    const HashTable *nodes = inline_graph_nodes(graph);
    ZVAL_NULL(return_value);
    if (nodes) {
        symfony_inline_service(return_value, nodes, id, definition, zend_string_equals(Z_STR_P(id), Z_STR_P(current)));
    }
}

static const HashTable *inline_builder_definitions(const zval *builder)
{
    if (Z_TYPE_P(builder) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(builder))
        || (Z_OBJCE_P(builder) != alias_layout.builder && !bind_builder_aliases(Z_OBJCE_P(builder)))) {
        return NULL;
    }
    const zval *map = OBJ_PROP(Z_OBJ_P(builder), alias_layout.definitions);
    return Z_TYPE_P(map) == IS_ARRAY ? Z_ARRVAL_P(map) : NULL;
}

/* A borrowed read of the eager fields of an ordinary definition. */
int symfony_zend_factory_builder_fields(const zval *value, const zval **fields)
{
    bool lazy;
    const zval *factory = symfony_zend_proxy_fields(value, &lazy);
    if (!factory) {
        return -1;
    }
    const zend_object *object = Z_OBJ_P(value);
    int synthetic = Z_TYPE_P(OBJ_PROP(object, reference_layout.synthetic));
    fields[0] = OBJ_PROP(object, reference_layout.arguments);
    fields[1] = factory;
    fields[2] = OBJ_PROP(object, reference_layout.properties);
    fields[3] = OBJ_PROP(object, reference_layout.calls);
    fields[4] = OBJ_PROP(object, reference_layout.configurator);
    if ((synthetic != IS_TRUE && synthetic != IS_FALSE)
        || Z_TYPE_P(fields[0]) != IS_ARRAY || Z_TYPE_P(fields[2]) != IS_ARRAY || Z_TYPE_P(fields[3]) != IS_ARRAY
        || (Z_TYPE_P(fields[4]) != IS_NULL && Z_TYPE_P(fields[4]) != IS_ARRAY && Z_TYPE_P(fields[4]) != IS_STRING)) {
        return -1;
    }
    return lazy || synthetic == IS_TRUE;
}

const zend_string *symfony_zend_factory_builder_name(const HashTable *definitions, size_t index)
{
    if (index >= definitions->nNumUsed || HT_IS_PACKED(definitions)
        || Z_TYPE(definitions->arData[index].val) == IS_UNDEF) {
        return NULL;
    }
    return definitions->arData[index].key;
}

extern void symfony_factory_builder_cycle(zval *out, const HashTable *definitions, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(factory_builder_cycle_args, 0, 1, MAY_BE_ARRAY | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void factory_builder_cycle(zval *out, zval *builder)
{
    ZVAL_NULL(out);
    if (ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex || zend_execute_internal) {
        return;
    }
    const HashTable *definitions = inline_builder_definitions(builder);
    if (!definitions) {
        return;
    }
    const zval *aliases = OBJ_PROP(Z_OBJ_P(builder), alias_layout.aliases);
    if (Z_TYPE_P(aliases) == IS_ARRAY) {
        symfony_factory_builder_cycle(out, definitions, Z_ARRVAL_P(aliases));
    }
}
SINGLE_READER(symfony_rust_factory_builder_cycle, factory_builder_cycle);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(inline_roots_args, 0, 4, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, analyzed, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, graph, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, selected, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_inline_roots)
{
    zval *builder, *analyzed, *graph, *selected;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(builder)
        Z_PARAM_ZVAL(analyzed)
        Z_PARAM_ZVAL(graph)
        Z_PARAM_ZVAL(selected)
    ZEND_PARSE_PARAMETERS_END();
    if (Z_TYPE_P(selected) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        RETURN_NULL();
    }
    const HashTable *definitions = inline_builder_definitions(builder);
    const HashTable *roots = inline_builder_definitions(analyzed);
    const HashTable *nodes = inline_graph_nodes(graph);
    ZVAL_NULL(return_value);
    if (definitions && roots && nodes) {
        symfony_inline_roots(return_value, definitions, nodes, roots, Z_ARRVAL_P(selected));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(inline_leaf_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void inline_leaf(zval *out, zval *definition)
{
    const zval *fields[5];
    ZVAL_BOOL(out, !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
        && symfony_zend_retention_fields(definition, fields)
        && pristine_reference_array(fields[0]) && pristine_reference_array(fields[1])
        && pristine_reference_array(fields[2]) && !fields[3] && !fields[4]);
}
SINGLE_READER(symfony_rust_inline_leaf, inline_leaf);

extern void symfony_proxy_candidates(zval *out, const zval *input);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(proxy_candidates_args, 0, 1, MAY_BE_BOOL | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void proxy_candidates(zval *out, zval *input)
{
    ZVAL_NULL(out);
    if (EXPECTED(!ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex)) {
        symfony_proxy_candidates(out, input);
    }
}
SINGLE_READER(symfony_rust_proxy_candidates, proxy_candidates);

extern void symfony_simple_root(zval *out, const zval *const fields[5], bool tracked,
    const symfony_inline_tables *tables);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(simple_root_args, 0, 3, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void simple_root(zval *out, zval *dumper, zval *id, zval *definition)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *builder = inline_builder(Z_OBJ_P(dumper));
    const zval *fields[5];
    if (!builder || !symfony_zend_inline_fields(definition, fields)) {
        return;
    }
    zend_object *object = Z_OBJ_P(definition);
    if ((object->ce != validity_layout.owner && !bind_validity_definition(object->ce))
        || (!validity_layout.trivial_bound && !bind_trivial_fields(object->ce))
        || Z_TYPE_P(OBJ_PROP(object, validity_layout.lazy)) != IS_FALSE) {
        return;
    }
    /* The reset tag belongs to the registered service. A different receiver
     * can be supplied by a proxy dumper, or by a callback replacing a service. */
    const zval *definitions = OBJ_PROP(builder, alias_layout.definitions);
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    if (Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(tags) != IS_ARRAY) {
        return;
    }
    const zval *registered = zend_symtable_find(Z_ARRVAL_P(definitions), Z_STR_P(id));
    if (!registered || Z_TYPE_P(registered) != IS_OBJECT || Z_OBJ_P(registered) != object) {
        return;
    }
    const zval *tracked = zend_hash_str_find(Z_ARRVAL_P(tags), ZEND_STRL("container.tracked_for_reset"));
    if (tracked && Z_TYPE_P(tracked) != IS_ARRAY) {
        return;
    }
    /* The namespace binding stays in PHP. Cache only the built-in check,
     * which is reset along with the property offsets at request shutdown. */
    if (UNEXPECTED(!inline_slots.filter_bound)) {
        const zend_function *filter = zend_fetch_function_str(ZEND_STRL("array_filter"));
        if (!filter || filter->type != ZEND_INTERNAL_FUNCTION) {
            return;
        }
        inline_slots.filter_bound = true;
    }
    symfony_inline_tables tables;
    bool references = read_inline_tables(&tables, Z_OBJ_P(dumper), builder, id)
        && zend_hash_num_elements(tables.calls);
    symfony_simple_root(out, fields, tracked != NULL, references ? &tables : NULL);
}
BAG_READER_3(symfony_rust_simple_root, simple_root);

static zend_always_inline int service_file_kind(zend_object *object, const zval *tag)
{
    if (!tag || !zend_is_true((zval *) tag)) {
        return tag ? 2 : 1;
    }
    const zval *tags = OBJ_PROP(object, validity_layout.tags);
    const zval *deprecated = OBJ_PROP(object, validity_layout.deprecation);
    if (Z_TYPE_P(tags) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY) {
        return 0;
    }
    const zval *found = zend_symtable_find(Z_ARRVAL_P(tags), Z_STR_P(tag));
    if (found && Z_TYPE_P(found) == IS_REFERENCE) {
        return 0;
    }
    return found && Z_TYPE_P(found) != IS_NULL && !zend_hash_num_elements(Z_ARRVAL_P(deprecated)) ? 1 : 2;
}

// A non-trivial definition may already have a reserved method name. Never
// create that name while inspecting the dumper's live maps.
int symfony_zend_service_factory(const zval *value, const zval *tag)
{
    zval decision;
    trivial_instance(&decision, (zval *) value);
    if (Z_TYPE(decision) != IS_FALSE) {
        return 0;
    }
    return service_file_kind(Z_OBJ_P(value), tag);
}

typedef struct {
    const HashTable *aliases, *definitions, *single_use, *methods;
    const zval *tag;
} symfony_call_tables;

extern void symfony_service_call(zval *out, const symfony_call_tables *tables, const zval *id, const zval *reference);

static zend_always_inline zend_object *read_call_tables(zend_object *object, symfony_call_tables *tables)
{
    zend_object *builder = inline_builder(object);
    if (UNEXPECTED(!builder)) {
        return NULL;
    }
    const zval *aliases = OBJ_PROP(builder, alias_layout.aliases);
    const zval *definitions = OBJ_PROP(builder, alias_layout.definitions);
    const zval *single = OBJ_PROP(object, inline_slots.single);
    const zval *methods = OBJ_PROP(object, inline_slots.methods);
    const zval *files = OBJ_PROP(object, inline_slots.files);
    const zval *factories = OBJ_PROP(object, inline_slots.factories);
    const zval *tag = OBJ_PROP(object, inline_slots.tag);
    if (Z_TYPE_P(aliases) != IS_ARRAY || Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(single) != IS_ARRAY) {
        return NULL;
    }
    bool split = Z_TYPE_P(files) == IS_TRUE && Z_TYPE_P(factories) == IS_FALSE;
    bool named = Z_TYPE_P(methods) == IS_ARRAY && (Z_TYPE_P(files) == IS_FALSE
        || (Z_TYPE_P(files) == IS_TRUE && (Z_TYPE_P(factories) == IS_TRUE || (split && Z_TYPE_P(tag) == IS_STRING))));
    *tables = (symfony_call_tables) {
        Z_ARRVAL_P(aliases), Z_ARRVAL_P(definitions), Z_ARRVAL_P(single),
        named ? Z_ARRVAL_P(methods) : &zend_empty_array, split ? tag : NULL,
    };
    return builder;
}

static zend_always_inline void service_call(zval *out, zval *dumper, zval *id, zval *reference)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || (Z_TYPE_P(reference) != IS_NULL && Z_TYPE_P(reference) != IS_OBJECT)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    symfony_call_tables tables;
    if (UNEXPECTED(!read_call_tables(Z_OBJ_P(dumper), &tables))) {
        return;
    }
    symfony_service_call(out, &tables, id, reference);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_call_args, 0, 3, MAY_BE_TRUE | MAY_BE_STRING | MAY_BE_OBJECT | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, reference, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_service_call, service_call);

/* A reflected closure shares static variables, but can have its own cache
 * for unqualified PHP calls. Keep the original calls in that frame. */
static zend_always_inline bool reflected_dumper_method(const zend_execute_data *call)
{
    const zend_execute_data *frame = call->prev_execute_data;
    return frame && frame->func && (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE);
}

/* Frameless calls already have the user frame as current_execute_data. */
static zend_always_inline const zend_execute_data *dumper_frame(void)
{
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        return frame->prev_execute_data;
    }
    return frame;
}

extern void symfony_service_conditionals(zval *out, const symfony_call_tables *tables, const zval *value, int64_t bound);

static zend_always_inline void service_conditionals(zval *out, zval *dumper, zval *value, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(bound) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    /* Keep the entire condition in PHP when a reflected wrapper can use
     * a different namespace binding under the tracing JIT. */
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || reflected_dumper_method(frame))) {
        return;
    }
    symfony_call_tables tables;
    if (read_call_tables(Z_OBJ_P(dumper), &tables)) {
        symfony_service_conditionals(out, &tables, value, Z_LVAL_P(bound));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_conditionals_args, 0, 3, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_service_conditionals, service_conditionals);

typedef struct {
    symfony_call_tables calls;
    const HashTable *variables;
    const HashTable *exported;
    const zend_object *builder;
    const zval *locals;
    const HashTable *directory;
    zend_object *dumper;
} symfony_argument_tables;

static zend_always_inline zend_object *definition_storage(const zval *storage, const zval *value)
{
    if (Z_TYPE_P(storage) != IS_OBJECT || Z_OBJCE_P(storage)->type != ZEND_INTERNAL_CLASS
        || !zend_string_equals_literal(Z_OBJCE_P(storage)->name, "SplObjectStorage")
        || zend_object_is_lazy(Z_OBJ_P(storage))) {
        return NULL;
    }
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.definition
        || (object->ce != validity_layout.owner && !bind_validity_definition(object->ce))) {
        return NULL;
    }
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    if (Z_TYPE_P(errors) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(errors))) {
        return NULL;
    }
    return Z_OBJ_P(storage);
}

bool symfony_zend_definition_variable(zval *out, const zval *storage, const zval *value)
{
    zend_object *map = definition_storage(storage, value);
    return map && map->handlers->read_dimension(map, (zval *) value, BP_VAR_IS, out) == out
        && Z_TYPE_P(out) == IS_OBJECT;
}

/* A mapped definition (even a null entry) follows the variable path. Use
 * SPL's uninitialized result to distinguish a miss from a mapped value. */
const zval *symfony_zend_inline_receiver(const zval *storage, const zval *value, zval *local, const zval **fields)
{
    if (Z_TYPE_P(value) != IS_OBJECT || Z_OBJCE_P(value) != reference_layout.definition) {
        return NULL;
    }
    zend_object *map = definition_storage(storage, value);
    if (!map || map->handlers->read_dimension(map, (zval *) value, BP_VAR_IS, local) != &EG(uninitialized_zval)
        || symfony_zend_factory_builder_fields(value, fields) != 0) {
        return NULL;
    }
    const zend_object *object = Z_OBJ_P(value);
    const zval *name = OBJ_PROP(object, reference_layout.class_name);
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    if ((Z_TYPE_P(name) != IS_STRING && Z_TYPE_P(name) != IS_NULL)
        || Z_TYPE_P(tags) != IS_ARRAY) {
        return NULL;
    }
    fields[5] = tags;
    return name;
}

static zend_always_inline zend_object *builder_bag_object(const zend_object *builder)
{
    /* Cache the declared offset for the bound class in this request.
     * Compilation can replace the bag, so always read the current object. */
    if (UNEXPECTED(builder->ce != alias_layout.builder)) {
        return NULL;
    }
    if (UNEXPECTED(!alias_layout.bag)) {
        const zend_property_info *field = zend_hash_str_find_ptr(&builder->ce->properties_info, ZEND_STRL("parameterBag"));
        if (!field || field->ce != builder->ce->parent || field->hooks || !(field->flags & ZEND_ACC_PROTECTED)
            || (field->flags & ZEND_ACC_STATIC) || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
            return NULL;
        }
        alias_layout.bag = field->offset;
    }
    const zval *value = OBJ_PROP(builder, alias_layout.bag);
    return Z_TYPE_P(value) == IS_OBJECT ? Z_OBJ_P(value) : NULL;
}

/* A nonempty array could be replaced by a parameter in dumpValue(). Only
 * skip PHP's strict array_search when even the element counts rule it out. */
bool symfony_zend_distinct_parameter(const zend_object *builder, size_t count)
{
    zend_object *bag = builder_bag_object(builder);
    if (!bag || zend_object_is_lazy(bag)
        || !zend_string_equals_literal(bag->ce->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\FrozenParameterBag")
        || !bag->ce->parent
        || !zend_string_equals_literal(bag->ce->parent->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\ParameterBag")) {
        return false;
    }
    const zend_property_info *field = zend_hash_str_find_ptr(&bag->ce->properties_info, ZEND_STRL("parameters"));
    const zend_function *all = zend_hash_str_find_ptr(&bag->ce->function_table, ZEND_STRL("all"));
    if (!all || all->common.scope != bag->ce->parent || !field || field->ce != bag->ce->parent
        || field->hooks || !(field->flags & ZEND_ACC_PROTECTED) || (field->flags & ZEND_ACC_STATIC)
        || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET) {
        return false;
    }
    const zval *values = OBJ_PROP(bag, field->offset);
    if (Z_TYPE_P(values) != IS_ARRAY || Z_ARRVAL_P(values)->nNumUsed > 256) {
        return false;
    }
    zval *item;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(values), item) {
        if (Z_TYPE_P(item) == IS_REFERENCE || Z_TYPE_P(item) == IS_INDIRECT
            || (Z_TYPE_P(item) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(item)) == count)) {
            return false;
        }
    } ZEND_HASH_FOREACH_END();
    return true;
}

/* Keep serialize_precision and PHP's exact spellings for negative zero,
 * infinities and NaNs. No object or array reaches the exporter. */
void symfony_zend_argument_double(zval *out, const zval *value)
{
    smart_str text = {0};
    if (Z_TYPE_P(value) == IS_DOUBLE && php_var_export_ex((zval *) value, 1, &text) == SUCCESS) {
        ZVAL_STR(out, smart_str_extract(&text));
    } else {
        smart_str_free(&text);
        ZVAL_NULL(out);
    }
}

const zval *symfony_zend_argument_class(const zval *value, bool *exposed, bool *shared)
{
    zval decision;
    trivial_instance(&decision, (zval *) value);
    if (Z_TYPE(decision) != IS_TRUE) {
        return NULL;
    }
    int stored = symfony_zend_inline_shared(value);
    if (stored < 0 || (!stored && !shared)) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(value);
    if (!stored) {
        const zval *tags = OBJ_PROP(object, reference_layout.tags);
        if (Z_TYPE_P(tags) != IS_ARRAY || zend_hash_str_exists(Z_ARRVAL_P(tags), ZEND_STRL("container.tracked_for_reset"))) {
            return NULL;
        }
    }
    if (shared) {
        *shared = stored != 0;
    }
    const zval *name = OBJ_PROP(object, reference_layout.class_name);
    const zval *visibility = OBJ_PROP(object, validity_layout.is_public);
    if (Z_TYPE_P(name) != IS_STRING || (Z_TYPE_P(visibility) != IS_FALSE && Z_TYPE_P(visibility) != IS_TRUE)
        || zend_hash_num_elements(Z_ARRVAL_P(OBJ_PROP(object, reference_layout.arguments)))
        || zend_hash_num_elements(Z_ARRVAL_P(OBJ_PROP(object, validity_layout.errors)))
        || Z_TYPE_P(OBJ_PROP(object, reference_layout.factory)) != IS_NULL
        || zend_string_equals_literal(Z_STR_P(name), "Symfony\\Component\\DependencyInjection\\ServiceLocator")) {
        return NULL;
    }
    *exposed = Z_TYPE_P(visibility) == IS_TRUE;
    return name;
}

extern void symfony_constructor_arguments(zval *out, const symfony_argument_tables *tables,
    const HashTable *values, int64_t bound);

extern void symfony_directory_plan(zval *out, const zval *pattern, int64_t count);
extern void symfony_relative_path(zval *out, const HashTable *plan, const HashTable *exports,
    const zval *input, bool split, int64_t bound);

const zval *symfony_zend_path_fragment(const HashTable *exports, const uint8_t *key, size_t length)
{
    return zend_symtable_str_find((HashTable *) exports, (const char *) key, length);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(directory_plan_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, pattern, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, optional, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void directory_plan(zval *out, zval *pattern, zval *count)
{
    ZVAL_NULL(out);
#ifdef PHP_WIN32
    (void) pattern;
    (void) count;
#else
    if (Z_TYPE_P(pattern) != IS_STRING || Z_TYPE_P(count) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || !symfony_zend_pcre_defaults()) {
        return;
    }
    const zend_function *format = zend_fetch_function_str(ZEND_STRL("sprintf"));
    if (format && format->type == ZEND_INTERNAL_FUNCTION) {
        symfony_directory_plan(out, pattern, Z_LVAL_P(count));
    }
#endif
}
BAG_READER_2(symfony_rust_directory_plan, directory_plan);

/* Bind the segments to the same pattern and depth that produced them.
 * Never reuse a previous dump after a callback changed the directory. */
static zend_always_inline const HashTable *current_directory(zend_object *owner, const zval *pattern)
{
    if (UNEXPECTED(!inline_slots.plan || Z_TYPE_P(pattern) != IS_STRING || !symfony_zend_pcre_defaults())) {
        return NULL;
    }
    const zval *value = OBJ_PROP(owner, inline_slots.plan);
    const zval *count = OBJ_PROP(owner, inline_slots.depth);
    if (Z_TYPE_P(value) != IS_ARRAY || Z_TYPE_P(count) != IS_LONG || (zend_ulong) Z_LVAL_P(count) > 6) {
        return NULL;
    }
    const HashTable *plan = Z_ARRVAL_P(value);
    if (!HT_IS_PACKED(plan) || plan->nNumUsed != (uint32_t) Z_LVAL_P(count) + 2
        || plan->nNumOfElements != plan->nNumUsed || Z_TYPE(plan->arPacked[0]) != IS_STRING
        || Z_STR(plan->arPacked[0]) != Z_STR_P(pattern)) {
        return NULL;
    }
    return plan;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(relative_path_args, 0, 3, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void relative_path(zval *out, zval *dumper, zval *input, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(input) != IS_STRING || Z_TYPE_P(bound) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    if (!inline_builder(owner)) {
        return;
    }
    const HashTable *plan = current_directory(owner, OBJ_PROP(owner, inline_slots.directory));
    const zval *exports = OBJ_PROP(owner, inline_slots.exported);
    const zval *files = OBJ_PROP(owner, inline_slots.files);
    if (plan && Z_TYPE_P(exports) == IS_ARRAY && (Z_TYPE_P(files) == IS_TRUE || Z_TYPE_P(files) == IS_FALSE)) {
        symfony_relative_path(out, plan, Z_ARRVAL_P(exports), input, Z_TYPE_P(files) == IS_TRUE, Z_LVAL_P(bound));
    }
}
BAG_READER_3(symfony_rust_relative_path, relative_path);

static zend_always_inline bool read_argument_context(symfony_argument_tables *tables, zval *dumper, zval *bound)
{
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(bound) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return false;
    }
    zend_object *object = Z_OBJ_P(dumper);
    tables->builder = read_call_tables(object, &tables->calls);
    if (!tables->builder) {
        return false;
    }
    const zval *variables = OBJ_PROP(object, inline_slots.reserved);
    const zval *exported = OBJ_PROP(object, inline_slots.exported);
    if (Z_TYPE_P(variables) != IS_ARRAY && Z_TYPE_P(variables) != IS_NULL) {
        return false;
    }
    tables->variables = Z_TYPE_P(variables) == IS_ARRAY ? Z_ARRVAL_P(variables) : &zend_empty_array;
    const zval *pattern = OBJ_PROP(object, inline_slots.directory);
    tables->directory = Z_TYPE_P(pattern) == IS_NULL ? NULL : current_directory(object, pattern);
    tables->exported = Z_TYPE_P(exported) == IS_ARRAY && (Z_TYPE_P(pattern) == IS_NULL || tables->directory)
        ? Z_ARRVAL_P(exported) : &zend_empty_array;
    tables->locals = OBJ_PROP(object, inline_slots.locals);
    tables->dumper = object;
    return true;
}

static zend_always_inline bool read_argument_tables(symfony_argument_tables *tables, zval *dumper, const zval *values, zval *bound)
{
    return Z_TYPE_P(values) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(values))
        && zend_hash_num_elements(Z_ARRVAL_P(values)) <= 4096 && read_argument_context(tables, dumper, bound);
}

static zend_always_inline void constructor_arguments(zval *out, zval *dumper, zval *values, zval *bound)
{
    ZVAL_NULL(out);
    symfony_argument_tables tables;
    if (!read_argument_tables(&tables, dumper, values, bound)) {
        return;
    }
    symfony_constructor_arguments(out, &tables, Z_ARRVAL_P(values), Z_LVAL_P(bound));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(constructor_arguments_args, 0, 3, MAY_BE_LONG | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_constructor_arguments, constructor_arguments);

extern void symfony_service_setup(zval *out, const symfony_argument_tables *tables, uint8_t kind,
    const HashTable *values, const zend_string *variable, int64_t bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_setup_args, 0, 4, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, variable, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline bool dumper_format_available(void)
{
    if (UNEXPECTED(!inline_slots.sprintf_bound)) {
        const zend_function *format = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("sprintf"));
        if (!format || format->type != ZEND_INTERNAL_FUNCTION) {
            return false;
        }
        inline_slots.sprintf_bound = true;
    }
    return true;
}

static zend_always_inline void object_factory(zval *out, zval *dumper, zval *callable, zval *bound)
{
    ZVAL_NULL(out);
    symfony_argument_tables tables;
    if (dumper_format_available() && read_argument_tables(&tables, dumper, callable, bound)) {
        symfony_service_setup(out, &tables, 3, Z_ARRVAL_P(callable), ZSTR_EMPTY_ALLOC(), Z_LVAL_P(bound));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(object_factory_args, 0, 3, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, callable, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_object_factory, object_factory);

int symfony_zend_preload_fields(const zval *value, const zend_string *tag, const zval **fields)
{
    if (reference_layout.definition && Z_TYPE_P(value) == IS_OBJECT
        && !instanceof_function(Z_OBJCE_P(value), reference_layout.definition)) {
        return 0;
    }
    zend_object *object = reference_definition(value);
    if (UNEXPECTED(!object || object->ce != reference_layout.definition
        || (!reference_layout.factory_bound && !bind_factory_fields()))) {
        return -1;
    }
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    if (UNEXPECTED(Z_TYPE_P(tags) != IS_ARRAY)) {
        return -1;
    }
    fields[0] = zend_hash_num_elements(Z_ARRVAL_P(tags))
        ? zend_symtable_find(Z_ARRVAL_P(tags), (zend_string *) tag) : NULL;
    fields[1] = OBJ_PROP(object, reference_layout.class_name);
    fields[2] = OBJ_PROP(object, reference_layout.factory);
    return 1;
}

typedef struct {
    zend_string *source;
    size_t start, length;
} symfony_preload_name;

void symfony_zend_preload_result(zval *out, const symfony_preload_name *names, size_t count)
{
    array_init_size(out, count);
    for (size_t i = 0; i < count; ++i) {
        zend_string *source = names[i].source;
        size_t len = names[i].length;
        ZEND_ASSERT(names[i].start <= ZSTR_LEN(source) && len <= ZSTR_LEN(source) - names[i].start);
        add_next_index_str(out, len == ZSTR_LEN(source) ? zend_string_copy(source)
            : zend_string_init(ZSTR_VAL(source) + names[i].start, len, 0));
    }
}

extern void symfony_preload_classes(zval *out, const zval *definition, const zend_string *tag, int64_t bound);

static zend_always_inline void preload_classes(zval *out, zval *dumper, zval *definition, zval *bound)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(definition) != IS_OBJECT || Z_TYPE_P(bound) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    if (UNEXPECTED(zend_object_is_lazy(owner)
        || (owner->ce != inline_slots.dumper && !bind_inline_dumper(owner->ce))
        || (!inline_slots.preload && !alias_field(owner->ce, ZEND_STRL("preloadTags"), MAY_BE_ARRAY, &inline_slots.preload)))) {
        return;
    }
    const zval *tags = OBJ_PROP(owner, inline_slots.preload);
    const zval *tag = Z_TYPE_P(tags) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(tags), 0) : NULL;
    if (tag && Z_TYPE_P(tag) == IS_STRING) {
        symfony_preload_classes(out, definition, Z_STR_P(tag), Z_LVAL_P(bound));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(preload_classes_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_preload_classes, preload_classes);

/* collectLineage() removes and reinserts the child after its parents.
 * Walk the live values without changing the PHP array cursor. */
const zval *symfony_zend_include_next(const HashTable *files, uint32_t *position)
{
    while (*position < files->nNumUsed) {
        uint32_t index = (*position)++;
        const zval *file = HT_IS_PACKED(files) ? &files->arPacked[index] : &files->arData[index].val;
        if (Z_TYPE_P(file) != IS_UNDEF) {
            return Z_TYPE_P(file) == IS_STRING ? file : NULL;
        }
    }
    return NULL;
}

int symfony_zend_include_mark(zval *changes, const HashTable *initial, const zval *file, uint32_t capacity)
{
    zend_string *key = Z_STR_P(file);
    if (Z_TYPE_P(changes) != IS_ARRAY) {
        if (initial) {
            ZVAL_ARR(changes, zend_array_dup((HashTable *) initial));
        } else {
            array_init_size(changes, capacity < 256 ? capacity : 256);
        }
    }
    HashTable *table = Z_ARRVAL_P(changes);
    zval flag;
    ZVAL_TRUE(&flag);
    zend_ulong index;
    if (ZEND_HANDLE_NUMERIC(key, index) ? zend_hash_index_add(table, index, &flag) : zend_hash_add(table, key, &flag)) {
        return 1;
    }
    zval *slot = zend_symtable_find(table, key);
    if (slot) {
        if (Z_TYPE_P(slot) == IS_TRUE) {
            return 0;
        }
        if (Z_TYPE_P(slot) != IS_NULL) {
            return -1;
        }
    }
    zend_symtable_update(table, key, &flag);
    return 1;
}

void symfony_zend_include_single(zval *out, const zval *file, const uint8_t *before, size_t prefix,
    const uint8_t *after, size_t suffix, bool publish)
{
    zend_string *text = zend_string_concat3((const char *) before, prefix,
        Z_STRVAL_P(file), Z_STRLEN_P(file), (const char *) after, suffix);
    if (!publish) {
        ZVAL_STR(out, text);
        return;
    }
    zval changes, flag;
    array_init_size(&changes, 1);
    ZVAL_TRUE(&flag);
    zend_symtable_add_new(Z_ARRVAL(changes), Z_STR_P(file), &flag);
    array_init_size(out, 2);
    add_next_index_str(out, text);
    add_next_index_zval(out, &changes);
}

void symfony_zend_include_result(zval *out, const uint8_t *text, size_t length, zval *changes)
{
    array_init_size(out, 2);
    add_next_index_stringl(out, (const char *) text, length);
    add_next_index_zval(out, changes);
    ZVAL_UNDEF(changes);
}

extern bool symfony_include_builtins(void);
extern void symfony_service_includes(zval *out, const HashTable *files, const HashTable *included, const zend_string *layout);

static PHP_FUNCTION(symfony_rust_include_builtins)
{
    ZEND_PARSE_PARAMETERS_NONE();
    const zend_execute_data *frame = dumper_frame();
    RETURN_BOOL(frame && frame->func && !(frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE) && symfony_include_builtins());
}

static zend_always_inline void service_includes(zval *out, zval *files, zval *included, zval *layout)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(files) != IS_ARRAY || Z_TYPE_P(included) != IS_ARRAY || Z_TYPE_P(layout) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    if (!dumper_format_available()) {
        return;
    }
    symfony_service_includes(out, Z_ARRVAL_P(files), Z_ARRVAL_P(included), Z_STR_P(layout));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_includes_args, 0, 3, MAY_BE_ARRAY | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, files, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, included, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, layout, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_service_includes, service_includes);

extern void symfony_circular_methods(zval *out, const symfony_argument_tables *tables,
    const HashTable *values, const zval *definition, const zend_string *id, int64_t bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(circular_methods_args, 0, 5, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

extern void symfony_service_block(zval *out, const zend_string *code, bool bound);

static zend_always_inline void service_block(zval *out, zval *code, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(code) != IS_STRING || (Z_TYPE_P(bound) != IS_FALSE && Z_TYPE_P(bound) != IS_TRUE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    symfony_service_block(out, Z_STR_P(code), Z_TYPE_P(bound) == IS_TRUE);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_block_args, 0, 2, MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, code, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_2(symfony_rust_service_block, service_block);

static PHP_FUNCTION(symfony_rust_circular_methods)
{
    zval *dumper, *values, *definition, *id, *bound;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(values)
        Z_PARAM_ZVAL(definition)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(bound)
    ZEND_PARSE_PARAMETERS_END();

    symfony_argument_tables tables;
    if (Z_TYPE_P(id) != IS_STRING || reflected_dumper_method(execute_data)
        || !dumper_format_available() || !read_argument_tables(&tables, dumper, values, bound)) {
        RETURN_NULL();
    }
    ZVAL_NULL(return_value);
    symfony_circular_methods(return_value, &tables, Z_ARRVAL_P(values), definition, Z_STR_P(id), Z_LVAL_P(bound));
}

static zend_always_inline void service_setup(INTERNAL_FUNCTION_PARAMETERS, uint8_t kind)
{
    zval *dumper, *values, *variable, *bound;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(values)
        Z_PARAM_ZVAL(variable)
        Z_PARAM_ZVAL(bound)
    ZEND_PARSE_PARAMETERS_END();

    symfony_argument_tables tables;
    if (Z_TYPE_P(variable) != IS_STRING || (kind == 1 && reflected_dumper_method(execute_data))
        || !dumper_format_available() || !read_argument_tables(&tables, dumper, values, bound)) {
        RETURN_NULL();
    }
    ZVAL_NULL(return_value);
    symfony_service_setup(return_value, &tables, kind, Z_ARRVAL_P(values), Z_STR_P(variable), Z_LVAL_P(bound));
}

static PHP_FUNCTION(symfony_rust_service_properties)
{
    service_setup(INTERNAL_FUNCTION_PARAM_PASSTHRU, 0);
}

static PHP_FUNCTION(symfony_rust_service_methods)
{
    service_setup(INTERNAL_FUNCTION_PARAM_PASSTHRU, 1);
}

extern void symfony_function_configurator(zval *out, const zend_string *name, const zend_string *variable);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(function_configurator_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, variable, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void function_configurator(zval *out, zval *name, zval *variable)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(name) != IS_STRING || Z_TYPE_P(variable) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    if (dumper_format_available()) {
        symfony_function_configurator(out, Z_STR_P(name), Z_STR_P(variable));
    }
}
BAG_READER_2(symfony_rust_function_configurator, function_configurator);

static PHP_FUNCTION(symfony_rust_service_configurator)
{
    service_setup(INTERNAL_FUNCTION_PARAM_PASSTHRU, 2);
}

/* The low-level adapter is a read-only probe outside addNewInstance. */
bool symfony_zend_stage_receiver(zval *pending, const symfony_argument_tables *tables)
{
    const zend_execute_data *frame = dumper_frame();
    if (!frame || !frame->func || frame->func->common.scope != inline_slots.dumper
        || !frame->func->common.function_name
        || !zend_string_equals_literal(frame->func->common.function_name, "addNewInstance")
        || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE)
        || Z_TYPE(frame->This) != IS_OBJECT || Z_OBJ(frame->This) != tables->dumper) {
        return false;
    }
    ZVAL_EMPTY_ARRAY(pending);
    return true;
}

extern void symfony_instance_statement(zval *out, const zval *definition, const HashTable *exports, const symfony_argument_tables *tables,
    const zval *class_name, const zval *factory, const HashTable *arguments, const zend_string *prefix, int64_t bound, bool expressions, zval *pending);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(instance_statement_args, 0, 4, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, prefix, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, expressions, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_instance_statement)
{
    zval *dumper, *definition, *prefix, *bound;
    bool expressions = false;
    ZEND_PARSE_PARAMETERS_START(4, 5)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(definition)
        Z_PARAM_ZVAL(prefix)
        Z_PARAM_ZVAL(bound)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(expressions)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_NULL(return_value);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(prefix) != IS_STRING || Z_TYPE_P(bound) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || !symfony_zend_pcre_defaults()) {
        return;
    }
    zend_object *service = reference_definition(definition);
    if (UNEXPECTED(!service || service->ce != reference_layout.definition
        || (!reference_layout.factory_bound && !bind_factory_fields()))) {
        return;
    }
    const zval *name = OBJ_PROP(service, reference_layout.class_name);
    if (UNEXPECTED(Z_TYPE_P(name) != IS_STRING && Z_TYPE_P(name) != IS_NULL)) {
        return;
    }
    if (Z_TYPE_P(name) == IS_STRING && zend_string_equals_literal(Z_STR_P(name), "Symfony\\Component\\DependencyInjection\\ServiceLocator")) {
        return;
    }
    zval *factory = OBJ_PROP(service, reference_layout.factory);
    zval *args = OBJ_PROP(service, reference_layout.arguments);
    if (Z_TYPE_P(args) != IS_ARRAY || (Z_TYPE_P(factory) != IS_NULL && Z_TYPE_P(factory) != IS_ARRAY
        && Z_TYPE_P(factory) != IS_STRING)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    symfony_argument_tables tables;
    /* Even a zero-argument factory can read the service and variable tables.
     * The packed pair is rooted by the definition throughout this call. */
    zval *inputs = zend_hash_num_elements(Z_ARRVAL_P(args)) ? args : NULL;
    if (!inputs && Z_TYPE_P(factory) == IS_ARRAY) {
        const HashTable *pair = Z_ARRVAL_P(factory);
        if (HT_IS_PACKED(pair) && pair->nNumUsed == 2 && pair->nNumOfElements == 2
            && Z_TYPE(pair->arPacked[0]) == IS_OBJECT) {
            inputs = factory;
        }
    }
    if (inputs ? !read_argument_tables(&tables, dumper, inputs, bound) : !inline_builder(owner)) {
        return;
    }
    zval *exports = OBJ_PROP(owner, inline_slots.exported);
    const zval *pattern = OBJ_PROP(owner, inline_slots.directory);
    if (Z_TYPE_P(exports) == IS_ARRAY && (Z_TYPE_P(pattern) == IS_NULL
        || (inputs ? tables.directory : current_directory(owner, pattern)))) {
        zval pending;
        ZVAL_NULL(&pending);
        symfony_instance_statement(return_value, definition, Z_ARRVAL_P(exports), inputs ? &tables : NULL,
            name, factory, Z_ARRVAL_P(args), Z_STR_P(prefix), Z_LVAL_P(bound), expressions, &pending);
        if (Z_TYPE(pending) == IS_ARRAY) {
            /* Rust no longer borrows the cache. Preserve its insertion order
             * and publish only the literals of a complete native statement. */
            SEPARATE_ARRAY(exports);
            zend_hash_merge(Z_ARRVAL_P(exports), Z_ARR(pending), entry_copy_default, false);
            zval_ptr_dtor(&pending);
        }
    }
}

extern void symfony_instance_expression(zval *out, const HashTable *exports, const zval *target, const zval *arguments);

static zend_always_inline const HashTable *instance_exports(zval *dumper, zval *target)
{
    if (Z_TYPE_P(dumper) != IS_OBJECT || (Z_TYPE_P(target) != IS_STRING && Z_TYPE_P(target) != IS_ARRAY)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || !symfony_zend_pcre_defaults()) {
        return NULL;
    }
    zend_object *object = Z_OBJ_P(dumper);
    if (!inline_builder(object)) {
        return NULL;
    }
    const zval *pattern = OBJ_PROP(object, inline_slots.directory);
    if (Z_TYPE_P(pattern) != IS_NULL && !current_directory(object, pattern)) {
        return NULL;
    }
    const zval *exports = OBJ_PROP(object, inline_slots.exported);
    return Z_TYPE_P(exports) == IS_ARRAY ? Z_ARRVAL_P(exports) : NULL;
}

extern void symfony_instance_binding(zval *out, const HashTable *exports, const zval *target, const zend_string *prefix);

static zend_always_inline void instance_binding(zval *out, zval *dumper, zval *target, zval *prefix)
{
    ZVAL_NULL(out);
    const HashTable *exports = instance_exports(dumper, target);
    if (exports && Z_TYPE_P(prefix) == IS_STRING && dumper_format_available()) {
        symfony_instance_binding(out, exports, target, Z_STR_P(prefix));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(instance_binding_args, 0, 3, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, target, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, prefix, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_instance_binding, instance_binding);

static zend_always_inline void instance_expression(zval *out, zval *dumper, zval *target, zval *arguments)
{
    ZVAL_NULL(out);
    const HashTable *exports = instance_exports(dumper, target);
    if (exports && (Z_TYPE_P(arguments) == IS_ARRAY || Z_TYPE_P(arguments) == IS_NULL)) {
        symfony_instance_expression(out, exports, target, arguments);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(instance_expression_args, 0, 3, MAY_BE_STRING | MAY_BE_BOOL | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, target, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, arguments, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_instance_expression, instance_expression);

extern void symfony_synthetic_entries(zval *result, const HashTable *definitions);
extern bool symfony_private_ids(zval *result, const HashTable *definitions);
extern void symfony_removed_entries(zval *result, const HashTable *ids, bool files);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(synthetic_entries_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void synthetic_entries(zval *out, zval *definitions)
{
    ZVAL_NULL(out);
    if (EXPECTED(Z_TYPE_P(definitions) == IS_ARRAY && !ZEND_OBSERVER_ENABLED
        && !zend_execute_internal && zend_execute_ex == execute_ex)) {
        symfony_synthetic_entries(out, Z_ARRVAL_P(definitions));
    }
}
SINGLE_READER(symfony_rust_synthetic_entries, synthetic_entries);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(private_ids_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, ids, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void private_ids(zval *return_value, zval *ids, zval *definitions)
{
    if (UNEXPECTED(Z_TYPE_P(ids) != IS_ARRAY || Z_TYPE_P(definitions) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        RETURN_NULL();
    }
    ZVAL_COPY(return_value, ids);
    if (!symfony_private_ids(return_value, Z_ARRVAL_P(definitions))) {
        zval_ptr_dtor(return_value);
        RETURN_NULL();
    }
}
BAG_READER_2(symfony_rust_private_ids, private_ids);

extern const zval *symfony_finalize_ids(zval *ids, const HashTable *definitions, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(finalize_ids_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, ids, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void finalize_ids(zval *out, zval *ids, zval *definitions, zval *aliases)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(ids) != IS_ARRAY || Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(aliases) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zval candidate, saved;
    ZVAL_COPY(&candidate, ids);
    const zval *last = symfony_finalize_ids(&candidate, Z_ARRVAL_P(definitions), Z_ARRVAL_P(aliases));
    if (UNEXPECTED(!last || Z_TYPE_P(last) != IS_OBJECT)) {
        zval_ptr_dtor(&candidate);
        return;
    }
    ZVAL_COPY(&saved, last);
    array_init_size(out, 2);
    add_next_index_zval(out, &candidate);
    add_next_index_zval(out, &saved);
}
BAG_READER_3(symfony_rust_finalize_ids, finalize_ids);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(removed_entries_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, ids, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, files, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void removed_entries(zval *return_value, zval *ids, zval *files)
{
    if (UNEXPECTED(Z_TYPE_P(ids) != IS_ARRAY || (Z_TYPE_P(files) != IS_TRUE && Z_TYPE_P(files) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || (Z_TYPE_P(files) == IS_FALSE && (!symfony_zend_pcre_defaults() || !symfony_zend_ascii_pcre())))) {
        RETURN_NULL();
    }
    ZVAL_NULL(return_value);
    symfony_removed_entries(return_value, Z_ARRVAL_P(ids), Z_TYPE_P(files) == IS_TRUE);
}
BAG_READER_2(symfony_rust_removed_entries, removed_entries);

uint8_t symfony_zend_factory_flags(const zval *value, const zval *tag)
{
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT)) {
        return UINT8_MAX;
    }
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(object)
        || (object->ce != validity_layout.owner && !bind_validity_definition(object->ce)))) {
        return UINT8_MAX;
    }
    int synthetic = Z_TYPE_P(OBJ_PROP(object, validity_layout.synthetic));
    int exposed = Z_TYPE_P(OBJ_PROP(object, validity_layout.is_public));
    if (UNEXPECTED((synthetic != IS_FALSE && synthetic != IS_TRUE)
        || (exposed != IS_FALSE && exposed != IS_TRUE))) {
        return UINT8_MAX;
    }
    uint8_t flags = (synthetic == IS_TRUE ? 1 : 0) | (exposed == IS_TRUE ? 2 : 0);
    if (tag && synthetic == IS_FALSE && exposed == IS_TRUE && zend_is_true((zval *) tag)) {
        const zval *tags = OBJ_PROP(object, validity_layout.tags);
        const zval *deprecated = OBJ_PROP(object, validity_layout.deprecation);
        if (UNEXPECTED(Z_TYPE_P(tags) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY)) {
            return UINT8_MAX;
        }
        const zval *found = zend_symtable_find(Z_ARRVAL_P(tags), Z_STR_P(tag));
        if (found && Z_TYPE_P(found) == IS_REFERENCE) {
            return UINT8_MAX;
        }
        flags |= (found && Z_TYPE_P(found) != IS_NULL ? 4 : 0)
            | (zend_hash_num_elements(Z_ARRVAL_P(deprecated)) ? 8 : 0);
    }
    return flags;
}

/* Stage the cache writes separately. An unsupported later row can still
 * invoke PHP with the original dumper state, including the first row. */
void symfony_zend_locator_cache(zval *pending, const char *key, size_t length, const char *bytes, size_t size)
{
    zval value;
    if (bytes) {
        ZVAL_STRINGL(&value, bytes, size);
    } else {
        ZVAL_TRUE(&value);
    }
    SEPARATE_ARRAY(pending);
    zend_symtable_str_update(Z_ARRVAL_P(pending), key, length, &value);
}

int symfony_zend_locator_flags(const zval *definition, const zval *tag)
{
    uint8_t flags = symfony_zend_factory_flags(definition, NULL);
    if (flags == UINT8_MAX) {
        return -1;
    }
    zend_object *object = Z_OBJ_P(definition);
    const zval *errors = OBJ_PROP(object, validity_layout.errors);
    if (Z_TYPE_P(errors) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(errors))) {
        return -1;
    }
    int shared = symfony_zend_inline_shared(definition);
    int kind = service_file_kind(object, tag);
    if (shared < 0 || !kind) {
        return -1;
    }
    return (shared ? 1 : 0) | (flags & 2) | (kind == 2 ? 4 : 0);
}

static ZEND_COLD bool bind_env_argument(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Argument\\EnvClosureArgument")
        || !alias_field(ce, ZEND_STRL("value"), MAY_BE_STRING, &inline_slots.env_value)
        || !alias_field(ce, ZEND_STRL("default"), MAY_BE_ANY, &inline_slots.env_default)
        || !alias_field(ce, ZEND_STRL("stringable"), MAY_BE_BOOL, &inline_slots.env_stringable)) {
        return false;
    }
    inline_slots.env_argument = ce;
    return true;
}

/* A compiled builder has moved the placeholder map out of its parameter bag.
 * Never ask an application bag to resolve a variable while dumping code. */
const HashTable *symfony_zend_env_placeholders(const zend_object *builder)
{
    zend_object *bag = builder_bag_object(builder);
    if (!bag || zend_object_is_lazy(bag)
        || !zend_string_equals_literal(bag->ce->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\FrozenParameterBag")
        || !symfony_zend_pcre_defaults()) {
        return NULL;
    }
    zval owner;
    ZVAL_OBJ(&owner, (zend_object *) builder);
    const zval *values = declared_field(&owner, ZEND_STRL("envPlaceholders"), true);
    return values && Z_TYPE_P(values) == IS_ARRAY ? Z_ARRVAL_P(values) : NULL;
}

/* Work on detached deltas until both the expression and the default have
 * been checked. A callback or a bad counter must see the initial state. */
bool symfony_zend_env_count(zval *pending, const zend_object *builder, zend_string *name, size_t occurrences)
{
    zval owner;
    ZVAL_OBJ(&owner, (zend_object *) builder);
    const zval *counts = declared_field(&owner, ZEND_STRL("envCounters"), true);
    if (!counts || Z_TYPE_P(counts) != IS_ARRAY || occurrences > 64) {
        return false;
    }
    const zval *count = zend_hash_find(Z_ARRVAL_P(pending), name);
    if (!count) {
        count = zend_hash_find(Z_ARRVAL_P(counts), name);
    }
    if (count && (Z_TYPE_P(count) != IS_LONG || Z_LVAL_P(count) > ZEND_LONG_MAX - (zend_long) occurrences)) {
        return false;
    }
    zval updated;
    ZVAL_LONG(&updated, (count ? Z_LVAL_P(count) : 0) + (zend_long) occurrences);
    SEPARATE_ARRAY(pending);
    zend_hash_update(Z_ARRVAL_P(pending), name, &updated);
    return true;
}

static zend_always_inline void publish_parameter_exports(const symfony_argument_tables *tables,
    zval *cache, zval *exports, zval *counts)
{
    if (zend_hash_num_elements(Z_ARRVAL_P(counts))) {
        /* The count planner just validated this exact private array.
         * No PHP calls can intervene between planning and publication. */
        zval builder;
        ZVAL_OBJ(&builder, (zend_object *) tables->builder);
        zval *target = (zval *) declared_field(&builder, ZEND_STRL("envCounters"), true);
        SEPARATE_ARRAY(target);
        zend_hash_merge(Z_ARRVAL_P(target), Z_ARRVAL_P(counts), entry_copy_default, true);
    }
    SEPARATE_ARRAY(cache);
    zend_hash_merge(Z_ARRVAL_P(cache), Z_ARRVAL_P(exports), entry_copy_default, false);
}

extern void symfony_env_closure_dump(zval *out, const symfony_argument_tables *tables,
    const zval *value, const zval *fallback, bool stringable, zval *exports, zval *counts, zend_long bound);

static zend_always_inline void env_closure_dump(zval *out, zval *dumper, zval *argument, zval *bound)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    symfony_argument_tables tables;
    if (!frame || reflected_dumper_method(frame) || !dumper_format_available()
        || !read_argument_context(&tables, dumper, bound) || !builder_bag_object(tables.builder)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    zval *cache = OBJ_PROP(owner, inline_slots.exported);
    if (Z_TYPE_P(cache) != IS_ARRAY || (!tables.directory && Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory)) != IS_NULL)) {
        return;
    }
    if (Z_TYPE_P(argument) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(argument))
        || (Z_OBJCE_P(argument) != inline_slots.env_argument && !bind_env_argument(Z_OBJCE_P(argument)))) {
        return;
    }
    zend_object *arg = Z_OBJ_P(argument);
    const zval *value = OBJ_PROP(arg, inline_slots.env_value);
    const zval *fallback = OBJ_PROP(arg, inline_slots.env_default);
    const zval *stringable = OBJ_PROP(arg, inline_slots.env_stringable);
    if (Z_TYPE_P(value) != IS_STRING || Z_TYPE_P(fallback) == IS_UNDEF
        || (Z_TYPE_P(stringable) != IS_TRUE && Z_TYPE_P(stringable) != IS_FALSE)) {
        return;
    }

    zval exports, counts;
    ZVAL_EMPTY_ARRAY(&exports);
    ZVAL_EMPTY_ARRAY(&counts);
    symfony_env_closure_dump(out, &tables, value, fallback, Z_TYPE_P(stringable) == IS_TRUE,
        &exports, &counts, Z_LVAL_P(bound));
    if (Z_TYPE_P(out) == IS_STRING && zend_hash_num_elements(Z_ARR(exports))) {
        publish_parameter_exports(&tables, cache, &exports, &counts);
    }
    zval_ptr_dtor(&exports);
    zval_ptr_dtor(&counts);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(env_closure_dump_args, 0, 3, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, argument, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_env_closure_dump, env_closure_dump);

extern void symfony_closure_dump(zval *out, const symfony_argument_tables *tables,
    const zval *value, zval *exports, zend_long bound);

bool symfony_zend_dump_is_list(const HashTable *values)
{
    return zend_array_is_list(values);
}

/* The case object owns its name. A special argument takes precedence
 * over UnitEnum in PhpDumper and must still report its PHP error path. */
const zend_string *symfony_zend_parameter_enum(const zval *value, const zend_string **name)
{
    if (Z_TYPE_P(value) != IS_OBJECT || !(Z_OBJCE_P(value)->ce_flags & ZEND_ACC_ENUM)
        || zend_object_is_lazy(Z_OBJ_P(value))) {
        return NULL;
    }
    zend_class_entry *ce = Z_OBJCE_P(value);
    const zend_class_entry *argument = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\argument\\argumentinterface"));
    if (argument && instanceof_function(ce, argument)) {
        return NULL;
    }
    const zval *slot = zend_enum_fetch_case_name(Z_OBJ_P(value));
    if (Z_TYPE_P(slot) != IS_STRING) {
        return NULL;
    }
    *name = Z_STR_P(slot);
    return ce->name;
}

extern bool symfony_parameter_export(zval *out, const symfony_argument_tables *tables,
    const HashTable *values, size_t indent, zval *exports, zend_long bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_export_args, 0, 4, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, indent, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_parameter_export)
{
    zval *dumper, *values, *indent, *bound;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(values)
        Z_PARAM_ZVAL(indent)
        Z_PARAM_ZVAL(bound)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_NULL(return_value);
    const zend_execute_data *frame = dumper_frame();
    symfony_argument_tables tables;
    if (!frame || reflected_dumper_method(frame) || !dumper_format_available()
        || Z_TYPE_P(indent) != IS_LONG || Z_LVAL_P(indent) < 4
        || Z_TYPE_P(values) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(values)) > 4096
        || !read_argument_context(&tables, dumper, bound) || !builder_bag_object(tables.builder)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    zval *cache = OBJ_PROP(owner, inline_slots.exported);
    if (Z_TYPE_P(cache) != IS_ARRAY || (!tables.directory && Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory)) != IS_NULL)) {
        return;
    }
    zval exports;
    ZVAL_EMPTY_ARRAY(&exports);
    bool has_enum = symfony_parameter_export(return_value, &tables, Z_ARRVAL_P(values),
        (size_t) Z_LVAL_P(indent), &exports, Z_LVAL_P(bound));
    if (Z_TYPE_P(return_value) == IS_STRING) {
        if (zend_hash_num_elements(Z_ARR(exports))) {
            SEPARATE_ARRAY(cache);
            zend_hash_merge(Z_ARRVAL_P(cache), Z_ARR(exports), entry_copy_default, false);
        }
        if (has_enum) {
            zend_string *code = Z_STR_P(return_value);
            array_init_size(return_value, 1);
            add_next_index_str(return_value, code);
        }
    }
    zval_ptr_dtor(&exports);
}

extern void symfony_array_dump(zval *out, const symfony_argument_tables *tables, const HashTable *values,
    zval *exports, bool interpolate, zend_long bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(array_dump_args, 0, 4, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, interpolate, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_array_dump)
{
    zval *dumper, *values, *interpolate, *bound;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(values)
        Z_PARAM_ZVAL(interpolate)
        Z_PARAM_ZVAL(bound)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_NULL(return_value);
    const zend_execute_data *frame = dumper_frame();
    symfony_argument_tables tables;
    if (!frame || reflected_dumper_method(frame) || !dumper_format_available()
        || (Z_TYPE_P(interpolate) != IS_TRUE && Z_TYPE_P(interpolate) != IS_FALSE)
        || Z_TYPE_P(values) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(values)) > 4096
        || !read_argument_context(&tables, dumper, bound)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    zval *cache = OBJ_PROP(owner, inline_slots.exported);
    if (Z_TYPE_P(cache) != IS_ARRAY || (!tables.directory && Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory)) != IS_NULL)) {
        return;
    }

    /* Keep exports detached until every leaf and binding has been checked. */
    zval exports;
    ZVAL_EMPTY_ARRAY(&exports);
    symfony_array_dump(return_value, &tables, Z_ARRVAL_P(values), &exports,
        Z_TYPE_P(interpolate) == IS_TRUE, Z_LVAL_P(bound));
    if (Z_TYPE_P(return_value) == IS_STRING && zend_hash_num_elements(Z_ARR(exports))) {
        SEPARATE_ARRAY(cache);
        zend_hash_merge(Z_ARRVAL_P(cache), Z_ARR(exports), entry_copy_default, false);
    }
    zval_ptr_dtor(&exports);
}

typedef struct {
    const HashTable *values, *dynamic, *deprecated, *required;
} symfony_dump_parameters;

static ZEND_COLD bool bind_frozen_parameters(zend_class_entry *ce)
{
    if (ce->type != ZEND_USER_CLASS || !ce->parent
        || !zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\FrozenParameterBag")
        || !zend_string_equals_literal(ce->parent->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\ParameterBag")
        || !alias_field(inline_slots.dumper, ZEND_STRL("dynamicParameters"), MAY_BE_ARRAY, &inline_slots.dynamic)) {
        return false;
    }
    const zend_function *get = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("get"));
    const zend_function *has = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("has"));
    const zend_function *all = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("all"));
    if (!get || !has || !all || get->common.scope != ce->parent || has->common.scope != ce->parent
        || all->common.scope != ce->parent) {
        return false;
    }
    static const char *const names[] = {"parameters", "deprecatedParameters", "nonEmptyParameters"};
    uint32_t *offsets[] = {&inline_slots.parameters, &inline_slots.deprecated, &inline_slots.required};
    for (uint32_t i = 0; i < 3; ++i) {
        const zend_property_info *field = zend_hash_str_find_ptr(&ce->properties_info, names[i], strlen(names[i]));
        if (!field || field->ce != (i ? ce : ce->parent) || field->hooks || !(field->flags & ZEND_ACC_PROTECTED)
            || (field->flags & ZEND_ACC_STATIC) || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
            || ZEND_TYPE_PURE_MASK(field->type) != MAY_BE_ARRAY) {
            return false;
        }
        *offsets[i] = field->offset;
    }
    inline_slots.frozen = ce;
    return true;
}

extern void symfony_container_header(zval *out, const zend_string *code, const HashTable *deprecated,
    const HashTable *required, bool files, bool directory, zend_long bound);

static zend_always_inline void container_header(zval *out, zval *dumper, zval *code, zval *bound)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    if (!frame || reflected_dumper_method(frame) || (frame->func && (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(code) != IS_STRING || Z_STRLEN_P(code) > 8192
        || Z_TYPE_P(bound) != IS_LONG) {
        return;
    }

    zend_object *owner = Z_OBJ_P(dumper);
    zend_object *builder = inline_builder(owner);
    zend_object *bag = builder ? builder_bag_object(builder) : NULL;
    if (!bag || zend_object_is_lazy(bag)
        || (bag->ce != inline_slots.frozen && !bind_frozen_parameters(bag->ce))) {
        return;
    }
    const zval *deprecated = OBJ_PROP(bag, inline_slots.deprecated);
    const zval *required = OBJ_PROP(bag, inline_slots.required);
    const int files = Z_TYPE_P(OBJ_PROP(owner, inline_slots.files));
    const int directory = Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory));
    if ((files != IS_FALSE && files != IS_TRUE) || (directory != IS_NULL && directory != IS_STRING)
        || Z_TYPE_P(deprecated) != IS_ARRAY || Z_TYPE_P(required) != IS_ARRAY
        || Z_ARRVAL_P(deprecated)->nNumUsed > 4096 || Z_ARRVAL_P(required)->nNumUsed > 4096) {
        return;
    }
    symfony_container_header(out, Z_STR_P(code), Z_ARRVAL_P(deprecated), Z_ARRVAL_P(required),
        files == IS_TRUE, directory == IS_STRING, Z_LVAL_P(bound));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(container_header_args, 0, 3, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, code, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_container_header, container_header);

extern void symfony_parameter_block(zval *out, const zend_string *code, zend_long section, zend_long bound);

static zend_always_inline void parameter_block(zval *out, zval *code, zval *section, zval *bound)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    if (frame && !reflected_dumper_method(frame) && Z_TYPE_P(code) == IS_STRING && Z_STRLEN_P(code) <= 8192
        && Z_TYPE_P(section) == IS_LONG && Z_TYPE_P(bound) == IS_LONG
        && zend_execute_ex == execute_ex && symfony_zend_pcre_defaults()) {
        symfony_parameter_block(out, Z_STR_P(code), Z_LVAL_P(section), Z_LVAL_P(bound));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_block_args, 0, 3, MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, code, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, section, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_parameter_block, parameter_block);

extern void symfony_parameter_metadata(zval *out, const HashTable *values, bool deprecated, zend_long bound);

static zend_always_inline void parameter_metadata(zval *out, zval *values, zval *deprecated, zval *bound)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    if (!frame || reflected_dumper_method(frame) || (frame->func && (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || Z_TYPE_P(values) != IS_ARRAY || !zend_hash_num_elements(Z_ARRVAL_P(values))
        || Z_ARRVAL_P(values)->nNumUsed > 4096 || (Z_TYPE_P(deprecated) != IS_TRUE && Z_TYPE_P(deprecated) != IS_FALSE)
        || Z_TYPE_P(bound) != IS_LONG || Z_LVAL_P(bound) < 0 || Z_LVAL_P(bound) > 2) {
        return;
    }
    symfony_parameter_metadata(out, Z_ARRVAL_P(values), Z_TYPE_P(deprecated) == IS_TRUE, Z_LVAL_P(bound));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_metadata_args, 0, 3, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, deprecated, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_parameter_metadata, parameter_metadata);

extern zend_long symfony_parameter_defaults(zval *out, const symfony_argument_tables *tables,
    const HashTable *values, zval *dynamic, zval *exports, zval *counts, zend_long bound, bool tail, bool first_enum);

static zend_always_inline void parameter_defaults(zval *out, zval *dumper, zval *bag, zval *bound)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    symfony_argument_tables tables;
    const bool tail = Z_TYPE_P(bound) == IS_FALSE || Z_TYPE_P(bound) == IS_TRUE;
    zval initial;
    ZVAL_LONG(&initial, 0);
    if (!frame || reflected_dumper_method(frame) || !dumper_format_available()
        || Z_TYPE_P(bag) != IS_OBJECT || !read_argument_context(&tables, dumper, tail ? &initial : bound)
        || Z_OBJ_P(bag) != builder_bag_object(tables.builder) || zend_object_is_lazy(Z_OBJ_P(bag))
        || (Z_OBJCE_P(bag) != inline_slots.frozen && !bind_frozen_parameters(Z_OBJCE_P(bag)))) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    zval *cache = OBJ_PROP(owner, inline_slots.exported);
    const zval *values = OBJ_PROP(Z_OBJ_P(bag), inline_slots.parameters);
    if (Z_TYPE_P(values) != IS_ARRAY || !zend_hash_num_elements(Z_ARRVAL_P(values))
        || Z_ARRVAL_P(values)->nNumUsed > 4096 || Z_TYPE_P(cache) != IS_ARRAY
        || (!tables.directory && Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory)) != IS_NULL)) {
        return;
    }

    zval dynamic, exports, counts;
    ZVAL_EMPTY_ARRAY(&dynamic);
    ZVAL_EMPTY_ARRAY(&exports);
    ZVAL_EMPTY_ARRAY(&counts);
    zend_long sites = symfony_parameter_defaults(out, &tables, Z_ARRVAL_P(values), &dynamic, &exports, &counts,
        tail ? 0 : Z_LVAL_P(bound), tail, Z_TYPE_P(bound) == IS_TRUE);
    if (Z_TYPE_P(out) == IS_STRING) {
        if (zend_hash_num_elements(Z_ARR(exports))) {
            publish_parameter_exports(&tables, cache, &exports, &counts);
        }
        zend_string *parameters = Z_STR_P(out);
        array_init_size(out, tail ? 3 : 2);
        add_next_index_str(out, parameters);
        add_next_index_zval(out, &dynamic);
        if (tail) {
            add_next_index_long(out, sites);
        }
    } else {
        zval_ptr_dtor(&dynamic);
    }
    zval_ptr_dtor(&exports);
    zval_ptr_dtor(&counts);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_defaults_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_parameter_defaults, parameter_defaults);

extern void symfony_parameter_dump(zval *out, const symfony_argument_tables *tables,
    const symfony_dump_parameters *parameters, const zval *name, zval *exports, zend_long bound);

bool symfony_zend_dump_parameters(const symfony_argument_tables *tables, symfony_dump_parameters *parameters)
{
    zend_object *bag = builder_bag_object(tables->builder);
    if (!bag || zend_object_is_lazy(bag)
        || (bag->ce != inline_slots.frozen && !bind_frozen_parameters(bag->ce))) {
        return false;
    }
    zend_object *owner = tables->dumper;
    zval *cache = OBJ_PROP(owner, inline_slots.exported);
    const zval *values = OBJ_PROP(bag, inline_slots.parameters);
    const zval *deprecated = OBJ_PROP(bag, inline_slots.deprecated);
    const zval *required = OBJ_PROP(bag, inline_slots.required);
    const zval *dynamic = OBJ_PROP(owner, inline_slots.dynamic);
    if (Z_TYPE_P(values) != IS_ARRAY || Z_TYPE_P(dynamic) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY
        || Z_TYPE_P(required) != IS_ARRAY || Z_TYPE_P(cache) != IS_ARRAY
        || (!tables->directory && Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory)) != IS_NULL)) {
        return false;
    }
    *parameters = (symfony_dump_parameters) {
        Z_ARRVAL_P(values), Z_ARRVAL_P(dynamic), Z_ARRVAL_P(deprecated), Z_ARRVAL_P(required),
    };
    return true;
}

static zend_always_inline void parameter_dump(zval *out, zval *dumper, zval *name, zval *bound)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    symfony_argument_tables tables;
    if (Z_TYPE_P(name) != IS_STRING || !frame || reflected_dumper_method(frame)
        || !dumper_format_available() || !read_argument_context(&tables, dumper, bound)) {
        return;
    }
    symfony_dump_parameters parameters;
    if (!symfony_zend_dump_parameters(&tables, &parameters)) {
        return;
    }
    zval *cache = OBJ_PROP(tables.dumper, inline_slots.exported);
    zval exports;
    ZVAL_EMPTY_ARRAY(&exports);
    symfony_parameter_dump(out, &tables, &parameters, name, &exports, Z_LVAL_P(bound));
    if (Z_TYPE_P(out) == IS_STRING && zend_hash_num_elements(Z_ARR(exports))) {
        SEPARATE_ARRAY(cache);
        zend_hash_merge(Z_ARRVAL_P(cache), Z_ARR(exports), entry_copy_default, false);
    }
    zval_ptr_dtor(&exports);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_dump_args, 0, 3, MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_parameter_dump, parameter_dump);

extern void symfony_iterator_dump(zval *out, const symfony_argument_tables *tables,
    const HashTable *values, zval *exports, zend_long bound);

/* Both forms capture the container without the surrounding local variables.
 * Publish new literal exports only when Rust accepted the entire expression. */
static zend_always_inline void deferred_dump(zval *out, zval *dumper, zval *value, zval *bound, bool iterator)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    symfony_argument_tables tables;
    if (!frame || reflected_dumper_method(frame) || !dumper_format_available()
        || !(iterator ? read_argument_tables(&tables, dumper, value, bound) : read_argument_context(&tables, dumper, bound))
        || !builder_bag_object(tables.builder)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    if (Z_TYPE_P(OBJ_PROP(owner, inline_slots.exported)) != IS_ARRAY
        || (!tables.directory && Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory)) != IS_NULL)
        || Z_TYPE_P(tables.locals) != IS_NULL || Z_TYPE_P(OBJ_PROP(owner, inline_slots.reserved)) != IS_NULL) {
        return;
    }

    zval exports;
    ZVAL_EMPTY_ARRAY(&exports);
    if (iterator) {
        symfony_iterator_dump(out, &tables, Z_ARRVAL_P(value), &exports, Z_LVAL_P(bound));
    } else {
        symfony_closure_dump(out, &tables, value, &exports, Z_LVAL_P(bound));
    }
    if (Z_TYPE_P(out) == IS_STRING && zend_hash_num_elements(Z_ARR(exports))) {
        zval code;
        ZVAL_COPY_VALUE(&code, out);
        array_init_size(out, 2);
        add_next_index_zval(out, &code);
        add_next_index_zval(out, &exports);
    } else {
        zval_ptr_dtor(&exports);
    }
}

static zend_always_inline void closure_dump(zval *out, zval *dumper, zval *value, zval *bound)
{
    deferred_dump(out, dumper, value, bound, false);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(closure_dump_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_closure_dump, closure_dump);

static zend_always_inline void iterator_dump(zval *out, zval *dumper, zval *values, zval *bound)
{
    deferred_dump(out, dumper, values, bound, true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(iterator_dump_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_iterator_dump, iterator_dump);

extern void symfony_locator_dump(zval *out, const symfony_argument_tables *tables,
    const HashTable *values, const HashTable *located, zval *ids, zval *exports, zend_long bound);

static zend_always_inline void dump_locator_values(zval *out, zval *dumper, zval *argument, zval *bound, bool expression)
{
    ZVAL_NULL(out);
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || reflected_dumper_method(frame))) {
        return;
    }
    const zval *values;
    if (expression) {
        /* Let PHP autoload the wrapper before bypassing its construction. */
        zend_object *service = reference_definition(argument);
        if (!service || service->ce != reference_layout.definition || !dumper_format_available()) {
            return;
        }
        const zend_class_entry *wrapper = zend_hash_str_find_ptr(EG(class_table),
            ZEND_STRL("symfony\\component\\dependencyinjection\\argument\\servicelocatorargument"));
        if (!wrapper || !zend_string_equals_literal(wrapper->name,
                "Symfony\\Component\\DependencyInjection\\Argument\\ServiceLocatorArgument")) {
            return;
        }
        values = OBJ_PROP(service, reference_layout.arguments);
    } else {
        values = symfony_zend_read_field(argument,
            ZEND_STRL("Symfony\\Component\\DependencyInjection\\Argument\\ServiceLocatorArgument"), ZEND_STRL("values"));
    }
    symfony_argument_tables tables;
    if (!values || Z_TYPE_P(values) != IS_ARRAY || (!expression && !zend_hash_num_elements(Z_ARRVAL_P(values)))
        || zend_hash_num_elements(Z_ARRVAL_P(values)) > 4096
        || !read_argument_context(&tables, dumper, bound) || !builder_bag_object(tables.builder)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    /* dumpValue saves and clears both variable tables. The locator does
     * not read them, but references and uninitialized slots are observable. */
    if (expression && Z_TYPE_P(tables.locals) != IS_NULL && Z_TYPE_P(tables.locals) != IS_OBJECT) {
        return;
    }
    const zval *located = OBJ_PROP(owner, inline_slots.located);
    if (Z_TYPE_P(located) != IS_ARRAY || Z_TYPE_P(OBJ_PROP(owner, inline_slots.exported)) != IS_ARRAY
        || (!tables.directory && Z_TYPE_P(OBJ_PROP(owner, inline_slots.directory)) != IS_NULL)
        || Z_TYPE_P(OBJ_PROP(owner, inline_slots.methods)) != IS_ARRAY
        || (Z_TYPE_P(OBJ_PROP(owner, inline_slots.files)) != IS_FALSE
            && (Z_TYPE_P(OBJ_PROP(owner, inline_slots.files)) != IS_TRUE
                || (Z_TYPE_P(OBJ_PROP(owner, inline_slots.factories)) != IS_TRUE
                    && (!tables.calls.tag || Z_TYPE_P(tables.calls.tag) != IS_STRING))))) {
        return;
    }

    zval ids, exports;
    ZVAL_EMPTY_ARRAY(&ids);
    ZVAL_EMPTY_ARRAY(&exports);
    symfony_locator_dump(out, &tables, Z_ARRVAL_P(values), Z_ARRVAL_P(located), &ids, &exports, Z_LVAL_P(bound));
    if (Z_TYPE_P(out) == IS_STRING && (zend_hash_num_elements(Z_ARR(ids)) || zend_hash_num_elements(Z_ARR(exports)))) {
        zval code;
        ZVAL_COPY_VALUE(&code, out);
        array_init_size(out, 3);
        add_next_index_zval(out, &code);
        add_next_index_zval(out, &ids);
        add_next_index_zval(out, &exports);
    } else {
        zval_ptr_dtor(&ids);
        zval_ptr_dtor(&exports);
    }
}

static zend_always_inline void locator_dump(zval *out, zval *dumper, zval *argument, zval *bound)
{
    dump_locator_values(out, dumper, argument, bound, false);
}

static zend_always_inline void expression_dump(zval *out, zval *dumper, zval *definition, zval *bound)
{
    dump_locator_values(out, dumper, definition, bound, true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(expression_dump_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_expression_dump, expression_dump);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(locator_dump_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, argument, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_locator_dump, locator_dump);

extern void symfony_service_header(zval *out, const zend_string *id, const zend_string *class_name,
    const zend_string *method, uint8_t flags, int64_t bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_header_args, 0, 4, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_service_header)
{
    zval *dumper, *id, *definition, *bound;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(definition)
        Z_PARAM_ZVAL(bound)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_NULL(return_value);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING || Z_TYPE_P(definition) != IS_OBJECT
        || Z_TYPE_P(bound) != IS_LONG || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    zend_object *builder = inline_builder(owner);
    if (UNEXPECTED(!builder || !builder_bag_object(builder))) {
        return;
    }
    /* A missing reservation must still update both method maps in PHP. */
    const zval *map = OBJ_PROP(owner, inline_slots.methods);
    const zval *method = Z_TYPE_P(map) == IS_ARRAY ? zend_symtable_find(Z_ARRVAL_P(map), Z_STR_P(id)) : NULL;
    if (UNEXPECTED(!method || Z_TYPE_P(method) != IS_STRING)) {
        return;
    }
    uint8_t visibility = symfony_zend_factory_flags(definition, NULL);
    if (UNEXPECTED(visibility > 3)) {
        return;
    }
    zend_object *object = Z_OBJ_P(definition);
    int shared = symfony_zend_inline_shared(definition);
    if (UNEXPECTED(shared < 0 || (!validity_layout.trivial_bound && !bind_trivial_fields(object->ce))
        || (!inline_slots.star && !alias_field(owner->ce, ZEND_STRL("docStar"), MAY_BE_STRING, &inline_slots.star))
        || (!inline_slots.autowired && !alias_field(object->ce, ZEND_STRL("autowired"), MAY_BE_BOOL, &inline_slots.autowired)))) {
        return;
    }
    const zval *name = OBJ_PROP(object, validity_layout.class_name);
    const zval *deprecated = OBJ_PROP(object, validity_layout.deprecation);
    const zval *star = OBJ_PROP(owner, inline_slots.star);
    int wired = Z_TYPE_P(OBJ_PROP(object, inline_slots.autowired));
    int lazy = Z_TYPE_P(OBJ_PROP(object, validity_layout.lazy));
    int files = Z_TYPE_P(OBJ_PROP(owner, inline_slots.files));
    int factories = Z_TYPE_P(OBJ_PROP(owner, inline_slots.factories));
    if (UNEXPECTED(Z_TYPE_P(name) != IS_STRING || Z_TYPE_P(deprecated) != IS_ARRAY
        || zend_hash_num_elements(Z_ARRVAL_P(deprecated)) || Z_TYPE_P(star) != IS_STRING
        || (Z_STRLEN_P(star) && !zend_string_equals_literal(Z_STR_P(star), "*"))
        || (wired != IS_TRUE && wired != IS_FALSE) || (lazy != IS_TRUE && lazy != IS_FALSE)
        || (files != IS_TRUE && files != IS_FALSE) || (factories != IS_TRUE && factories != IS_FALSE))) {
        return;
    }
    bool split = files == IS_TRUE && factories == IS_FALSE;
    if (split) {
        const zval *key = OBJ_PROP(owner, inline_slots.tag);
        const zval *tags = OBJ_PROP(object, validity_layout.tags);
        if (UNEXPECTED(Z_TYPE_P(key) != IS_STRING || Z_TYPE_P(tags) != IS_ARRAY)) {
            return;
        }
        if (zend_is_true((zval *) key)) {
            const zval *tag = zend_symtable_find(Z_ARRVAL_P(tags), Z_STR_P(key));
            if (UNEXPECTED(tag && Z_TYPE_P(tag) == IS_REFERENCE)) {
                return;
            }
            split = !tag || Z_TYPE_P(tag) == IS_NULL;
        }
    }
    uint8_t flags = shared | (visibility & 2) | (wired == IS_TRUE ? 4 : 0)
        | (lazy == IS_TRUE ? 8 : 0) | (Z_STRLEN_P(star) ? 16 : 0) | (split ? 32 : 0);
    symfony_service_header(return_value, Z_STR_P(id), Z_STR_P(name), Z_STR_P(method), flags, Z_LVAL_P(bound));
}

extern void symfony_service_class(zval *out, const zval *name, const HashTable *exports, int64_t bound);

static zend_always_inline void service_class(zval *out, zval *dumper, zval *definition, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(definition) != IS_OBJECT || Z_TYPE_P(bound) != IS_LONG
        || zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults() || !symfony_zend_ascii_pcre()) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    zend_object *builder = inline_builder(owner);
    bool lazy;
    if (!builder || !symfony_zend_proxy_fields(definition, &lazy) || lazy || !builder_bag_object(builder)) {
        return;
    }
    const zval *name = OBJ_PROP(Z_OBJ_P(definition), reference_layout.class_name);
    const zval *exports = OBJ_PROP(owner, inline_slots.exported);
    const zval *pattern = OBJ_PROP(owner, inline_slots.directory);
    /* Only slash-free names are eligible. An unbound directory expression
     * must still run in PHP even when the name cannot match it. */
    if (Z_TYPE_P(name) == IS_STRING && Z_TYPE_P(exports) == IS_ARRAY
        && (Z_TYPE_P(pattern) == IS_NULL || current_directory(owner, pattern))) {
        symfony_service_class(out, name, Z_ARRVAL_P(exports), Z_LVAL_P(bound));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_class_args, 0, 3, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()
BAG_READER_3(symfony_rust_service_class, service_class);

extern void symfony_instance_sharing(zval *out, const zval *id, const HashTable *calls,
    const HashTable *single, const HashTable *circular, uint8_t flags, bool bound);

void symfony_zend_sharing_result(zval *out, const uint8_t *before, size_t prefix, const uint8_t *slot,
    size_t length, const uint8_t *after, size_t suffix, const zval *last)
{
    zend_string *statement = suffix
        ? zend_string_concat3((const char *) before, prefix, (const char *) slot, length, (const char *) after, suffix)
        : zend_string_init((const char *) before, prefix, false);
    zend_array *plan = zend_new_array(last ? 3 : 2);
    zend_hash_real_init_packed(plan);
    ZEND_HASH_FILL_PACKED(plan) {
        ZEND_HASH_FILL_SET_STR(statement);
        ZEND_HASH_FILL_NEXT();
        if (length) {
            ZEND_HASH_FILL_SET_STR(zend_string_init((const char *) slot, length, false));
        } else {
            ZEND_HASH_FILL_SET_NULL();
        }
        ZEND_HASH_FILL_NEXT();
        if (last) {
            zval row;
            ZVAL_COPY(&row, last);
            ZEND_HASH_FILL_SET(&row);
            ZEND_HASH_FILL_NEXT();
        }
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(out, plan);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(instance_sharing_args, 0, 6, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, simple, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, proxy, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_instance_sharing)
{
    zval *dumper, *id, *definition, *simple, *proxy, *bound;
    ZEND_PARSE_PARAMETERS_START(6, 6)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(definition)
        Z_PARAM_ZVAL(simple)
        Z_PARAM_ZVAL(proxy)
        Z_PARAM_ZVAL(bound)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_NULL(return_value);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || (Z_TYPE_P(simple) != IS_TRUE && Z_TYPE_P(simple) != IS_FALSE)
        || (Z_TYPE_P(proxy) != IS_TRUE && Z_TYPE_P(proxy) != IS_FALSE)
        || (Z_TYPE_P(bound) != IS_TRUE && Z_TYPE_P(bound) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    zend_object *owner = Z_OBJ_P(dumper);
    zend_object *builder = inline_builder(owner);
    int shared = symfony_zend_inline_shared(definition);
    if (UNEXPECTED(!builder || shared < 0)) {
        return;
    }
    const zval *definitions = OBJ_PROP(builder, alias_layout.definitions);
    const zval *single = OBJ_PROP(owner, inline_slots.single);
    const zval *circular = OBJ_PROP(owner, inline_slots.circular);
    const zval *calls = OBJ_PROP(Z_OBJ_P(definition), reference_layout.calls);
    if (UNEXPECTED(Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(single) != IS_ARRAY
        || Z_TYPE_P(circular) != IS_ARRAY || Z_TYPE_P(calls) != IS_ARRAY)) {
        return;
    }
    /* Visibility comes from the registered service, even for an inline definition. */
    const zval *registered = zend_symtable_find(Z_ARRVAL_P(definitions), Z_STR_P(id));
    uint8_t visibility = registered ? symfony_zend_factory_flags(registered, NULL) : UINT8_MAX;
    if (visibility <= 3) {
        uint8_t flags = shared | (visibility & 2) | (Z_TYPE_P(simple) == IS_TRUE ? 4 : 0)
            | (Z_TYPE_P(proxy) == IS_TRUE ? 8 : 0);
        symfony_instance_sharing(return_value, id, Z_ARRVAL_P(calls),
            Z_ARRVAL_P(single), Z_ARRVAL_P(circular), flags, Z_TYPE_P(bound) == IS_TRUE);
    }
}

extern void symfony_instance_guard(zval *out, const zend_string *slot, bool simple);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(instance_guard_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, slot, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, simple, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void instance_guard(zval *out, zval *slot, zval *simple)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(slot) == IS_STRING && (Z_TYPE_P(simple) == IS_TRUE || Z_TYPE_P(simple) == IS_FALSE)
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        const zend_function *format = zend_fetch_function_str(ZEND_STRL("sprintf"));
        if (format && format->type == ZEND_INTERNAL_FUNCTION) {
            symfony_instance_guard(out, Z_STR_P(slot), Z_TYPE_P(simple) == IS_TRUE);
        }
    }
}
BAG_READER_2(symfony_rust_instance_guard, instance_guard);

extern void symfony_service_accessor(zval *out, const zend_string *id, bool exposed,
    bool bound, const zend_string *setup);

static zend_always_inline void service_accessor(zval *out, zval *dumper, zval *id, zval *bound, zval *setup)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || (Z_TYPE_P(bound) != IS_FALSE && Z_TYPE_P(bound) != IS_TRUE)
        || (setup && Z_TYPE_P(setup) != IS_STRING && Z_TYPE_P(setup) != IS_NULL)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    zend_object *builder = inline_builder(Z_OBJ_P(dumper));
    if (UNEXPECTED(!builder)) {
        return;
    }
    const zval *definitions = OBJ_PROP(builder, alias_layout.definitions);
    if (UNEXPECTED(Z_TYPE_P(definitions) != IS_ARRAY)) {
        return;
    }
    /* Match getDefinition(), including PHP's conversion of numeric keys.
     * Missing definitions and custom visibility getters stay in PHP. */
    const zval *definition = zend_symtable_find(Z_ARRVAL_P(definitions), Z_STR_P(id));
    if (definition) {
        uint8_t flags = symfony_zend_factory_flags(definition, NULL);
        if (flags <= 3) {
            symfony_service_accessor(out, Z_STR_P(id), (flags & 2) != 0, Z_TYPE_P(bound) == IS_TRUE,
                setup && Z_TYPE_P(setup) == IS_STRING ? Z_STR_P(setup) : NULL);
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_accessor_args, 0, 3, MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, setup, IS_MIXED, 0, "null")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_service_accessor)
{
    zval *dumper, *id, *bound, *setup = NULL;
    ZEND_PARSE_PARAMETERS_START(3, 4)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(bound)
        Z_PARAM_OPTIONAL
        Z_PARAM_ZVAL(setup)
    ZEND_PARSE_PARAMETERS_END();
    service_accessor(return_value, dumper, id, bound, setup);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_service_accessor, 3)
{
    service_accessor(return_value, arg1, arg2, arg3, NULL);
}

static const zend_frameless_function_info service_accessor_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_service_accessor, 3), 3}, {0}
};

extern void symfony_unshared_factory(zval *out, const zend_string *key, bool exposed, bool lazy,
    bool bound, const zend_string *body);

static zend_always_inline void unshared_factory(zval *out, zval *definition, zval *key, zval *bound, zval *body)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definition) != IS_OBJECT || Z_TYPE_P(key) != IS_STRING
        || (Z_TYPE_P(bound) != IS_FALSE && Z_TYPE_P(bound) != IS_TRUE)
        || (body && Z_TYPE_P(body) != IS_STRING && Z_TYPE_P(body) != IS_NULL)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    uint8_t flags = symfony_zend_factory_flags(definition, NULL);
    if (UNEXPECTED(flags > 3)) {
        return;
    }
    bool lazy = false;
    bool closure = body && Z_TYPE_P(body) == IS_STRING;
    if (closure) {
        zend_object *object = Z_OBJ_P(definition);
        if (UNEXPECTED(!validity_layout.trivial_bound && !bind_trivial_fields(object->ce))) {
            return;
        }
        int type = Z_TYPE_P(OBJ_PROP(object, validity_layout.lazy));
        if (UNEXPECTED(type != IS_TRUE && type != IS_FALSE)) {
            return;
        }
        lazy = type == IS_TRUE;
    }
    symfony_unshared_factory(out, Z_STR_P(key), (flags & 2) != 0, lazy,
        Z_TYPE_P(bound) == IS_TRUE, closure ? Z_STR_P(body) : NULL);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(unshared_factory_args, 0, 3, MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, body, IS_MIXED, 0, "null")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_unshared_factory)
{
    zval *definition, *key, *bound, *body = NULL;
    ZEND_PARSE_PARAMETERS_START(3, 4)
        Z_PARAM_ZVAL(definition)
        Z_PARAM_ZVAL(key)
        Z_PARAM_ZVAL(bound)
        Z_PARAM_OPTIONAL
        Z_PARAM_ZVAL(body)
    ZEND_PARSE_PARAMETERS_END();
    unshared_factory(return_value, definition, key, bound, body);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_unshared_factory, 3)
{
    unshared_factory(return_value, arg1, arg2, arg3, NULL);
}

static const zend_frameless_function_info unshared_factory_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_unshared_factory, 3), 3}, {0}
};

/* PHP ships the same xxHash routine used for its xxh128 algorithm. */
#if __has_include(<ext/hash/xxhash/xxhash.h>)
# define XXH_INLINE_ALL
# include <ext/hash/xxhash/xxhash.h>
# define SYMFONY_PROXY_HASH 1
#endif

uint64_t symfony_proxy_suffix(const unsigned char *data, size_t len)
{
#ifdef SYMFONY_PROXY_HASH
    return XXH3_128bits(data, len).low64;
#else
    return 0;
#endif
}

extern void symfony_proxy_factory(zval *out, const zval *dumper, const HashTable *tags,
    const zend_string *id, const zend_string *declared,
    const zend_string *class_name, const zend_string *code, uint8_t flags, int64_t bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(proxy_factory_args, 0, 5, MAY_BE_STRING | MAY_BE_LONG | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, factoryCode, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_proxy_factory)
{
    zval *dumper, *definition, *id, *code, *bound;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_ZVAL(dumper)
        Z_PARAM_ZVAL(definition)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(code)
        Z_PARAM_ZVAL(bound)
    ZEND_PARSE_PARAMETERS_END();

    ZVAL_NULL(return_value);
    if (Z_TYPE_P(dumper) != IS_OBJECT || Z_TYPE_P(definition) != IS_OBJECT || Z_TYPE_P(id) != IS_STRING
        || Z_TYPE_P(code) != IS_STRING || Z_TYPE_P(bound) != IS_LONG
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    uint8_t visibility = symfony_zend_factory_flags(definition, NULL);
    if (UNEXPECTED(visibility > 3)) {
        return;
    }
    int shared = symfony_zend_inline_shared(definition);
    zend_object *object = Z_OBJ_P(definition);
    const zval *name = OBJ_PROP(object, validity_layout.class_name);
    const zval *tags = OBJ_PROP(object, validity_layout.tags);
    if (UNEXPECTED(shared < 0 || Z_TYPE_P(name) != IS_STRING || !Z_STRLEN_P(name)
        || Z_STRLEN_P(name) > 4096 || Z_TYPE_P(tags) != IS_ARRAY)) {
        return;
    }
    const zval *tag = zend_hash_str_find(Z_ARRVAL_P(tags), ZEND_STRL("proxy"));
    if (UNEXPECTED(tag && Z_TYPE_P(tag) != IS_ARRAY && Z_TYPE_P(tag) != IS_NULL)) {
        return;
    }
    /* Unloaded classes must still invoke the application's autoloader at
     * ReflectionClass construction, after var_export and str_contains. */
    zend_class_entry *ce = zend_string_equals_literal(Z_STR_P(name), "object")
        ? zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("stdclass"))
        : zend_lookup_class_ex(Z_STR_P(name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (UNEXPECTED(!ce || !(ce->ce_flags & ZEND_ACC_LINKED))) {
        return;
    }
    uint8_t flags = shared | (visibility & 2);
    if ((tag && Z_TYPE_P(tag) != IS_NULL)
        || (ce->ce_flags & (ZEND_ACC_EXPLICIT_ABSTRACT_CLASS | ZEND_ACC_IMPLICIT_ABSTRACT_CLASS))
        || ((ce->ce_flags & ZEND_ACC_INTERFACE) && zend_hash_num_elements(&ce->function_table))) {
        flags |= 4;
    }
    for (const zend_class_entry *parent = ce; parent; parent = parent->parent) {
        if (parent->type == ZEND_INTERNAL_CLASS) {
            flags |= 4;
            break;
        }
    }
#ifndef SYMFONY_PROXY_HASH
    if (flags & 4) {
        return;
    }
#endif
    symfony_proxy_factory(return_value, dumper, tag && Z_TYPE_P(tag) == IS_ARRAY ? Z_ARRVAL_P(tag) : NULL,
        Z_STR_P(id), Z_STR_P(name), ce->name,
        Z_STR_P(code), flags, Z_LVAL_P(bound));
}

void symfony_zend_reserve_factory(zval *ids, zval *used, const zend_string *id,
    const char *name, size_t length, const char *key, size_t key_length)
{
    SEPARATE_ARRAY(ids);
    SEPARATE_ARRAY(used);
    zval value;
    ZVAL_STRINGL(&value, name, length);
    zend_hash_add_new(Z_ARRVAL_P(ids), (zend_string *) id, &value);
    ZVAL_TRUE(&value);
    zend_hash_str_update(Z_ARRVAL_P(used), key, key_length, &value);
}

extern bool symfony_factory_entries(zval *code, zval *warm, const HashTable *definitions, zval *ids,
    zval *used, const zval *tag, uint8_t mode, uint8_t bound, const HashTable *aliases);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(factory_entries_args, 0, 5, MAY_BE_ARRAY | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, ids, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, used, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, tag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, mode, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void factory_batch(zval *out, const HashTable *definitions, const zval *ids,
    const zval *used, const zval *tag, uint8_t mode, const HashTable *aliases)
{
    /* Only private copies are updated. A later custom definition can
     * discard the batch and replay the entire loop in PHP. */
    zval names, reserved, code, warm;
    ZVAL_COPY(&names, ids);
    ZVAL_COPY(&reserved, used);
    ZVAL_NULL(&code);
    ZVAL_NULL(&warm);
    if (!symfony_factory_entries(&code, &warm, definitions, &names, &reserved,
        tag, mode, reference_layout.dumper_sites, aliases)) {
        zval_ptr_dtor(&names);
        zval_ptr_dtor(&reserved);
        ZVAL_NULL(out);
        return;
    }
    if (Z_ARRVAL(names) == Z_ARRVAL_P(ids)) {
        zval_ptr_dtor(&names);
        zval_ptr_dtor(&reserved);
        ZVAL_COPY_VALUE(out, &code);
        return;
    }
    array_init_size(out, 4);
    add_next_index_zval(out, &code);
    add_next_index_zval(out, &warm);
    add_next_index_zval(out, &names);
    add_next_index_zval(out, &reserved);
}

static PHP_FUNCTION(symfony_rust_factory_entries)
{
    zval *definitions, *ids, *used, *tag, *mode;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_ZVAL(definitions)
        Z_PARAM_ZVAL(ids)
        Z_PARAM_ZVAL(used)
        Z_PARAM_ZVAL(tag)
        Z_PARAM_ZVAL(mode)
    ZEND_PARSE_PARAMETERS_END();
    if (UNEXPECTED(Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(ids) != IS_ARRAY
        || Z_TYPE_P(used) != IS_ARRAY || Z_TYPE_P(tag) != IS_STRING || Z_TYPE_P(mode) != IS_LONG
        || Z_LVAL_P(mode) < 0 || Z_LVAL_P(mode) > 2 || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults())) {
        RETURN_NULL();
    }

    factory_batch(return_value, Z_ARRVAL_P(definitions), ids, used, tag, (uint8_t) Z_LVAL_P(mode), NULL);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(factory_tables_args, 0, 1, MAY_BE_ARRAY | MAY_BE_STRING | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, dumper, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void factory_tables(zval *out, zval *dumper)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(dumper) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults())) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (UNEXPECTED(!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE))) {
        return;
    }
    zend_object *object = Z_OBJ_P(dumper);
    zend_object *builder = inline_builder(object);
    if (UNEXPECTED(!builder
        || (!inline_slots.sorted && !alias_field(object->ce, ZEND_STRL("sortedDefinitions"), MAY_BE_ARRAY, &inline_slots.sorted))
        || (!inline_slots.used && !alias_field(object->ce, ZEND_STRL("usedMethodNames"), MAY_BE_ARRAY, &inline_slots.used)))) {
        return;
    }
    const zval *definitions = OBJ_PROP(object, inline_slots.sorted);
    /* ksort() passes this property by reference. Borrow the sorted array
     * for this read-only scan, without separating or updating its slot. */
    ZVAL_DEREF(definitions);
    const zval *aliases = OBJ_PROP(builder, alias_layout.aliases);
    const zval *ids = OBJ_PROP(object, inline_slots.methods);
    const zval *used = OBJ_PROP(object, inline_slots.used);
    const zval *tag = OBJ_PROP(object, inline_slots.tag);
    int files = Z_TYPE_P(OBJ_PROP(object, inline_slots.files));
    int factories = Z_TYPE_P(OBJ_PROP(object, inline_slots.factories));
    if (UNEXPECTED(Z_TYPE_P(definitions) != IS_ARRAY || Z_TYPE_P(aliases) != IS_ARRAY
        || Z_TYPE_P(ids) != IS_ARRAY || Z_TYPE_P(used) != IS_ARRAY || Z_TYPE_P(tag) != IS_STRING
        || (files != IS_TRUE && files != IS_FALSE) || (factories != IS_TRUE && factories != IS_FALSE))) {
        return;
    }
    factory_batch(out, Z_ARRVAL_P(definitions), ids, used, tag,
        files == IS_TRUE && factories == IS_FALSE, Z_ARRVAL_P(aliases));
}
SINGLE_READER(symfony_rust_factory_tables, factory_tables);

extern uint8_t symfony_dumper_builtins(const zend_string *id, uint8_t bound);
extern void symfony_dumper_method(zval *out, const zend_string *id, const HashTable *used);
extern size_t symfony_dumper_variable(unsigned char name[16], int64_t *next, const HashTable *reserved);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(dumper_method_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, used, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_dumper_method)
{
    zval *id, *used;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(used)
    ZEND_PARSE_PARAMETERS_END();
    RETVAL_NULL();
    if (UNEXPECTED(Z_TYPE_P(id) != IS_STRING || Z_TYPE_P(used) != IS_ARRAY
        || zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults())) {
        return;
    }
    if (UNEXPECTED(reference_layout.dumper_sites != 3)) {
        uint8_t sites = symfony_dumper_builtins(Z_STR_P(id), reference_layout.dumper_sites);
        if (!sites) {
            return;
        }
        if (sites & ~reference_layout.dumper_sites) {
            const zend_function *caller = execute_data->prev_execute_data ? execute_data->prev_execute_data->func : NULL;
            if (caller && caller->common.scope && caller->common.function_name
                && zend_string_equals_literal(caller->common.scope->name, "Symfony\\Component\\DependencyInjection\\Dumper\\PhpDumper")
                && zend_string_equals_literal(caller->common.function_name, "generateMethodName")) {
                reference_layout.dumper_sites |= sites;
                return;
            }
        }
    }
    symfony_dumper_method(return_value, Z_STR_P(id), Z_ARRVAL_P(used));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(dumper_variable_args, 0, 2, MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, index, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, reserved, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void dumper_variable(zval *out, zval *index, zval *reserved)
{
    if (UNEXPECTED(Z_TYPE_P(index) != IS_LONG || Z_TYPE_P(reserved) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        ZVAL_NULL(out);
        return;
    }
    unsigned char name[16] = {0};
    int64_t next = Z_LVAL_P(index);
    size_t len = symfony_dumper_variable(name, &next, Z_ARRVAL_P(reserved));
    if (UNEXPECTED(!len)) {
        ZVAL_NULL(out);
    } else if (UNEXPECTED(next != Z_LVAL_P(index) + 1)) {
        /* Only a skipped reserved word needs a nonsequential counter. */
        array_init_size(out, 2);
        add_next_index_stringl(out, (const char *) name, len);
        add_next_index_long(out, next);
    } else if (len == 1) {
        ZVAL_CHAR(out, name[0]);
    } else {
        ZVAL_STRINGL(out, (const char *) name, len);
    }
}

BAG_READER_2(symfony_rust_dumper_variable, dumper_variable);

extern bool symfony_binding_builtins(int first);
extern int symfony_service_binding(const HashTable *bindings, const zval *hint,
    const zval *target, const zval *parsed, const zval *variable, const zval **hit);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(service_binding_args, 0, 5, MAY_BE_OBJECT | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, bindings, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, hint, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, target, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, parsed, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, variable, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_service_binding)
{
    zval *bindings, *hint, *target, *parsed, *variable;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_ZVAL(bindings)
        Z_PARAM_ZVAL(hint)
        Z_PARAM_ZVAL(target)
        Z_PARAM_ZVAL(parsed)
        Z_PARAM_ZVAL(variable)
    ZEND_PARSE_PARAMETERS_END();
    if (UNEXPECTED(Z_TYPE_P(bindings) != IS_ARRAY || Z_TYPE_P(hint) != IS_STRING
        || Z_TYPE_P(target) != IS_STRING || Z_TYPE_P(parsed) != IS_STRING || Z_TYPE_P(variable) != IS_STRING
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || (Z_STRLEN_P(hint) && !symfony_zend_pcre_defaults()))) {
        RETURN_NULL();
    }
    const zval *hit = NULL;
    int sites = symfony_service_binding(Z_ARRVAL_P(bindings), hint, target, parsed, variable, &hit);
    if (UNEXPECTED(sites < 0 || (hit && Z_TYPE_P(hit) != IS_OBJECT))) {
        RETURN_NULL();
    }
    int first = sites & ~reference_layout.binding_sites;
    if (UNEXPECTED(first)) {
        /* Let PHP resolve each unqualified function on first use. A later
         * compiler pass can define a namespace override between two calls. */
        if (!symfony_binding_builtins(first)) {
            RETURN_NULL();
        }
        const zend_function *caller = execute_data->prev_execute_data ? execute_data->prev_execute_data->func : NULL;
        if (caller && caller->common.scope && caller->common.function_name
            && zend_string_equals_literal(caller->common.scope->name, "Symfony\\Component\\DependencyInjection\\Compiler\\ResolveBindingsPass")
            && zend_string_equals_literal(caller->common.function_name, "processValue")) {
            reference_layout.binding_sites |= sites;
            RETURN_NULL();
        }
    }
    if (!hit) {
        RETURN_FALSE;
    }
    RETURN_COPY(hit);
}

extern void symfony_decorator_arguments(zval *out, const zval *arguments, const zval *properties, const zval *calls);

enum definition_scan { SCAN_FACTORY, SCAN_POSITIONAL, SCAN_BINDINGS, SCAN_LOCATOR, SCAN_DECORATOR };

static zend_always_inline void read_definition_tree(zval *out, zval *value, enum definition_scan scan)
{
    if (UNEXPECTED(ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *definition = reference_definition(value);
    if (UNEXPECTED(!definition || (!reference_layout.factory_bound && !bind_factory_fields()))) {
        return;
    }
    if (scan == SCAN_LOCATOR) {
        const zval *bindings = OBJ_PROP(definition, reference_layout.bindings);
        const zval *tags = OBJ_PROP(definition, reference_layout.tags);
        if (Z_TYPE_P(bindings) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(bindings))
            || Z_TYPE_P(tags) != IS_ARRAY
            || zend_hash_str_exists(Z_ARRVAL_P(tags), ZEND_STRL("container.service_locator"))) {
            return;
        }
    }
    const zval *factory = OBJ_PROP(definition, reference_layout.factory);
    const zval *name = OBJ_PROP(definition, reference_layout.class_name);
    const zval *arguments = OBJ_PROP(definition, reference_layout.arguments);
    const zval *properties = OBJ_PROP(definition, reference_layout.properties);
    const zval *calls = OBJ_PROP(definition, reference_layout.calls);
    const zval *changes = OBJ_PROP(definition, reference_layout.changes);
    const zval *configurator = OBJ_PROP(definition, reference_layout.configurator);
    /* PHP handles callable strings, expression compilation and indirect writes. */
    if ((Z_TYPE_P(factory) != IS_NULL && Z_TYPE_P(factory) != IS_ARRAY)
        || (Z_TYPE_P(name) != IS_NULL && Z_TYPE_P(name) != IS_STRING)
        || Z_TYPE_P(arguments) != IS_ARRAY || Z_TYPE_P(properties) != IS_ARRAY || Z_TYPE_P(calls) != IS_ARRAY
        || (!zend_hash_num_elements(Z_ARRVAL_P(calls)) && !pristine_reference_array(calls))
        || Z_TYPE_P(changes) != IS_ARRAY || (Z_TYPE_P(configurator) != IS_NULL && Z_TYPE_P(configurator) != IS_ARRAY)) {
        return;
    }
    /* Reapplying either setter changes a noncanonical marker to true. */
    if (zend_hash_num_elements(Z_ARRVAL_P(changes))) {
        const zval *created = zend_hash_str_find(Z_ARRVAL_P(changes), ZEND_STRL("factory"));
        const zval *configured = zend_hash_str_find(Z_ARRVAL_P(changes), ZEND_STRL("configurator"));
        if ((created && Z_TYPE_P(created) != IS_TRUE) || (configured && Z_TYPE_P(configured) != IS_TRUE)) {
            return;
        }
    }
    if (scan == SCAN_DECORATOR) {
        if (Z_TYPE_P(factory) == IS_NULL && Z_TYPE_P(configurator) == IS_NULL) {
            symfony_decorator_arguments(out, arguments, properties, calls);
        }
    } else if (scan == SCAN_BINDINGS || scan == SCAN_LOCATOR) {
        ZVAL_BOOL(out, symfony_definition_children_unchanged(arguments, properties, calls, factory, configurator,
            scan == SCAN_LOCATOR));
    } else if (scan == SCAN_POSITIONAL) {
        ZVAL_BOOL(out, symfony_positional_definition(arguments, properties, calls, factory, configurator));
    } else {
        symfony_resolve_factory_class(out, factory, name, arguments, properties, calls, configurator);
    }
}

bool symfony_zend_plain_inner(const zval *value)
{
    return Z_OBJ_P(value)->properties == NULL;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(decorator_arguments_args, 0, 1, MAY_BE_BOOL | MAY_BE_LONG)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void decorator_arguments(zval *out, zval *value)
{
    ZVAL_FALSE(out);
    read_definition_tree(out, value, SCAN_DECORATOR);
}
SINGLE_READER(symfony_rust_decorator_arguments, decorator_arguments);

extern bool symfony_decorator_transfer(zval *roles, zval *kept, const HashTable *names, uint32_t capacity);

void symfony_zend_keep_all_tags(zval *roles, zval *kept)
{
    ZVAL_COPY_VALUE(kept, roles);
    ZVAL_EMPTY_ARRAY(roles);
}

zval *symfony_zend_decorator_slot(zval *roles, const zval *key)
{
    return Z_TYPE_P(key) == IS_LONG
        ? zend_hash_index_find(Z_ARRVAL_P(roles), Z_LVAL_P(key))
        : zend_symtable_find(Z_ARRVAL_P(roles), Z_STR_P(key));
}

void symfony_zend_keep_decorator_tag(zval *roles, zval *kept, const zval *key, zval *slot, uint32_t capacity)
{
    if (Z_TYPE_P(kept) == IS_UNDEF) {
        array_init_size(kept, capacity);
        SEPARATE_ARRAY(roles);
        /* Duplication can compact a mixed table with deleted entries. */
        slot = symfony_zend_decorator_slot(roles, key);
    }
    HashTable *from = Z_ARRVAL_P(roles);
    HashTable *to = Z_ARRVAL_P(kept);
    ZEND_ASSERT(slot && GC_REFCOUNT(from) == 1);
    /* Transfer ownership of the value. Leave the hash chain in the
     * slot untouched until Zend has unlinked it. */
    if (HT_IS_PACKED(from)) {
        zend_hash_index_add_new(to, slot - from->arPacked, slot);
        ZVAL_UNDEF(slot);
        zend_hash_packed_del_val(from, slot);
    } else {
        Bucket *bucket = (Bucket *) slot;
        if (bucket->key) {
            zend_hash_add_new(to, bucket->key, slot);
        } else {
            zend_hash_index_add_new(to, bucket->h, slot);
        }
        ZVAL_UNDEF(slot);
        zend_hash_del_bucket(from, bucket);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(decorator_transfer_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, tags, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, names, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void decorator_transfer(zval *out, zval *tags, zval *names)
{
    if (UNEXPECTED(Z_TYPE_P(tags) != IS_ARRAY || Z_TYPE_P(names) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        ZVAL_NULL(out);
        return;
    }
    zval roles = {0}, kept = {0};
    ZVAL_COPY(&roles, tags);
    uint32_t capacity = MIN(zend_hash_num_elements(Z_ARRVAL_P(tags)), zend_hash_num_elements(Z_ARRVAL_P(names)));
    if (!symfony_decorator_transfer(&roles, &kept, Z_ARRVAL_P(names), capacity)) {
        zval_ptr_dtor(&roles);
        zval_ptr_dtor(&kept);
        ZVAL_NULL(out);
    } else if (Z_ISUNDEF(kept)) {
        zval_ptr_dtor(&roles);
        ZVAL_EMPTY_ARRAY(out);
    } else {
        array_init_size(out, 2);
        zend_hash_real_init_packed(Z_ARRVAL_P(out));
        ZEND_HASH_FILL_PACKED(Z_ARRVAL_P(out)) {
            ZEND_HASH_FILL_ADD(&roles);
            ZEND_HASH_FILL_ADD(&kept);
        } ZEND_HASH_FILL_END();
    }
}
BAG_READER_2(symfony_rust_decorator_transfer, decorator_transfer);

const zval *symfony_zend_decoration(const zval *value)
{
    zend_object *object = reference_definition(value);
    if (!object) {
        return NULL;
    }
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    const zval *decorated = OBJ_PROP(object, reference_layout.decorated);
    if (Z_TYPE_P(tags) != IS_ARRAY || zend_hash_str_exists(Z_ARRVAL_P(tags), ZEND_STRL("container.decoration_order"))
        || (Z_TYPE_P(decorated) != IS_NULL && Z_TYPE_P(decorated) != IS_ARRAY)) {
        return NULL;
    }
    return decorated;
}

extern void symfony_decorator_order(zval *out, const HashTable *definitions);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(decorator_order_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline zend_object *builder_parameter_bag(const zend_object *owner)
{
    zend_object *bag = builder_bag_object(owner);
    if (!bag || zend_object_is_lazy(bag)
        || (bag->ce != build_bag.base && bag->ce != build_bag.child && !bind_build_bag(bag->ce))) {
        return NULL;
    }
    return bag;
}

extern bool symfony_callable_idle(const HashTable *definitions);

bool symfony_zend_callable_inactive(const zval *value)
{
    zval accepted;
    attribute_definition(&accepted, value, false);
    return Z_TYPE(accepted) == IS_FALSE;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(callable_idle_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void callable_idle(zval *out, zval *definitions)
{
    ZVAL_BOOL(out, Z_TYPE_P(definitions) == IS_ARRAY && symfony_callable_idle(Z_ARRVAL_P(definitions)));
}
SINGLE_READER(symfony_rust_callable_idle, callable_idle);

extern void symfony_callable_methods(zval *out, const HashTable *methods);
extern void symfony_callable_declarations(zval *out, const HashTable *tags);
extern bool symfony_callable_scalars(const zval *attributes);

int32_t symfony_zend_callable_slot(const HashTable *methods, uint32_t slot, const zend_string **attribute)
{
    const Bucket *bucket = &methods->arData[slot];
    if (Z_TYPE(bucket->val) == IS_UNDEF) {
        return 0;
    }
    if (Z_TYPE(bucket->val) != IS_PTR || !bucket->key) {
        return -1;
    }
    const zend_function *fn = Z_PTR(bucket->val);
    if (!fn->common.attributes) {
        return 0;
    }
    const zend_class_entry *scope = fn->common.scope;
    if (!scope || fn->type != ZEND_USER_FUNCTION
        || !(fn->common.fn_flags & ZEND_ACC_PUBLIC) || (fn->common.fn_flags & ZEND_ACC_CTOR)
        || fn == scope->destructor || !fn->common.function_name
        || !zend_string_equals_ci(fn->common.function_name, bucket->key)) {
        return -1;
    }

    zend_attribute *item;
    ZEND_HASH_FOREACH_PTR(fn->common.attributes, item) {
        if (!item->offset) {
            if (*attribute || !item->lcname) {
                return -1;
            }
            *attribute = item->lcname;
        }
    } ZEND_HASH_FOREACH_END();
    return *attribute ? 1 : 0;
}

void symfony_zend_callable_tags(zval *out, const HashTable *methods, const uint32_t *slots, size_t count)
{
    if (!count) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    array_init_size(out, count);
    for (size_t i = 0; i < count; ++i) {
        const zend_function *fn = Z_PTR(methods->arData[slots[i]].val);
        /* Rule methods require a fresh attribute instance in PHP. */
        if (methods != &fn->common.scope->function_table || (fn->common.fn_flags & ZEND_ACC_ABSTRACT)) {
            add_next_index_str(out, zend_string_copy(fn->common.function_name));
            continue;
        }
        zval tag;
        array_init_size(&tag, 2);
        add_assoc_str(&tag, "method", zend_string_copy(fn->common.function_name));
        add_assoc_str(&tag, "declared_by", zend_string_copy(fn->common.scope->name));
        add_next_index_zval(out, &tag);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(callable_methods_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, className, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void callable_methods(zval *out, zval *name)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(name) != IS_STRING || !Z_STRLEN_P(name) || ZEND_OBSERVER_ENABLED
        || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    /* Let getAttributes(IS_INSTANCEOF) autoload the filter on its first use. */
    const zend_class_entry *filter = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\attribute\\ascallable"));
    if (!filter || !(filter->ce_flags & ZEND_ACC_LINKED)) {
        return;
    }
    const zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (ce && ce->type == ZEND_USER_CLASS && (ce->ce_flags & ZEND_ACC_LINKED)
        && zend_string_equals(ce->name, Z_STR_P(name)) && !HT_IS_PACKED(&ce->function_table)) {
        symfony_callable_methods(out, &ce->function_table);
    }
}
SINGLE_READER(symfony_rust_callable_methods, callable_methods);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(callable_declarations_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, tags, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void callable_declarations(zval *out, zval *tags)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(tags) == IS_ARRAY) {
        symfony_callable_declarations(out, Z_ARRVAL_P(tags));
    }
}
SINGLE_READER(symfony_rust_callable_declarations, callable_declarations);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(callable_scalars_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, attributes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void callable_scalars(zval *out, zval *attributes)
{
    ZVAL_BOOL(out, Z_TYPE_P(attributes) == IS_ARRAY && symfony_callable_scalars(attributes));
}
SINGLE_READER(symfony_rust_callable_scalars, callable_scalars);

extern bool symfony_decorator_candidate(bool wired, const HashTable *tags);
extern int32_t symfony_decorator_attributes(const zend_string *const *names, size_t count);
void symfony_zend_constraint(HashTable *table, const uint8_t *key, size_t length, const zval *value)
{
    zval row;
    if (Z_TYPE_P(value) == IS_STRING) {
        array_init_size(&row, 1);
        add_next_index_str(&row, zend_string_copy(Z_STR_P(value)));
    } else {
        ZVAL_COPY(&row, value);
    }
    zend_hash_str_add_new(table, (const char *) key, length, &row);
}

extern bool symfony_decorator_filter_builtin(void);
extern bool symfony_decorator_constraints(zval *out, const zval *within, const zval *around);

static zend_always_inline void decorator_candidate(zval *out, zval *value)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *object = reference_definition(value);
    if (!object || (!inline_slots.autowired
        && !alias_field(reference_layout.definition, ZEND_STRL("autowired"), MAY_BE_BOOL, &inline_slots.autowired))) {
        return;
    }
    int wired = Z_TYPE_P(OBJ_PROP(object, inline_slots.autowired));
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    if (Z_TYPE_P(tags) == IS_ARRAY && (wired == IS_TRUE || wired == IS_FALSE)) {
        ZVAL_BOOL(out, symfony_decorator_candidate(wired == IS_TRUE, Z_ARRVAL_P(tags)));
    }
}
SINGLE_READER(symfony_rust_decorator_candidate, decorator_candidate);

static ZEND_COLD bool decorator_filters_loaded(void)
{
    /* IS_INSTANCEOF may autoload both filters even on an unmarked class.
     * An alias can also make the same attribute match both filters. */
    zend_class_entry *service = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\attribute\\asdecorator"));
    zend_class_entry *tag = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\attribute\\astagdecorator"));
    if (!service || !tag || !(service->ce_flags & ZEND_ACC_LINKED) || !(tag->ce_flags & ZEND_ACC_LINKED)
        || instanceof_function(service, tag) || instanceof_function(tag, service)) {
        return false;
    }
    attribute_layout.decorator_filters = true;
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(decorator_attributes_args, 0, 1, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, className, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void decorator_attributes(zval *out, zval *name)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(name) != IS_STRING || !Z_STRLEN_P(name) || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || zend_execute_ex != execute_ex || (!attribute_layout.decorator_filters && !decorator_filters_loaded())) {
        return;
    }
    zend_class_entry *ce = zend_lookup_class_ex(Z_STR_P(name), NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
    if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED)) {
        return;
    }
    const zend_string *names[16];
    size_t count = 0;
    if (ce->attributes) {
        zend_attribute *item;
        ZEND_HASH_FOREACH_PTR(ce->attributes, item) {
            if (count == sizeof(names) / sizeof(*names) || item->offset) {
                return;
            }
            names[count++] = item->lcname;
        } ZEND_HASH_FOREACH_END();
    }
    int32_t group = symfony_decorator_attributes(names, count);
    if (group >= 0) {
        ZVAL_LONG(out, group);
    }
}
SINGLE_READER(symfony_rust_decorator_attributes, decorator_attributes);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(decorator_constraints_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, attribute, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void decorator_constraints(zval *out, zval *attribute)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(attribute) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    if (UNEXPECTED(!attribute_layout.decorator_order_bound)) {
        if (!symfony_decorator_filter_builtin()) {
            return;
        }
        zend_execute_data *frame = EG(current_execute_data);
        if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
            frame = frame->prev_execute_data;
        }
        if (frame && frame->func && frame->func->common.scope && frame->func->common.function_name
            && zend_string_equals_literal(frame->func->common.scope->name,
                "Symfony\\Component\\DependencyInjection\\Compiler\\AutowireAsDecoratorPass")
            && zend_string_equals_literal(frame->func->common.function_name, "setOrderConstraints")) {
            attribute_layout.decorator_order_bound = true;
        }
    }
    zend_string *name = Z_OBJCE_P(attribute)->name;
    if (!zend_string_equals_literal(name, "Symfony\\Component\\DependencyInjection\\Attribute\\AsDecorator")
        && !zend_string_equals_literal(name, "Symfony\\Component\\DependencyInjection\\Attribute\\AsTagDecorator")) {
        return;
    }
    const zval *within = declared_field(attribute, ZEND_STRL("within"), false);
    const zval *around = declared_field(attribute, ZEND_STRL("around"), false);
    if (within && around && symfony_decorator_constraints(out, within, around) && Z_TYPE_P(out) == IS_NULL) {
        ZVAL_EMPTY_ARRAY(out);
    }
}
SINGLE_READER(symfony_rust_decorator_constraints, decorator_constraints);

extern int32_t symfony_tag_decorator_mode(uint32_t targets, const zval *behavior);
extern bool symfony_tag_decorator_reusable(const HashTable *payload);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(tag_decorator_mode_args, 0, 2, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, services, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, behavior, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void tag_decorator_mode(zval *out, zval *services, zval *behavior)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(services) == IS_ARRAY) {
        ZVAL_LONG(out, symfony_tag_decorator_mode(zend_hash_num_elements(Z_ARRVAL_P(services)), behavior));
    }
}
BAG_READER_2(symfony_rust_tag_decorator_mode, tag_decorator_mode);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(tag_decorator_reusable_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, payload, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static bool standard_decorator_cloner(void)
{
    if (zend_hash_str_exists(EG(function_table), ZEND_STRL("symfony\\component\\varexporter\\deepclone_from_array"))
        || zend_hash_str_exists(EG(function_table), ZEND_STRL("symfony\\component\\varexporter\\deepclone_to_array"))) {
        return false;
    }
    zend_function *fn = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("deepclone_from_array"));
    if (!fn) {
        return false;
    }
    if (fn->type == ZEND_INTERNAL_FUNCTION) {
        return fn->internal_function.module && !strcmp(fn->internal_function.module->name, "deepclone");
    }
    if (fn->type != ZEND_USER_FUNCTION || !fn->op_array.filename) {
        return false;
    }
    const char suffix[] = "/symfony/polyfill-deepclone/bootstrap81.php";
    size_t length = ZSTR_LEN(fn->op_array.filename);
    return length >= sizeof(suffix) - 1 && !memcmp(ZSTR_VAL(fn->op_array.filename) + length - (sizeof(suffix) - 1),
        suffix, sizeof(suffix) - 1);
}

static zend_always_inline void tag_decorator_reusable(zval *out, zval *payload)
{
    ZVAL_BOOL(out, Z_TYPE_P(payload) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
        && standard_decorator_cloner() && symfony_tag_decorator_reusable(Z_ARRVAL_P(payload)));
}
SINGLE_READER(symfony_rust_tag_decorator_reusable, tag_decorator_reusable);

extern bool symfony_decorator_bindings(bool pop);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(decorator_bindings_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, pop, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_decorator_bindings)
{
    bool pop;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_BOOL(pop)
    ZEND_PARSE_PARAMETERS_END();
    RETURN_BOOL(symfony_decorator_bindings(pop));
}

extern bool symfony_decorator_stacks(zval *out, const HashTable *definitions);
extern void symfony_decorator_stack(zval *out, const HashTable *stacks, const zval *root, bool bound);

const zval *symfony_zend_stack_arguments(const zval *value)
{
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.child) {
        return NULL;
    }
    const zval *arguments = OBJ_PROP(object, reference_layout.arguments);
    return Z_TYPE_P(arguments) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(arguments)) ? arguments : NULL;
}

/* Return 1 for plain definitions, 2 for children, 3 for named references
 * and aliases. Accessors on any other class stay in PHP. */
uint8_t symfony_zend_stack_member(const zval *value, const zval **id)
{
    if (Z_TYPE_P(value) != IS_OBJECT) {
        return 0;
    }
    zend_object *object = reference_definition(value);
    if (object) {
        if (object->ce != reference_layout.child) {
            return 1;
        }
        uint32_t parent;
        if (!alias_field(object->ce, ZEND_STRL("parent"), MAY_BE_STRING, &parent)) {
            return 0;
        }
        *id = OBJ_PROP(object, parent);
        return Z_TYPE_P(*id) == IS_STRING ? 2 : 0;
    }

    zend_long behavior;
    bool typed;
    *id = symfony_zend_reference_id(value, &behavior, &typed);
    if (!*id) {
        *id = symfony_zend_alias_id(value, false);
    }
    return *id ? 3 : 0;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(decorator_stacks_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void decorator_stacks(zval *out, zval *definitions)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
        && symfony_decorator_stacks(out, Z_ARRVAL_P(definitions)) && Z_TYPE_P(out) == IS_NULL) {
        ZVAL_EMPTY_ARRAY(out);
    }
}
SINGLE_READER(symfony_rust_decorator_stacks, decorator_stacks);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(decorator_stack_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, stacks, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, root, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void decorator_stack(zval *out, zval *stacks, zval *root, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(stacks) == IS_ARRAY && Z_TYPE_P(root) == IS_STRING
        && (Z_TYPE_P(bound) == IS_TRUE || Z_TYPE_P(bound) == IS_FALSE)
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_decorator_stack(out, Z_ARRVAL_P(stacks), root, Z_TYPE_P(bound) == IS_TRUE);
    }
}
BAG_READER_3(symfony_rust_decorator_stack, decorator_stack);

extern bool symfony_placeholder_parameters(const HashTable *parameters);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(placeholder_parameters_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, parameters, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_placeholder_parameters)
{
    HashTable *parameters;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ARRAY_HT(parameters)
    ZEND_PARSE_PARAMETERS_END();
    RETURN_BOOL(!ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
        && symfony_placeholder_parameters(parameters));
}

extern int64_t symfony_placeholder_bindings(int64_t bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(placeholder_bindings_args, 0, 1, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_LONG, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_placeholder_bindings)
{
    zend_long bound;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(bound)
    ZEND_PARSE_PARAMETERS_END();
    RETURN_LONG(symfony_placeholder_bindings(bound));
}

extern void symfony_placeholder_values(zval *out, const HashTable *groups, const HashTable *context, int64_t bound);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(placeholder_values_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, groups, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, context, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bound, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void placeholder_values(zval *out, zval *groups, zval *context, zval *bound)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(groups) == IS_ARRAY && Z_TYPE_P(context) == IS_ARRAY && Z_TYPE_P(bound) == IS_LONG
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_placeholder_values(out, Z_ARRVAL_P(groups), Z_ARRVAL_P(context), Z_LVAL_P(bound));
    }
}
BAG_READER_3(symfony_rust_placeholder_values, placeholder_values);

extern void symfony_processor_types(zval *out, const HashTable *declarations, const HashTable *allowed);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(processor_types_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, declarations, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, allowed, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void processor_types(zval *out, zval *declarations, zval *allowed)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(declarations) == IS_ARRAY && Z_TYPE_P(allowed) == IS_ARRAY
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_processor_types(out, Z_ARRVAL_P(declarations), Z_ARRVAL_P(allowed));
    }
}
BAG_READER_2(symfony_rust_processor_types, processor_types);

extern void symfony_missing_dependencies(zval *out, const HashTable *tagged,
    const HashTable *definitions, const HashTable *aliases, zend_long offset);
extern void symfony_missing_alias(zval *out, const HashTable *aliases, const zval *id, size_t offset, bool observed);

bool symfony_zend_missing_defined(const HashTable *definitions, const HashTable *tagged, size_t index)
{
    const zval *value;
    if (HT_IS_PACKED(tagged)) {
        value = zend_hash_index_find(definitions, index);
    } else {
        const Bucket *row = &tagged->arData[index];
        value = row->key ? zend_hash_find(definitions, row->key) : zend_hash_index_find(definitions, row->h);
    }
    if (!value) {
        return false;
    }
    ZVAL_DEREF(value);
    return Z_TYPE_P(value) != IS_NULL;
}

void symfony_zend_missing_step(zval *out, const HashTable *tagged, size_t index, const zval *tag)
{
    zval key;
    alias_slot_key(&key, tagged, index);
    zend_array *step = zend_new_array(3);
    zend_hash_real_init_packed(step);
    ZEND_HASH_FILL_PACKED(step) {
        ZEND_HASH_FILL_SET_LONG(index + 1);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET(&key);
        ZEND_HASH_FILL_NEXT();
        if (tag) {
            Z_TRY_ADDREF_P((zval *) tag);
            ZEND_HASH_FILL_SET(tag);
        } else {
            ZEND_HASH_FILL_SET_NULL();
        }
        ZEND_HASH_FILL_NEXT();
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(out, step);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(missing_dependencies_args, 0, 3, MAY_BE_ARRAY | MAY_BE_BOOL | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, tagged, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, offset, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void missing_dependencies(zval *out, zval *builder, zval *tagged, zval *offset)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(tagged) != IS_ARRAY || Z_TYPE_P(offset) != IS_LONG
        || Z_LVAL_P(offset) < -1 || Z_LVAL_P(offset) > (zend_long) Z_ARRVAL_P(tagged)->nNumUsed
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(builder);
    if (UNEXPECTED(zend_object_is_lazy(owner) || (owner->ce != alias_layout.builder && !bind_builder_aliases(owner->ce)))) {
        return;
    }
    const zval *definitions = OBJ_PROP(owner, alias_layout.definitions);
    const zval *aliases = OBJ_PROP(owner, alias_layout.aliases);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(aliases) == IS_ARRAY) {
        symfony_missing_dependencies(out, Z_ARRVAL_P(tagged), Z_ARRVAL_P(definitions), Z_ARRVAL_P(aliases), Z_LVAL_P(offset));
    }
}
BAG_READER_3(symfony_rust_missing_dependencies, missing_dependencies);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(missing_alias_args, 0, 3, MAY_BE_ARRAY | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, offset, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void missing_alias(zval *out, zval *aliases, zval *id, zval *offset)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(aliases) == IS_ARRAY && Z_TYPE_P(id) == IS_STRING && Z_TYPE_P(offset) == IS_LONG
        && Z_LVAL_P(offset) >= 0 && Z_LVAL_P(offset) <= Z_ARRVAL_P(aliases)->nNumUsed) {
        bool observed = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex;
        symfony_missing_alias(out, Z_ARRVAL_P(aliases), id, (size_t) Z_LVAL_P(offset), observed);
    }
}
BAG_READER_3(symfony_rust_missing_alias, missing_alias);

extern void symfony_removal_plan(zval *out, const HashTable *entries, size_t start, bool alias, bool observed, bool direct);
extern bool symfony_plain_abstract(const HashTable *properties);

/* Slot two holds a prepared message, true for a custom reader, or null
 * when the regular builder must process the log's environment markers. */
void symfony_zend_alias_log_step(zval *out, const HashTable *entries, size_t slot, size_t next,
    const char *prefix, size_t before, const char *suffix, size_t after)
{
    zval key;
    alias_slot_key(&key, entries, slot);
    zend_string *message = NULL;
    if (prefix && Z_TYPE(key) == IS_STRING && (!memchr(Z_STRVAL(key), '_', Z_STRLEN(key)) || symfony_plain_log(&key))) {
        message = zend_string_concat3(prefix, before, Z_STRVAL(key), Z_STRLEN(key), suffix, after);
    }
    zend_array *step = zend_new_array(3);
    zend_hash_real_init_packed(step);
    ZEND_HASH_FILL_PACKED(step) {
        ZEND_HASH_FILL_SET_LONG(next);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET(&key);
        ZEND_HASH_FILL_NEXT();
        if (message) {
            ZEND_HASH_FILL_SET_STR(message);
        } else {
            ZEND_HASH_FILL_SET_NULL();
        }
        ZEND_HASH_FILL_NEXT();
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(out, step);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(alias_removal_args, 0, 3, MAY_BE_ARRAY | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, offset, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void alias_removal(zval *out, zval *builder, zval *aliases, zval *offset)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(aliases) == IS_ARRAY && Z_TYPE_P(offset) == IS_LONG
        && Z_LVAL_P(offset) >= 0 && Z_LVAL_P(offset) <= Z_ARRVAL_P(aliases)->nNumUsed && Z_TYPE_P(builder) == IS_OBJECT) {
        bool observed = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex;
        zend_object *owner = Z_OBJ_P(builder);
        bool direct = build_bag.log_bound && !zend_object_is_lazy(owner)
            && (owner->ce == alias_layout.builder || bind_builder_aliases(owner->ce)) && builder_bag_object(owner);
        symfony_removal_plan(out, Z_ARRVAL_P(aliases), (size_t) Z_LVAL_P(offset), true, observed, direct);
    }
}
BAG_READER_3(symfony_rust_alias_removal, alias_removal);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(abstract_removal_args, 0, 2, MAY_BE_ARRAY | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, definitions, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, offset, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void abstract_removal(zval *out, zval *definitions, zval *offset)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(offset) == IS_LONG
        && Z_LVAL_P(offset) >= 0 && Z_LVAL_P(offset) <= Z_ARRVAL_P(definitions)->nNumUsed) {
        bool observed = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex;
        symfony_removal_plan(out, Z_ARRVAL_P(definitions), (size_t) Z_LVAL_P(offset), false, observed, false);
    }
}
BAG_READER_2(symfony_rust_abstract_removal, abstract_removal);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(plain_abstract_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, properties, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void plain_abstract(zval *out, zval *builder, zval *properties)
{
    ZVAL_FALSE(out);
    /* PHP must bind the namespace lookup in resolveEnvPlaceholders first. */
    if (!build_bag.log_bound || Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(properties) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *owner = Z_OBJ_P(builder);
    if (!zend_object_is_lazy(owner) && (owner->ce == alias_layout.builder || bind_builder_aliases(owner->ce))
        && builder_bag_object(owner) && symfony_log_builtin()) {
        ZVAL_BOOL(out, symfony_plain_abstract(Z_ARRVAL_P(properties)));
    }
}
BAG_READER_2(symfony_rust_plain_abstract, plain_abstract);

static zend_always_inline void decorator_order(zval *out, zval *builder)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(builder) != IS_OBJECT || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    zend_object *owner = Z_OBJ_P(builder);
    if (zend_object_is_lazy(owner) || (owner->ce != alias_layout.builder && !bind_builder_aliases(owner->ce))) {
        return;
    }
    /* Reading a custom or deprecated parameter can change the decorated
       service between the priority and dependency scans. */
    zend_object *bag = builder_parameter_bag(owner);
    if (!bag) {
        return;
    }
    const zval *parameters = OBJ_PROP(bag, build_bag.parameters);
    const zval *definitions = OBJ_PROP(owner, alias_layout.definitions);
    if (Z_TYPE_P(definitions) == IS_ARRAY && Z_TYPE_P(parameters) == IS_ARRAY
        && !zend_hash_str_exists(Z_ARRVAL_P(parameters), ZEND_STRL("container.behavior_describing_tags"))) {
        symfony_decorator_order(out, Z_ARRVAL_P(definitions));
    }
}
SINGLE_READER(symfony_rust_decorator_order, decorator_order);

typedef struct {
    size_t index;
    int64_t priority;
} symfony_resolved_priority;

extern uint32_t symfony_order_constraints(zval *out, const HashTable *items, const HashTable *constraints,
    const HashTable *aliases, const zval *before, const zval *after, bool priorities, uint32_t bound);

void symfony_zend_sorted_items(zval *out, const HashTable *items, const size_t *order)
{
    array_init_size(out, items->nNumUsed);
    if (!items->nNumUsed) {
        return;
    }
    zend_hash_real_init_packed(Z_ARRVAL_P(out));
    ZEND_HASH_FILL_PACKED(Z_ARRVAL_P(out)) {
        for (uint32_t i = 0; i < items->nNumUsed; ++i) {
            zval copy;
            ZVAL_COPY(&copy, &items->arPacked[order[i]]);
            ZEND_HASH_FILL_SET(&copy);
            ZEND_HASH_FILL_NEXT();
        }
    } ZEND_HASH_FILL_END();
}

void symfony_zend_sorted_priorities(zval *out, const HashTable *items, const symfony_resolved_priority *order)
{
    array_init_size(out, items->nNumUsed);
    if (!items->nNumUsed) {
        return;
    }
    zend_hash_real_init_mixed(Z_ARRVAL_P(out));
    for (uint32_t i = 0; i < items->nNumUsed; ++i) {
        zval priority;
        ZVAL_LONG(&priority, order[i].priority);
        zend_hash_add_new(Z_ARRVAL_P(out), items->arData[order[i].index].key, &priority);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(order_constraints_args, 0, 6, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, items, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, constraints, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, aliases, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, before, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, after, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, priorities, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_order_constraints)
{
    zval *items, *constraints, *aliases, *before, *after, *priorities;
    ZEND_PARSE_PARAMETERS_START(6, 6)
        Z_PARAM_ZVAL(items)
        Z_PARAM_ZVAL(constraints)
        Z_PARAM_ZVAL(aliases)
        Z_PARAM_ZVAL(before)
        Z_PARAM_ZVAL(after)
        Z_PARAM_ZVAL(priorities)
    ZEND_PARSE_PARAMETERS_END();
    if (UNEXPECTED(Z_TYPE_P(items) != IS_ARRAY || Z_TYPE_P(constraints) != IS_ARRAY || Z_TYPE_P(aliases) != IS_ARRAY
        || Z_TYPE_P(before) != IS_STRING || Z_TYPE_P(after) != IS_STRING
        || (Z_TYPE_P(priorities) != IS_TRUE && Z_TYPE_P(priorities) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        RETURN_NULL();
    }
    /* Only the actual sorter may bind the unqualified PHP calls. On the
     * first valid traversal PHP binds that branch with at most one item. */
    const zend_function *caller = execute_data->prev_execute_data ? execute_data->prev_execute_data->func : NULL;
    bool sorter = caller && caller->common.scope && caller->common.function_name
        && zend_string_equals_literal(caller->common.scope->name, "Symfony\\Component\\DependencyInjection\\Compiler\\BeforeAfterSorter")
        && (Z_TYPE_P(priorities) == IS_TRUE ? zend_string_equals_literal(caller->common.function_name, "sortWithPriorities")
            : zend_string_equals_literal(caller->common.function_name, "sort"));
    ZVAL_NULL(return_value);
    uint32_t sites = symfony_order_constraints(return_value, Z_ARRVAL_P(items), Z_ARRVAL_P(constraints),
        Z_ARRVAL_P(aliases), before, after, Z_TYPE_P(priorities) == IS_TRUE,
        sorter ? reference_layout.constraint_sites : UINT32_MAX);
    if (sorter) {
        reference_layout.constraint_sites |= sites;
    }
}

typedef struct {
    int64_t priority, occurrence;
    uint32_t source;
    uint8_t reference;
} symfony_tag_rank;

/* Mirrors tagged_order::Reference in Rust. */
enum { TAG_PLAIN, TAG_TYPED, TAG_NAMED };

extern void symfony_tagged_order(zval *out, const zval *rows);
extern void symfony_tagged_references(zval *out, const zval *rows);
extern void symfony_tagged_class_map(zval *out, const zval *rows);
extern void symfony_tagged_entry(zval *out, const HashTable *attributes, const zval *id, bool needs_default);

void symfony_zend_tagged_row(zval *out, const zval *id, const zval *priority)
{
    zval empty, service, rank, declared;
    if (priority) {
        ZVAL_COPY(&rank, priority);
        ZVAL_COPY(&declared, priority);
    } else {
        ZVAL_LONG(&rank, 0);
        ZVAL_NULL(&declared);
    }
    ZVAL_EMPTY_ARRAY(&empty);
    ZVAL_COPY(&service, id);
    zend_array *row = zend_new_array(7);
    zend_hash_real_init_packed(row);
    ZEND_HASH_FILL_PACKED(row) {
        ZEND_HASH_FILL_SET(&rank);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET_LONG(0);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET_NULL();
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET(&service);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET_NULL();
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET(&empty);
        ZEND_HASH_FILL_NEXT();
        ZEND_HASH_FILL_SET(&declared);
        ZEND_HASH_FILL_NEXT();
    } ZEND_HASH_FILL_END();
    ZVAL_ARR(out, row);
}

/* Keep PHP's numeric string conversion and next free index. Rust checks
 * the packed rows and ranks them before this callback-free insertion. */
void symfony_zend_tagged_classes(zval *out, const zval *input, const symfony_tag_rank *order)
{
    const HashTable *rows = Z_ARRVAL_P(input);
    array_init_size(out, rows->nNumUsed);
    HashTable *classes = Z_ARRVAL_P(out);
    for (uint32_t i = 0; i < rows->nNumUsed; ++i) {
        zval *row = Z_ARRVAL(rows->arPacked[order[i].source])->arPacked;
        zval *key = &row[2], *name = &row[4];
        zend_ulong index;
        zval *added;
        if (Z_TYPE_P(key) == IS_LONG) {
            added = zend_hash_index_add(classes, Z_LVAL_P(key), name);
        } else if (ZEND_HANDLE_NUMERIC(Z_STR_P(key), index)) {
            added = zend_hash_index_add(classes, index, name);
        } else {
            added = zend_hash_add(classes, Z_STR_P(key), name);
        }
        if (added) {
            Z_TRY_ADDREF_P(name);
        }
    }
}

/* A Composer override can have the same file name and property layout.
 * Decline constructors with additional work before allocating any records.
 * The supported PHP 8.5 opcodes are the same with and without OPcache. */
static bool reference_constructor(zend_class_entry *ce, const uint8_t *expected, uint32_t count)
{
    const zend_function *ctor = ce->constructor;
    if (ctor->type != ZEND_USER_FUNCTION || ctor->op_array.last != count) {
        return false;
    }
    for (uint32_t i = 0; i < count; ++i) {
        if (ctor->op_array.opcodes[i].opcode != expected[i]) {
            return false;
        }
    }
    return true;
}

static ZEND_COLD bool bind_plain_writer(void)
{
    static const uint8_t plain_ops[] = {
        ZEND_RECV, ZEND_RECV_INIT, ZEND_ASSIGN_OBJ, ZEND_OP_DATA, ZEND_ASSIGN_OBJ, ZEND_OP_DATA, ZEND_RETURN
    };
    zend_class_entry *base = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\reference"));
    zend_class_entry *contract = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\containerinterface"));
    if (!promoted_record(base, ZEND_STRL("/Reference.php"), 2, 2)
        || !reference_constructor(base, plain_ops, sizeof(plain_ops)) || !bind_reference(base)
        || !contract || !(contract->ce_flags & ZEND_ACC_LINKED)) {
        return false;
    }
    zend_class_constant *mode = zend_hash_str_find_ptr(CE_CONSTANTS_TABLE(contract),
        ZEND_STRL("EXCEPTION_ON_INVALID_REFERENCE"));
    if (!mode || Z_TYPE(mode->value) != IS_LONG || Z_LVAL(mode->value) != 1) {
        return false;
    }
    reference_layout.plain_writer = true;
    return true;
}

bool symfony_zend_typed_writer(void)
{
    if (EXPECTED(reference_layout.typed_writer)) {
        return true;
    }
    static const uint8_t typed_ops[] = {
        ZEND_RECV, ZEND_RECV, ZEND_RECV_INIT, ZEND_RECV_INIT, ZEND_RECV_INIT,
        ZEND_ASSIGN_OBJ, ZEND_OP_DATA, ZEND_ASSIGN_OBJ, ZEND_OP_DATA,
        ZEND_IS_IDENTICAL, ZEND_JMPZ, ZEND_QM_ASSIGN, ZEND_JMP, ZEND_QM_ASSIGN,
        ZEND_ASSIGN_OBJ, ZEND_OP_DATA, ZEND_INIT_STATIC_METHOD_CALL,
        ZEND_SEND_VAR_EX, ZEND_SEND_VAR_EX, ZEND_DO_FCALL, ZEND_RETURN
    };
    zend_class_entry *base = reference_layout.reference;
    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\dependencyinjection\\typedreference"));
    if (!reference_layout.plain_writer || !record_layout(ce, base, ZEND_STRL("/TypedReference.php"), 5, 5)
        || !reference_constructor(ce, typed_ops, sizeof(typed_ops)) || !bind_reference(ce)
        || !alias_field(ce, ZEND_STRL("type"), MAY_BE_STRING, &reference_layout.type)
        || !alias_field(ce, ZEND_STRL("name"), MAY_BE_STRING | MAY_BE_NULL, &reference_layout.name)
        || !alias_field(ce, ZEND_STRL("attributes"), MAY_BE_ARRAY, &reference_layout.attributes)) {
        return false;
    }
    for (int i = 0; i < 5; ++i) {
        const zend_property_info *prop = ce->properties_info_table[i];
        if (!prop || prop->hooks || (prop->flags & ZEND_ACC_READONLY)
            || Z_TYPE(ce->default_properties_table[i]) != IS_UNDEF) {
            return false;
        }
    }
    reference_layout.typed_writer = true;
    return true;
}

/* The rank carries the constructor choice from Rust. No object exists until
 * both the input and every class needed by this batch have been checked. */
void symfony_zend_tagged_references(zval *out, const zval *input, const symfony_tag_rank *order)
{
    const HashTable *rows = Z_ARRVAL_P(input);
    if (!rows->nNumUsed) {
        ZVAL_EMPTY_ARRAY(out);
        return;
    }
    array_init_size(out, rows->nNumUsed);
    HashTable *refs = Z_ARRVAL_P(out);
    for (uint32_t i = 0; i < rows->nNumUsed; ++i) {
        zval *row = Z_ARRVAL(rows->arPacked[order[i].source])->arPacked;
        zval *key = &row[2];
        zend_class_entry *ce = order[i].reference != TAG_PLAIN ? reference_layout.typed : reference_layout.reference;
        zend_object *ref = zend_objects_new(ce);
        object_properties_init(ref, ce);
        ZVAL_COPY(record_property(ref, reference_layout.id), &row[3]);
        ZVAL_LONG(record_property(ref, reference_layout.behavior), 1);
        if (order[i].reference != TAG_PLAIN) {
            ZVAL_COPY(record_property(ref, reference_layout.type), &row[4]);
            ZVAL_EMPTY_ARRAY(record_property(ref, reference_layout.attributes));
            zval *name = record_property(ref, reference_layout.name);
            if (order[i].reference != TAG_NAMED) {
                ZVAL_NULL(name);
            } else if (Z_TYPE_P(key) == IS_LONG) {
                ZVAL_STR(name, zend_long_to_str(Z_LVAL_P(key)));
            } else {
                ZVAL_COPY(name, key);
            }
        }

        /* Indexed iterators keep the position of the first occurrence,
         * but the last reference wins. PHP converts canonical numeric keys. */
        zval entry;
        ZVAL_OBJ(&entry, ref);
        if (Z_TYPE_P(key) == IS_NULL) {
            zend_hash_next_index_insert_new(refs, &entry);
        } else if (Z_TYPE_P(key) == IS_LONG) {
            zend_hash_index_update(refs, Z_LVAL_P(key), &entry);
        } else {
            zend_symtable_update(refs, Z_STR_P(key), &entry);
        }
    }
}

void symfony_zend_tagged_rows(zval *out, const zval *input, const symfony_tag_rank *order)
{
    if (!order) {
        /* Preserve the original type flags, including immutable OPcache arrays. */
        ZVAL_COPY(out, input);
        return;
    }
    const HashTable *rows = Z_ARRVAL_P(input);
    array_init_size(out, rows->nNumUsed);
    zend_hash_real_init_mixed(Z_ARRVAL_P(out));
    for (uint32_t i = 0; i < rows->nNumUsed; ++i) {
        uint32_t index = order[i].source;
        zval copy;
        ZVAL_COPY(&copy, &rows->arPacked[index]);
        zend_hash_index_add_new(Z_ARRVAL_P(out), index, &copy);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(tagged_order_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, rows, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void tagged_order(zval *out, zval *rows)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(rows) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_tagged_order(out, rows);
    }
}
SINGLE_READER(symfony_rust_tagged_order, tagged_order);
static zend_always_inline void tagged_references(zval *out, zval *rows)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(rows) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        /* A missing class needs a PHP autoload. Decline before sorting,
         * as the row-only fallback will perform the sort in that case. */
        if (EXPECTED(reference_layout.plain_writer) || !zend_hash_num_elements(Z_ARRVAL_P(rows)) || bind_plain_writer()) {
            symfony_tagged_references(out, rows);
        }
    }
}
SINGLE_READER(symfony_rust_tagged_references, tagged_references);
static zend_always_inline void tagged_class_map(zval *out, zval *rows)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(rows) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_tagged_class_map(out, rows);
    }
}
SINGLE_READER(symfony_rust_tagged_class_map, tagged_class_map);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(tagged_entry_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, attributes, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, id, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, needsDefault, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void tagged_entry(zval *out, zval *attributes, zval *id, zval *needs_default)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(attributes) == IS_ARRAY && (Z_TYPE_P(id) == IS_STRING || Z_TYPE_P(id) == IS_LONG)
        && (Z_TYPE_P(needs_default) == IS_TRUE || Z_TYPE_P(needs_default) == IS_FALSE)
        && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_tagged_entry(out, Z_ARRVAL_P(attributes), id, Z_TYPE_P(needs_default) == IS_TRUE);
    }
}
BAG_READER_3(symfony_rust_tagged_entry, tagged_entry);

static zend_always_inline const HashTable *definition_tags(const zval *value)
{
    zend_object *object = reference_definition(value);
    if (UNEXPECTED(!object)) {
        return NULL;
    }
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    return Z_TYPE_P(tags) == IS_ARRAY ? Z_ARRVAL_P(tags) : NULL;
}

const HashTable *symfony_zend_service_tags(const zval *value)
{
    return definition_tags(value);
}

/* Listing tags on a plain definition needs only one private field. Do
 * not bind the constructor, factory or decoration fields on a cold scan. */
static ZEND_COLD bool bind_tag_owner(zend_class_entry *ce)
{
    if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Definition")
        || !alias_field(ce, ZEND_STRL("tags"), MAY_BE_ARRAY, &alias_layout.tag_offset)) {
        return false;
    }
    alias_layout.tag_owner = ce;
    return true;
}

/* Return to Rust only for nonempty tag tables or an unsupported definition.
 * Every search reads fresh properties, including changes from PHP callbacks. */
const HashTable *symfony_zend_next_service_tags(const HashTable *definitions, size_t *slot)
{
    for (size_t i = *slot; i < definitions->nNumUsed; ++i) {
        const zval *value = service_slot_at(definitions, i);
        if (UNEXPECTED(Z_TYPE_P(value) == IS_UNDEF)) {
            continue;
        }
        const HashTable *tags;
        if (EXPECTED(Z_TYPE_P(value) == IS_OBJECT && !zend_object_is_lazy(Z_OBJ_P(value))
            && (Z_OBJCE_P(value) == alias_layout.tag_owner || (!alias_layout.tag_owner && bind_tag_owner(Z_OBJCE_P(value)))))) {
            const zval *field = OBJ_PROP(Z_OBJ_P(value), alias_layout.tag_offset);
            tags = Z_TYPE_P(field) == IS_ARRAY ? Z_ARRVAL_P(field) : NULL;
        } else {
            tags = definition_tags(value);
        }
        if (UNEXPECTED(!tags) || zend_hash_num_elements(tags)) {
            *slot = i;
            return tags;
        }
    }
    *slot = definitions->nNumUsed;
    return NULL;
}

/* Read both tag slots while the definition is hot. Stop at custom or
 * lazy definitions so PHP can still run their callbacks in order. */
const zval *symfony_zend_next_service_match(const HashTable *definitions, const zval *name, size_t *slot, bool *excluded)
{
    for (size_t i = *slot; i < definitions->nNumUsed; ++i) {
        const zval *value = service_slot_at(definitions, i);
        if (UNEXPECTED(Z_TYPE_P(value) == IS_UNDEF)) {
            continue;
        }
        const HashTable *tags = definition_tags(value);
        if (UNEXPECTED(!tags)) {
            *slot = i;
            return NULL;
        }
        if (!zend_hash_num_elements(tags)) {
            continue;
        }
        const zval *attributes = symfony_zend_service_entry(tags, name);
        if (!attributes) {
            continue;
        }
        ZVAL_DEREF(attributes);
        if (Z_TYPE_P(attributes) == IS_NULL) {
            continue;
        }
        const zval *marker = zend_hash_str_find(tags, ZEND_STRL("container.excluded"));
        if (marker) {
            ZVAL_DEREF(marker);
        }
        *excluded = marker && Z_TYPE_P(marker) != IS_NULL;
        *slot = i;

        return attributes;
    }
    *slot = definitions->nNumUsed;
    return NULL;
}

const zval *symfony_zend_resource_class(const zval *value)
{
    /* The preceding tag lookup checked the definition and its layout. */
    if (UNEXPECTED(!reference_layout.factory_bound && !bind_factory_fields())) {
        return NULL;
    }
    const zval *name = OBJ_PROP(Z_OBJ_P(value), reference_layout.class_name);
    return Z_TYPE_P(name) == IS_STRING ? name : NULL;
}

void symfony_zend_tag_match(zval *out, const zend_string *key, zend_ulong index, const zval *attributes)
{
    if (Z_TYPE_P(out) == IS_NULL) {
        array_init(out);
    }
    zval copy;
    ZVAL_COPY(&copy, attributes);
    if (key) {
        zend_hash_add_new(Z_ARRVAL_P(out), (zend_string *) key, &copy);
    } else {
        zend_hash_index_add_new(Z_ARRVAL_P(out), index, &copy);
    }
}

extern bool symfony_tagged_services(zval *out, const HashTable *definitions, const zval *name, bool reject_abstract, bool resources);
extern bool symfony_resource_contains_builtin(void);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(tagged_services_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, throwOnAbstract, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static ZEND_COLD bool resource_lookup_ready(void)
{
    if (!symfony_resource_contains_builtin()) {
        return false;
    }
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (frame && frame->func && frame->func->common.scope == alias_layout.builder
        && frame->func->common.function_name && zend_string_equals_literal(frame->func->common.function_name, "findTaggedResourceIds")) {
        /* The first literal class must bind the unqualified str_contains()
           in ParameterBag::resolveValue before a late namespace override. */
        reference_layout.resource_bound = true;
        return false;
    }
    return true;
}

static zend_always_inline void tagged_lookup(zval *out, zval *builder, zval *name, zval *reject, bool resources)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(name) != IS_STRING
        || (Z_TYPE_P(reject) != IS_TRUE && Z_TYPE_P(reject) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *owner = Z_OBJ_P(builder);
    if (UNEXPECTED(zend_object_is_lazy(owner) || (owner->ce != alias_layout.builder && !bind_builder_aliases(owner->ce)))) {
        return;
    }
    const zval *definitions = OBJ_PROP(owner, alias_layout.definitions);
    if (UNEXPECTED(Z_TYPE_P(definitions) != IS_ARRAY)) {
        return;
    }
    bool complete = symfony_tagged_services(out, Z_ARRVAL_P(definitions), name, Z_TYPE_P(reject) == IS_TRUE, resources);
    if (complete && Z_TYPE_P(out) == IS_NULL) {
        ZVAL_EMPTY_ARRAY(out);
    } else if (!complete || (resources && (!builder_parameter_bag(owner)
        || (UNEXPECTED(!reference_layout.resource_bound) && !resource_lookup_ready())))) {
        zval_ptr_dtor(out);
        ZVAL_NULL(out);
    }
}

static zend_always_inline void tagged_services(zval *out, zval *builder, zval *name, zval *reject)
{
    tagged_lookup(out, builder, name, reject, false);
}
BAG_READER_3(symfony_rust_tagged_services, tagged_services);

static zend_always_inline void tagged_resources(zval *out, zval *builder, zval *name, zval *reject)
{
    tagged_lookup(out, builder, name, reject, true);
}
BAG_READER_3(symfony_rust_tagged_resources, tagged_resources);

extern bool symfony_locator_values(const zval *values);
extern void symfony_locator_keys(zval *out, const HashTable *values);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(locator_leaf_args, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void locator_leaf(zval *out, zval *value)
{
    if (Z_TYPE_P(value) == IS_ARRAY) {
        ZVAL_BOOL(out, !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex
            && symfony_locator_values(value));
        return;
    }
    ZVAL_FALSE(out);
    read_definition_tree(out, value, SCAN_LOCATOR);
}
SINGLE_READER(symfony_rust_locator_leaf, locator_leaf);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(locator_keys_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void locator_keys(zval *out, zval *values)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(values) == IS_ARRAY && !ZEND_OBSERVER_ENABLED && !zend_execute_internal && zend_execute_ex == execute_ex) {
        symfony_locator_keys(out, Z_ARRVAL_P(values));
    }
}
SINGLE_READER(symfony_rust_locator_keys, locator_keys);

extern void symfony_runtime_locators(zval *out, const HashTable *source, bool expression);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(runtime_locators_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void runtime_locators(zval *out, zval *values)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(values) != IS_ARRAY || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    symfony_runtime_locators(out, Z_ARRVAL_P(values), false);
}
SINGLE_READER(symfony_rust_runtime_locators, runtime_locators);

extern const HashTable *symfony_expression_arguments(const HashTable *arguments);
extern bool symfony_argument_bag(const zend_object *bag);

/* An immutable bag inherits both value transforms but does not implement
 * environment lookups. Do not put it in the environment bag slot. */
static ZEND_COLD bool bind_argument_bag(zend_object *bag)
{
    if (!symfony_argument_bag(bag) || (!build_bag.base && !bind_build_bag(bag->ce->parent ? bag->ce->parent : bag->ce))) {
        return false;
    }
    build_bag.argument_bag = bag->ce;
    return true;
}

static zend_always_inline bool argument_bag(zend_object *bag)
{
    return !zend_object_is_lazy(bag) && (bag->ce == build_bag.argument_bag || bag->ce == build_bag.base
        || bag->ce == build_bag.child || bind_argument_bag(bag));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(expression_arguments_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, arguments, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void expression_arguments(zval *out, zval *bag, zval *arguments)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(bag) != IS_OBJECT || Z_TYPE_P(arguments) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex || !argument_bag(Z_OBJ_P(bag)))) {
        return;
    }
    /* A disabled or replaced parameter helper must keep its usual PHP call. */
    if (UNEXPECTED(!build_bag.expression_unescape)) {
        const zend_function *fn = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("symfony_rust_parameter_unescape"));
        if (!fn || fn->type != ZEND_INTERNAL_FUNCTION) {
            return;
        }
        build_bag.expression_unescape = true;
    }
    const HashTable *source = symfony_expression_arguments(Z_ARRVAL_P(arguments));
    if (source) {
        symfony_runtime_locators(out, source, true);
    }
}
BAG_READER_2(symfony_rust_expression_arguments, expression_arguments);

static zend_always_inline void positional_definition(zval *out, zval *value)
{
    ZVAL_FALSE(out);
    read_definition_tree(out, value, SCAN_POSITIONAL);
}
SINGLE_READER(symfony_rust_positional_definition, positional_definition);

static zend_always_inline void binding_leaf(zval *out, zval *value)
{
    ZVAL_FALSE(out);
    read_definition_tree(out, value, SCAN_BINDINGS);
}
SINGLE_READER(symfony_rust_binding_leaf, binding_leaf);

static zend_always_inline void factory_class(zval *out, zval *value)
{
    ZVAL_NULL(out);
    read_definition_tree(out, value, SCAN_FACTORY);
}
SINGLE_READER(symfony_rust_factory_class, factory_class);


extern bool symfony_skip_reference_validation(bool root, bool synthetic, bool abstract_service);
extern bool symfony_checked_references(const HashTable *definitions, const zval *value);

int symfony_zend_reference_abstract(const zval *value)
{
    zend_object *object = reference_definition(value);
    if (!object) {
        return -1;
    }
    int type = Z_TYPE_P(OBJ_PROP(object, reference_layout.abstract_flag));
    return type == IS_TRUE ? 1 : type == IS_FALSE ? 0 : -1;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(checked_references_args, 0, 3, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, root, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void checked_references(zval *out, zval *builder, zval *value, zval *root)
{
    ZVAL_FALSE(out);
    if (Z_TYPE_P(builder) != IS_OBJECT || (Z_TYPE_P(root) != IS_TRUE && Z_TYPE_P(root) != IS_FALSE)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    /* The outer loop assigns currentId and checks the exclusion tag in PHP. */
    if (Z_TYPE_P(root) == IS_TRUE && Z_TYPE_P(value) == IS_ARRAY) {
        return;
    }
    zend_object *owner = Z_OBJ_P(builder);
    if (zend_object_is_lazy(owner)
        || (owner->ce != alias_layout.builder && !bind_builder_aliases(owner->ce))) {
        return;
    }
    const zval *map = OBJ_PROP(owner, alias_layout.definitions);
    if (Z_TYPE_P(map) != IS_ARRAY) {
        return;
    }
    zend_object *definition = reference_definition(value);
    if (!definition) {
        ZVAL_BOOL(out, symfony_checked_references(Z_ARRVAL_P(map), value));
        return;
    }
    int synthetic = Z_TYPE_P(OBJ_PROP(definition, reference_layout.synthetic));
    int abstract_flag = Z_TYPE_P(OBJ_PROP(definition, reference_layout.abstract_flag));
    if ((synthetic != IS_FALSE && synthetic != IS_TRUE) || (abstract_flag != IS_FALSE && abstract_flag != IS_TRUE)) {
        return;
    }
    if (symfony_skip_reference_validation(Z_TYPE_P(root) == IS_TRUE, synthetic == IS_TRUE, abstract_flag == IS_TRUE)) {
        ZVAL_TRUE(out);
        return;
    }
    /* Method calls are rebuilt by the setter. A changed factory or configurator
       may also be normalized by AbstractRecursivePass. Preserve those effects. */
    const zval *changes = OBJ_PROP(definition, reference_layout.changes);
    if (Z_TYPE_P(changes) != IS_ARRAY
        || !pristine_reference_array(OBJ_PROP(definition, reference_layout.calls))
        || zend_hash_str_exists(Z_ARRVAL_P(changes), ZEND_STRL("factory"))
        || zend_hash_str_exists(Z_ARRVAL_P(changes), ZEND_STRL("configurator"))) {
        return;
    }
    const zval *arguments = OBJ_PROP(definition, reference_layout.arguments);
    const zval *properties = OBJ_PROP(definition, reference_layout.properties);
    if (Z_TYPE_P(arguments) == IS_ARRAY && Z_TYPE_P(properties) == IS_ARRAY
        && (!zend_hash_num_elements(Z_ARRVAL_P(arguments)) || symfony_checked_references(Z_ARRVAL_P(map), arguments))
        && (!zend_hash_num_elements(Z_ARRVAL_P(properties)) || symfony_checked_references(Z_ARRVAL_P(map), properties))) {
        ZVAL_TRUE(out);
    }
}
BAG_READER_3(symfony_rust_checked_references, checked_references);

static zend_always_inline void reference_skip(zval *result, zval *definition)
{
    ZVAL_NULL(result);
    if (UNEXPECTED(ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    int available = symfony_zend_reference_available(definition);
    if (UNEXPECTED(available < 0)) {
        return;
    }
    zend_object *object = Z_OBJ_P(definition);
    int synthetic = Z_TYPE_P(OBJ_PROP(object, reference_layout.synthetic));
    int abstract_flag = Z_TYPE_P(OBJ_PROP(object, reference_layout.abstract_flag));
    if ((synthetic != IS_FALSE && synthetic != IS_TRUE) || (abstract_flag != IS_FALSE && abstract_flag != IS_TRUE)) {
        return;
    }
    bool pristine = reference_layout.bound
        && pristine_reference_array(OBJ_PROP(object, reference_layout.arguments))
        && pristine_reference_array(OBJ_PROP(object, reference_layout.properties))
        && pristine_reference_array(OBJ_PROP(object, reference_layout.calls));
    ZVAL_BOOL(result, symfony_reference_skip(synthetic == IS_TRUE, abstract_flag == IS_TRUE, !available, pristine));
}
SINGLE_READER(symfony_rust_reference_skip, reference_skip);

int symfony_zend_nullable_inner(const zval *value, const zval *id)
{
    zend_object *object = reference_definition(value);
    if (!object) {
        return -1;
    }
    const zval *inner = OBJ_PROP(object, reference_layout.inner);
    if (Z_TYPE_P(inner) == IS_NULL) {
        return 0;
    }
    if (Z_TYPE_P(inner) != IS_STRING) {
        return -1;
    }
    if (!zend_string_equals(Z_STR_P(inner), Z_STR_P(id))) {
        return 0;
    }
    const zval *mode = OBJ_PROP(object, reference_layout.decoration);
    if (Z_TYPE_P(mode) == IS_NULL) {
        return 0;
    }
    return Z_TYPE_P(mode) == IS_LONG ? Z_LVAL_P(mode) == 2 : -1;
}

const zval *symfony_zend_reference_entries(const HashTable *source, const Bucket **mixed)
{
    if (HT_IS_PACKED(source)) {
        return source->arPacked;
    }
    *mixed = source->arData;
    return NULL;
}

void symfony_zend_reference_write(zval *result, const HashTable *source, const zend_string *key, zend_ulong index, const zval *value)
{
    if (Z_TYPE_P(result) == IS_NULL) {
        ZVAL_ARR(result, zend_array_dup((HashTable *) source));
    }
    HashTable *out = Z_ARRVAL_P(result);
    if (!value) {
        if (key) {
            zend_hash_del(out, (zend_string *) key);
        } else {
            zend_hash_index_del(out, index);
        }
        return;
    }
    zval copy;
    ZVAL_COPY(&copy, value);
    if (key) {
        zend_hash_update(out, (zend_string *) key, &copy);
    } else {
        zend_hash_index_update(out, index, &copy);
    }
}

void symfony_zend_reference_list(zval *result, const HashTable *source)
{
    const HashTable *array = Z_TYPE_P(result) == IS_ARRAY ? Z_ARRVAL_P(result) : source;
    if (!zend_hash_num_elements(array)) {
        zval_ptr_dtor(result);
        ZVAL_EMPTY_ARRAY(result);
    } else if (!HT_IS_PACKED(array) || !HT_IS_WITHOUT_HOLES(array)
        || array->nNextFreeElement != (zend_long) zend_hash_num_elements(array)) {
        HashTable *list = zend_array_to_list(array);
        zval_ptr_dtor(result);
        ZVAL_ARR(result, list);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(invalid_references_args, 0, 5, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, current, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, root, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, depth, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_invalid_references)
{
    zval *builder, *current, *values, *root, *depth;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_ZVAL(builder)
        Z_PARAM_ZVAL(current)
        Z_PARAM_ZVAL(values)
        Z_PARAM_ZVAL(root)
        Z_PARAM_ZVAL(depth)
    ZEND_PARSE_PARAMETERS_END();
    if (UNEXPECTED(Z_TYPE_P(builder) != IS_OBJECT || Z_TYPE_P(current) != IS_STRING || Z_TYPE_P(values) != IS_ARRAY
        || Z_TYPE_P(root) != IS_LONG || (zend_ulong) Z_LVAL_P(root) > 2
        || Z_TYPE_P(depth) != IS_LONG || (zend_ulong) Z_LVAL_P(depth) >= 48
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        RETURN_NULL();
    }
    if (reference_layout.bound && !zend_hash_num_elements(Z_ARRVAL_P(values))) {
        RETURN_EMPTY_ARRAY();
    }
    zend_object *object = Z_OBJ_P(builder);
    if (UNEXPECTED(zend_object_is_lazy(object)
        || (object->ce != alias_layout.builder && !bind_builder_aliases(object->ce)))) {
        RETURN_NULL();
    }
    const zval *defs = OBJ_PROP(object, alias_layout.definitions);
    const zval *aliases = OBJ_PROP(object, alias_layout.aliases);
    if (Z_TYPE_P(defs) != IS_ARRAY || Z_TYPE_P(aliases) != IS_ARRAY) {
        RETURN_NULL();
    }
    ZVAL_NULL(return_value);
    bool list = false;
    if (!symfony_invalid_references(return_value, Z_ARRVAL_P(defs), Z_ARRVAL_P(aliases), current, Z_ARRVAL_P(values),
        (uint8_t) Z_LVAL_P(root), (uint8_t) Z_LVAL_P(depth), &list)) {
        return;
    }
    if (UNEXPECTED(list && !reference_layout.bound)) {
        zend_execute_data *frame = execute_data->prev_execute_data;
        if (frame && frame->func && frame->func->common.scope
            && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\Compiler\\ResolveInvalidReferencesPass")
            && zend_string_equals_literal(frame->func->common.function_name, "processValue")) {
            /* Let the original PHP site bind its namespaced array_values. */
            reference_layout.bound = symfony_invalid_lists_builtin();
            zval_ptr_dtor(return_value);
            RETURN_NULL();
        }
    }
    if (Z_TYPE_P(return_value) == IS_NULL) {
        ZVAL_COPY(return_value, values);
    }
}

extern void symfony_definition_calls(zval *result, const zval *input);
extern bool symfony_definition_first(const zend_string *name, const zend_string *method);
extern int symfony_definition_scan(zval *result, const HashTable *calls, const zval *slots, const zend_string *method, bool remove);

void symfony_zend_remove_call(zval *result, const HashTable *calls, size_t index)
{
    if (Z_TYPE_P(result) == IS_FALSE) {
        ZVAL_ARR(result, zend_array_dup((HashTable *) calls));
    }
    zend_hash_index_del(Z_ARRVAL_P(result), index);
}

static zend_always_inline void definition_calls(zval *result, zval *definition, zval *input, zval *current)
{
    ZVAL_NULL(result);
    if (Z_TYPE_P(definition) != IS_OBJECT || Z_TYPE_P(input) != IS_ARRAY
        || Z_TYPE_P(current) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(current))
        || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex) {
        return;
    }
    zend_class_entry *ce = Z_OBJCE_P(definition);
    if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\DependencyInjection\\Definition")) {
        const zend_function *adder = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("addmethodcall"));
        if (!adder || !adder->common.scope || !zend_string_equals_literal(adder->common.scope->name, "Symfony\\Component\\DependencyInjection\\Definition")) {
            return;
        }
    }
    symfony_definition_calls(result, input);
}

static zend_always_inline void definition_scan(zval *result, zval *input, zval *method, bool remove)
{
    ZVAL_NULL(result);
    if (Z_TYPE_P(input) != IS_ARRAY || Z_TYPE_P(method) != IS_STRING) {
        return;
    }
    HashTable *calls = Z_ARRVAL_P(input);
    ZVAL_FALSE(result);
    if (!zend_hash_num_elements(calls)) {
        return;
    }
    if (!HT_IS_PACKED(calls)) {
        ZVAL_NULL(result);
        return;
    }
    /* The common first hit needs no iterator. Check the actual tuple
     * layout before borrowing the method, even on a restored definition. */
    if (!remove || calls->nNumUsed == 1) {
        const zval *row = calls->arPacked;
        if (Z_TYPE_P(row) == IS_ARRAY && HT_IS_PACKED(Z_ARRVAL_P(row)) && Z_ARRVAL_P(row)->nNumUsed) {
            const zval *name = Z_ARRVAL_P(row)->arPacked;
            if (Z_TYPE_P(name) == IS_STRING) {
                if (symfony_definition_first(Z_STR_P(name), Z_STR_P(method))) {
                    if (remove) {
                        symfony_zend_remove_call(result, calls, 0);
                    } else {
                        ZVAL_TRUE(result);
                    }
                    return;
                }
                if (calls->nNumUsed == 1) {
                    return;
                }
            }
        }
    }
    int found = symfony_definition_scan(result, calls, calls->arPacked, Z_STR_P(method), remove);
    if (UNEXPECTED(found < 0)) {
        zval_ptr_dtor(result);
        ZVAL_NULL(result);
    } else if (!remove) {
        ZVAL_BOOL(result, found);
    }
}

static zend_always_inline void definition_has(zval *result, zval *input, zval *method)
{
    definition_scan(result, input, method, false);
}

static zend_always_inline void definition_without(zval *result, zval *input, zval *method)
{
    definition_scan(result, input, method, true);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(definition_calls_args, 0, 3, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, definition, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, calls, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, current, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(definition_has_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, calls, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, method, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(definition_without_args, 0, 2, MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, calls, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, method, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_definition_calls, definition_calls);
BAG_READER_2(symfony_rust_definition_has, definition_has);
BAG_READER_2(symfony_rust_definition_without, definition_without);

extern bool symfony_parameter_replace_supported(void);
extern size_t symfony_parameter_percent(zval *result, const zend_string *input, bool escape);

unsigned char *symfony_zend_output_buffer(zval *output, size_t capacity)
{
    if (UNEXPECTED(capacity > ZSTR_MAX_LEN || capacity > ZEND_LONG_MAX)) {
        return NULL;
    }
    ZVAL_STR(output, zend_string_alloc(capacity, 0));
    return (unsigned char *) Z_STRVAL_P(output);
}

static zend_always_inline bool parameter_string(zval *result, const zval *value, bool escape)
{
    if (!escape && Z_STRLEN_P(value) == 2 && zend_string_equals_literal(Z_STR_P(value), "%%")) {
        ZVAL_CHAR(result, '%');
        return true;
    }
    size_t length = symfony_parameter_percent(result, Z_STR_P(value), escape);
    if (!length) {
        ZVAL_COPY(result, value);
    } else if (UNEXPECTED(length == SIZE_MAX)) {
        return false;
    } else {
        Z_STRLEN_P(result) = length;
        Z_STRVAL_P(result)[length] = '\0';
    }
    return true;
}

extern void symfony_dumper_text(zval *out, const zend_string *input, bool exported);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(dumper_text_args, 0, 0, MAY_BE_BOOL | MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, value, IS_MIXED, 0, "null")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, exported, IS_MIXED, 0, "false")
ZEND_END_ARG_INFO()

static zend_always_inline void dumper_text(zval *out, const zval *value, const zval *flag)
{
    ZVAL_NULL(out);
    if (!symfony_zend_pcre_defaults() || !symfony_zend_ascii_pcre() || zend_execute_ex != execute_ex
        || (flag && Z_TYPE_P(flag) != IS_TRUE && Z_TYPE_P(flag) != IS_FALSE)) {
        return;
    }
    const zend_execute_data *frame = dumper_frame();
    if (!frame || !frame->func || (frame->func->common.fn_flags & ZEND_ACC_FAKE_CLOSURE)) {
        return;
    }
    bool exported = flag && Z_TYPE_P(flag) == IS_TRUE;
    if (!value || (!exported && Z_TYPE_P(value) == IS_NULL)) {
        symfony_dumper_text(out, NULL, false);
        return;
    }
    if (Z_TYPE_P(value) != IS_STRING || Z_STRLEN_P(value) > 65536) {
        return;
    }
    symfony_dumper_text(out, Z_STR_P(value), exported);
    /* Without placeholders a literal export can reuse the original bytes
     * or pass through the same Rust percent writer as the parameter bag. */
    if (exported && Z_TYPE_P(out) == IS_FALSE) {
        ZVAL_COPY(out, value);
    } else if (exported && Z_TYPE_P(out) == IS_TRUE && !parameter_string(out, value, false)) {
        ZVAL_NULL(out);
    }
}

static PHP_FUNCTION(symfony_rust_dumper_text)
{
    zval *value = NULL, *flag = NULL;
    ZEND_PARSE_PARAMETERS_START(0, 2)
        Z_PARAM_OPTIONAL
        Z_PARAM_ZVAL(value)
        Z_PARAM_ZVAL(flag)
    ZEND_PARSE_PARAMETERS_END();
    dumper_text(return_value, value, flag);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_dumper_text, 1) { dumper_text(return_value, arg1, NULL); }
static ZEND_FRAMELESS_FUNCTION(symfony_rust_dumper_text, 2) { dumper_text(return_value, arg1, arg2); }
static const zend_frameless_function_info dumper_text_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_dumper_text, 1), 1},
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_dumper_text, 2), 2},
    {0}
};

/* Rebuild rather than duplicating the table. foreach assigns by value,
 * starts a new internal cursor and drops the old next-index history. */
static bool parameter_quote_array(zval *result, HashTable *values, bool escape, unsigned depth)
{
    if (UNEXPECTED(depth == 0)) {
        return false;
    }
    if (!zend_hash_num_elements(values)) {
        ZVAL_EMPTY_ARRAY(result);
        return true;
    }
    array_init_size(result, zend_hash_num_elements(values));
    zend_string *key;
    zend_ulong index;
    zval *value;
    ZEND_HASH_FOREACH_KEY_VAL(values, index, key, value) {
        ZVAL_DEREF(value);
        zval item;
        if (Z_TYPE_P(value) == IS_STRING) {
            if (UNEXPECTED(!parameter_string(&item, value, escape))) {
                goto scoped;
            }
        } else if (Z_TYPE_P(value) == IS_ARRAY) {
            if (UNEXPECTED(!parameter_quote_array(&item, Z_ARRVAL_P(value), escape, depth - 1))) {
                goto scoped;
            }
        } else if (UNEXPECTED(Z_TYPE_P(value) == IS_INDIRECT)) {
            goto scoped;
        } else {
            ZVAL_COPY(&item, value);
        }
        if (key) {
            zend_symtable_update(Z_ARRVAL_P(result), key, &item);
        } else {
            zend_hash_index_update(Z_ARRVAL_P(result), index, &item);
        }
    } ZEND_HASH_FOREACH_END();
    return true;
scoped:
    zval_ptr_dtor(result);
    ZVAL_NULL(result);
    return false;
}

static zend_always_inline zend_execute_data *parameter_quote_frame(bool escape)
{
    zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    if (!frame || !frame->func || !frame->func->common.scope || !frame->func->common.function_name
        || Z_TYPE(frame->This) != IS_OBJECT
        || !zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\ParameterBag")) {
        return NULL;
    }
    zend_string *name = frame->func->common.function_name;
    if (escape ? !zend_string_equals_literal(name, "escapeValue") : !zend_string_equals_literal(name, "unescapeValue")) {
        return NULL;
    }
    return frame;
}

static zend_always_inline void parameter_quote(zval *result, zval *value, bool escape)
{
    const uint8_t site = escape ? 1 : 2;
    ZVAL_NULL(result);
    if (UNEXPECTED(!(parameter_replace_ready & site))) {
        /* Let each method bind its own namespaced str_replace call first. */
        if (Z_TYPE_P(value) == IS_STRING && parameter_quote_frame(escape)
            && symfony_parameter_replace_supported()) {
            parameter_replace_ready |= site;
        }
        return;
    }
    if (Z_TYPE_P(value) == IS_STRING) {
        parameter_string(result, value, escape);
    } else if (Z_TYPE_P(value) == IS_ARRAY) {
        zend_execute_data *frame = parameter_quote_frame(escape);
        if (!frame || ZEND_OBSERVER_ENABLED || zend_execute_ex != execute_ex) {
            return;
        }
        /* A child calling parent::escapeValue() can override every recursive call. */
        zend_class_entry *ce = Z_OBJCE(frame->This);
        if (ce != frame->func->common.scope) {
            const zend_function *method = escape
                ? zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("escapevalue"))
                : zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("unescapevalue"));
            if (!method || method->common.scope != frame->func->common.scope) {
                return;
            }
        }
        parameter_quote_array(result, Z_ARRVAL_P(value), escape, 48);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_quote_args, 0, 1, MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void parameter_escape(zval *result, zval *value)
{
    parameter_quote(result, value, true);
}

static zend_always_inline void parameter_unescape(zval *result, zval *value)
{
    parameter_quote(result, value, false);
}

SINGLE_READER(symfony_rust_parameter_escape, parameter_escape);
SINGLE_READER(symfony_rust_parameter_unescape, parameter_unescape);

extern bool symfony_parameter_builtins(void);
extern void symfony_parameter_tokens(zval *result, const zend_string *input);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_tokens_args, 0, 1, MAY_BE_STRING | MAY_BE_ARRAY | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, value, IS_STRING, 0)
ZEND_END_ARG_INFO()

static zend_always_inline bool parameter_caller(const zend_execute_data *frame)
{
    return frame && frame->func && frame->func->common.scope && frame->func->common.function_name
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\ParameterBag\\ParameterBag")
        && zend_string_equals_literal(frame->func->common.function_name, "resolveString");
}

static zend_always_inline void parameter_tokens(zval *result, zval *input)
{
    ZVAL_NULL(result);
    if (UNEXPECTED(Z_TYPE_P(input) != IS_STRING || Z_STRLEN_P(input) > 65536
        || zend_execute_ex != execute_ex || !regular_pcre_settings() || !symfony_zend_ascii_pcre())) {
        return;
    }
    symfony_parameter_tokens(result, Z_STR_P(input));
    if (UNEXPECTED(parameter_patterns_ready != 2)) {
        /* PHP binds the two namespace calls independently. An exact name
         * only reaches preg_match. Let the first use of each site bind it. */
        uint8_t required = Z_TYPE_P(result) == IS_STRING ? 1 : 2;
        if (parameter_patterns_ready < required) {
            zend_execute_data *frame = EG(current_execute_data);
            if (frame && frame->func->type == ZEND_INTERNAL_FUNCTION) {
                frame = frame->prev_execute_data;
            }
            if (parameter_caller(frame) && symfony_parameter_builtins()) {
                parameter_patterns_ready = required;
            }
            zval_ptr_dtor(result);
            ZVAL_NULL(result);
            return;
        }
    }
#ifdef SYMFONY_HAS_PCRE_CACHE
    /* The successful anchored match clears the previous PCRE error even
     * when there is no replacement. Do this before invoking any getter. */
    if (Z_TYPE_P(result) != IS_NULL) {
        PCRE_G(error_code) = PHP_PCRE_NO_ERROR;
    }
#endif
}

SINGLE_READER(symfony_rust_parameter_tokens, parameter_tokens);

/* The recursive scanner has already checked the definition and its
 * initialized fields. These additional setters run in the parameter pass. */
bool symfony_zend_parameter_header(const zval *value, const zval **name)
{
    zend_object *object = reference_definition(value);
    if (!object || object->ce != reference_layout.definition || !reference_layout.factory_bound) {
        return false;
    }
    const zval *changes = OBJ_PROP(object, reference_layout.changes);
    const zval *tags = OBJ_PROP(object, reference_layout.tags);
    const zval *bindings = OBJ_PROP(object, reference_layout.bindings);
    if (Z_TYPE_P(changes) != IS_ARRAY || Z_TYPE_P(tags) != IS_ARRAY || Z_TYPE_P(bindings) != IS_ARRAY
        || zend_hash_num_elements(Z_ARRVAL_P(bindings)) || zend_hash_str_exists(Z_ARRVAL_P(tags), ZEND_STRL("proxy"))
        || zend_hash_str_exists(Z_ARRVAL_P(changes), ZEND_STRL("file"))) {
        return false;
    }
    const zval *changed = zend_hash_str_find(Z_ARRVAL_P(changes), ZEND_STRL("class"));
    if (!changed) {
        *name = NULL;
        return true;
    }
    const zval *field = OBJ_PROP(object, reference_layout.class_name);
    *name = field;
    return Z_TYPE_P(changed) == IS_TRUE && (Z_TYPE_P(field) == IS_NULL || Z_TYPE_P(field) == IS_STRING);
}

static ZEND_COLD bool bind_resolution_fields(void)
{
    static const char *const names[] = {"deprecatedParameters", "nonEmptyParameters"};
    uint32_t *offsets[] = {&build_bag.deprecated, &build_bag.non_empty};
    zend_class_entry *ce = build_bag.base;
    for (uint32_t i = 0; i < 2; ++i) {
        const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, names[i], strlen(names[i]));
        if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PROTECTED)
            || (info->flags & ZEND_ACC_STATIC) || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
            || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY) {
            return false;
        }
        *offsets[i] = info->offset;
    }
    build_bag.resolution_bound = true;
    return true;
}

/* Each method binds its own namespace lookups. Let Zend make that choice:
 * declaring a local function later must not change an already bound call. */
static ZEND_COLD bool runtime_builtin_bound(const zend_class_entry *ce, const char *method_name, size_t method_length,
    const char *local, size_t local_length, const char *global, size_t global_length)
{
    const zend_function *method = zend_hash_str_find_ptr(&ce->function_table, method_name, method_length);
    if (!method || method->type != ZEND_USER_FUNCTION || method->common.scope != ce) {
        return false;
    }
    const zend_op_array *op = &method->op_array;
    void **cache = RUN_TIME_CACHE(op);
    if (!cache || op->cache_size < (int) sizeof(void *)) {
        return false;
    }
    for (uint32_t i = 0; i < op->last; ++i) {
        const zend_op *call = &op->opcodes[i];
        if (call->opcode != ZEND_JMP_FRAMELESS && call->opcode != ZEND_INIT_NS_FCALL_BY_NAME) {
            continue;
        }
        bool frameless = call->opcode == ZEND_JMP_FRAMELESS;
        const zval *name = frameless ? RT_CONSTANT(call, call->op1) : RT_CONSTANT(call, call->op2);
        if (Z_TYPE_P(name) != IS_STRING || Z_STRLEN_P(name) != local_length
            || zend_binary_strcasecmp(Z_STRVAL_P(name), local_length, local, local_length) != 0) {
            continue;
        }
        uint32_t offset = frameless ? call->extended_value : call->result.num;
        if (offset % sizeof(void *) || offset > op->cache_size - sizeof(void *)) {
            return false;
        }
        void *bound = cache[offset / sizeof(void *)];
        if (frameless) {
            return (uintptr_t) bound == ZEND_JMP_FL_HIT;
        }
        const zend_function *fn = zend_hash_str_find_ptr(EG(function_table), global, global_length);
        return fn && fn->type == ZEND_INTERNAL_FUNCTION && bound == fn;
    }
    return false;
}

static ZEND_COLD bool runtime_env_bound(const zend_class_entry *ce)
{
    build_bag.runtime_env = runtime_builtin_bound(ce, ZEND_STRL("get"),
        ZEND_STRL("symfony\\component\\dependencyinjection\\parameterbag\\str_starts_with"), ZEND_STRL("str_starts_with"));
    return build_bag.runtime_env;
}

extern bool symfony_constructor_builtins(void);
extern void symfony_constructor_keys(zval *out, const HashTable *source);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(constructor_keys_args, 0, 2, MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, arguments, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static ZEND_COLD bool constructor_keys_bound(const zend_class_entry *ce)
{
    /* The enclosing calls bind once, but OPcache can give each new
     * static closure a fresh lookup for preg_replace. Recheck declarations. */
    if (!runtime_builtin_bound(ce, ZEND_STRL("createservice"),
            ZEND_STRL("symfony\\component\\dependencyinjection\\array_combine"), ZEND_STRL("array_combine"))
        || !symfony_constructor_builtins()) {
        return false;
    }
    build_bag.constructor_functions = EG(function_table)->nNumUsed;
    return true;
}

static zend_always_inline void constructor_keys(zval *out, zval *container, zval *arguments)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT || Z_TYPE_P(arguments) != IS_ARRAY
        || zend_execute_ex != execute_ex || !symfony_zend_pcre_defaults())) {
        return;
    }
    zend_object *builder = Z_OBJ_P(container);
    if (UNEXPECTED(zend_object_is_lazy(builder)
        || (builder->ce != alias_layout.builder && !bind_builder_aliases(builder->ce))
        || (build_bag.constructor_functions != EG(function_table)->nNumUsed && !constructor_keys_bound(builder->ce)))) {
        return;
    }
    symfony_constructor_keys(out, Z_ARRVAL_P(arguments));
}
BAG_READER_2(symfony_rust_constructor_keys, constructor_keys);

extern void symfony_runtime_withers(zval *out, const HashTable *calls);
extern uint8_t symfony_runtime_setter(const HashTable *call);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(runtime_withers_args, 0, 1, MAY_BE_ARRAY | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, calls, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void runtime_withers(zval *out, zval *calls)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(calls) == IS_ARRAY) {
        symfony_runtime_withers(out, Z_ARRVAL_P(calls));
    }
}
SINGLE_READER(symfony_rust_runtime_withers, runtime_withers);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(runtime_setter_args, 0, 2, MAY_BE_BOOL | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, call, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static ZEND_COLD bool runtime_conditions_bound(const zend_class_entry *ce)
{
    build_bag.setter_conditions = runtime_builtin_bound(ce, ZEND_STRL("getserviceconditionals"),
        ZEND_STRL("symfony\\component\\dependencyinjection\\array_values"), ZEND_STRL("array_values"))
        && runtime_builtin_bound(ce, ZEND_STRL("getinitializedconditionals"),
            ZEND_STRL("symfony\\component\\dependencyinjection\\array_values"), ZEND_STRL("array_values"));
    return build_bag.setter_conditions;
}

static zend_always_inline void runtime_setter(zval *out, zval *container, zval *call)
{
    ZVAL_NULL(out);
    if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT || Z_TYPE_P(call) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    zend_object *builder = Z_OBJ_P(container);
    if (UNEXPECTED(zend_object_is_lazy(builder)
        || (builder->ce != alias_layout.builder && !bind_builder_aliases(builder->ce))
        || (!build_bag.setter_conditions && !runtime_conditions_bound(builder->ce))
        || !builder_parameter_bag(builder))) {
        return;
    }
    uint8_t kind = symfony_runtime_setter(Z_ARRVAL_P(call));
    if (kind == 2 && !build_bag.setter_text) {
        /* The unescape helper binds str_replace separately. */
        build_bag.setter_text = (parameter_replace_ready & 2) && runtime_builtin_bound(build_bag.base,
            ZEND_STRL("resolvevalue"), ZEND_STRL("symfony\\component\\dependencyinjection\\parameterbag\\str_contains"),
            ZEND_STRL("str_contains"));
    }
    if (kind) {
        ZVAL_BOOL(out, kind == 1 || (kind == 2 && build_bag.setter_text));
    }
}
BAG_READER_2(symfony_rust_runtime_setter, runtime_setter);

const zval *symfony_zend_runtime_parameter(const zend_object *owner, const zval *value)
{
    zend_object *object = Z_OBJ_P(value);
    if (UNEXPECTED(zend_object_is_lazy(object))) {
        return NULL;
    }
    if (UNEXPECTED(object->ce != build_bag.parameter)) {
        const zend_function *exists = zend_hash_str_find_ptr(EG(function_table), ZEND_STRL("array_key_exists"));
        if (!exists || exists->type != ZEND_INTERNAL_FUNCTION
            || !zend_string_equals_literal(object->ce->name, "Symfony\\Component\\DependencyInjection\\Parameter")
            || !alias_field(object->ce, ZEND_STRL("id"), MAY_BE_STRING, &build_bag.parameter_id)) {
            return NULL;
        }
        build_bag.parameter = object->ce;
    }
    const zval *id = OBJ_PROP(object, build_bag.parameter_id);
    if (Z_TYPE_P(id) != IS_STRING || zend_string_starts_with_literal(Z_STR_P(id), "env(")) {
        return NULL;
    }
    zend_object *bag = builder_parameter_bag(owner);
    if (!bag || (!build_bag.resolution_bound && !bind_resolution_fields())
        || (bag->ce != build_bag.base && !build_bag.runtime_env && !runtime_env_bound(bag->ce))) {
        return NULL;
    }
    const zval *parameters = OBJ_PROP(bag, build_bag.parameters);
    const zval *deprecated = OBJ_PROP(bag, build_bag.deprecated);
    const zval *required = OBJ_PROP(bag, build_bag.non_empty);
    if (Z_TYPE_P(parameters) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY || Z_TYPE_P(required) != IS_ARRAY
        || (zend_hash_num_elements(Z_ARRVAL_P(deprecated)) && symfony_zend_service_entry(Z_ARRVAL_P(deprecated), id))
        || (zend_hash_num_elements(Z_ARRVAL_P(required)) && symfony_zend_service_entry(Z_ARRVAL_P(required), id))) {
        return NULL;
    }
    return symfony_zend_service_entry(Z_ARRVAL_P(parameters), id);
}

/* Auto aliases may bypass resolveValue only once the corresponding
 * namespace calls have actually run in the original pass. */
extern bool symfony_auto_alias_builtin(bool environment);

static ZEND_COLD bool auto_alias_caller(void)
{
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    return frame && frame->func && frame->func->common.scope && frame->func->common.function_name
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\Compiler\\AutoAliasServicePass")
        && zend_string_equals_literal(frame->func->common.function_name, "process");
}

static const HashTable *plain_parameter_values(const zend_object *bag, bool *literal_only)
{
    if (UNEXPECTED(!build_bag.resolved)) {
        const zend_property_info *field = zend_hash_str_find_ptr(&bag->ce->properties_info, ZEND_STRL("resolved"));
        if (!field || field->ce != build_bag.base || field->hooks || !(field->flags & ZEND_ACC_PROTECTED)
            || (field->flags & ZEND_ACC_STATIC) || field->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
            || ZEND_TYPE_PURE_MASK(field->type) != MAY_BE_BOOL) {
            return NULL;
        }
        build_bag.resolved = field->offset;
    }
    const zval *parameters = OBJ_PROP(bag, build_bag.parameters);
    const zval *deprecated = OBJ_PROP(bag, build_bag.deprecated);
    const zval *required = OBJ_PROP(bag, build_bag.non_empty);
    int resolved = Z_TYPE_P(OBJ_PROP(bag, build_bag.resolved));
    if (Z_TYPE_P(parameters) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY
        || Z_TYPE_P(required) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(deprecated))
        || zend_hash_num_elements(Z_ARRVAL_P(required)) || (resolved != IS_TRUE && resolved != IS_FALSE)) {
        return NULL;
    }
    *literal_only = resolved == IS_TRUE || parameter_patterns_ready < 2;
    return Z_ARRVAL_P(parameters);
}

const HashTable *symfony_zend_auto_alias_parameters(const zend_object *bag, bool whole, bool *literal_only)
{
    if (parameter_patterns_ready < (whole ? 1 : 2) || !symfony_zend_pcre_defaults() || !symfony_zend_ascii_pcre()
        || (!build_bag.resolution_bound && !bind_resolution_fields())) {
        return NULL;
    }
    if (bag->ce != build_bag.base && !build_bag.alias_env) {
        if (auto_alias_caller() && symfony_auto_alias_builtin(true)) {
            build_bag.alias_env = true;
        }
        return NULL;
    }
    return plain_parameter_values(bag, literal_only);
}

bool symfony_zend_receiver_text(void)
{
    if (UNEXPECTED(!build_bag.receiver_text)) {
        build_bag.receiver_text = runtime_builtin_bound(build_bag.base, ZEND_STRL("resolvevalue"),
            ZEND_STRL("symfony\\component\\dependencyinjection\\parameterbag\\str_contains"), ZEND_STRL("str_contains"));
    }
    return build_bag.receiver_text;
}

extern uint8_t symfony_runtime_arguments(const HashTable *arguments);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(runtime_arguments_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, arguments, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void runtime_arguments(zval *out, zval *parameters, zval *arguments)
{
    ZVAL_FALSE(out);
    if (UNEXPECTED(Z_TYPE_P(parameters) != IS_OBJECT || Z_TYPE_P(arguments) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        return;
    }
    if (UNEXPECTED(!argument_bag(Z_OBJ_P(parameters)))) {
        return;
    }
    uint8_t kind = symfony_runtime_arguments(Z_ARRVAL_P(arguments));
    /* Named keys use str_contains. Text values also need str_replace. */
    bool text_ready = kind == 4 || (kind == 2 && (parameter_replace_ready & 2));
    ZVAL_BOOL(out, kind == 1 || (text_ready && symfony_zend_receiver_text()));
}
BAG_READER_2(symfony_rust_runtime_arguments, runtime_arguments);

const HashTable *symfony_zend_receiver_parameters(const zend_object *bag)
{
    if (!parameter_patterns_ready || !symfony_zend_pcre_defaults() || !symfony_zend_ascii_pcre()
        || (!build_bag.resolution_bound && !bind_resolution_fields())
        || (bag->ce != build_bag.base && !build_bag.runtime_env && !runtime_env_bound(bag->ce))) {
        return NULL;
    }
    bool literal_only;
    const HashTable *parameters = plain_parameter_values(bag, &literal_only);
    /* Resolved bags escape the parameter through a different call site. */
    return parameters && Z_TYPE_P(OBJ_PROP(bag, build_bag.resolved)) == IS_FALSE ? parameters : NULL;
}

bool symfony_zend_receiver_definition(const zval *value)
{
    return reference_definition(value) != NULL;
}

const zval *symfony_zend_receiver_alias(const zend_object *builder, const zval *id, bool *declared)
{
    if (container_slots.loading == ZEND_VIRTUAL_PROPERTY_OFFSET || zend_string_equals_literal(Z_STR_P(id), "service_container")) {
        return NULL;
    }
    /* doGet tries the parent container before following a builder alias. */
    const uint32_t offsets[] = {container_slots.aliases, container_slots.factories, container_slots.methods,
        container_slots.files, container_slots.loading};
    for (size_t i = 0; i < sizeof(offsets) / sizeof(*offsets); ++i) {
        const zval *map = OBJ_PROP(builder, offsets[i]);
        if (Z_TYPE_P(map) != IS_ARRAY || (zend_hash_num_elements(Z_ARRVAL_P(map))
            && symfony_zend_service_entry(Z_ARRVAL_P(map), id))) {
            return NULL;
        }
    }
    const zval *definitions = OBJ_PROP(builder, alias_layout.definitions);
    if (Z_TYPE_P(definitions) != IS_ARRAY) {
        return NULL;
    }
    const zval *definition = symfony_zend_service_entry(Z_ARRVAL_P(definitions), id);
    if (definition) {
        *declared = Z_TYPE_P(definition) == IS_OBJECT
            && (Z_OBJCE_P(definition) == alias_layout.definition || definition_result(Z_OBJCE_P(definition)));
        return NULL;
    }
    const zval *aliases = OBJ_PROP(builder, alias_layout.aliases);
    if (Z_TYPE_P(aliases) != IS_ARRAY || !zend_hash_num_elements(Z_ARRVAL_P(aliases))) {
        return NULL;
    }
    const zval *value = symfony_zend_service_entry(Z_ARRVAL_P(aliases), id);
    return value ? symfony_zend_alias_id(value, true) : NULL;
}

extern const zval *symfony_runtime_receivers(const zend_object *builder, const zend_object *bag, const zval *value,
    const HashTable *local, const HashTable *privates, const HashTable *shared, bool *construct, bool *declared);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(runtime_receivers_args, 0, 4, MAY_BE_ARRAY | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, callable, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, inlineServices, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_runtime_receivers)
{
    zval *container, *parameters, *callable, *local;
    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_ZVAL(container)
        Z_PARAM_ZVAL(parameters)
        Z_PARAM_ZVAL(callable)
        Z_PARAM_ZVAL(local)
    ZEND_PARSE_PARAMETERS_END();
    if (UNEXPECTED(Z_TYPE_P(container) != IS_OBJECT || Z_TYPE_P(parameters) != IS_OBJECT
        || Z_TYPE_P(callable) != IS_ARRAY || Z_TYPE_P(local) != IS_ARRAY
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex)) {
        RETURN_NULL();
    }
    const HashTable *pair = Z_ARRVAL_P(callable);
    /* Assigning the configurator target can write through a PHP reference. */
    if (UNEXPECTED(!HT_IS_PACKED(pair) || pair->nNumUsed != 2 || pair->nNumOfElements != 2
        || Z_ISREF(pair->arPacked[0]) || Z_TYPE(pair->arPacked[1]) != IS_STRING)) {
        RETURN_NULL();
    }
    zend_object *builder = Z_OBJ_P(container);
    zend_object *bag = Z_OBJ_P(parameters);
    if (UNEXPECTED(zend_object_is_lazy(builder) || zend_object_is_lazy(bag)
        || (builder->ce != alias_layout.builder && !bind_builder_aliases(builder->ce))
        || (bag->ce != build_bag.base && bag->ce != build_bag.child && !bind_build_bag(bag->ce))
        || (builder->ce != container_slots.owner && !container_layout(builder->ce))
        || container_slots.privates == ZEND_VIRTUAL_PROPERTY_OFFSET)) {
        RETURN_NULL();
    }
    const zval *privates = OBJ_PROP(builder, container_slots.privates);
    const zval *shared = OBJ_PROP(builder, container_slots.services);
    if (UNEXPECTED(Z_TYPE_P(privates) != IS_ARRAY || Z_TYPE_P(shared) != IS_ARRAY)) {
        RETURN_NULL();
    }
    bool construct = false, declared = false;
    const zval *target = symfony_runtime_receivers(builder, bag, pair->arPacked, Z_ARRVAL_P(local),
        Z_ARRVAL_P(privates), Z_ARRVAL_P(shared), &construct, &declared);
    if (!target) {
        if (construct) {
            RETURN_TRUE;
        }
        RETURN_NULL();
    }
    if (declared) {
        RETURN_COPY(target);
    }
    if (target == pair->arPacked) {
        RETURN_COPY(callable);
    }
    array_init_size(return_value, 2);
    zend_hash_real_init_packed(Z_ARRVAL_P(return_value));
    ZEND_HASH_FILL_PACKED(Z_ARRVAL_P(return_value)) {
        zval copy;
        ZVAL_COPY(&copy, target);
        ZEND_HASH_FILL_SET(&copy);
        ZEND_HASH_FILL_NEXT();
        Z_TRY_ADDREF(pair->arPacked[1]);
        ZEND_HASH_FILL_SET(pair->arPacked + 1);
        ZEND_HASH_FILL_NEXT();
    } ZEND_HASH_FILL_END();
}

extern void symfony_auto_alias(zval *out, const HashTable *definitions, const HashTable *aliases,
    const zend_object *bag, const zval *format);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(auto_alias_args, 0, 2, MAY_BE_STRING | MAY_BE_FALSE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, builder, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, format, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void auto_alias(zval *out, zval *builder, zval *format)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(format) != IS_STRING || !Z_STRLEN_P(format) || Z_STRLEN_P(format) > 65536
        || ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const HashTable *definitions = inline_builder_definitions(builder);
    if (!definitions) {
        return;
    }
    zend_object *owner = Z_OBJ_P(builder);
    const zval *aliases = OBJ_PROP(owner, alias_layout.aliases);
    zend_object *bag = builder_parameter_bag(owner);
    if (!bag || Z_TYPE_P(aliases) != IS_ARRAY) {
        return;
    }
    if (UNEXPECTED(!build_bag.alias_contains)) {
        if (auto_alias_caller() && symfony_auto_alias_builtin(false)) {
            build_bag.alias_contains = true;
        }
        return;
    }
    symfony_auto_alias(out, definitions, Z_ARRVAL_P(aliases), bag, format);
}
BAG_READER_2(symfony_rust_auto_alias, auto_alias);

extern void symfony_parameter_roots(zval *out, const HashTable *definitions, size_t start, bool observed, bool resume);
extern bool symfony_parameter_values(zval *out, const HashTable *input, const HashTable *parameters);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(parameter_walk_args, 0, 3, MAY_BE_ARRAY | MAY_BE_LONG | MAY_BE_STRING | MAY_BE_TRUE | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, values, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, root, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static zend_always_inline void parameter_walk(zval *out, zval *input, zval *value, zval *root)
{
    ZVAL_NULL(out);
    if (Z_TYPE_P(input) != IS_ARRAY) {
        return;
    }
    zend_object *bag = Z_TYPE_P(value) == IS_OBJECT ? Z_OBJ_P(value) : NULL;
    bool observed = ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex
        || !bag || zend_object_is_lazy(bag)
        || (bag->ce != build_bag.base && bag->ce != build_bag.child && !bind_build_bag(bag->ce));
    if (Z_TYPE_P(root) == IS_TRUE || (Z_TYPE_P(root) == IS_LONG && Z_LVAL_P(root) >= 0)) {
        bool resume = Z_TYPE_P(root) == IS_LONG;
        symfony_parameter_roots(out, Z_ARRVAL_P(input), resume ? (size_t) Z_LVAL_P(root) : 0, observed, resume);
        return;
    }
    if (observed) {
        return;
    }
    /* Let the first regex call bind in PHP. A direct lookup must never
     * bypass a deprecation callback or a required non-empty parameter. */
    if (Z_TYPE_P(root) != IS_FALSE || !parameter_patterns_ready
        || !regular_pcre_settings() || !symfony_zend_ascii_pcre()
        || (!build_bag.resolution_bound && !bind_resolution_fields())) {
        return;
    }
    const zval *parameters = OBJ_PROP(bag, build_bag.parameters);
    const zval *deprecated = OBJ_PROP(bag, build_bag.deprecated);
    const zval *required = OBJ_PROP(bag, build_bag.non_empty);
    if (Z_TYPE_P(parameters) != IS_ARRAY || Z_TYPE_P(deprecated) != IS_ARRAY
        || Z_TYPE_P(required) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(deprecated))
        || zend_hash_num_elements(Z_ARRVAL_P(required))) {
        return;
    }
    if (symfony_parameter_values(out, Z_ARRVAL_P(input), Z_ARRVAL_P(parameters))) {
#ifdef SYMFONY_HAS_PCRE_CACHE
        PCRE_G(error_code) = PHP_PCRE_NO_ERROR;
#endif
    }
}
BAG_READER_3(symfony_rust_parameter_walk, parameter_walk);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(parameter_failed_args, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_parameter_failed)
{
    ZEND_PARSE_PARAMETERS_NONE();
    ZVAL_NULL(return_value);
#ifdef SYMFONY_HAS_PCRE_CACHE
    /* preg_replace_callback sets this code when the callback throws. */
    const zend_execute_data *frame = execute_data->prev_execute_data;
    if (parameter_caller(frame) || (frame && frame->func && frame->func->common.scope
        && frame->func->common.function_name && zend_string_equals_literal(frame->func->common.function_name, "dumpValue")
        && zend_string_equals_literal(frame->func->common.scope->name, "Symfony\\Component\\DependencyInjection\\Dumper\\PhpDumper"))) {
        PCRE_G(error_code) = PHP_PCRE_INTERNAL_ERROR;
    }
#endif
}

_Static_assert(ZEND_ACC_READONLY == (1 << 7), "The Rust service locator checks writable slots.");
extern void symfony_factory_begin(zval *result, zend_execute_data *frame);
extern void symfony_factory_types(zval *result, zend_execute_data *frame);

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_TYPE_MASK_EX(factory_begin_args, 0, 0, Closure, MAY_BE_ARRAY | MAY_BE_NULL)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_factory_begin)
{
    ZEND_PARSE_PARAMETERS_NONE();
    symfony_factory_begin(return_value, execute_data->prev_execute_data);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_factory_begin, 0)
{
    symfony_factory_begin(return_value, EG(current_execute_data));
}

static const zend_frameless_function_info factory_begin_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_factory_begin, 0), 0}, {0}
};

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(factory_types_args, 0, 0, IS_ARRAY, 1)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_factory_types)
{
    ZEND_PARSE_PARAMETERS_NONE();
    symfony_factory_types(return_value, execute_data->prev_execute_data);
}

extern void symfony_factory_message(zval *result, const zval *id, const zval *caller, const HashTable *factories);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(factory_message_args, 0, 3, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, id, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, caller, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, factories, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_factory_message)
{
    HashTable *factories;
    zval *id, *caller;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ZVAL(id)
        Z_PARAM_ZVAL(caller)
        Z_PARAM_ARRAY_HT(factories)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_NULL(return_value);
    symfony_factory_message(return_value, id, caller, factories);
}

extern void symfony_locator_service(zval *result, zend_execute_data *frame);
extern void symfony_locator_types(zval *result, const HashTable *map, zend_execute_data *frame);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(locator_service_args, 0, 0, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_locator_service)
{
    ZEND_PARSE_PARAMETERS_NONE();
    symfony_locator_service(return_value, execute_data->prev_execute_data);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_locator_service, 0)
{
    symfony_locator_service(return_value, EG(current_execute_data));
}

static const zend_frameless_function_info locator_service_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_locator_service, 0), 0}, {0}
};

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(locator_types_args, 0, 1, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, map, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_locator_types)
{
    HashTable *map;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ARRAY_HT(map)
    ZEND_PARSE_PARAMETERS_END();
    symfony_locator_types(return_value, map, execute_data->prev_execute_data);
}

static void register_container_availability(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("get", zim_ContainerAvailability_get, container_get_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets a service.\n     *\n     * @psalm-overload (string $id): object\n     *\n     * @throws ServiceCircularReferenceException When a circular reference is detected\n     * @throws ServiceNotFoundException          When the service is not defined\n     *\n     * @see Reference\n     */")
        ZEND_RAW_FENTRY("has", zim_ContainerAvailability_has, container_check_args, ZEND_ACC_PUBLIC, NULL, NULL)
        ZEND_RAW_FENTRY("initialized", zim_ContainerAvailability_initialized, container_check_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns true if the given service has actually been initialized.\n     */")
        ZEND_FE_END
    };
    register_native_trait(ZEND_STRL("Symfony\\Component\\DependencyInjection\\Internal\\ContainerAvailability"), entries);
}

extern bool symfony_replace_exception_status(int64_t code);

/* Only cache the class after verifying all three virtual calls. The
 * original status slot and its current value are checked on every read. */
static ZEND_COLD bool inherits_exception_predicates(zend_class_entry *ce)
{
    const zend_class_entry *owner = response_status_info->ce;
    const zend_function *client = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("isclienterror"));
    const zend_function *server = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("isservererror"));
    const zend_function *redirect = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("isredirect"));
    if (!client || !server || !redirect || client->common.scope != owner
        || server->common.scope != owner || redirect->common.scope != owner) {
        return false;
    }
    exception_status_class = ce;
    return true;
}

static zend_always_inline void exception_status(zval *result, zval *source)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(source);
    if (ZEND_OBSERVER_ENABLED || zend_execute_internal || zend_execute_ex != execute_ex) {
        return;
    }
    const zval *code = response_status(source);
    if (code && (Z_OBJCE_P(source) == response_status_info->ce
        || Z_OBJCE_P(source) == exception_status_class || inherits_exception_predicates(Z_OBJCE_P(source)))) {
        ZVAL_BOOL(result, symfony_replace_exception_status(Z_LVAL_P(code)));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(exception_status_args, 0, 1, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_exception_status, exception_status);

static zend_always_inline void response_test(zval *result, zval *source, zval *kind)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(kind);
    const zval *code = response_status(source);
    if (code && Z_TYPE_P(kind) == IS_STRING) {
        int value = symfony_response_test(Z_LVAL_P(code), Z_STR_P(kind));
        if (value >= 0) {
            ZVAL_BOOL(result, value);
        }
    }
}

/* Run nontrivial reads in Response scope. A subclass can shadow a private
 * helper, so resolve the original declaration on the ancestor itself. */
static ZEND_COLD void response_status_scoped(zval *result, zval *source, const char *method, size_t length, zval *location)
{
    ZVAL_DEREF(source);
    if (Z_TYPE_P(source) == IS_OBJECT) {
        zend_object *object = Z_OBJ_P(source);
        for (zend_class_entry *ce = object->ce; ce; ce = ce->parent) {
            if (!zend_string_equals_literal(ce->name, "Symfony\\Component\\HttpFoundation\\Response")) {
                continue;
            }
            zend_function *reader = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("matchesstatus"));
            if (!reader || reader->common.scope != ce || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
                || (reader->common.fn_flags & ZEND_ACC_STATIC)) {
                break;
            }
            zval params[2];
            ZVAL_STRINGL(&params[0], method, length);
            if (location) {
                ZVAL_COPY_VALUE(&params[1], location);
            }
            zend_call_known_instance_method(reader, object, result, location ? 2 : 1, params);
            zval_ptr_dtor(&params[0]);
            return;
        }
    }
    zend_throw_error(NULL, "ResponseStatus requires a Symfony response.");
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(status_args, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

#define RESPONSE_PREDICATES(X) \
    X(isInvalid, invalid, "Is response invalid?\n     *\n     * @see https://www.w3.org/Protocols/rfc2616/rfc2616-sec10.html") \
    X(isInformational, informational, "Is response informative?") \
    X(isSuccessful, successful, "Is response successful?") \
    X(isRedirection, redirection, "Is the response a redirect?") \
    X(isClientError, client_error, "Is there a client error?") \
    X(isServerError, server_error, "Was there a server side error?") \
    X(isOk, ok, "Is the response OK?") \
    X(isForbidden, forbidden, "Is the response forbidden?") \
    X(isNotFound, not_found, "Is the response a not found error?") \
    X(isEmpty, empty, "Is the response empty?")

#define STATUS_READER(method, name, doc) \
    extern bool symfony_status_##name(int64_t code); \
    static PHP_METHOD(ResponseStatus, method) { \
        const zval *code = response_status(ZEND_THIS); \
        if (EXPECTED(code != NULL)) { \
            RETURN_BOOL(symfony_status_##name(Z_LVAL_P(code))); \
        } \
        response_status_scoped(return_value, ZEND_THIS, ZEND_STRL(#method), NULL); \
    }

RESPONSE_PREDICATES(STATUS_READER)
#undef STATUS_READER

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(status_redirect_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, location, IS_MIXED, 0)
ZEND_END_ARG_INFO()

extern bool symfony_status_redirect(int64_t code);
extern const zval *symfony_status_location(const HashTable *headers, const zval *missing);

static zend_always_inline void response_redirected(zval *result, zval *source, zval *location)
{
    ZVAL_DEREF(location);
    const zval *code = response_status(source);
    if (EXPECTED(code != NULL)) {
        bool redirect = symfony_status_redirect(Z_LVAL_P(code));
        if (Z_TYPE_P(location) == IS_NULL || !redirect) {
            ZVAL_BOOL(result, redirect);
            return;
        }
        ZVAL_DEREF(source);
        zend_object *object = Z_OBJ_P(source);
        if (Z_TYPE_P(location) == IS_STRING && original_slot(object->ce, response_headers_info)
            && !ZEND_OBSERVER_ENABLED && zend_execute_ex == execute_ex) {
            bool response;
            const zval *headers = header_source(OBJ_PROP(object, response_headers_info->offset), false, &response);
            if (headers && response) {
                zval missing;
                ZVAL_NULL(&missing);
                const zval *target = symfony_status_location(Z_ARRVAL_P(headers), &missing);
                if (target) {
                    ZVAL_BOOL(result, zend_compare(location, (zval *) target) == 0);
                    return;
                }
            }
        }
    }
    response_status_scoped(result, source, ZEND_STRL("isRedirect"), location);
}

BAG_READER_2(symfony_rust_response_redirected, response_redirected);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_code_args, 0, 0, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_assign_args, 0, 1, IS_STATIC, 0)
    ZEND_ARG_TYPE_INFO(0, code, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, text, IS_STRING, 1, "NULL")
ZEND_END_ARG_INFO()

static ZEND_COLD void response_code_scoped(INTERNAL_FUNCTION_PARAMETERS, zval *args)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *method = args
        ? zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("writestatuscodescoped"))
        : zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readstatuscodescoped"));
    if (!method || method->common.scope != scope || !(method->common.fn_flags & ZEND_ACC_PRIVATE)
        || (method->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Response")) {
        zend_throw_error(NULL, "ResponseStatus requires a Symfony response.");
        return;
    }
    zend_call_known_instance_method(method, Z_OBJ_P(ZEND_THIS), return_value, args ? 2 : 0, args);
}

static PHP_METHOD(ResponseStatus, getStatusCode)
{
    const zval *code = response_status(ZEND_THIS);
    if (EXPECTED(code != NULL)) {
        RETURN_LONG(Z_LVAL_P(code));
    }
    response_code_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, NULL);
}

/* Cache only the class metadata for inherited setters. A child can keep
 * both properties yet override validation, or hook just one of the writes. */
static ZEND_COLD bool inherits_response_status(zend_class_entry *scope, zend_class_entry *child)
{
    zend_function *validator = zend_hash_str_find_ptr(&child->function_table, ZEND_STRL("isinvalid"));
    if (!validator || validator->type != ZEND_INTERNAL_FUNCTION || validator->common.scope != scope
        || validator->internal_function.handler != zim_ResponseStatus_isInvalid
        || !child->properties_info_table || !scope->properties_info_table
        || !original_slot(child, scope->properties_info_table[OBJ_PROP_TO_NUM(response_slots.status)])
        || !original_slot(child, scope->properties_info_table[OBJ_PROP_TO_NUM(response_slots.text)])) {
        return false;
    }
    response_slots.writer = child;
    return true;
}

static zend_always_inline bool can_write_response_status(zend_class_entry *scope, zend_object *object)
{
    if (UNEXPECTED(zend_object_is_lazy(object))) {
        return false;
    }
    if (UNEXPECTED(scope != response_slots.owner)
        && (!zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Response")
            || !response_layout(scope))) {
        return false;
    }
    return object->ce == scope || object->ce == response_slots.writer
        || inherits_response_status(scope, object->ce);
}

extern bool symfony_response_assignment(int64_t code, const zval *text, const HashTable *table, zval *result);

static PHP_METHOD(ResponseStatus, setStatusCode)
{
    if (UNEXPECTED(!ZEND_NUM_ARGS())) {
        zend_missing_arg_error(execute_data);
        return;
    }
    zval *code = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_ISREF_P(code))) {
        zend_unwrap_reference(code);
    }
    if (UNEXPECTED(Z_TYPE_P(code) != IS_LONG)
        && !symfony_zend_coerce_scalar(execute_data, code, MAY_BE_LONG, "int", 1)) {
        return;
    }
    zval *text = NULL;
    if (ZEND_NUM_ARGS() > 1) {
        text = ZEND_CALL_ARG(execute_data, 2);
        if (UNEXPECTED(Z_ISREF_P(text))) {
            zend_unwrap_reference(text);
        }
        if (Z_TYPE_P(text) == IS_NULL) {
            text = NULL;
        } else if (UNEXPECTED(Z_TYPE_P(text) != IS_STRING) && !http_coerce_string(execute_data, text, true, 2)) {
            return;
        }
    }

    /* References and unset slots require PHP assignment. */
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    if (EXPECTED(can_write_response_status(execute_data->func->common.scope, object))) {
        zval *number = OBJ_PROP(object, response_slots.status);
        zval *phrase = OBJ_PROP(object, response_slots.text);
        if (EXPECTED(Z_TYPE_P(number) == IS_LONG && Z_TYPE_P(phrase) == IS_STRING)) {
            const HashTable *table = NULL;
            if (!text) {
                const zval *members = CE_STATIC_MEMBERS(response_slots.owner);
                if (members) {
                    const zval *values = &members[response_slots.texts];
                    ZVAL_DEREF(values);
                    if (Z_TYPE_P(values) == IS_ARRAY) {
                        table = Z_ARRVAL_P(values);
                    }
                }
            }
            zval reason;
            if (symfony_response_assignment(Z_LVAL_P(code), text, table, &reason)) {
                ZVAL_LONG(number, Z_LVAL_P(code));
                zend_string_release(Z_STR_P(phrase));
                ZVAL_COPY_VALUE(phrase, &reason);
                RETURN_OBJ_COPY(object);
            }
        }
    }

    zval args[2];
    ZVAL_COPY_VALUE(&args[0], code);
    if (text) {
        ZVAL_COPY_VALUE(&args[1], text);
    } else {
        ZVAL_NULL(&args[1]);
    }
    response_code_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, args);
}

static void register_response_status(void)
{
    static const zend_function_entry entries[] = {
#define STATUS_ENTRY(method, name, doc) \
        ZEND_RAW_FENTRY(#method, zim_ResponseStatus_##method, status_args, ZEND_ACC_PUBLIC, NULL, \
            "/**\n     * " doc "\n     *\n     * @final\n     */")
        RESPONSE_PREDICATES(STATUS_ENTRY)
#undef STATUS_ENTRY
#undef RESPONSE_PREDICATES
        ZEND_RAW_FENTRY("setStatusCode", zim_ResponseStatus_setStatusCode, response_assign_args, ZEND_ACC_PUBLIC, NULL,
            "/**\n     * Sets the response status code.\n     *\n     * If the status text is null it will be automatically populated for the known\n     * status codes and left empty otherwise.\n     *\n     * @return $this\n     *\n     * @throws \\InvalidArgumentException When the HTTP status code is not valid\n     *\n     * @final\n     */")
        ZEND_RAW_FENTRY("getStatusCode", zim_ResponseStatus_getStatusCode, response_code_args, ZEND_ACC_PUBLIC, NULL,
            "/**\n     * Retrieves the status code for the current web response.\n     *\n     * @final\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\ResponseStatus"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

static zend_always_inline void response_reason(zval *result, zval *status, zval *text, zval *table)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(status);
    ZVAL_DEREF(text);
    ZVAL_DEREF(table);
    if (Z_TYPE_P(status) == IS_LONG && Z_TYPE_P(table) == IS_ARRAY) {
        const zval *reason = symfony_response_reason(Z_LVAL_P(status), text, Z_ARRVAL_P(table));
        if (reason) {
            ZVAL_COPY(result, (zval *) reason);
        }
    }
}

static void render_response(zval *result, zval *source)
{
    zend_object *object = http_response(source);
    if (!object) {
        return;
    }
    const zval *version = OBJ_PROP(object, response_slots.version);
    const zval *status = OBJ_PROP(object, response_slots.status);
    const zval *text = OBJ_PROP(object, response_slots.text);
    const zval *body = OBJ_PROP(object, response_slots.content);
    bool response;
    zval *bag = OBJ_PROP(object, response_slots.headers);
    ZVAL_DEREF(bag);
    const zval *headers = header_source(bag, false, &response);
    if (!headers || !response) {
        return;
    }
    const zval *cookies = OBJ_PROP(Z_OBJ_P(bag), response_cookie_offset);
    if (Z_TYPE_P(cookies) == IS_ARRAY && Z_TYPE_P(version) == IS_STRING && Z_TYPE_P(status) == IS_LONG
        && Z_TYPE_P(text) == IS_STRING && Z_TYPE_P(body) == IS_STRING) {
        symfony_response_render(Z_STR_P(version), Z_LVAL_P(status), Z_STR_P(text),
            Z_ARRVAL_P(headers), Z_ARRVAL_P(cookies), Z_STR_P(body), result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_test_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, kind, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_reason_args, 0, 3, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, code, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, text, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, table, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_response_test, response_test);
BAG_READER_3(symfony_rust_response_reason, response_reason);

extern bool symfony_response_header_builtins(void);
extern void symfony_initial_response(const HashTable *input, const HashTable *token, zval *result);
extern void symfony_response_case(const HashTable *headers, const HashTable *names, bool without, zval *result);
extern void symfony_response_max_age(const HashTable *headers, const HashTable *cache, zval *result);

static bool response_bag_layout(zend_class_entry *ce)
{
    const zend_property_info *info = zend_hash_str_find_ptr(&ce->properties_info, ZEND_STRL("tokenCacheControl"));
    if (!info || info->ce != ce || info->hooks || !(info->flags & ZEND_ACC_PRIVATE)
        || (info->flags & (ZEND_ACC_STATIC | ZEND_ACC_READONLY)) || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || !ce->parent || !zend_string_equals_literal(ce->parent->name, "Symfony\\Component\\HttpFoundation\\HeaderBag")
        || !negotiation_slot(ce->parent, ZEND_STRL("headers"), MAY_BE_ARRAY, &response_header_offset)
        || !negotiation_slot(ce->parent, ZEND_STRL("cacheControl"), MAY_BE_ARRAY, &response_slots.control)
        || !negotiation_slot(ce, ZEND_STRL("computedCacheControl"), MAY_BE_ARRAY, &response_slots.computed)
        || !negotiation_slot(ce, ZEND_STRL("headerNames"), MAY_BE_ARRAY, &response_slots.header_names)) {
        return false;
    }
    response_slots.tokens = info->offset;
    return true;
}

#define response_headers(bag, full) response_headers_for(bag, SF_READS, full)
static zend_always_inline const HashTable *response_headers_for(zval *bag, uint8_t use, bool full)
{
    bool response;
    const zval *headers = header_source_for(bag, use, full, &response);
    return headers && response && (response_slots.tokens || response_bag_layout(response_bag))
        ? Z_ARRVAL_P(headers) : NULL;
}

static zend_always_inline bool empty_response_slot(zend_object *bag, uint32_t offset)
{
    const zval *value = OBJ_PROP(bag, offset);
    return Z_TYPE_P(value) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(value)) == 0;
}

static zend_always_inline bool response_builtins(void)
{
    if (UNEXPECTED(response_slots.functions != EG(function_table)->nNumUsed)) {
        if (!symfony_response_header_builtins()) {
            return false;
        }
        response_slots.functions = EG(function_table)->nNumUsed;
    }
    return true;
}

extern bool symfony_cache_target(const zval *target);

static zend_always_inline void cache_target(zval *result, zval *target)
{
    ZVAL_DEREF(target);
    if (Z_TYPE_P(target) == IS_STRING && symfony_zend_pcre_defaults()
        && response_builtins() && symfony_cache_target(target)) {
        ZVAL_STR(result, zend_string_concat2(Z_STRVAL_P(target), Z_STRLEN_P(target), ZEND_STRL("-Cache-Control")));
    } else {
        ZVAL_NULL(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(cache_target_args, 0, 1, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, target, IS_MIXED, 0)
ZEND_END_ARG_INFO()

SINGLE_READER(symfony_rust_cache_target, cache_target);
#undef SINGLE_READER

static zend_always_inline void response_initial(zval *result, zval *bag, zval *input)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(bag);
    ZVAL_DEREF(input);
    if (Z_TYPE_P(input) != IS_ARRAY || !response_headers_for(bag, SF_WRITES, true) || !symfony_zend_pcre_defaults()) {
        return;
    }
    if (!response_builtins()) {
        return;
    }
    zend_object *object = Z_OBJ_P(bag);
    const zval *tokens = OBJ_PROP(object, response_slots.tokens);
    if (Z_TYPE_P(tokens) == IS_ARRAY && empty_response_slot(object, response_header_offset)
        && empty_response_slot(object, response_slots.header_names)
        && empty_response_slot(object, response_slots.control)
        && empty_response_slot(object, response_slots.computed)) {
        symfony_initial_response(Z_ARRVAL_P(input), Z_ARRVAL_P(tokens), result);
    }
}

static zend_always_inline void response_case(zval *result, zval *bag, zval *without)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(bag);
    ZVAL_DEREF(without);
    const HashTable *headers = response_headers(bag, true);
    if (headers && (Z_TYPE_P(without) == IS_FALSE || Z_TYPE_P(without) == IS_TRUE)) {
        const zval *names = OBJ_PROP(Z_OBJ_P(bag), response_slots.header_names);
        if (Z_TYPE_P(names) == IS_ARRAY) {
            symfony_response_case(headers, Z_ARRVAL_P(names), Z_TYPE_P(without) == IS_TRUE, result);
        }
    }
}

/* Borrow only plain array properties. The Rust planner rejects any reference,
 * object or conversion in slots that would be replaced. No input pointer
 * escapes the planner and Zend performs the actual copy-on-write updates. */
typedef struct {
    const HashTable *headers, *names, *control, *computed, *token;
} symfony_directive_state;

extern bool symfony_response_directives(const symfony_directive_state *state, bool direct,
    const zend_string *operation, const zval *value, zval (*fields)[5]);

static void publish_response_field(zval *headers, zval *names, const char *key,
    size_t length, const char *name, zval *value)
{
    zval list;
    array_init_size(&list, 1);
    zend_hash_next_index_insert_new(Z_ARRVAL(list), value);
    zend_hash_str_update(Z_ARRVAL_P(headers), key, length, &list);

    const zval *original = zend_hash_str_find(Z_ARRVAL_P(names), key, length);
    if (!original || Z_TYPE_P(original) != IS_STRING || !zend_string_equals_cstr(Z_STR_P(original), name, length)) {
        zval spelling;
        ZVAL_STRINGL(&spelling, name, length);
        SEPARATE_ARRAY(names);
        zend_hash_str_update(Z_ARRVAL_P(names), key, length, &spelling);
    }
}

/* Slots of one built-in response bag: headers, names, control, computed and
 * tokens, in the order of symfony_directive_state. */
static zend_always_inline bool directive_slots(zval *bag, zval *slots[5], symfony_directive_state *state)
{
    ZVAL_DEREF(bag);
    if (!symfony_zend_pcre_defaults() || !response_builtins() || !response_headers_for(bag, SF_WRITES, false)) {
        return false;
    }
    zend_object *object = Z_OBJ_P(bag);
    slots[0] = OBJ_PROP(object, response_header_offset);
    slots[1] = OBJ_PROP(object, response_slots.header_names);
    slots[2] = OBJ_PROP(object, response_slots.control);
    slots[3] = OBJ_PROP(object, response_slots.computed);
    slots[4] = OBJ_PROP(object, response_slots.tokens);
    for (size_t i = 0; i < 5; ++i) {
        if (Z_TYPE_P(slots[i]) != IS_ARRAY) {
            return false;
        }
    }
    *state = (symfony_directive_state) {
        Z_ARRVAL_P(slots[0]), Z_ARRVAL_P(slots[1]), Z_ARRVAL_P(slots[2]), Z_ARRVAL_P(slots[3]), Z_ARRVAL_P(slots[4])
    };
    return true;
}

/* Transfer owned outputs in the order defined by Directives::finish. */
static void publish_directives(zval *slots[5], zval (*fields)[5], const char *key, size_t length, const char *name)
{
    SEPARATE_ARRAY(slots[0]);
    if (Z_TYPE((*fields)[4]) == IS_STRING) {
        publish_response_field(slots[0], slots[1], key, length, name, &(*fields)[4]);
    }
    if (Z_TYPE((*fields)[3]) != IS_STRING) {
        return;
    }
    publish_response_field(slots[0], slots[1], ZEND_STRL("cache-control"), "Cache-Control", &(*fields)[3]);
    for (size_t i = 0; i < 3; ++i) {
        zval_ptr_dtor(slots[i + 2]);
        ZVAL_COPY_VALUE(slots[i + 2], &(*fields)[i]);
    }
}

static zend_always_inline void response_change(zval *result, zval *source, zval *kind, zval *value)
{
    ZVAL_FALSE(result);
    ZVAL_DEREF(source);
    ZVAL_DEREF(kind);
    ZVAL_DEREF(value);
    zend_object *response = http_response(source);
    zval *slots[5], fields[5];
    symfony_directive_state state;
    if (Z_TYPE_P(kind) == IS_STRING
        && directive_slots(response ? OBJ_PROP(response, response_slots.headers) : source, slots, &state)
        && symfony_response_directives(&state, !response, Z_STR_P(kind), value, &fields)) {
        publish_directives(slots, &fields, ZEND_STRL("etag"), "ETag");
        ZVAL_TRUE(result);
    }
}

extern bool symfony_response_write(const symfony_directive_state *state, const char *name,
    size_t length, const zval *value, zval (*fields)[5]);

/* Replace Cache-Control or a field that changes its computed value. */
static zend_always_inline void response_write(zval *result, zval *bag, zval *name, zval *value)
{
    ZVAL_FALSE(result);
    ZVAL_DEREF(name);
    ZVAL_DEREF(value);
    char key[16];
    if (Z_TYPE_P(name) != IS_STRING || Z_STRLEN_P(name) >= sizeof(key)) {
        return;
    }
    const size_t length = Z_STRLEN_P(name);
    zend_str_tolower_copy(key, Z_STRVAL_P(name), length);
    for (size_t i = 0; i < length; ++i) {
        key[i] = key[i] == '_' ? '-' : key[i];
    }
    zval *slots[5], fields[5];
    symfony_directive_state state;
    if (directive_slots(bag, slots, &state) && symfony_response_write(&state, key, length, value, &fields)) {
        publish_directives(slots, &fields, key, length, Z_STRVAL_P(name));
        ZVAL_TRUE(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_change_args, 0, 3, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, target, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, kind, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_3(symfony_rust_response_change, response_change);
BAG_READER_3(symfony_rust_response_write, response_write);

extern int symfony_header_drop(const char *name, size_t length, bool response);

/* Remove one plain row of a built-in bag. Rust selects the related maps.
 * ksort() leaves a reference in the directives, and PHP writes through it. */
static zend_always_inline void header_drop(zval *result, zval *bag, zval *name)
{
    ZVAL_FALSE(result);
    ZVAL_DEREF(bag);
    ZVAL_DEREF(name);
    char key[64];
    bool response;
    if (Z_TYPE_P(name) != IS_STRING || Z_STRLEN_P(name) >= sizeof(key)
        || !response_builtins() || !header_source_for(bag, SF_OWN, false, &response)) {
        return;
    }
    const size_t length = Z_STRLEN_P(name);
    zend_str_tolower_copy(key, Z_STRVAL_P(name), length);
    for (size_t i = 0; i < length; ++i) {
        key[i] = key[i] == '_' ? '-' : key[i];
    }
    const int kind = symfony_header_drop(key, length, response);
    if (!kind || (response && !response_headers_for(bag, SF_OWN, false))
        || (!response && !http_slots.cache_control && !negotiation_slot(header_bag,
            ZEND_STRL("cacheControl"), MAY_BE_ARRAY, &http_slots.cache_control))) {
        return;
    }
    zend_object *object = Z_OBJ_P(bag);
    zval *maps[4] = {OBJ_PROP(object, (response ? response_header_offset : header_offset)),
        response ? OBJ_PROP(object, response_slots.header_names) : NULL,
        OBJ_PROP(object, (response ? response_slots.control : http_slots.cache_control)),
        response ? OBJ_PROP(object, response_slots.computed) : NULL};
    for (size_t i = 0; i < 4; ++i) {
        if (maps[i] && Z_TYPE_P(maps[i] = Z_ISREF_P(maps[i]) ? Z_REFVAL_P(maps[i]) : maps[i]) != IS_ARRAY) {
            return;
        }
    }
    const zval *row = zend_hash_str_find(Z_ARRVAL_P(maps[0]), key, length), *value;
    const zval *spelling = maps[1] ? zend_hash_str_find(Z_ARRVAL_P(maps[1]), key, length) : NULL;
    if ((row && Z_TYPE_P(row) != IS_ARRAY) || (spelling && Z_TYPE_P(spelling) != IS_STRING)) {
        return;
    }
    if (row) {
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(row), value) {
            if (Z_TYPE_P(value) != IS_STRING && Z_TYPE_P(value) != IS_NULL) {
                return;
            }
        } ZEND_HASH_FOREACH_END();
        SEPARATE_ARRAY(maps[0]);
        zend_hash_str_del(Z_ARRVAL_P(maps[0]), key, length);
    }
    if (spelling) {
        SEPARATE_ARRAY(maps[1]);
        zend_hash_str_del(Z_ARRVAL_P(maps[1]), key, length);
    }
    for (size_t i = 2; kind == 2 && i < 4; ++i) {
        if (maps[i]) {
            zval_ptr_dtor(maps[i]);
            ZVAL_EMPTY_ARRAY(maps[i]);
        }
    }
    ZVAL_TRUE(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(header_drop_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_header_drop, header_drop);

extern int symfony_response_conditional(const zend_string *method,
    const HashTable *headers, const HashTable *request);

static zend_always_inline void response_conditional(zval *result, zval *source, zval *request)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(request);
    zend_object *object = http_response(source);
    if (!object || !http_request(request) || !response_builtins() || !symfony_zend_pcre_defaults()) {
        return;
    }
    zval *bag = OBJ_PROP(object, response_slots.headers);
    ZVAL_DEREF(bag);
    const HashTable *headers = response_headers(bag, false);
    bool response;
    const zval *fields = header_source(OBJ_PROP(Z_OBJ_P(request), http_slots.headers), false, &response);
    if (!headers || !fields || response) {
        return;
    }
    zval temporary;
    const zval *method = http_read(request, false, &temporary);
    if (method) {
        int matched = symfony_response_conditional(Z_STR_P(method), headers, Z_ARRVAL_P(fields));
        if (matched >= 0) {
            ZVAL_BOOL(result, matched);
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_conditional_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_response_conditional, response_conditional);

typedef struct {
    const char *name;
    size_t len;
} symfony_field_name;

/* Separate a cloned response only after all removed rows have been checked.
 * An object or reference in any row requires the original destruction order. */
bool symfony_zend_remove_response_fields(zval *source, const symfony_field_name *fields, size_t count)
{
    zend_object *response = http_response(source);
    if (!response || !response_builtins() || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        return false;
    }
    zval *bag = OBJ_PROP(response, response_slots.headers);
    ZVAL_DEREF(bag);
    if (!response_headers_for(bag, SF_WRITES, false)) {
        return false;
    }
    zval *headers = OBJ_PROP(Z_OBJ_P(bag), response_header_offset);
    zval *names = OBJ_PROP(Z_OBJ_P(bag), response_slots.header_names);
    if (Z_TYPE_P(headers) != IS_ARRAY || Z_TYPE_P(names) != IS_ARRAY || count > 7) {
        return false;
    }
    char keys[7][32];
    for (size_t i = 0; i < count; ++i) {
        const size_t n = fields[i].len;
        if (n >= sizeof(keys[i])) {
            return false;
        }
        zend_str_tolower_copy(keys[i], fields[i].name, n);
        const zval *spelling = zend_hash_str_find(Z_ARRVAL_P(names), keys[i], n);
        const zval *row = zend_hash_str_find(Z_ARRVAL_P(headers), keys[i], n);
        if ((spelling && Z_TYPE_P(spelling) != IS_STRING) || (row && Z_TYPE_P(row) != IS_ARRAY)) {
            return false;
        }
        if (row) {
            const zval *value;
            ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(row), value) {
                if (Z_TYPE_P(value) != IS_STRING && Z_TYPE_P(value) != IS_NULL) {
                    return false;
                }
            } ZEND_HASH_FOREACH_END();
        }
    }
    SEPARATE_ARRAY(names);
    SEPARATE_ARRAY(headers);
    for (size_t i = 0; i < count; ++i) {
        zend_hash_str_del(Z_ARRVAL_P(names), keys[i], fields[i].len);
        zend_hash_str_del(Z_ARRVAL_P(headers), keys[i], fields[i].len);
    }
    return true;
}

extern void symfony_http_date_value(const zend_string *line, zval *result);

static zend_always_inline void response_date_input(zval *result, zval *bag, zval *name)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(name);
    if (Z_TYPE_P(name) != IS_STRING || !symfony_zend_pcre_defaults() || !response_builtins()) {
        return;
    }
    bool response;
    const zval *headers = header_source(bag, false, &response);
    if (headers) {
        const zval *first = symfony_header_first(headers, name, result, response);
        if (first && Z_TYPE_P(first) == IS_STRING) {
            symfony_http_date_value(Z_STR_P(first), result);
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_date_input_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, name, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_response_date_input, response_date_input);

/* Reflection and parent:: can invoke HeaderBag's implementation on a
 * ResponseHeaderBag. Choose the field by method scope, then verify that
 * the receiver still inherits the same declaration. */
static ZEND_COLD const zend_property_info *directive_layout(zend_class_entry *scope)
{
    if (scope->type != ZEND_USER_CLASS) {
        return NULL;
    }
    bool computed = zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\ResponseHeaderBag");
    if (!computed && !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\HeaderBag")) {
        return NULL;
    }
    const zend_property_info *info = computed
        ? zend_hash_str_find_ptr(&scope->properties_info, ZEND_STRL("computedCacheControl"))
        : zend_hash_str_find_ptr(&scope->properties_info, ZEND_STRL("cacheControl"));
    if (!info || info->ce != scope || info->hooks || (info->flags & ZEND_ACC_STATIC)
        || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET || ZEND_TYPE_PURE_MASK(info->type) != MAY_BE_ARRAY) {
        return NULL;
    }
    if (computed) {
        computed_directives = info;
    } else {
        raw_directives = info;
    }
    return info;
}

static zend_always_inline const HashTable *directive_map(zend_object *bag, zend_class_entry *scope)
{
    if (UNEXPECTED(zend_object_is_lazy(bag) || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return NULL;
    }
    const zend_property_info *info = computed_directives;
    if (!info || info->ce != scope) {
        info = raw_directives;
        if (!info || info->ce != scope) {
            info = directive_layout(scope);
        }
    }
    if (!info || (bag->ce != scope && (!bag->ce->properties_info_table || !original_slot(bag->ce, info)))) {
        return NULL;
    }
    const zval *slot = OBJ_PROP(bag, info->offset);
    ZVAL_DEREF(slot);
    return Z_TYPE_P(slot) == IS_ARRAY ? Z_ARRVAL_P(slot) : NULL;
}

static ZEND_COLD void directive_scoped(INTERNAL_FUNCTION_PARAMETERS, zval *key, bool presence)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readdirectivescoped"));
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || (!zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\HeaderBag")
            && !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\ResponseHeaderBag"))) {
        zend_throw_error(NULL, "CacheControlMethods requires a Symfony header bag.");
        return;
    }
    zval flag;
    ZVAL_BOOL(&flag, presence);
    zend_call_known_instance_method_with_2_params(reader, Z_OBJ_P(ZEND_THIS), return_value, key, &flag);
}

static zend_always_inline void directive_method(INTERNAL_FUNCTION_PARAMETERS, bool presence)
{
    if (UNEXPECTED(!ZEND_NUM_ARGS())) {
        zend_missing_arg_error(execute_data);
        return;
    }
    zval *key = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_ISREF_P(key))) {
        zend_unwrap_reference(key);
    }
    if (UNEXPECTED(Z_TYPE_P(key) != IS_STRING) && !http_coerce_string(execute_data, key, false, 1)) {
        return;
    }
    const HashTable *map = directive_map(Z_OBJ_P(ZEND_THIS), execute_data->func->common.scope);
    if (UNEXPECTED(!map)) {
        directive_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, key, presence);
        if (presence || EG(exception)) {
            return;
        }
    } else {
        /* Zend can use the incoming string directly, including integer keys.
         * A present null still satisfies array_key_exists(). */
        zval *value = zend_symtable_find(map, Z_STR_P(key));
        if (presence) {
            RETURN_BOOL(value != NULL);
        }
        if (!value) {
            RETURN_NULL();
        }
        ZVAL_COPY_DEREF(return_value, value);
    }
    /* The weak PHP return conversion can invoke __toString() and replace
     * the table. Only the result copy is live across that call. */
    if (UNEXPECTED(Z_TYPE_P(return_value) > IS_TRUE && Z_TYPE_P(return_value) != IS_STRING)
        && !zend_verify_scalar_type_hint(MAY_BE_STRING | MAY_BE_BOOL, return_value, false, false)) {
        /* Zend chains a failing string conversion under the return type error. */
        zend_verify_return_error(execute_data->func, return_value);
    }
}

static PHP_METHOD(CacheControlMethods, hasCacheControlDirective)
{
    directive_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

static PHP_METHOD(CacheControlMethods, getCacheControlDirective)
{
    directive_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

/* Mirrors CacheFlag in response/policy.rs. */
enum { SF_CACHE_IMMUTABLE, SF_CACHE_MUST_REVALIDATE };
extern bool symfony_response_cache_flag(const HashTable *cache, uint8_t flag);

static zend_always_inline const HashTable *response_directives(zend_object *object, zend_class_entry *scope)
{
    if (zend_object_is_lazy(object) || (!response_headers_info && !response_status_layout(scope))
        || scope != response_headers_info->ce || !object->ce->properties_info_table
        || !original_slot(object->ce, response_headers_info)) {
        return NULL;
    }
    const zval *bag = OBJ_PROP(object, response_headers_info->offset);
    ZVAL_DEREF(bag);
    if (Z_TYPE_P(bag) != IS_OBJECT) {
        return NULL;
    }
    /* A derived bag can override the first check and replace the second
     * receiver. Do not select the inherited slot on its behalf. */
    zend_object *headers = Z_OBJ_P(bag);
    if (UNEXPECTED(!computed_directives)) {
        directive_layout(headers->ce);
    }
    return computed_directives && headers->ce == computed_directives->ce
        ? directive_map(headers, headers->ce) : NULL;
}

static zend_always_inline void response_flag_method(INTERNAL_FUNCTION_PARAMETERS, uint8_t flag)
{
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    zend_class_entry *scope = execute_data->func->common.scope;
    const HashTable *map = response_directives(object, scope);
    if (EXPECTED(map)) {
        RETURN_BOOL(symfony_response_cache_flag(map, flag));
    }
    zend_function *reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readcacheflagscoped"));
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\Response")) {
        zend_throw_error(NULL, "ResponseCacheMethods requires a Symfony response.");
        return;
    }
    zval immutable;
    ZVAL_BOOL(&immutable, flag == SF_CACHE_IMMUTABLE);
    zend_call_known_instance_method_with_1_params(reader, object, return_value, &immutable);
}

static PHP_METHOD(ResponseCacheMethods, isImmutable)
{
    response_flag_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, SF_CACHE_IMMUTABLE);
}

static PHP_METHOD(ResponseCacheMethods, mustRevalidate)
{
    response_flag_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, SF_CACHE_MUST_REVALIDATE);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(directive_get_args, 0, 1, MAY_BE_STRING | MAY_BE_BOOL | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()

static void register_directive_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("hasCacheControlDirective", zim_CacheControlMethods_hasCacheControlDirective, parameter_has_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns true if the Cache-Control directive is defined.\n     */")
        ZEND_RAW_FENTRY("getCacheControlDirective", zim_CacheControlMethods_getCacheControlDirective, directive_get_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns a Cache-Control directive value by name.\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\CacheControlMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

static void register_response_cache_methods(void)
{
    static const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("isImmutable", zim_ResponseCacheMethods_isImmutable, status_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns true if the response is marked as \"immutable\".\n     *\n     * @final\n     */")
        ZEND_RAW_FENTRY("mustRevalidate", zim_ResponseCacheMethods_mustRevalidate, status_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Returns true if the response must be revalidated by shared caches once it has become stale.\n     *\n     * This method indicates that the response must not be served stale by a\n     * cache in any circumstance without first revalidating with the origin.\n     * When present, the TTL of the response should not be overridden to be\n     * greater than the value provided by the origin.\n     *\n     * @final\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\ResponseCacheMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

extern bool symfony_response_cacheable(int64_t status);
extern void symfony_response_policy(const HashTable *headers, const HashTable *cache,
    int64_t status, const zend_string *operation, zval *result);

static zend_always_inline void response_policy(zval *result, zval *source, zval *kind)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(kind);
    if (Z_TYPE_P(kind) != IS_STRING) {
        return;
    }
    zend_string *operation = Z_STR_P(kind);
    /* getTtl() has a meaningful null result. False requests ordered replay. */
    if (zend_string_equals_literal(operation, "getTtl")) {
        ZVAL_FALSE(result);
    }
    zend_object *object = http_response(source);
    if (!object || !response_builtins()) {
        return;
    }
    const zval *code = OBJ_PROP(object, response_slots.status);
    bool full = zend_string_equals_literal(operation, "isCacheable");
    if (full && Z_TYPE_P(code) == IS_LONG && !symfony_response_cacheable(Z_LVAL_P(code))) {
        ZVAL_FALSE(result);
        return;
    }
    zval *bag = OBJ_PROP(object, response_slots.headers);
    ZVAL_DEREF(bag);
    full = full || zend_string_equals_literal(operation, "isValidateable");
    const HashTable *headers = response_headers(bag, full);
    if (!headers || (zend_string_equals_literal(operation, "getVary") && !symfony_zend_pcre_defaults())) {
        return;
    }
    const zval *cache = OBJ_PROP(Z_OBJ_P(bag), response_slots.computed);
    if (Z_TYPE_P(cache) == IS_ARRAY && Z_TYPE_P(code) == IS_LONG) {
        symfony_response_policy(headers, Z_ARRVAL_P(cache), Z_LVAL_P(code), operation, result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_policy_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, kind, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_response_policy, response_policy);

static zend_always_inline void response_age(zval *result, zval *source)
{
    ZVAL_FALSE(result);
    zend_object *object = http_response(source);
    if (object) {
        zval *bag = OBJ_PROP(object, response_slots.headers);
        ZVAL_DEREF(bag);
        const HashTable *headers = response_headers(bag, false);
        if (headers) {
            const zval *cache = OBJ_PROP(Z_OBJ_P(bag), response_slots.computed);
            if (Z_TYPE_P(cache) == IS_ARRAY) {
                symfony_response_max_age(headers, Z_ARRVAL_P(cache), result);
            }
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_initial_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, headers, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_case_args, 0, 2, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, withoutCookies, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_age_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_response_initial, response_initial);
BAG_READER_2(symfony_rust_response_case, response_case);

static PHP_FUNCTION(symfony_rust_response_age)
{
    zval *response;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ZVAL(response)
    ZEND_PARSE_PARAMETERS_END();
    response_age(return_value, response);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_response_age, 1)
{
    response_age(return_value, arg1);
}

static const zend_frameless_function_info response_age_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_response_age, 1), 1}, {0}
};

extern bool symfony_prepared_headers(const HashTable *headers, const HashTable *server, int64_t status);
extern int symfony_json_type(const HashTable *headers);

extern void symfony_default_media_type(const HashTable *headers, const HashTable *server,
    int64_t status, const zval *charset, zval *result);

static zend_always_inline void response_default_type(zval *result, zval *source, zval *request)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(request);
    zend_object *object = http_response(source);
    zend_object *incoming = http_request(request);
    if (!object || !incoming || !response_builtins()
        || (!http_slots.preference_layout && !preference_layout(http_slots.owner))) {
        return;
    }
    const zval *status = OBJ_PROP(object, response_slots.status);
    zval *bag = OBJ_PROP(object, response_slots.headers);
    ZVAL_DEREF(bag);
    const HashTable *headers = response_headers(bag, true);
    const HashTable *server = http_server(incoming);
    const zval *format = OBJ_PROP(incoming, http_slots.format);
    const zval *names = headers ? OBJ_PROP(Z_OBJ_P(bag), response_slots.header_names) : NULL;
    if (!headers || !server || Z_TYPE_P(status) != IS_LONG
        || Z_TYPE_P(OBJ_PROP(object, response_slots.version)) != IS_STRING
        || Z_TYPE_P(names) != IS_ARRAY || zend_hash_str_exists(Z_ARRVAL_P(names), ZEND_STRL("content-type"))
        || Z_TYPE_P(format) != IS_NULL || route_format(incoming, format) != format) {
        return;
    }
    symfony_default_media_type(headers, server, Z_LVAL_P(status), OBJ_PROP(object, response_slots.charset), result);
    if (Z_TYPE_P(result) == IS_STRING) {
        zval temporary;
        const zval *method = http_read(request, false, &temporary);
        if (!method || zend_string_equals_literal(Z_STR_P(method), "HEAD")) {
            zval_ptr_dtor(result);
            ZVAL_NULL(result);
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_default_type_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_response_default_type, response_default_type);

static zend_always_inline void response_prepared(zval *result, zval *source, zval *request)
{
    ZVAL_FALSE(result);
    ZVAL_DEREF(request);
    zend_object *object = http_response(source);
    zend_object *incoming = http_request(request);
    if (!object || !incoming || !response_builtins()) {
        return;
    }
    const zval *status = OBJ_PROP(object, response_slots.status);
    zval *bag = OBJ_PROP(object, response_slots.headers);
    ZVAL_DEREF(bag);
    const HashTable *headers = response_headers(bag, true);
    const HashTable *server = http_server(incoming);
    if (!headers || !server || Z_TYPE_P(status) != IS_LONG
        || Z_TYPE_P(OBJ_PROP(object, response_slots.version)) != IS_STRING
        || Z_TYPE_P(OBJ_PROP(object, response_slots.charset)) == IS_UNDEF
        || !symfony_prepared_headers(headers, server, Z_LVAL_P(status))) {
        return;
    }
    /* Resolve the method only after the content and length checks. HEAD
     * needs the original setter and length restoration in their live order. */
    zval temporary;
    const zval *method = http_read(request, false, &temporary);
    ZVAL_BOOL(result, method && !zend_string_equals_literal(Z_STR_P(method), "HEAD"));
}

static zend_always_inline void response_json_type(zval *result, zval *bag, zval *callback)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(bag);
    ZVAL_DEREF(callback);
    if (Z_TYPE_P(callback) == IS_NULL) {
        const HashTable *headers = response_headers(bag, true);
        if (headers) {
            int value = symfony_json_type(headers);
            if (value >= 0) {
                ZVAL_BOOL(result, value);
            }
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_prepared_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, response, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(response_json_type_args, 0, 2, _IS_BOOL, 1)
    ZEND_ARG_TYPE_INFO(0, bag, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, callback, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_response_prepared, response_prepared);
BAG_READER_2(symfony_rust_response_json_type, response_json_type);

/* An empty ordinary map always renders as Zend's permanent empty string.
 * Response headers still need the cookie map, even with no other fields. */
static zend_always_inline void render_map(zval *result, const HashTable *values, bool cookies)
{
    if (!zend_hash_num_elements(values)) {
        ZVAL_EMPTY_STRING(result);
        return;
    }
    symfony_render_fields(values, cookies, result);
}

static zend_always_inline void render_text(zval *result, zval *source, zval *part)
{
    ZVAL_NULL(result);
    ZVAL_DEREF(source);
    ZVAL_DEREF(part);
    if (Z_TYPE_P(part) != IS_STRING || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        return;
    }
    if (UNEXPECTED(http_slots.render_functions != EG(function_table)->nNumUsed)) {
        if (!symfony_render_builtins()) {
            return;
        }
        http_slots.render_functions = EG(function_table)->nNumUsed;
    }
    if (zend_string_equals_literal(Z_STR_P(part), "headers")) {
        bool response;
        const zval *fields = header_source(source, false, &response);
        if (fields && response) {
            const zval *cookies = OBJ_PROP(Z_OBJ_P(source), response_cookie_offset);
            if (Z_TYPE_P(cookies) == IS_ARRAY) {
                symfony_render_cookie_headers(Z_ARRVAL_P(fields), Z_ARRVAL_P(cookies), result);
            }
        } else if (fields) {
            render_map(result, Z_ARRVAL_P(fields), false);
        }
    } else if (zend_string_equals_literal(Z_STR_P(part), "cookie")) {
        symfony_render_cookie(source, result);
    } else if (zend_string_equals_literal(Z_STR_P(part), "cookies")) {
        const HashTable *values = render_cookies(source);
        if (values) {
            render_map(result, values, true);
        }
    } else if (zend_string_equals_literal(Z_STR_P(part), "response")) {
        render_response(result, source);
    } else if (zend_string_equals_literal(Z_STR_P(part), "request")) {
        zend_object *object = http_request(source);
        if (!object || (!http_slots.cookies && !render_layout(http_slots.owner))) {
            return;
        }
        const zval *method = OBJ_PROP(object, http_slots.method);
        const zval *uri = OBJ_PROP(object, http_slots.request_uri);
        const zval *body = OBJ_PROP(object, http_slots.content);
        if (Z_TYPE_P(method) != IS_STRING || Z_TYPE_P(uri) != IS_STRING || Z_TYPE_P(body) != IS_STRING) {
            return;
        }
        const HashTable *cookies = render_cookies(OBJ_PROP(object, http_slots.cookies));
        const HashTable *server = http_server(object);
        const zval *headers = symfony_zend_http_headers(source);
        if (cookies && server && headers) {
            symfony_render_request(method, uri, server, Z_ARRVAL_P(headers), cookies, body, result);
        }
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(render_text_args, 0, 2, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, source, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, part, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_render_text, render_text);

bool symfony_zend_body_stream(const zval *content, bool resource, zval *result)
{
    php_stream *stream;
    if (Z_TYPE_P(content) == IS_STRING) {
        /* Leave wrapper overrides and writes that can spill to disk in PHP. */
        if (Z_STRLEN_P(content) >= PHP_STREAM_MAX_MEM
            || php_stream_locate_url_wrapper("php://temp", NULL, STREAM_LOCATE_WRAPPERS_ONLY) != &php_stream_php_wrapper) {
            return false;
        }
        php_stream_context *context = php_stream_context_get_default(false);
        stream = php_stream_open_wrapper_ex("php://temp", "r+", REPORT_ERRORS, NULL, context);
        if (!stream) {
            return false;
        }
        php_stream_write(stream, Z_STRVAL_P(content), Z_STRLEN_P(content));
        php_stream_rewind(stream);
        php_stream_to_zval(stream, result);
        return true;
    }
    if (Z_RES_P(content)->type != php_file_le_stream()) {
        return false;
    }
    stream = Z_RES_P(content)->ptr;
    if (!stream || (!php_stream_is(stream, PHP_STREAM_IS_TEMP) && !php_stream_is(stream, PHP_STREAM_IS_MEMORY))
        || stream->readfilters.head || stream->writefilters.head || (stream->flags & PHP_STREAM_FLAG_NO_SEEK)) {
        return false;
    }
    php_stream_rewind(stream);
    if (resource) {
        ZVAL_COPY(result, content);
    } else {
        zend_string *data = php_stream_copy_to_mem(stream, PHP_STREAM_COPY_ALL, 0);
        ZVAL_STR(result, data ? data : ZSTR_EMPTY_ALLOC());
    }
    return true;
}

bool symfony_zend_body_json(const zval *content, zval *result)
{
    return php_json_decode_ex(result, Z_STRVAL_P(content), Z_STRLEN_P(content),
        PHP_JSON_OBJECT_AS_ARRAY | PHP_JSON_BIGINT_AS_STRING | PHP_JSON_THROW_ON_ERROR, 512) == SUCCESS;
}

/* Recognize a closure declared by StreamedJsonResponse. The engine puts the
 * declaring method in the name, so no other source can produce it. */
static const zend_function *stream_closure(const zval *callback)
{
    if (!callback || Z_TYPE_P(callback) != IS_OBJECT || Z_OBJCE_P(callback) != zend_ce_closure
        || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        return NULL;
    }
    const zend_function *fn = zend_get_closure_method_def(Z_OBJ_P(callback));
    static const char prefix[] = "{closure:Symfony\\Component\\HttpFoundation\\StreamedJsonResponse::stream";
    return fn->type == ZEND_USER_FUNCTION && fn->common.function_name
        && ZSTR_LEN(fn->common.function_name) > sizeof(prefix)
        && !memcmp(ZSTR_VAL(fn->common.function_name), prefix, sizeof(prefix) - 1) ? fn : NULL;
}

bool symfony_zend_stream_echo(const zval *callback)
{
    return stream_closure(callback) != NULL;
}

/* json_encode() also publishes the last error with partial output. */
bool symfony_zend_stream_options(const zval *callback, bool key, zend_long *options)
{
    const zend_function *fn = stream_closure(callback);
    HashTable *vars = fn ? ZEND_MAP_PTR_GET(fn->op_array.static_variables_ptr) : NULL;
    const zval *value = !vars ? NULL : key ? zend_hash_str_find(vars, ZEND_STRL("keyEncodingOptions"))
        : zend_hash_str_find(vars, ZEND_STRL("jsonEncodingOptions"));
    if (!value || Z_TYPE_P(value) != IS_LONG || !(Z_LVAL_P(value) & PHP_JSON_THROW_ON_ERROR)
        || (Z_LVAL_P(value) & PHP_JSON_PARTIAL_OUTPUT_ON_ERROR)) {
        return false;
    }
    *options = Z_LVAL_P(value);
    return true;
}

void symfony_zend_stream_write(const char *text, size_t length)
{
    zend_write(text, length);
}

/* The caller has excluded objects that run PHP code. Returns false before
 * any output, so that PHP can encode the value again and throw. */
bool symfony_zend_stream_encode(zval *value, zend_long options, bool key)
{
    smart_str buffer = {0};
    /* json_encode() keeps the last error when it throws. */
    const php_json_error_code last = JSON_G(error_code);
    zend_result encoded = php_json_encode_ex(&buffer, value, (int) options, PHP_JSON_PARSER_DEFAULT_DEPTH);
    JSON_G(error_code) = last;
    if (encoded != SUCCESS || !buffer.s) {
        smart_str_free(&buffer);
        return false;
    }
    if (key) {
        smart_str_appendc(&buffer, ':');
    }
    zend_write(ZSTR_VAL(buffer.s), ZSTR_LEN(buffer.s));
    smart_str_free(&buffer);
    return true;
}

/* True if a write cannot call a user output handler. */
bool symfony_zend_stream_quiet(void)
{
    const php_output_handler *handler = php_output_get_active_handler();
    return handler ? !handler->size && !(handler->flags & PHP_OUTPUT_HANDLER_DISABLED) : SG(headers_sent);
}

const HashTable *symfony_zend_plain_object(const zval *value)
{
    zend_object *object = Z_OBJ_P(value);
    if (object->ce != zend_standard_class_def || object->handlers != zend_get_std_object_handlers()
        || zend_object_is_lazy(object)) {
        return NULL;
    }
    return object->properties ? object->properties : &zend_empty_array;
}

static zend_always_inline void body_read(zval *result, zval *request, zval *resource)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(resource);
    zval *content = body_content(http_request(request), resource);
    if (content) {
        symfony_body_read(content, Z_TYPE_P(resource) == IS_TRUE, result);
    } else {
        ZVAL_NULL(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(body_read_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, resource, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_body_read, body_read);

bool symfony_zend_body_reader(bool payload)
{
    const zend_execute_data *frame = EG(current_execute_data);
    if (frame && frame->func && frame->func->type == ZEND_INTERNAL_FUNCTION) {
        frame = frame->prev_execute_data;
    }
    const zend_function *reader = frame ? frame->func : NULL;
    if (!reader || !reader->common.scope || !reader->common.function_name
        || !zend_string_equals_literal(reader->common.scope->name, "Symfony\\Component\\HttpFoundation\\Request")) {
        return false;
    }
    return payload ? zend_string_equals_literal(reader->common.function_name, "getPayload")
                   : zend_string_equals_literal(reader->common.function_name, "toArray");
}

static zend_always_inline void body_decode(zval *result, zval *request, zval *payload)
{
    ZVAL_DEREF(request);
    ZVAL_DEREF(payload);
    zval *content = body_content(http_request(request), payload);
    if (content) {
        bool form = Z_TYPE_P(payload) == IS_TRUE;
        symfony_body_decode(form ? symfony_zend_http_input(request, true) : NULL, content, form, result);
    } else {
        ZVAL_NULL(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(body_decode_args, 0, 2, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, payload, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_body_decode, body_decode);

extern void symfony_url_suffix(zval *result, const zval *uri, const zval *info, const zval *path);
extern void symfony_url_directory(zval *result, const zval *prefix, const zval *path, const HashTable *operations);

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(url_suffix_args, 0, 3, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, uri, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, info, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(url_directory_args, 0, 3, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, prefix, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, operations, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

/* A namespace override may run PHP callbacks. Keep its arguments rooted
 * in a regular call frame through any reentrant access. */
static PHP_FUNCTION(symfony_rust_url_directory)
{
    zval *prefix, *path, *operations;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ZVAL(prefix)
        Z_PARAM_ZVAL(path)
        Z_PARAM_ZVAL(operations)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(operations);
    if (UNEXPECTED(Z_TYPE_P(operations) != IS_ARRAY)) {
        ZVAL_NULL(return_value);
        zend_type_error("Invalid value given for argument `operations`.");
        return;
    }
    symfony_url_directory(return_value, prefix, path, Z_ARRVAL_P(operations));
}

static PHP_FUNCTION(symfony_rust_url_suffix)
{
    zval *uri, *info, *path;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ZVAL(uri)
        Z_PARAM_ZVAL(info)
        Z_PARAM_ZVAL(path)
    ZEND_PARSE_PARAMETERS_END();
    symfony_url_suffix(return_value, uri, info, path);
}

#undef BAG_READER_3

static PHP_FUNCTION(symfony_rust_parameter_contains)
{
    HashTable *parameters;
    zval *key;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ARRAY_HT(parameters)
        Z_PARAM_ZVAL(key)
    ZEND_PARSE_PARAMETERS_END();
    RETURN_BOOL(symfony_parameter_contains(parameters, key));
}

extern bool symfony_stack_pop(zval *field, zval *result);

extern bool symfony_stack_rewind(int64_t key, int64_t next);

bool symfony_zend_stack_take(zval *field, uint32_t index, bool rewind, zval *result)
{
    HashTable *requests = Z_ARRVAL_P(field);
    if (HT_HAS_ITERATORS(requests) || ZEND_OBSERVER_ENABLED || zend_execute_internal) {
        return false;
    }
    SEPARATE_ARRAY(field);
    requests = Z_ARRVAL_P(field);
    Bucket *bucket = NULL;
    zval *last;
    if (EXPECTED(HT_IS_PACKED(requests))) {
        if (UNEXPECTED(index >= requests->nNumUsed)) {
            return false;
        }
        last = &requests->arPacked[index];
    } else {
        /* Copying a mixed table can compact deleted buckets. Its final
         * insertion, numeric key and next free key are independent. */
        if (UNEXPECTED(!requests->nNumUsed)) {
            return false;
        }
        bucket = &requests->arData[requests->nNumUsed - 1];
        last = &bucket->val;
        rewind = !bucket->key && symfony_stack_rewind((zend_long) bucket->h, requests->nNextFreeElement);
    }
    /* The PHP adapter reserves false for a scoped read. Leave malformed
     * entries in place so they are popped exactly once before type checking. */
    zval *value = last;
    ZVAL_DEREF(value);
    if (UNEXPECTED(Z_TYPE_P(value) != IS_OBJECT)) {
        return false;
    }
    ZVAL_COPY_VALUE(result, last);
    ZVAL_UNDEF(last);
    if (rewind) {
        --requests->nNextFreeElement;
    }
    if (bucket) {
        zend_hash_del_bucket(requests, bucket);
    } else {
        zend_hash_packed_del_val(requests, last);
    }
    zend_hash_internal_pointer_reset(requests);
    if (Z_ISREF_P(result)) {
        zend_unwrap_reference(result);
    }
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(stack_method_args, 0, 0, Symfony\\Component\\HttpFoundation\\Request, 1)
ZEND_END_ARG_INFO()

/* Keep magic reads, warnings and user-defined array_pop in the declaring
 * PHP scope, even when a child declares another private helper. */
static ZEND_COLD void stack_method_scoped(INTERNAL_FUNCTION_PARAMETERS, zend_long offset)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readstack"));
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\RequestStack")) {
        zend_throw_error(NULL, "RequestStackMethods requires a Symfony request stack.");
        return;
    }
    zval position;
    ZVAL_LONG(&position, offset);
    zend_call_known_instance_method_with_1_params(reader, Z_OBJ_P(ZEND_THIS), return_value, &position);
}

static zend_always_inline void stack_method(INTERNAL_FUNCTION_PARAMETERS, zend_long offset)
{
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_object *object = Z_OBJ_P(ZEND_THIS);
    ZVAL_NULL(return_value);
    /* Use the private slot owned by the method's scope. A child may have
     * unrelated properties, including one with the same spelling. */
    bool handled = false;
    if (EXPECTED(!zend_object_is_lazy(object) && (scope == stack_owner || stack_layout(scope)))) {
        zval *field = OBJ_PROP(object, stack_offset);
        ZVAL_DEREF(field);
        if (EXPECTED(Z_TYPE_P(field) == IS_ARRAY)) {
            HashTable *requests = Z_ARRVAL_P(field);
            /* All four methods return null without a lookup on an empty
             * array. A nonempty array may still be missing key zero. */
            if (!zend_hash_num_elements(requests)) {
                return;
            }
            handled = offset == -1
                ? symfony_stack_pop(field, return_value)
                : symfony_stack_select(return_value, requests, offset);
        }
    }
    if (UNEXPECTED(!handled)) {
        stack_method_scoped(INTERNAL_FUNCTION_PARAM_PASSTHRU, offset);
        if (EG(exception)) {
            return;
        }
    }

    /* Internal handlers enforce their own return types. A malformed
     * entry must be removed before pop() reports its public type error. */
    if (Z_TYPE_P(return_value) == IS_NULL) {
        return;
    }
    if (EXPECTED(Z_TYPE_P(return_value) == IS_OBJECT)) {
        if (UNEXPECTED(!stack_request_class)) {
            zend_string *name = ZEND_TYPE_NAME(execute_data->func->common.arg_info[-1].type);
            stack_request_class = zend_lookup_class_ex(name, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
        }
        if (stack_request_class && instanceof_function(Z_OBJCE_P(return_value), stack_request_class)) {
            return;
        }
    }
    zend_verify_return_error(execute_data->func, return_value);
}

#define STACK_METHODS(X) \
    X(pop, -1, "/**\n     * Pops the current request from the stack.\n     *\n     * This operation lets the current request go out of scope.\n     *\n     * This method should generally not be called directly as the stack\n     * management should be taken care of by the application itself.\n     */") \
    X(getCurrentRequest, 1, NULL) \
    X(getMainRequest, 0, "/**\n     * Gets the main request.\n     *\n     * Be warned that making your code aware of the main request\n     * might make it un-compatible with other features of your framework\n     * like ESI support.\n     */") \
    X(getParentRequest, 2, "/**\n     * Returns the parent request of the current.\n     *\n     * Be warned that making your code aware of the parent request\n     * might make it un-compatible with other features of your framework\n     * like ESI support.\n     *\n     * If current Request is the main request, it returns null.\n     */")

#define STACK_HANDLER(method, offset, doc) \
    static PHP_METHOD(RequestStackMethods, method) { \
        stack_method(INTERNAL_FUNCTION_PARAM_PASSTHRU, offset); \
    }

STACK_METHODS(STACK_HANDLER)
#undef STACK_HANDLER

static PHP_METHOD(RequestStackMethods, getSession)
{
    symfony_session_target_t target = stack_session_select(ZEND_THIS);
    if (target.kind == SF_SESSION_READY && session_instance(target.value, execute_data)) {
        RETURN_COPY((zval *) target.value);
    }
    if (target.kind == SF_SESSION_MISSING && session_missing(execute_data, return_value, true)) {
        return;
    }
    if (target.kind == SF_SESSION_DEFERRED) {
        /* Hold the selected receiver even if the factory pops this stack. */
        zend_object *request = Z_OBJ_P(target.value);
        zend_function *get = zend_hash_str_find_ptr(&request->ce->function_table, ZEND_STRL("getsession"));
        /* Only the exact Request can reach this branch. Its PHP method
         * remains callable under preload and temporary extension loading. */
        if (get && get->common.scope == request->ce && (get->common.fn_flags & ZEND_ACC_PUBLIC)
            && !(get->common.fn_flags & ZEND_ACC_STATIC)
            && (get->type == ZEND_USER_FUNCTION || get->internal_function.handler == zim_RequestSessionMethods_getSession)) {
            GC_ADDREF(request);
            zend_call_known_instance_method_with_0_params(get, request, return_value);
            OBJ_RELEASE(request);
            return;
        }
    }
    zend_class_entry *scope = execute_data->func->common.scope;
    zend_function *reader = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("readstacksession"));
    if (!reader || reader->common.scope != scope || !(reader->common.fn_flags & ZEND_ACC_PRIVATE)
        || (reader->common.fn_flags & ZEND_ACC_STATIC)
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\RequestStack")) {
        zend_throw_error(NULL, "RequestStackMethods requires a Symfony request stack.");
        return;
    }
    zend_call_known_instance_method_with_0_params(reader, Z_OBJ_P(ZEND_THIS), return_value);
}

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(session_adapter_args, 0, 0, Symfony\\Component\\HttpFoundation\\Session\\SessionInterface, 1)
ZEND_END_ARG_INFO()

/* Reuse the public PHP frame after PHP has checked and normalized the
 * arguments. This also keeps late binding on inherited session methods. */
#define SESSION_ADAPTER(name, entry, slot, handler) \
    static zend_always_inline void entry(zval *result) { \
        zend_execute_data *frame = request_adapter_frame(slot); \
        if (UNEXPECTED(!frame)) { \
            zend_throw_error(NULL, "Expected a session method."); \
            return; \
        } \
        handler(frame, result); \
    } \
    static PHP_FUNCTION(name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        entry(return_value); \
    } \
    static ZEND_FRAMELESS_FUNCTION(name, 0) { entry(return_value); } \
    static const zend_frameless_function_info entry##_direct[] = { \
        {(void *) ZEND_FRAMELESS_FUNCTION_NAME(name, 0), 0}, {0} \
    }

SESSION_ADAPTER(symfony_rust_session_get, session_get, SF_REQUEST_SESSION, zim_RequestSessionMethods_getSession);
SESSION_ADAPTER(symfony_rust_session_has, session_has, SF_REQUEST_HAS_SESSION, session_has_adapter);
SESSION_ADAPTER(symfony_rust_stack_get_session, stack_get_session, SF_STACK_SESSION, zim_RequestStackMethods_getSession);
#undef SESSION_ADAPTER

extern void symfony_request_limiter_reset(const zval *packed, const Bucket *mixed, uint32_t count, zval *last);

static ZEND_COLD bool limiter_scoped(const zval *source)
{
    zend_class_entry *scope = EG(current_execute_data)->func->common.scope;
    if (!scope) {
        /* The PHP trait passes its own private callback to the global
         * adapter. The live frame owns the closure, including on reentry. */
        zval result;
        ZVAL_UNDEF(&result);
        call_user_function(NULL, NULL, ZEND_CALL_ARG(EG(current_execute_data), 2), &result, 1, (zval *) source);
        zval_ptr_dtor(&result);
        return !EG(exception);
    }
    zend_function *method = limiter_slots.scoped;
    if (!method || method->common.scope != scope) {
        method = zend_hash_str_find_ptr(&scope->function_table, ZEND_STRL("resetsourcescoped"));
        if (!method || method->common.scope != scope || !(method->common.fn_flags & ZEND_ACC_PRIVATE)
            || !(method->common.fn_flags & ZEND_ACC_STATIC)) {
            zend_throw_error(NULL, "RequestLimiterReset requires a request limiter.");
            return false;
        }
        limiter_slots.scoped = method;
    }
    zend_call_known_function(method, NULL, scope, NULL, 1, (zval *) source, NULL);
    return !EG(exception);
}

static ZEND_COLD zend_function *limiter_method(zend_class_entry *ce)
{
    zend_function *method = zend_hash_str_find_ptr(&ce->function_table, ZEND_STRL("reset"));
    if (!method || method->type != ZEND_USER_FUNCTION || !(method->common.fn_flags & ZEND_ACC_PUBLIC)
        || (method->common.fn_flags & (ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT | ZEND_ACC_DEPRECATED | ZEND_ACC_GENERATOR
            | ZEND_ACC_CALL_VIA_TRAMPOLINE | ZEND_ACC_NEVER_CACHE))
        || method->common.required_num_args) {
        return NULL;
    }
    limiter_slots.other = limiter_slots.source;
    limiter_slots.alternate = limiter_slots.reset;
    limiter_slots.source = ce;
    limiter_slots.reset = method;
    return method;
}

/* Execute every callback, including void methods. A warm zero-argument
 * method with no local variables needs neither argument setup nor CV
 * initialization. Zend initializes the first frame and all other shapes. */
bool symfony_zend_limiter_call(const zval *source)
{
    if (UNEXPECTED(EG(exception))) {
        return false;
    }
    if (UNEXPECTED(Z_TYPE_P(source) != IS_OBJECT || Z_OBJ_HT_P(source) != zend_get_std_object_handlers()
        || EG(fake_scope))) {
        return limiter_scoped(source);
    }
    zend_class_entry *type = Z_OBJCE_P(source);
    zend_function *method = limiter_slots.reset;
    if (UNEXPECTED(limiter_slots.source != type)) {
        if (limiter_slots.other == type) {
            method = limiter_slots.alternate;
        } else if (!(method = limiter_method(type))) {
            return limiter_scoped(source);
        }
    }

    zend_execute_data *call = zend_vm_stack_push_call_frame(
        ZEND_CALL_TOP_FUNCTION | ZEND_CALL_HAS_THIS, method, 0, Z_OBJ_P(source));
    uint32_t trace = EG(jit_trace_num);
    if (!method->op_array.last_var && RUN_TIME_CACHE(&method->op_array)
        && !ZEND_OBSERVER_ENABLED && zend_execute_ex == execute_ex) {
        call->prev_execute_data = EG(current_execute_data);
        call->opline = method->op_array.opcodes;
        call->call = NULL;
        call->return_value = NULL;
        call->run_time_cache = RUN_TIME_CACHE(&method->op_array);
        EG(current_execute_data) = call;
    } else {
        zend_init_func_execute_data(call, &method->op_array, NULL);
    }
    ZEND_OBSERVER_FCALL_BEGIN(call);
    zend_execute_ex(call);
    EG(jit_trace_num) = trace;
    zend_vm_stack_free_call_frame(call);
    return !EG(exception);
}

static zend_always_inline void reset_limiter_sources(zval *sources)
{
    zval last;
    ZVAL_UNDEF(&last);
    if (Z_TYPE_P(sources) == IS_ARRAY && zend_hash_num_elements(Z_ARR_P(sources))) {
        HashTable *items = Z_ARR_P(sources);
        if (HT_IS_PACKED(items)) {
            symfony_request_limiter_reset(items->arPacked, NULL, items->nNumUsed, &last);
        } else {
            symfony_request_limiter_reset(NULL, items->arData, items->nNumUsed, &last);
        }
    }
    zval_ptr_dtor(sources);
    zval_ptr_dtor(&last);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(limiter_sources_args, 0, 2, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, sources, IS_ARRAY, 0)
    ZEND_ARG_OBJ_INFO(0, fallback, Closure, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_limiter_reset)
{
    zval *sources, *fallback;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ARRAY(sources)
        Z_PARAM_OBJECT_OF_CLASS(fallback, zend_ce_closure)
    ZEND_PARSE_PARAMETERS_END();
    /* Move the by-value argument to the foreach temporary. Retaining
     * it in this frame would keep unused receivers alive in exception
     * traces, past the point where PHP releases the loop snapshot. */
    zval *slot = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_ISREF_P(slot))) {
        zend_unwrap_reference(slot);
    }
    zval snapshot;
    ZVAL_COPY_VALUE(&snapshot, slot);
    ZVAL_EMPTY_ARRAY(slot);
    reset_limiter_sources(&snapshot);
    RETURN_NULL();
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(limiter_reset_args, 0, 1, IS_VOID, 0)
    ZEND_ARG_OBJ_INFO(0, request, Symfony\\Component\\HttpFoundation\\Request, 0)
ZEND_END_ARG_INFO()

static PHP_METHOD(RequestLimiterReset, reset)
{
    RETVAL_NULL();
    if (!ZEND_NUM_ARGS()) {
        zend_missing_arg_error(execute_data);
        return;
    }
    zval *request = ZEND_CALL_ARG(execute_data, 1);
    ZVAL_DEREF(request);
    if (!limiter_slots.request) {
        limiter_slots.request = zend_hash_str_find_ptr(EG(class_table), ZEND_STRL("symfony\\component\\httpfoundation\\request"));
    }
    if (UNEXPECTED(Z_TYPE_P(request) != IS_OBJECT || !limiter_slots.request
        || !instanceof_function(Z_OBJCE_P(request), limiter_slots.request))) {
        http_argument_error(execute_data, request, "Symfony\\Component\\HttpFoundation\\Request", 1);
        return;
    }
    /* Resolve the protected getter on the actual subclass. Always execute
     * it, even when it previously returned the same sources. */
    zend_object *chain = Z_OBJ_P(ZEND_THIS);
    if (UNEXPECTED(limiter_slots.chain != chain->ce)) {
        zend_function *read = zend_hash_str_find_ptr(&chain->ce->function_table, ZEND_STRL("getlimiters"));
        if (!read || (read->common.fn_flags & (ZEND_ACC_PRIVATE | ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT))
            || !zend_string_equals_literal(execute_data->func->common.scope->name,
                "Symfony\\Component\\HttpFoundation\\RateLimiter\\AbstractRequestRateLimiter")) {
            zend_throw_error(NULL, "RequestLimiterReset requires a request limiter.");
            return;
        }
        limiter_slots.chain = chain->ce;
        limiter_slots.read = read;
    }
    zval sources;
    zend_function *read = limiter_slots.read;
    ZVAL_UNDEF(&sources);
    if (EXPECTED(read->type == ZEND_USER_FUNCTION && !EG(fake_scope)
        && !(read->common.fn_flags & (ZEND_ACC_DEPRECATED | ZEND_ACC_CALL_VIA_TRAMPOLINE)))) {
        zend_execute_data *call = zend_vm_stack_push_call_frame(
            ZEND_CALL_TOP_FUNCTION | ZEND_CALL_HAS_THIS, read, 1, chain);
        ZVAL_COPY(ZEND_CALL_ARG(call, 1), request);
        uint32_t trace = EG(jit_trace_num);
        zend_init_func_execute_data(call, &read->op_array, &sources);
        ZEND_OBSERVER_FCALL_BEGIN(call);
        zend_execute_ex(call);
        EG(jit_trace_num) = trace;
        zend_vm_stack_free_call_frame(call);
    } else {
        zend_call_known_instance_method_with_1_params(read, chain, &sources, request);
    }
    if (UNEXPECTED(EG(exception))) {
        zval_ptr_dtor(&sources);
        return;
    }
    /* A by-reference getter still supplies a by-value foreach snapshot. */
    if (UNEXPECTED(Z_ISREF(sources))) {
        zend_unwrap_reference(&sources);
    }
    reset_limiter_sources(&sources);
}

static void register_limiter_reset(void)
{
    static const zend_function_entry entries[] = {
        ZEND_ME(RequestLimiterReset, reset, limiter_reset_args, ZEND_ACC_PUBLIC)
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\RequestLimiterReset"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

/* Reuse the declaring PHP frame when preloading or temporary loading
 * prevents registration of the native trait. Only cache declared methods.
 * A first-class callable can own a temporary copy of its function. */
static ZEND_COLD void stack_reader_bind(zval *result, zend_execute_data *frame)
{
    const zend_function *method = frame->func;
    zend_class_entry *scope = method->common.scope;
    if (method->type != ZEND_USER_FUNCTION || !scope || !method->common.function_name
        || !zend_string_equals_literal(scope->name, "Symfony\\Component\\HttpFoundation\\RequestStack")
        || !instanceof_function(Z_OBJCE(frame->This), scope)
        || !(method->common.fn_flags & ZEND_ACC_HAS_RETURN_TYPE)
        || !ZEND_TYPE_HAS_NAME(method->common.arg_info[-1].type)
        || !zend_string_equals_literal(ZEND_TYPE_NAME(method->common.arg_info[-1].type),
            "Symfony\\Component\\HttpFoundation\\Request")) {
        zend_throw_error(NULL, "Expected a request stack method.");
        return;
    }
    int position = -2;
#define STACK_BIND(name, offset, doc) \
    if (zend_string_equals_literal(method->common.function_name, #name)) { position = offset; }
    STACK_METHODS(STACK_BIND)
#undef STACK_BIND
    if (position == -2) {
        zend_throw_error(NULL, "Expected a request stack method.");
        return;
    }
    if (!(method->common.fn_flags & (ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE))) {
        stack_readers[position + 1] = method;
    }
    stack_method(frame, result, position);
}

static zend_always_inline void stack_reader(zval *result, zend_execute_data *frame)
{
    if (UNEXPECTED(!frame || !frame->func || Z_TYPE(frame->This) != IS_OBJECT)) {
        zend_throw_error(NULL, "Expected a request stack method.");
        return;
    }
#define STACK_READ(name, offset, doc) \
    if (frame->func == stack_readers[(offset) + 1]) { \
        stack_method(frame, result, offset); \
        return; \
    }
    STACK_METHODS(STACK_READ)
#undef STACK_READ
    stack_reader_bind(result, frame);
}

static PHP_FUNCTION(symfony_rust_stack_read)
{
    ZEND_PARSE_PARAMETERS_NONE();
    stack_reader(return_value, execute_data->prev_execute_data);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_stack_read, 0)
{
    stack_reader(return_value, EG(current_execute_data));
}

static const zend_frameless_function_info stack_read_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_stack_read, 0), 0}, {0}
};

/* Use the active method only on Request itself. Inherited methods may
 * have independent registries and initialization hooks. */
static zend_always_inline zval *format_registry(zend_execute_data *frame, bool write)
{
    if (UNEXPECTED(!frame || ZEND_CALL_NUM_ARGS(frame) < (write ? 2 : 1)
        || ZEND_OBSERVER_ENABLED || zend_execute_internal)) {
        return NULL;
    }
    zend_class_entry *ce = write ? Z_OBJCE(frame->This) : zend_get_called_scope(frame);
    if (UNEXPECTED(!ce || ce != frame->func->common.scope || (http_slots.owner != ce && !http_layout(ce))
        || (!http_slots.preference_layout && !preference_layout(ce)))) {
        return NULL;
    }
    zval *members = CE_STATIC_MEMBERS(ce);
    return members ? &members[http_slots.formats] : NULL;
}

static zend_always_inline void mime_list(zval *result)
{
    zend_execute_data *frame = request_adapter_frame(SF_GET_MIME_TYPES);
    zval *map = format_registry(frame, false);
    if (EXPECTED(map)) {
        mime_lookup(result, map, ZEND_CALL_ARG(frame, 1), true);
    } else {
        ZVAL_FALSE(result);
    }
}

static zend_always_inline void mime_write(zval *result)
{
    ZVAL_FALSE(result);
    zend_execute_data *frame = request_adapter_frame(SF_SET_FORMAT);
    zval *map = format_registry(frame, true);
    if (UNEXPECTED(!map || Z_TYPE_P(map) != IS_ARRAY)) {
        return;
    }
    zval *name = ZEND_CALL_ARG(frame, 1), *mime = ZEND_CALL_ARG(frame, 2);
    if (UNEXPECTED(Z_TYPE_P(name) != IS_STRING || (Z_TYPE_P(mime) != IS_STRING && Z_TYPE_P(mime) != IS_ARRAY))) {
        return;
    }
    /* Preserve snapshots and let PHP assign through typed references.
     * Publish before releasing the old row, which can run user code. */
    SEPARATE_ARRAY(map);
    zend_ulong index;
    zval *target = ZEND_HANDLE_NUMERIC(Z_STR_P(name), index)
        ? zend_hash_index_lookup(Z_ARRVAL_P(map), index)
        : zend_hash_lookup(Z_ARRVAL_P(map), Z_STR_P(name));
    zval previous, next;
    if (!symfony_mime_replacement(&next, target, mime)) {
        return;
    }
    /* Leave u2.next intact in the hash bucket. */
    ZVAL_COPY_VALUE(&previous, target);
    ZVAL_COPY_VALUE(target, &next);
    ZVAL_TRUE(result);
    zval_ptr_dtor(&previous);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(mime_list_args, 0, 0, MAY_BE_ARRAY | MAY_BE_FALSE)
ZEND_END_ARG_INFO()

extern bool symfony_stack_clear_formats(zval *slot, zval *old);

static ZEND_COLD bool stack_formats_bind(void)
{
    zend_class_entry *ce = zend_hash_str_find_ptr(EG(class_table),
        ZEND_STRL("symfony\\component\\httpfoundation\\request"));
    return ce && (ce->ce_flags & ZEND_ACC_LINKED)
        && (ce == http_slots.owner || http_layout(ce)) && preference_layout(ce);
}

static zend_always_inline void stack_reset(zval *result)
{
    ZVAL_FALSE(result);
    if (UNEXPECTED(!request_adapter_frame(SF_STACK_RESET) || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || (!http_slots.preference_layout && !stack_formats_bind()))) {
        return;
    }
    /* Read the live static slot each time. Autoload and typed references
     * need PHP property access. A destructor may reenter after
     * Rust has published null and released its borrow. */
    zval *members = CE_STATIC_MEMBERS(http_slots.owner);
    if (!members) {
        return;
    }
    zval *slot = &members[http_slots.formats], old;
    if (!Z_ISREF_P(slot) && symfony_stack_clear_formats(slot, &old)) {
        ZVAL_TRUE(result);
        zval_ptr_dtor(&old);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(stack_reset_args, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

#define FORMAT_ADAPTER(name, handler) \
    static PHP_FUNCTION(name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        handler(return_value); \
    } \
    static ZEND_FRAMELESS_FUNCTION(name, 0) { handler(return_value); } \
    static const zend_frameless_function_info handler##_direct[] = { \
        {(void *) ZEND_FRAMELESS_FUNCTION_NAME(name, 0), 0}, {0} \
    }

FORMAT_ADAPTER(symfony_rust_mime_list, mime_list);
FORMAT_ADAPTER(symfony_rust_mime_write, mime_write);
FORMAT_ADAPTER(symfony_rust_stack_reset, stack_reset);
#undef FORMAT_ADAPTER

static void register_stack_methods(void)
{
    static const zend_function_entry entries[] = {
#define STACK_ENTRY(method, offset, doc) \
        ZEND_RAW_FENTRY(#method, zim_RequestStackMethods_##method, stack_method_args, ZEND_ACC_PUBLIC, NULL, doc)
        STACK_METHODS(STACK_ENTRY)
#undef STACK_ENTRY
#undef STACK_METHODS
        ZEND_RAW_FENTRY("getSession", zim_RequestStackMethods_getSession, request_get_session_args,
            ZEND_ACC_PUBLIC, NULL, "/**\n     * Gets the current session.\n     *\n     * @throws SessionNotFoundException\n     */")
        ZEND_FE_END
    };
    zend_class_entry trait = {
        .name = zend_string_init_interned(ZEND_STRL("Symfony\\Component\\HttpFoundation\\Internal\\RequestStackMethods"), true),
        .ce_flags = ZEND_ACC_TRAIT,
        .info.internal.builtin_functions = entries,
    };
    zend_register_internal_class_ex(&trait, NULL);
}

static zend_always_inline void stack_pop(zval *result, zval *stack)
{
    zval *field = stack_field(stack);
    if (!field || !symfony_stack_pop(field, result)) {
        ZVAL_FALSE(result);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(stack_pop_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, stack, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_stack_pop)
{
    zval *stack;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ZVAL(stack)
    ZEND_PARSE_PARAMETERS_END();
    stack_pop(return_value, stack);
}

static ZEND_FRAMELESS_FUNCTION(symfony_rust_stack_pop, 1)
{
    stack_pop(return_value, arg1);
}

static const zend_frameless_function_info stack_pop_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_stack_pop, 1), 1},
    {0}
};

static zend_always_inline void stack_head(zval *result, HashTable *requests)
{
    if (!symfony_stack_select(result, requests, 0)) {
        ZVAL_NULL(result);
        zend_error(E_WARNING, "Undefined array key 0");
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(stack_head_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, requests, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_stack_head)
{
    HashTable *requests;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ARRAY_HT(requests)
    ZEND_PARSE_PARAMETERS_END();
    stack_head(return_value, requests);
}

extern bool symfony_stack_can_seed(const HashTable *target, const HashTable *source, const zval *packed);

static zend_always_inline void stack_seed(zval *result, zval *stack, zval *values)
{
    zval *field = stack_field(stack);
    HashTable *source = Z_ARRVAL_P(values);
    if (!field || ZEND_OBSERVER_ENABLED || zend_execute_internal
        || !symfony_stack_can_seed(Z_ARRVAL_P(field), source, symfony_zend_packed_values(source))) {
        ZVAL_FALSE(result);
        return;
    }
    zval_ptr_dtor(field);
    ZVAL_COPY(field, values);
    ZVAL_TRUE(result);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(stack_seed_args, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, stack, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, requests, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_stack_seed)
{
    zval *stack, *values;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_ZVAL(stack)
        Z_PARAM_ARRAY(values)
    ZEND_PARSE_PARAMETERS_END();
    stack_seed(return_value, stack, values);
}

/* The first declared property is usable only with the pinned private
 * layout. Never initialize a lazy helper or call a getter during planning. */
bool symfony_zend_stack_returns_value(const zval *helper)
{
    if (Z_TYPE_P(helper) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(helper))) {
        return false;
    }
    const zend_class_entry *ce = Z_OBJCE_P(helper);
    if (ce->type != ZEND_USER_CLASS || !ce->default_properties_count || !ce->properties_info_table) {
        return false;
    }
    const zend_property_info *info = ce->properties_info_table[0];
    if (!info || info->ce != ce || info->hooks || info->offset == ZEND_VIRTUAL_PROPERTY_OFFSET
        || !zend_string_equals_literal(info->name, "\0Symfony\\Component\\HttpFoundation\\UrlHelper\0requestStack")) {
        return false;
    }
    const zval *stack = OBJ_PROP(Z_OBJ_P(helper), info->offset);
    if (Z_TYPE_P(stack) != IS_OBJECT || zend_object_is_lazy(Z_OBJ_P(stack))) {
        return false;
    }
    const zend_function *method = zend_hash_str_find_ptr(&Z_OBJCE_P(stack)->function_table,
        ZEND_STRL("getmainrequest"));
    return method && !(method->common.fn_flags & ZEND_ACC_RETURN_REFERENCE);
}

extern int symfony_url_route(const zval *helper, const zval *path, bool absolute, uint8_t *site);

static zend_always_inline void url_route(zval *result, zval *helper, zval *path, bool absolute)
{
    ZVAL_DEREF(path);
    if (!ZEND_OBSERVER_ENABLED && !zend_execute_internal) {
        int route = symfony_url_route(helper, path, absolute, &url_bindings[absolute]);
        if (route >= 0) {
            ZVAL_LONG(result, route);
            return;
        }
    }
    ZVAL_NULL(result);
}

/* The relative path never inspects the helper. Both arguments are borrowed
 * without coercion so the direct entry cannot throw a type error. */
static zend_always_inline void url_plan(zval *result, zval *helper, zval *path)
{
    ZVAL_DEREF(helper);
    if (UNEXPECTED(Z_TYPE_P(helper) != IS_OBJECT && Z_TYPE_P(helper) != IS_NULL)) {
        ZVAL_NULL(result);
        return;
    }
    url_route(result, helper, path, Z_TYPE_P(helper) != IS_NULL);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(url_plan_args, 0, 2, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, helper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
ZEND_END_ARG_INFO()

BAG_READER_2(symfony_rust_url_plan, url_plan);
#undef BAG_READER_2

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(url_route_args, 0, 3, IS_LONG, 1)
    ZEND_ARG_TYPE_INFO(0, helper, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, absolute, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_url_route)
{
    zval *helper, *path;
    bool absolute;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_ZVAL(helper)
        Z_PARAM_ZVAL(path)
        Z_PARAM_BOOL(absolute)
    ZEND_PARSE_PARAMETERS_END();
    ZVAL_DEREF(helper);
    url_route(return_value, helper, path, absolute);
}

bool symfony_zend_returns_value(const zval *receiver, const char *name, size_t length)
{
    if (Z_TYPE_P(receiver) != IS_OBJECT) {
        return false;
    }
    const zend_function *method = zend_hash_str_find_ptr(&Z_OBJCE_P(receiver)->function_table, name, length);
    return method && (method->common.fn_flags & ZEND_ACC_PUBLIC)
        && !(method->common.fn_flags & (ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT | ZEND_ACC_RETURN_REFERENCE));
}

/* The persistent layout has only interned string keys and null slots.
 * No getter result is stored outside the returned request-local array. */
static HashTable expression_fields;
extern void symfony_expression_shape(HashTable *fields, bool persistent);

void symfony_zend_expression_key(HashTable *fields, const char *name, size_t length, bool persistent)
{
    zend_string *key = persistent ? zend_string_init_interned(name, length, true) : zend_string_init(name, length, false);
    zval value;
    ZVAL_NULL(&value);
    zend_hash_add_new(fields, key, &value);
    zend_string_release(key);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(matcher_values_args, 0, 6, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, request, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, method, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, host, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, ip, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, attributes, IS_MIXED, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(symfony_rust_matcher_values)
{
    if (UNEXPECTED(ZEND_NUM_ARGS() != 6)) {
        zend_wrong_parameters_count_error(6, 6);
        RETURN_THROWS();
    }

    HashTable *context;
    if (EXPECTED(GC_FLAGS(&expression_fields) & IS_ARRAY_IMMUTABLE)) {
        context = zend_array_dup(&expression_fields);
    } else {
        /* A temporary module loaded by dl() has no shared layout. */
        context = zend_new_array(6);
        symfony_expression_shape(context, false);
    }
    if (UNEXPECTED(context->nNumUsed != 6 || HT_IS_PACKED(context))) {
        zend_array_destroy(context);
        zend_throw_error(NULL, "Invalid matcher context layout.");
        RETURN_THROWS();
    }
    for (uint32_t i = 0; i < 6; ++i) {
        ZVAL_COPY_DEREF(&context->arData[i].val, ZEND_CALL_ARG(execute_data, i + 1));
    }
    RETURN_ARR(context);
}

int symfony_zend_http_shutdown(int type, int module_number)
{
    (void) module_number;
    if (type == MODULE_PERSISTENT && expression_fields.nNumOfElements) {
        GC_DEL_FLAGS(&expression_fields, IS_ARRAY_IMMUTABLE);
        zend_hash_destroy(&expression_fields);
        memset(&expression_fields, 0, sizeof(expression_fields));
    }
    return SUCCESS;
}

int symfony_zend_http_startup(int type, int module_number)
{
    /* Keep this table out of the startup stack. Only dl() needs a copy
     * because its handlers cannot be embedded in cached opcodes. */
    static const zend_function_entry entries[] = {
        /* The frameless backtrace omits SensitiveParameter redaction.
         * Keep ordinary Zend frames for helpers that can raise diagnostics
         * from parameter parsing, array access or URL conversion. */
        ZEND_RAW_FENTRY("symfony_rust_url_plan", zif_symfony_rust_url_plan,
            url_plan_args, 0, url_plan_direct, NULL)
        ZEND_FE(symfony_rust_url_route, url_route_args)
        ZEND_FE(symfony_rust_limiter_reset, limiter_sources_args)
        ZEND_FE(symfony_rust_header_utils_map, header_map_args)
        ZEND_FE(symfony_rust_stack_lookup, stack_lookup_args)
        ZEND_RAW_FENTRY("symfony_rust_stack_pop", zif_symfony_rust_stack_pop,
            stack_pop_args, 0, stack_pop_direct, NULL)
        ZEND_FE(symfony_rust_stack_head, stack_head_args)
        ZEND_RAW_FENTRY("symfony_rust_stack_reset", zif_symfony_rust_stack_reset,
            stack_reset_args, 0, stack_reset_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_stack_read", zif_symfony_rust_stack_read,
            stack_method_args, 0, stack_read_direct, NULL)
        ZEND_FE(symfony_rust_stack_seed, stack_seed_args)
        ZEND_RAW_FENTRY("symfony_rust_stack_ready_session", zif_symfony_rust_stack_ready_session,
            stack_session_args, 0, stack_session_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_session_ready", zif_symfony_rust_session_ready,
            session_ready_args, 0, session_ready_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_session_cookies", zif_symfony_rust_session_cookies,
            session_cookies_args, 0, session_cookies_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_session_target", zif_symfony_rust_session_target,
            session_target_args, 0, session_target_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_session_get", zif_symfony_rust_session_get,
            session_adapter_args, 0, session_get_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_session_has", zif_symfony_rust_session_has,
            request_bool_args, 0, session_has_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_stack_get_session", zif_symfony_rust_stack_get_session,
            session_adapter_args, 0, stack_get_session_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_stack_session_target", zif_symfony_rust_stack_session_target,
            stack_session_target_args, 0, stack_session_target_direct, NULL)
        ZEND_FE(symfony_rust_session_present, session_present_args)
        ZEND_RAW_FENTRY("symfony_rust_mime_list", zif_symfony_rust_mime_list,
            mime_list_args, 0, mime_list_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_mime_write", zif_symfony_rust_mime_write,
            request_bool_args, 0, mime_write_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_mime_row", zif_symfony_rust_mime_row,
            mime_row_args, 0, symfony_mime_row_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_mime_first", zif_symfony_rust_mime_first,
            mime_read_args, 0, mime_first_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_mime_all", zif_symfony_rust_mime_all,
            mime_read_args, 0, mime_all_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_format_read", zif_symfony_rust_format_read,
            format_read_args, 0, format_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_format_subtype", zif_symfony_rust_format_subtype,
            format_read_args, 0, format_subtype_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_suffix_read", zif_symfony_rust_suffix_read,
            suffix_read_args, 0, symfony_suffix_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_preferred_read", zif_symfony_rust_preferred_read,
            preferred_read_args, 0, preferred_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_language_read", zif_symfony_rust_language_read,
            language_read_args, 0, language_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_preference_read", zif_symfony_rust_preference_read,
            preference_read_args, 0, preference_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_accept_read", zif_symfony_rust_accept_read,
            accept_read_args, 0, accept_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_path_read", zif_symfony_rust_path_read,
            path_read_args, 0, path_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_query_normalize", zif_symfony_rust_query_normalize,
            query_normalize_args, 0, query_normalize_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_body_decode", zif_symfony_rust_body_decode,
            body_decode_args, 0, body_decode_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_request_string", zif_symfony_rust_request_string,
            request_string_args, 0, request_string_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_request_list", zif_symfony_rust_request_list,
            request_array_args, 0, request_list_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_request_predicate", zif_symfony_rust_request_predicate,
            request_bool_args, 0, request_predicate_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_suffix_resolve", zif_symfony_rust_suffix_resolve,
            suffix_adapter_args, 0, suffix_adapter_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_resolve", zif_symfony_rust_route_resolve,
            format_adapter_args, 0, route_adapter_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_preferred_resolve", zif_symfony_rust_preferred_resolve,
            format_adapter_args, 0, preferred_adapter_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_locale_write", zif_symfony_rust_locale_write,
            locale_adapter_args, 0, locale_set_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_locale_write_default", zif_symfony_rust_locale_write_default,
            locale_adapter_args, 0, locale_set_default_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_request_inherit_format", zif_symfony_rust_request_inherit_format,
            inherit_format_args, 0, symfony_request_inherit_format_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_format", zif_symfony_rust_route_format,
            route_format_args, 0, route_format_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_locale_default", zif_symfony_rust_locale_default,
            locale_default_args, 0, locale_default_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_redirected", zif_symfony_rust_response_redirected,
            status_redirect_args, 0, response_redirected_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_test", zif_symfony_rust_response_test,
            response_test_args, 0, response_test_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_reason", zif_symfony_rust_response_reason,
            response_reason_args, 0, response_reason_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_initial", zif_symfony_rust_response_initial,
            response_initial_args, 0, response_initial_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_case", zif_symfony_rust_response_case,
            response_case_args, 0, response_case_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_policy", zif_symfony_rust_response_policy,
            response_policy_args, 0, response_policy_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_change", zif_symfony_rust_response_change,
            response_change_args, 0, response_change_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_header_drop", zif_symfony_rust_header_drop,
            header_drop_args, 0, header_drop_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_write", zif_symfony_rust_response_write,
            response_change_args, 0, response_write_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_conditional", zif_symfony_rust_response_conditional,
            response_conditional_args, 0, response_conditional_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_date_input", zif_symfony_rust_response_date_input,
            response_date_input_args, 0, response_date_input_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_default_type", zif_symfony_rust_response_default_type,
            response_default_type_args, 0, response_default_type_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_age", zif_symfony_rust_response_age,
            response_age_args, 0, response_age_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_prepared", zif_symfony_rust_response_prepared,
            response_prepared_args, 0, response_prepared_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_response_json_type", zif_symfony_rust_response_json_type,
            response_json_type_args, 0, response_json_type_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_render_text", zif_symfony_rust_render_text,
            render_text_args, 0, render_text_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_body_read", zif_symfony_rust_body_read,
            body_read_args, 0, body_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_network_read", zif_symfony_rust_network_read,
            network_read_args, 0, network_read_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_network_reads", zif_symfony_rust_network_reads,
            network_reads_args, 0, network_reads_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parse_globals", zif_symfony_rust_parse_globals,
            parse_globals_args, 0, parse_globals_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_http_method", zif_symfony_rust_http_method,
            http_method_args, 0, http_method_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_http_method_test", zif_symfony_rust_http_method_test,
            http_method_test_args, 0, http_method_test_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_header_values", zif_symfony_rust_header_values,
            parameter_array_args, 0, header_values_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_header_exists", zif_symfony_rust_header_exists,
            bag_contains_args, 0, header_exists_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_header_first", zif_symfony_rust_header_first,
            parameter_value_args, 0, header_first_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_header_includes", zif_symfony_rust_header_includes,
            header_includes_args, 0, header_includes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_bag_contains", zif_symfony_rust_bag_contains,
            bag_contains_args, 0, bag_contains_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_array", zif_symfony_rust_parameter_array,
            parameter_array_args, 0, parameter_array_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_order", zif_symfony_rust_route_order,
            route_order_args, 0, route_order_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_static_prefix", zif_symfony_rust_route_static_prefix,
            route_static_prefix_args, 0, route_static_prefix_direct, NULL)
        ZEND_FE(symfony_rust_route_entry, route_entry_args)
        ZEND_RAW_FENTRY("symfony_rust_route_static_conflict", zif_symfony_rust_route_static_conflict,
            route_static_conflict_args, 0, route_static_conflict_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_hostless", zif_symfony_rust_route_hostless,
            route_hostless_args, 0, route_hostless_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_cache_export", zif_symfony_rust_route_cache_export,
            route_cache_export_args, 0, route_cache_export_direct, NULL)
        ZEND_FE(symfony_rust_route_common_prefix, route_common_prefix_args)
        ZEND_FE(symfony_rust_route_prefix_candidate, route_prefix_candidate_args)
        ZEND_FE(symfony_rust_route_expression, route_expression_args)
        ZEND_FE(symfony_rust_route_default_pattern, route_default_pattern_args)
        ZEND_RAW_FENTRY("symfony_rust_route_capture_groups", zif_symfony_rust_route_capture_groups,
            route_requirement_args, 0, route_capture_groups_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_requirement", zif_symfony_rust_route_requirement,
            route_requirement_args, 0, route_requirement_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_methods", zif_symfony_rust_route_methods,
            route_rules_args, 0, route_methods_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_schemes", zif_symfony_rust_route_schemes,
            route_rules_args, 0, route_schemes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_controller_attribute", zif_symfony_rust_controller_attribute,
            controller_attribute_args, 0, controller_attribute_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_resolve_attributes", zif_symfony_rust_resolve_attributes,
            resolve_attributes_args, 0, resolve_attributes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_resolve_plain_arguments", zif_symfony_rust_resolve_plain_arguments,
            resolve_attributes_args, 0, resolve_plain_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_argument_attribute", zif_symfony_rust_argument_attribute,
            argument_attribute_args, 0, argument_attribute_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_variadic_attribute", zif_symfony_rust_variadic_attribute,
            argument_value_args, 0, variadic_attribute_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_named_arguments", zif_symfony_rust_named_arguments,
            named_arguments_args, 0, named_arguments_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_cached_parameters", zif_symfony_rust_cached_parameters,
            cached_parameters_args, 0, cached_parameters_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_argument_metadata", zif_symfony_rust_argument_metadata,
            argument_metadata_args, 0, argument_metadata_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_export", zif_symfony_rust_definition_export,
            export_properties_args, 0, definition_export_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_reference_export", zif_symfony_rust_reference_export,
            export_properties_args, 0, reference_export_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_alias_export", zif_symfony_rust_alias_export,
            export_properties_args, 0, alias_export_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_argument_export", zif_symfony_rust_argument_export,
            export_properties_args, 0, argument_export_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_inherit", zif_symfony_rust_definition_inherit,
            definition_inherit_args, 0, definition_inherit_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_class_resolution", zif_symfony_rust_class_resolution,
            definition_visibility_args, 0, class_resolution_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_visibility", zif_symfony_rust_definition_visibility,
            definition_visibility_args, 0, definition_visibility_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_attribute_targets", zif_symfony_rust_attribute_targets,
            attribute_targets_args, 0, attribute_targets_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_attribute_registration", zif_symfony_rust_attribute_registration,
            attribute_definition_args, 0, attribute_registration_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_attribute_recursive", zif_symfony_rust_attribute_recursive,
            attribute_definition_args, 0, attribute_recursive_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_attribute_lookup", zif_symfony_rust_attribute_lookup,
            attribute_lookup_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_autoconfigure", zif_symfony_rust_autoconfigure,
            autoconfigure_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_rule_lists", zif_symfony_rust_rule_lists,
            autoconfigure_wrap_args, 0, rule_lists_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_rule_tags", zif_symfony_rust_rule_tags,
            autoconfigure_tags_args, 0, rule_tags_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_autowire_type", zif_symfony_rust_autowire_type,
            autowire_name_args, 0, autowire_type_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_autowire_target", zif_symfony_rust_autowire_target,
            autowire_name_args, 0, autowire_target_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_autowire_common", zif_symfony_rust_autowire_common,
            autowire_common_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_autowire_alias", zif_symfony_rust_autowire_alias,
            autowire_alias_args, 0, autowire_alias_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_id", zif_symfony_rust_definition_id,
            definition_id_args, 0, definition_id_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_find_definition", zif_symfony_rust_find_definition,
            find_definition_args, 0, find_definition_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_keys", zif_symfony_rust_config_keys,
            config_keys_args, 0, config_keys_direct, NULL)
        ZEND_FE(symfony_rust_config_group, config_group_args)
        ZEND_RAW_FENTRY("symfony_rust_config_defaults", zif_symfony_rust_config_defaults,
            config_defaults_args, 0, config_defaults_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_finalize", zif_symfony_rust_config_finalize,
            config_finalize_args, 0, config_complete_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_fresh", zif_symfony_rust_config_fresh,
            config_fresh_args, 0, config_fresh_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_composer_candidates", zif_symfony_rust_composer_candidates,
            composer_candidates_args, 0, composer_candidates_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_tracking", zif_symfony_rust_config_tracking,
            config_tracking_args, 0, config_tracking_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_cached_entry", zif_symfony_rust_cached_entry,
            cached_entry_args, 0, cached_entry_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_directory_times", zif_symfony_rust_directory_times,
            directory_times_args, 0, directory_times_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_directory_files", zif_symfony_rust_directory_files,
            directory_files_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_class_files", zif_symfony_rust_class_files,
            class_files_args, 0, class_files_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_values", zif_symfony_rust_config_values,
            config_values_args, 0, config_values_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_prototype", zif_symfony_rust_config_prototype,
            config_prototype_args, 0, config_prototype_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_prototype_defaults", zif_symfony_rust_config_prototype_defaults,
            config_prototype_defaults_args, 0, config_prototype_defaults_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_prototype_final", zif_symfony_rust_config_prototype_final,
            config_values_args, 0, config_prototype_final_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_append", zif_symfony_rust_config_append,
            config_merge_args, 0, config_append_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_xml", zif_symfony_rust_config_xml,
            config_xml_args, 0, config_xml_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_config_merge", zif_symfony_rust_config_merge,
            config_merge_args, 0, config_merge_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_no_preload", zif_symfony_rust_no_preload,
            no_preload_args, 0, no_preload_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_hot_path", zif_symfony_rust_hot_path,
            hot_path_args, 0, hot_path_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_subscriber_type", zif_symfony_rust_subscriber_type,
            subscriber_type_args, 0, subscriber_type_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_subscriber_name", zif_symfony_rust_subscriber_name,
            autowire_name_args, 0, subscriber_name_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_factory_builder_cycle", zif_symfony_rust_factory_builder_cycle,
            factory_builder_cycle_args, 0, factory_builder_cycle_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_callable_idle", zif_symfony_rust_callable_idle,
            callable_idle_args, 0, callable_idle_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_callable_methods", zif_symfony_rust_callable_methods,
            callable_methods_args, 0, callable_methods_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_callable_declarations", zif_symfony_rust_callable_declarations,
            callable_declarations_args, 0, callable_declarations_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_callable_scalars", zif_symfony_rust_callable_scalars,
            callable_scalars_args, 0, callable_scalars_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_decorator_candidate", zif_symfony_rust_decorator_candidate,
            attribute_definition_args, 0, decorator_candidate_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_decorator_attributes", zif_symfony_rust_decorator_attributes,
            decorator_attributes_args, 0, decorator_attributes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_decorator_constraints", zif_symfony_rust_decorator_constraints,
            decorator_constraints_args, 0, decorator_constraints_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tag_decorator_mode", zif_symfony_rust_tag_decorator_mode,
            tag_decorator_mode_args, 0, tag_decorator_mode_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tag_decorator_reusable", zif_symfony_rust_tag_decorator_reusable,
            tag_decorator_reusable_args, 0, tag_decorator_reusable_direct, NULL)
        ZEND_FE(symfony_rust_decorator_bindings, decorator_bindings_args)
        ZEND_RAW_FENTRY("symfony_rust_decorator_stacks", zif_symfony_rust_decorator_stacks,
            decorator_stacks_args, 0, decorator_stacks_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_decorator_stack", zif_symfony_rust_decorator_stack,
            decorator_stack_args, 0, decorator_stack_direct, NULL)
        ZEND_FE(symfony_rust_placeholder_parameters, placeholder_parameters_args)
        ZEND_FE(symfony_rust_placeholder_bindings, placeholder_bindings_args)
        ZEND_RAW_FENTRY("symfony_rust_placeholder_values", zif_symfony_rust_placeholder_values,
            placeholder_values_args, 0, placeholder_values_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_processor_types", zif_symfony_rust_processor_types,
            processor_types_args, 0, processor_types_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_missing_dependencies", zif_symfony_rust_missing_dependencies,
            missing_dependencies_args, 0, missing_dependencies_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_missing_alias", zif_symfony_rust_missing_alias,
            missing_alias_args, 0, missing_alias_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_alias_removal", zif_symfony_rust_alias_removal,
            alias_removal_args, 0, alias_removal_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_abstract_removal", zif_symfony_rust_abstract_removal,
            abstract_removal_args, 0, abstract_removal_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_plain_abstract", zif_symfony_rust_plain_abstract,
            plain_abstract_args, 0, plain_abstract_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_lazy_proxy_target", zif_symfony_rust_lazy_proxy_target,
            lazy_proxy_target_args, 0, lazy_proxy_target_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_required_walk", zif_symfony_rust_required_walk,
            tagged_iterator_walk_args, 0, required_walk_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_autowire_inline_walk", zif_symfony_rust_autowire_inline_walk,
            tagged_iterator_walk_args, 0, autowire_inline_walk_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_autowire_inline", zif_symfony_rust_autowire_inline,
            autowire_inline_args, 0, autowire_inline_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_required_members", zif_symfony_rust_required_members,
            required_members_args, 0, required_members_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_iterator_walk", zif_symfony_rust_tagged_iterator_walk,
            tagged_iterator_walk_args, 0, tagged_iterator_walk_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_subscriber_walk", zif_symfony_rust_subscriber_walk,
            subscriber_walk_args, 0, subscriber_walk_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_errors", zif_symfony_rust_definition_errors,
            definition_errors_args, 0, definition_errors_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_private_references", zif_symfony_rust_private_references,
            private_references_args, 0, private_references_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_subscriber_plan", zif_symfony_rust_subscriber_plan,
            subscriber_plan_args, 0, subscriber_plan_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_inline_leaf", zif_symfony_rust_inline_leaf, inline_leaf_args, 0, inline_leaf_direct, NULL)
        ZEND_FE(symfony_rust_inline_service, inline_service_args)
        ZEND_FE(symfony_rust_inline_roots, inline_roots_args)
        ZEND_FE(symfony_rust_invalid_references, invalid_references_args)
        ZEND_RAW_FENTRY("symfony_rust_build_parameters", zif_symfony_rust_build_parameters,
            build_parameters_args, 0, build_parameters_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_plain_log", zif_symfony_rust_plain_log,
            plain_log_args, 0, plain_log_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_pass_resource_plan", zif_symfony_rust_pass_resource_plan,
            compiler_passes_args, 0, pass_resource_plan_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_next_resource", zif_symfony_rust_next_resource,
            next_resource_args, 0, next_resource_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_reusable_pass_resource", zif_symfony_rust_reusable_pass_resource,
            reusable_pass_resource_args, 0, reusable_pass_resource_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_connected_definitions", zif_symfony_rust_connected_definitions,
            connected_definitions_args, 0, connected_definitions_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_references", zif_symfony_rust_definition_references,
            definition_references_args, 0, definition_references_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_alias_order", zif_symfony_rust_alias_order,
            alias_order_args, 0, alias_order_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_alias_replacement", zif_symfony_rust_alias_replacement,
            alias_replacement_args, 0, alias_replacement_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_required_references", zif_symfony_rust_required_references,
            required_references_args, 0, required_references_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_service_alternatives", zif_symfony_rust_service_alternatives,
            service_alternatives_args, 0, service_alternatives_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_reference_analysis", zif_symfony_rust_reference_analysis,
            reference_analysis_args, 0, reference_analysis_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_clear_graph", zif_symfony_rust_clear_graph,
            clear_graph_args, 0, clear_graph_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_connect_aliases", zif_symfony_rust_connect_aliases,
            connect_aliases_args, 0, connect_aliases_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_connect_references", zif_symfony_rust_connect_references,
            connect_references_args, 0, connect_references_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_reference_cycles", zif_symfony_rust_reference_cycles,
            reference_cycles_args, 0, reference_cycles_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_runtime_resolution", zif_symfony_rust_runtime_resolution,
            runtime_resolution_args, 0, runtime_resolution_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_expression_arguments", zif_symfony_rust_expression_arguments,
            expression_arguments_args, 0, expression_arguments_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_runtime_locators", zif_symfony_rust_runtime_locators,
            runtime_locators_args, 0, runtime_locators_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_runtime_arguments", zif_symfony_rust_runtime_arguments,
            runtime_arguments_args, 0, runtime_arguments_direct, NULL)
        ZEND_FE(symfony_rust_runtime_receivers, runtime_receivers_args)
        ZEND_RAW_FENTRY("symfony_rust_constructor_keys", zif_symfony_rust_constructor_keys,
            constructor_keys_args, 0, constructor_keys_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_runtime_withers", zif_symfony_rust_runtime_withers,
            runtime_withers_args, 0, runtime_withers_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_runtime_setter", zif_symfony_rust_runtime_setter,
            runtime_setter_args, 0, runtime_setter_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_extension_overrides", zif_symfony_rust_extension_overrides,
            extension_overrides_args, 0, extension_overrides_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_behavior_tags", zif_symfony_rust_behavior_tags,
            behavior_tags_args, 0, behavior_tags_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_service_tag_names", zif_symfony_rust_service_tag_names,
            service_tag_names_args, 0, service_tag_names_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_listed_service_ids", zif_symfony_rust_listed_service_ids,
            listed_service_ids_args, 0, listed_service_ids_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_bulk_definitions", zif_symfony_rust_bulk_definitions,
            bulk_definitions_args, 0, bulk_definitions_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_alias_imports", zif_symfony_rust_alias_imports,
            alias_imports_args, 0, alias_imports_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_imports", zif_symfony_rust_definition_imports,
            definition_imports_args, 0, definition_imports_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_extension_merge", zif_symfony_rust_extension_merge,
            extension_merge_args, 0, extension_merge_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_extension_passes", zif_symfony_rust_extension_passes,
            extension_passes_args, 0, extension_passes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_compiler_passes", zif_symfony_rust_compiler_passes,
            compiler_passes_args, 0, compiler_passes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_factory_class", zif_symfony_rust_factory_class,
            factory_class_args, 0, factory_class_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_decorator_arguments", zif_symfony_rust_decorator_arguments,
            decorator_arguments_args, 0, decorator_arguments_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_decorator_transfer", zif_symfony_rust_decorator_transfer,
            decorator_transfer_args, 0, decorator_transfer_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_decorator_order", zif_symfony_rust_decorator_order,
            decorator_order_args, 0, decorator_order_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_entry", zif_symfony_rust_tagged_entry,
            tagged_entry_args, 0, tagged_entry_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_order", zif_symfony_rust_tagged_order,
            tagged_order_args, 0, tagged_order_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_references", zif_symfony_rust_tagged_references,
            tagged_order_args, 0, tagged_references_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_class_map", zif_symfony_rust_tagged_class_map,
            tagged_order_args, 0, tagged_class_map_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_services", zif_symfony_rust_tagged_services,
            tagged_services_args, 0, tagged_services_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_resources", zif_symfony_rust_tagged_resources,
            tagged_services_args, 0, tagged_resources_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_locator_leaf", zif_symfony_rust_locator_leaf,
            locator_leaf_args, 0, locator_leaf_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_locator_keys", zif_symfony_rust_locator_keys,
            locator_keys_args, 0, locator_keys_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_binding_leaf", zif_symfony_rust_binding_leaf,
            checked_arguments_args, 0, binding_leaf_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_inherited_methods", zif_symfony_rust_inherited_methods,
            inherited_methods_args, 0, inherited_methods_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_alias_entries", zif_symfony_rust_alias_entries,
            alias_entries_args, 0, alias_entries_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_inline_graph", zif_symfony_rust_inline_graph,
            inline_graph_args, 0, inline_graph_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_constructor_arguments", zif_symfony_rust_constructor_arguments,
            constructor_arguments_args, 0, constructor_arguments_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_inline_variables", zif_symfony_rust_inline_variables,
            inline_variables_args, 0, inline_variables_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_service_call", zif_symfony_rust_service_call,
            service_call_args, 0, service_call_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_container_header", zif_symfony_rust_container_header,
            container_header_args, 0, container_header_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_block", zif_symfony_rust_parameter_block,
            parameter_block_args, 0, parameter_block_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_defaults", zif_symfony_rust_parameter_defaults,
            parameter_defaults_args, 0, parameter_defaults_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_dump", zif_symfony_rust_parameter_dump,
            parameter_dump_args, 0, parameter_dump_direct, NULL)
        ZEND_FE(symfony_rust_parameter_export, parameter_export_args)
        ZEND_RAW_FENTRY("symfony_rust_parameter_metadata", zif_symfony_rust_parameter_metadata,
            parameter_metadata_args, 0, parameter_metadata_direct, NULL)
        ZEND_FE(symfony_rust_array_dump, array_dump_args)
        ZEND_RAW_FENTRY("symfony_rust_closure_dump", zif_symfony_rust_closure_dump,
            closure_dump_args, 0, closure_dump_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_env_closure_dump", zif_symfony_rust_env_closure_dump,
            env_closure_dump_args, 0, env_closure_dump_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_iterator_dump", zif_symfony_rust_iterator_dump,
            iterator_dump_args, 0, iterator_dump_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_expression_dump", zif_symfony_rust_expression_dump,
            expression_dump_args, 0, expression_dump_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_locator_dump", zif_symfony_rust_locator_dump,
            locator_dump_args, 0, locator_dump_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_service_conditionals", zif_symfony_rust_service_conditionals,
            service_conditionals_args, 0, service_conditionals_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_object_factory", zif_symfony_rust_object_factory,
            object_factory_args, 0, object_factory_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_preload_classes", zif_symfony_rust_preload_classes,
            preload_classes_args, 0, preload_classes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_dumper_text", zif_symfony_rust_dumper_text,
            dumper_text_args, 0, dumper_text_direct, NULL)
        ZEND_FE(symfony_rust_literal_builtins, literal_builtins_args)
        ZEND_FE(symfony_rust_include_builtins, literal_builtins_args)
        ZEND_RAW_FENTRY("symfony_rust_service_includes", zif_symfony_rust_service_includes,
            service_includes_args, 0, service_includes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_function_configurator", zif_symfony_rust_function_configurator,
            function_configurator_args, 0, function_configurator_direct, NULL)
        ZEND_FE(symfony_rust_service_configurator, service_setup_args)
        ZEND_RAW_FENTRY("symfony_rust_service_accessor", zif_symfony_rust_service_accessor,
            service_accessor_args, 0, service_accessor_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_unshared_factory", zif_symfony_rust_unshared_factory,
            unshared_factory_args, 0, unshared_factory_direct, NULL)
        ZEND_FE(symfony_rust_proxy_factory, proxy_factory_args)
        ZEND_RAW_FENTRY("symfony_rust_service_class", zif_symfony_rust_service_class,
            service_class_args, 0, service_class_direct, NULL)
        ZEND_FE(symfony_rust_service_header, service_header_args)
        ZEND_RAW_FENTRY("symfony_rust_service_block", zif_symfony_rust_service_block,
            service_block_args, 0, service_block_direct, NULL)
        ZEND_FE(symfony_rust_circular_methods, circular_methods_args)
        ZEND_RAW_FENTRY("symfony_rust_simple_root", zif_symfony_rust_simple_root,
            simple_root_args, 0, simple_root_direct, NULL)
        ZEND_FE(symfony_rust_service_methods, service_setup_args)
        ZEND_FE(symfony_rust_service_properties, service_setup_args)
        ZEND_RAW_FENTRY("symfony_rust_instance_binding", zif_symfony_rust_instance_binding,
            instance_binding_args, 0, instance_binding_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_instance_expression", zif_symfony_rust_instance_expression,
            instance_expression_args, 0, instance_expression_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_instance_guard", zif_symfony_rust_instance_guard,
            instance_guard_args, 0, instance_guard_direct, NULL)
        ZEND_FE(symfony_rust_instance_sharing, instance_sharing_args)
        ZEND_FE(symfony_rust_instance_statement, instance_statement_args)
        ZEND_RAW_FENTRY("symfony_rust_directory_plan", zif_symfony_rust_directory_plan,
            directory_plan_args, 0, directory_plan_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_relative_path", zif_symfony_rust_relative_path,
            relative_path_args, 0, relative_path_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_literal_class", zif_symfony_rust_literal_class,
            literal_class_args, 0, literal_class_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_proxy_candidates", zif_symfony_rust_proxy_candidates,
            proxy_candidates_args, 0, proxy_candidates_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_trivial_instance", zif_symfony_rust_trivial_instance,
            trivial_instance_args, 0, trivial_instance_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_synthetic_entries", zif_symfony_rust_synthetic_entries,
            synthetic_entries_args, 0, synthetic_entries_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_private_ids", zif_symfony_rust_private_ids,
            private_ids_args, 0, private_ids_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_finalize_ids", zif_symfony_rust_finalize_ids,
            finalize_ids_args, 0, finalize_ids_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_removed_entries", zif_symfony_rust_removed_entries,
            removed_entries_args, 0, removed_entries_direct, NULL)
        ZEND_FE(symfony_rust_factory_entries, factory_entries_args)
        ZEND_RAW_FENTRY("symfony_rust_factory_tables", zif_symfony_rust_factory_tables,
            factory_tables_args, 0, factory_tables_direct, NULL)
        ZEND_FE(symfony_rust_dumper_method, dumper_method_args)
        ZEND_RAW_FENTRY("symfony_rust_dumper_variable", zif_symfony_rust_dumper_variable,
            dumper_variable_args, 0, dumper_variable_direct, NULL)
        ZEND_FE(symfony_rust_order_constraints, order_constraints_args)
        ZEND_FE(symfony_rust_service_binding, service_binding_args)
        ZEND_RAW_FENTRY("symfony_rust_positional_definition", zif_symfony_rust_positional_definition,
            checked_arguments_args, 0, positional_definition_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_arguments", zif_symfony_rust_definition_arguments,
            named_arguments_args, 0, definition_arguments_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_checked_arguments", zif_symfony_rust_checked_arguments,
            checked_arguments_args, 0, checked_arguments_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_checked_references", zif_symfony_rust_checked_references,
            checked_references_args, 0, checked_references_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_reference_skip", zif_symfony_rust_reference_skip,
            reference_skip_args, 0, reference_skip_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_calls", zif_symfony_rust_definition_calls,
            definition_calls_args, 0, definition_calls_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_has", zif_symfony_rust_definition_has,
            definition_has_args, 0, definition_has_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_definition_without", zif_symfony_rust_definition_without,
            definition_without_args, 0, definition_without_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_escape", zif_symfony_rust_parameter_escape,
            parameter_quote_args, 0, parameter_escape_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_unescape", zif_symfony_rust_parameter_unescape,
            parameter_quote_args, 0, parameter_unescape_direct, NULL)
        ZEND_FE(symfony_rust_parameter_failed, parameter_failed_args)
        ZEND_RAW_FENTRY("symfony_rust_auto_alias", zif_symfony_rust_auto_alias,
            auto_alias_args, 0, auto_alias_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_walk", zif_symfony_rust_parameter_walk,
            parameter_walk_args, 0, parameter_walk_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_tokens", zif_symfony_rust_parameter_tokens,
            parameter_tokens_args, 0, parameter_tokens_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_factory_begin", zif_symfony_rust_factory_begin,
            factory_begin_args, 0, factory_begin_direct, NULL)
        ZEND_FE(symfony_rust_factory_types, factory_types_args)
        ZEND_FE(symfony_rust_factory_message, factory_message_args)
        ZEND_RAW_FENTRY("symfony_rust_locator_service", zif_symfony_rust_locator_service,
            locator_service_args, 0, locator_service_direct, NULL)
        ZEND_FE(symfony_rust_locator_types, locator_types_args)
        ZEND_RAW_FENTRY("symfony_rust_reset_methods", zif_symfony_rust_reset_methods,
            reset_methods_args, 0, reset_methods_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_tagged_reset", zif_symfony_rust_tagged_reset,
            tagged_reset_args, 0, tagged_reset_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_container_reset", zif_symfony_rust_container_reset,
            container_reset_args, 0, container_reset_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_container_service", zif_symfony_rust_container_service,
            container_service_args, 0, container_service_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_container_available", zif_symfony_rust_container_available,
            container_available_args, 0, container_available_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_exception_status", zif_symfony_rust_exception_status,
            exception_status_args, 0, exception_status_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_default_argument", zif_symfony_rust_default_argument,
            default_argument_args, 0, default_argument_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_session_argument", zif_symfony_rust_session_argument,
            session_argument_args, 0, session_argument_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_request_argument", zif_symfony_rust_request_argument,
            request_argument_args, 0, request_argument_direct, NULL)
        ZEND_FE(symfony_rust_dispatch_cached, dispatch_cached_args)
        ZEND_RAW_FENTRY("symfony_rust_kernel_event_required", zif_symfony_rust_kernel_event_required,
            kernel_event_args, 0, kernel_event_required_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_plain_match", zif_symfony_rust_route_plain_match,
            route_plain_match_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_attributes", zif_symfony_rust_route_attributes,
            route_attributes_args, 0, route_attributes_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_defaults", zif_symfony_rust_route_defaults,
            route_defaults_args, 0, route_defaults_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_alias", zif_symfony_rust_route_alias,
            route_alias_args, 0, route_alias_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_values", zif_symfony_rust_route_values,
            route_values_args, 0, route_values_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_import", zif_symfony_rust_route_import,
            route_import_args, 0, route_import_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_alias_import", zif_symfony_rust_alias_import,
            alias_import_args, 0, alias_import_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_dynamic_selection", zif_symfony_rust_route_dynamic_selection,
            route_dynamic_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_path_selection", zif_symfony_rust_route_path_selection,
            route_path_selection_args, 0, route_path_selection_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_host_selection", zif_symfony_rust_route_host_selection,
            route_static_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_static_selection", zif_symfony_rust_route_static_selection,
            route_static_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_scheme", zif_symfony_rust_route_scheme,
            route_scheme_args, 0, route_scheme_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_method", zif_symfony_rust_route_method,
            route_method_args, 0, route_method_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_prefix", zif_symfony_rust_route_prefix,
            route_prefix_args, 0, route_prefix_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_slash", zif_symfony_rust_route_slash,
            route_slash_args, 0, route_slash_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_filter_query", zif_symfony_rust_route_filter_query,
            route_filter_query_args, 0, route_filter_query_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_parameter_slot", zif_symfony_rust_route_parameter_slot,
            route_parameter_slot_args, 0, route_parameter_slot_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_context_path", zif_symfony_rust_route_context_path,
            route_context_path_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_optional_path", zif_symfony_rust_route_optional_path,
            route_optional_path_args, 0, route_optional_path_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_validation_pattern", zif_symfony_rust_route_validation_pattern,
            route_validation_pattern_args, 0, route_validation_pattern_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_authority", zif_symfony_rust_route_authority,
            route_authority_args, 0, NULL, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_static_url", zif_symfony_rust_route_static_url,
            route_static_url_args, 0, route_static_url_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_scalar_parameters", zif_symfony_rust_route_scalar_parameters,
            route_scalar_parameters_args, 0, route_scalar_parameters_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_encode", zif_symfony_rust_route_encode,
            route_encode_args, 0, route_encode_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_encode_path", zif_symfony_rust_route_encode_path,
            route_encode_path_args, 0, route_encode_path_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_localized", zif_symfony_rust_route_localized,
            route_localized_args, 0, route_localized_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_localized_object", zif_symfony_rust_route_localized_object,
            route_localized_object_args, 0, route_localized_object_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_host", zif_symfony_rust_route_host,
            route_path_args, 0, route_host_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_route_path", zif_symfony_rust_route_path,
            route_path_args, 0, route_path_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_parameter_value", zif_symfony_rust_parameter_value,
            parameter_value_args, 0, parameter_value_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_input_scalar", zif_symfony_rust_input_scalar,
            parameter_value_args, 0, input_scalar_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_bag_integer", zif_symfony_rust_bag_integer,
            parameter_value_args, 0, bag_integer_direct, NULL)
        ZEND_FE(symfony_rust_parameter_contains, parameter_contains_args)
        ZEND_RAW_FENTRY("symfony_rust_matcher_run", zif_symfony_rust_matcher_run,
            matcher_run_args, 0, matcher_run_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_matcher_compare", zif_symfony_rust_matcher_compare,
            matcher_compare_args, 0, matcher_compare_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_cache_target", zif_symfony_rust_cache_target,
            cache_target_args, 0, cache_target_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_matcher_path", zif_symfony_rust_matcher_path,
            matcher_path_args, 0, matcher_path_direct, NULL)
        ZEND_RAW_FENTRY("symfony_rust_matcher_decode", zif_symfony_rust_matcher_decode,
            matcher_decode_args, 0, matcher_decode_direct, NULL)
        ZEND_FE(symfony_rust_url_directory, url_directory_args)
        ZEND_FE(symfony_rust_url_suffix, url_suffix_args)
        ZEND_FE(symfony_rust_request_bags, request_bag_args)
        ZEND_FE(symfony_rust_request_replacements, request_bag_args)
        ZEND_RAW_FENTRY("symfony_rust_matcher_direct", zif_symfony_rust_matcher_direct,
            matcher_direct_args, 0, matcher_direct_calls, NULL)
        ZEND_FE(symfony_rust_matcher_values, matcher_values_args)
        ZEND_FE_END
    };
    request_checks[SF_METHOD_EXACT] = zend_string_init_interned(ZEND_STRL("exact"), true);
    request_checks[SF_METHOD_SAFE] = zend_string_init_interned(ZEND_STRL("safe"), true);
    request_checks[SF_METHOD_IDEMPOTENT] = zend_string_init_interned(ZEND_STRL("idempotent"), true);
    request_checks[SF_METHOD_CACHEABLE] = zend_string_init_interned(ZEND_STRL("cacheable"), true);
    (void) module_number;
    zend_function_entry *temporary = NULL;
    if (type != MODULE_PERSISTENT) {
        temporary = emalloc(sizeof(entries));
        memcpy(temporary, entries, sizeof(entries));
        for (zend_function_entry *p = temporary; p->fname; ++p) {
            p->frameless_function_infos = NULL;
        }
    }
    zend_result status = zend_register_functions(NULL, temporary ? temporary : entries, NULL, type);
    if (temporary) {
        efree(temporary);
    }
    if (status == FAILURE) {
        return FAILURE;
    }
    if (type == MODULE_PERSISTENT) {
        prepare_listing_names();
    }
    /* PHP 8.5 preload_fix_trait_methods() assumes every cloned trait
     * method has a user op_array. Use the PHP adapters for preload and dl(). */
    char *preload = NULL;
    if (type == MODULE_PERSISTENT && (cfg_get_string("opcache.preload", &preload) != SUCCESS || !preload || !*preload)) {
        /* A debug Zend VM aborts if an internal public method accepts
         * surplus positional arguments as PHP methods do. Keep the public
         * PHP adapters there. Private dispatcher calls have fixed arity. */
        if (!ZEND_DEBUG) {
            register_container_availability();
            register_response_status();
            register_directive_methods();
            register_response_cache_methods();
            register_stack_methods();
            register_limiter_reset();
        }
        register_event_methods();
        if (!ZEND_DEBUG) {
            register_locale_methods();
            register_format_methods();
            register_request_read_methods();
            register_request_data_methods();
            register_session_methods();
            register_header_constructor();
            register_parameter_constructor();
            register_parameter_methods();
            register_input_methods();
        }
    }
    zend_function *lookup = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_stack_lookup"));
    zend_string *attribute = zend_string_init_interned(ZEND_STRL("SensitiveParameter"), true);
    zend_function *reset = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_limiter_reset"));
    zend_add_parameter_attribute(reset, 0, attribute, 0);
    zend_add_parameter_attribute(reset, 1, attribute, 0);
    zend_function *map = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_header_utils_map"));
    zend_add_parameter_attribute(map, 0, attribute, 0);
    zend_function *bags = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_request_bags"));
    zend_function *replacements = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_request_replacements"));
    zend_function *inherit = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_request_inherit_format"));
    zend_add_parameter_attribute(inherit, 0, attribute, 0);
    zend_add_parameter_attribute(inherit, 1, attribute, 0);
    for (uint32_t i = 0; i < bags->common.num_args; ++i) {
        zend_add_parameter_attribute(replacements, i, attribute, 0);
        zend_add_parameter_attribute(bags, i, attribute, 0);
    }
    zend_function *route = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_url_route"));
    zend_add_parameter_attribute(route, 0, attribute, 0);
    zend_add_parameter_attribute(route, 1, attribute, 0);
    zend_function *plan = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_url_plan"));
    zend_add_parameter_attribute(plan, 0, attribute, 0);
    zend_add_parameter_attribute(plan, 1, attribute, 0);
    zend_add_parameter_attribute(lookup, 0, attribute, 0);
    zend_function *pop = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_stack_pop"));
    zend_add_parameter_attribute(pop, 0, attribute, 0);
    zend_function *head = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_stack_head"));
    zend_add_parameter_attribute(head, 0, attribute, 0);
    zend_function *seed = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_stack_seed"));
    zend_add_parameter_attribute(seed, 0, attribute, 0);
    zend_add_parameter_attribute(seed, 1, attribute, 0);
    zend_function *stack_session = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_stack_ready_session"));
    zend_add_parameter_attribute(stack_session, 0, attribute, 0);
    zend_function *session_target = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_session_target"));
    zend_add_parameter_attribute(session_target, 0, attribute, 0);
    zend_function *stack_session_target = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_stack_session_target"));
    zend_add_parameter_attribute(stack_session_target, 0, attribute, 0);
    zend_function *session_ready = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_session_ready"));
    zend_add_parameter_attribute(session_ready, 0, attribute, 0);
    zend_function *session_cookies = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_session_cookies"));
    zend_add_parameter_attribute(session_cookies, 0, attribute, 0);
    zend_function *session_present = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_session_present"));
    zend_add_parameter_attribute(session_present, 0, attribute, 0);
    zend_function *mime_row_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_mime_row"));
    zend_add_parameter_attribute(mime_row_func, 0, attribute, 0);
    zend_function *mime_first_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_mime_first"));
    zend_add_parameter_attribute(mime_first_func, 0, attribute, 0);
    zend_function *mime_all_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_mime_all"));
    zend_add_parameter_attribute(mime_all_func, 0, attribute, 0);
    zend_function *format_read_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_format_read"));
    zend_add_parameter_attribute(format_read_func, 0, attribute, 0);
    zend_function *format_subtype_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_format_subtype"));
    zend_add_parameter_attribute(format_subtype_func, 0, attribute, 0);
    zend_function *suffix_read_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_suffix_read"));
    zend_add_parameter_attribute(suffix_read_func, 0, attribute, 0);
    zend_function *preferred_read_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_preferred_read"));
    zend_add_parameter_attribute(preferred_read_func, 0, attribute, 0);
    zend_function *language = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_language_read"));
    zend_add_parameter_attribute(language, 0, attribute, 0);
    zend_add_parameter_attribute(language, 1, attribute, 0);
    zend_function *preference = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_preference_read"));
    zend_add_parameter_attribute(preference, 0, attribute, 0);
    zend_function *accept_read_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_accept_read"));
    zend_add_parameter_attribute(accept_read_func, 0, attribute, 0);
    zend_function *path = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_path_read"));
    zend_add_parameter_attribute(path, 0, attribute, 0);
    zend_add_parameter_attribute(path, 2, attribute, 0);
    zend_function *query = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_query_normalize"));
    zend_add_parameter_attribute(query, 0, attribute, 0);
    zend_function *body_decode_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_body_decode"));
    zend_add_parameter_attribute(body_decode_func, 0, attribute, 0);
    zend_function *suffix_resolve_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_suffix_resolve"));
    zend_add_parameter_attribute(suffix_resolve_func, 0, attribute, 0);
    zend_function *route_resolve_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_resolve"));
    zend_add_parameter_attribute(route_resolve_func, 0, attribute, 0);
    zend_function *preferred_resolve_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_preferred_resolve"));
    zend_add_parameter_attribute(preferred_resolve_func, 0, attribute, 0);
    zend_function *route_format_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_format"));
    zend_add_parameter_attribute(route_format_func, 0, attribute, 0);
    zend_function *locale = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_locale_default"));
    zend_add_parameter_attribute(locale, 0, attribute, 0);
    zend_function *redirected = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_redirected"));
    zend_add_parameter_attribute(redirected, 0, attribute, 0);
    zend_add_parameter_attribute(redirected, 1, attribute, 0);
    zend_function *response_test_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_test"));
    zend_add_parameter_attribute(response_test_func, 0, attribute, 0);
    zend_function *response_initial_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_initial"));
    zend_add_parameter_attribute(response_initial_func, 0, attribute, 0);
    zend_add_parameter_attribute(response_initial_func, 1, attribute, 0);
    zend_function *response_case_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_case"));
    zend_add_parameter_attribute(response_case_func, 0, attribute, 0);
    zend_function *response_policy_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_policy"));
    zend_add_parameter_attribute(response_policy_func, 0, attribute, 0);
    zend_function *response_change_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_change"));
    zend_add_parameter_attribute(response_change_func, 0, attribute, 0);
    zend_add_parameter_attribute(response_change_func, 2, attribute, 0);
    zend_add_parameter_attribute(zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_header_drop")), 0, attribute, 0);
    zend_function *cached_entry_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_cached_entry"));
    zend_add_parameter_attribute(cached_entry_func, 0, attribute, 0);
    zend_add_parameter_attribute(cached_entry_func, 1, attribute, 0);
    zend_function *response_write_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_write"));
    zend_add_parameter_attribute(response_write_func, 0, attribute, 0);
    zend_add_parameter_attribute(response_write_func, 2, attribute, 0);
    zend_function *response_conditional_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_conditional"));
    zend_add_parameter_attribute(response_conditional_func, 0, attribute, 0);
    zend_add_parameter_attribute(response_conditional_func, 1, attribute, 0);
    zend_function *response_date_input_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_date_input"));
    zend_add_parameter_attribute(response_date_input_func, 0, attribute, 0);
    zend_function *response_default_type_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_default_type"));
    zend_add_parameter_attribute(response_default_type_func, 0, attribute, 0);
    zend_add_parameter_attribute(response_default_type_func, 1, attribute, 0);
    zend_function *response_age_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_age"));
    zend_add_parameter_attribute(response_age_func, 0, attribute, 0);
    zend_function *response_prepared_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_prepared"));
    zend_add_parameter_attribute(response_prepared_func, 0, attribute, 0);
    zend_add_parameter_attribute(response_prepared_func, 1, attribute, 0);
    zend_function *response_json_type_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_response_json_type"));
    zend_add_parameter_attribute(response_json_type_func, 0, attribute, 0);
    zend_function *render = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_render_text"));
    zend_add_parameter_attribute(render, 0, attribute, 0);
    zend_function *body_read_func = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_body_read"));
    zend_add_parameter_attribute(body_read_func, 0, attribute, 0);
    zend_function *network = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_network_read"));
    zend_add_parameter_attribute(network, 0, attribute, 0);
    zend_function *network_list = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_network_reads"));
    zend_add_parameter_attribute(network_list, 0, attribute, 0);
    zend_function *empty_uploads = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_empty_uploads"));
    zend_add_parameter_attribute(empty_uploads, 0, attribute, 0);
    zend_function *globals_check = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_parse_globals"));
    zend_add_parameter_attribute(globals_check, 0, attribute, 0);
    zend_function *read_method = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_http_method"));
    zend_function *test_method = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_http_method_test"));
    zend_add_parameter_attribute(read_method, 0, attribute, 0);
    zend_add_parameter_attribute(test_method, 0, attribute, 0);
    zend_add_parameter_attribute(test_method, 2, attribute, 0);
    zend_function *write_key = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_header_write_key"));
    zend_add_parameter_attribute(write_key, 0, attribute, 0);
    zend_function *read_values = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_header_values"));
    zend_function *read_exists = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_header_exists"));
    zend_function *read_first = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_header_first"));
    zend_function *read_includes = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_header_includes"));
    for (uint32_t i = 0; i < 2; ++i) {
        zend_add_parameter_attribute(read_values, i, attribute, 0);
        zend_add_parameter_attribute(read_exists, i, attribute, 0);
    }
    for (uint32_t i = 0; i < 3; ++i) {
        zend_add_parameter_attribute(read_first, i, attribute, 0);
        zend_add_parameter_attribute(read_includes, i, attribute, 0);
    }
    zend_function *parameter_contains = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_parameter_contains"));
    zend_add_parameter_attribute(parameter_contains, 0, attribute, 0);
    zend_add_parameter_attribute(parameter_contains, 1, attribute, 0);
    zend_function *parameter_array = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_parameter_array"));
    zend_add_parameter_attribute(parameter_array, 0, attribute, 0);
    zend_add_parameter_attribute(parameter_array, 1, attribute, 0);
    zend_function *route_order_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_order"));
    zend_add_parameter_attribute(route_order_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_order_fn, 1, attribute, 0);
    for (int host = 0; host < 2; ++host) {
        unsigned char pattern[9];
        size_t length = symfony_route_terminal_pattern(pattern, host != 0);
        route_terminal_patterns[host] = zend_string_init_interned((const char *) pattern, length, true);
    }
    zend_function *route_static_prefix_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_static_prefix"));
    zend_add_parameter_attribute(route_static_prefix_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_static_prefix_fn, 1, attribute, 0);
    zend_function *route_entry_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_entry"));
    for (uint32_t i = 0; i < 5; ++i) {
        zend_add_parameter_attribute(route_entry_fn, i, attribute, 0);
    }
    zend_function *route_static_conflict_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_static_conflict"));
    zend_add_parameter_attribute(route_static_conflict_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_static_conflict_fn, 1, attribute, 0);
    zend_function *route_hostless_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_hostless"));
    zend_add_parameter_attribute(route_hostless_fn, 0, attribute, 0);
    zend_function *route_cache_export_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_cache_export"));
    zend_add_parameter_attribute(route_cache_export_fn, 0, attribute, 0);
    zend_function *route_prefix_candidate_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_prefix_candidate"));
    for (uint32_t i = 0; i < 6; ++i) {
        zend_add_parameter_attribute(route_prefix_candidate_fn, i, attribute, 0);
    }
    zend_function *route_common_prefix_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_common_prefix"));
    zend_add_parameter_attribute(route_common_prefix_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_common_prefix_fn, 1, attribute, 0);
    zend_function *route_expression_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_expression"));
    zend_add_parameter_attribute(route_expression_fn, 0, attribute, 0);
    zend_function *route_default_pattern_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_default_pattern"));
    zend_add_parameter_attribute(route_default_pattern_fn, 0, attribute, 0);
    zend_function *route_capture_groups_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_capture_groups"));
    zend_add_parameter_attribute(route_capture_groups_fn, 0, attribute, 0);
    zend_function *route_requirement_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_requirement"));
    zend_add_parameter_attribute(route_requirement_fn, 0, attribute, 0);
    zend_function *route_methods_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_methods"));
    zend_add_parameter_attribute(route_methods_fn, 0, attribute, 0);
    zend_function *route_schemes_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_schemes"));
    zend_add_parameter_attribute(route_schemes_fn, 0, attribute, 0);
    zend_function *controller_attribute_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_controller_attribute"));
    zend_add_parameter_attribute(controller_attribute_fn, 0, attribute, 0);
    zend_function *resolve_attributes_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_resolve_attributes"));
    zend_add_parameter_attribute(resolve_attributes_fn, 0, attribute, 0);
    zend_add_parameter_attribute(resolve_attributes_fn, 1, attribute, 0);
    zend_add_parameter_attribute(resolve_attributes_fn, 2, attribute, 0);
    zend_function *resolve_plain_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_resolve_plain_arguments"));
    zend_add_parameter_attribute(resolve_plain_fn, 0, attribute, 0);
    zend_add_parameter_attribute(resolve_plain_fn, 1, attribute, 0);
    zend_add_parameter_attribute(resolve_plain_fn, 2, attribute, 0);
    zend_function *argument_attribute_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_argument_attribute"));
    zend_add_parameter_attribute(argument_attribute_fn, 0, attribute, 0);
    zend_add_parameter_attribute(argument_attribute_fn, 1, attribute, 0);
    zend_function *variadic_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_variadic_attribute"));
    zend_add_parameter_attribute(variadic_fn, 0, attribute, 0);
    zend_add_parameter_attribute(variadic_fn, 1, attribute, 0);
    zend_function *request_argument_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_request_argument"));
    zend_add_parameter_attribute(request_argument_fn, 0, attribute, 0);
    zend_add_parameter_attribute(request_argument_fn, 1, attribute, 0);
    zend_function *exception_status_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_exception_status"));
    zend_add_parameter_attribute(exception_status_fn, 0, attribute, 0);
    zend_function *default_argument_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_default_argument"));
    zend_add_parameter_attribute(default_argument_fn, 0, attribute, 0);
    zend_function *argument_metadata_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_argument_metadata"));
    zend_add_parameter_attribute(argument_metadata_fn, 0, attribute, 0);
    zend_function *named_arguments_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_named_arguments"));
    zend_add_parameter_attribute(named_arguments_fn, 0, attribute, 0);
    zend_add_parameter_attribute(named_arguments_fn, 1, attribute, 0);
    zend_function *definition_arguments_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_definition_arguments"));
    zend_add_parameter_attribute(definition_arguments_fn, 0, attribute, 0);
    zend_add_parameter_attribute(definition_arguments_fn, 1, attribute, 0);
    zend_function *dumper_method_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_dumper_method"));
    zend_add_parameter_attribute(dumper_method_fn, 0, attribute, 0);
    zend_add_parameter_attribute(dumper_method_fn, 1, attribute, 0);
    zend_function *order_constraints_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_order_constraints"));
    zend_add_parameter_attribute(order_constraints_fn, 0, attribute, 0);
    zend_function *service_binding_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_service_binding"));
    zend_add_parameter_attribute(service_binding_fn, 0, attribute, 0);
    zend_function *decorator_arguments_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_decorator_arguments"));
    zend_add_parameter_attribute(decorator_arguments_fn, 0, attribute, 0);
    zend_function *decorator_transfer_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_decorator_transfer"));
    zend_add_parameter_attribute(decorator_transfer_fn, 0, attribute, 0);
    zend_function *decorator_order_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_decorator_order"));
    zend_add_parameter_attribute(decorator_order_fn, 0, attribute, 0);
    zend_function *tagged_entry_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_tagged_entry"));
    zend_add_parameter_attribute(tagged_entry_fn, 0, attribute, 0);
    zend_function *parameter_walk_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_parameter_walk"));
    zend_add_parameter_attribute(parameter_walk_fn, 0, attribute, 0);
    zend_add_parameter_attribute(parameter_walk_fn, 1, attribute, 0);
    zend_function *tagged_order_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_tagged_order"));
    zend_add_parameter_attribute(tagged_order_fn, 0, attribute, 0);
    zend_function *tagged_refs_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_tagged_references"));
    zend_add_parameter_attribute(tagged_refs_fn, 0, attribute, 0);
    zend_function *tagged_class_map_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_tagged_class_map"));
    zend_add_parameter_attribute(tagged_class_map_fn, 0, attribute, 0);
    zend_function *tag_names_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_service_tag_names"));
    zend_add_parameter_attribute(tag_names_fn, 0, attribute, 0);
    zend_function *tagged_services_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_tagged_services"));
    zend_add_parameter_attribute(tagged_services_fn, 0, attribute, 0);
    zend_function *tagged_resources_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_tagged_resources"));
    zend_add_parameter_attribute(tagged_resources_fn, 0, attribute, 0);
    zend_function *locator_keys_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_locator_keys"));
    zend_add_parameter_attribute(locator_keys_fn, 0, attribute, 0);
    zend_function *locator_leaf_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_locator_leaf"));
    zend_add_parameter_attribute(locator_leaf_fn, 0, attribute, 0);
    zend_function *cached_parameters_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_cached_parameters"));
    zend_add_parameter_attribute(cached_parameters_fn, 0, attribute, 0);
    zend_add_parameter_attribute(cached_parameters_fn, 1, attribute, 0);
    zend_function *session_argument_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_session_argument"));
    zend_add_parameter_attribute(session_argument_fn, 0, attribute, 0);
    zend_add_parameter_attribute(session_argument_fn, 1, attribute, 0);
    event_register_direct();
    zend_function *dispatch_cached_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_dispatch_cached"));
    for (uint32_t i = 0; i < 3; ++i) {
        zend_add_parameter_attribute(dispatch_cached_fn, i, attribute, 0);
    }
    zend_function *compiled_call_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_compiled_call"));
    if (compiled_call_fn) {
        compiled_call_adapter = compiled_call_fn->internal_function.handler;
        compiled_call_fn->internal_function.handler = compiled_call_direct;
        for (uint32_t i = 0; i < 3; ++i) {
            zend_add_parameter_attribute(compiled_call_fn, i, attribute, 0);
        }
    }
    zend_function *kernel_event_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_kernel_event_required"));
    zend_add_parameter_attribute(kernel_event_fn, 0, attribute, 0);
    zend_add_parameter_attribute(kernel_event_fn, 1, attribute, 0);
    zend_function *route_plain_match_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_plain_match"));
    for (uint32_t i = 0; i < 4; ++i) {
        zend_add_parameter_attribute(route_plain_match_fn, i, attribute, 0);
    }
    zend_function *route_attributes_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_attributes"));
    zend_add_parameter_attribute(route_attributes_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_attributes_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_attributes_fn, 2, attribute, 0);
    zend_function *route_defaults_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_defaults"));
    zend_add_parameter_attribute(route_defaults_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_defaults_fn, 1, attribute, 0);
    zend_function *route_alias_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_alias"));
    zend_add_parameter_attribute(route_alias_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_alias_fn, 1, attribute, 0);
    zend_function *route_values_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_values"));
    zend_add_parameter_attribute(route_values_fn, 0, attribute, 0);
    zend_function *route_dynamic_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_dynamic_selection"));
    zend_add_parameter_attribute(route_dynamic_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_dynamic_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_dynamic_fn, 2, attribute, 0);
    zend_add_parameter_attribute(route_dynamic_fn, 3, attribute, 0);
    zend_function *route_path_selection_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_path_selection"));
    zend_add_parameter_attribute(route_path_selection_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_path_selection_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_path_selection_fn, 2, attribute, 0);
    zend_function *route_host_selection_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_host_selection"));
    zend_add_parameter_attribute(route_host_selection_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_host_selection_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_host_selection_fn, 2, attribute, 0);
    zend_add_parameter_attribute(route_host_selection_fn, 3, attribute, 0);
    zend_function *route_static_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_static_selection"));
    zend_add_parameter_attribute(route_static_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_static_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_static_fn, 2, attribute, 0);
    zend_add_parameter_attribute(route_static_fn, 3, attribute, 0);
    zend_function *route_scheme_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_scheme"));
    zend_add_parameter_attribute(route_scheme_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_scheme_fn, 1, attribute, 0);
    zend_function *route_method_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_method"));
    zend_add_parameter_attribute(route_method_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_method_fn, 1, attribute, 0);
    zend_function *route_prefix_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_prefix"));
    zend_add_parameter_attribute(route_prefix_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_prefix_fn, 1, attribute, 0);
    zend_function *route_import_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_import"));
    zend_add_parameter_attribute(route_import_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_import_fn, 1, attribute, 0);
    zend_function *alias_import_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_alias_import"));
    zend_add_parameter_attribute(alias_import_fn, 0, attribute, 0);
    zend_add_parameter_attribute(alias_import_fn, 1, attribute, 0);
    zend_function *route_slash_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_slash"));
    zend_add_parameter_attribute(route_slash_fn, 0, attribute, 0);
    zend_function *route_filter_query_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_filter_query"));
    zend_add_parameter_attribute(route_filter_query_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_filter_query_fn, 0, attribute, 0);
    zend_function *route_parameter_slot_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_parameter_slot"));
    zend_add_parameter_attribute(route_parameter_slot_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_parameter_slot_fn, 2, attribute, 0);
    zend_function *route_context_path_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_context_path"));
    zend_add_parameter_attribute(route_context_path_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_context_path_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_context_path_fn, 2, attribute, 0);
    zend_add_parameter_attribute(route_context_path_fn, 3, attribute, 0);
    zend_function *route_optional_path_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_optional_path"));
    zend_add_parameter_attribute(route_optional_path_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_optional_path_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_optional_path_fn, 2, attribute, 0);
    zend_function *route_validation_pattern_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_validation_pattern"));
    zend_add_parameter_attribute(route_validation_pattern_fn, 0, attribute, 0);
    zend_function *route_authority_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_authority"));
    zend_add_parameter_attribute(route_authority_fn, 0, attribute, 0);
    zend_add_parameter_attribute(route_authority_fn, 1, attribute, 0);
    zend_add_parameter_attribute(route_authority_fn, 2, attribute, 0);
    zend_function *route_static_url_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_static_url"));
    zend_add_parameter_attribute(route_static_url_fn, 0, attribute, 0);
    zend_function *route_scalar_parameters_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_scalar_parameters"));
    zend_add_parameter_attribute(route_scalar_parameters_fn, 0, attribute, 0);
    zend_function *route_encode_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_encode"));
    zend_add_parameter_attribute(route_encode_fn, 0, attribute, 0);
    zend_function *route_encode_path_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_encode_path"));
    zend_add_parameter_attribute(route_encode_path_fn, 0, attribute, 0);
    zend_function *route_localized_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_localized"));
    zend_add_parameter_attribute(route_localized_fn, 0, attribute, 0);
    zend_function *route_localized_object_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_localized_object"));
    zend_add_parameter_attribute(route_localized_object_fn, 0, attribute, 0);
    zend_function *route_host_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_host"));
    zend_add_parameter_attribute(route_host_fn, 0, attribute, 0);
    zend_function *route_path_fn = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_route_path"));
    zend_add_parameter_attribute(route_path_fn, 0, attribute, 0);
    zend_function *bag_has = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_bag_contains"));
    zend_add_parameter_attribute(bag_has, 0, attribute, 0);
    zend_add_parameter_attribute(bag_has, 1, attribute, 0);
    zend_function *parameter_value = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_parameter_value"));
    zend_function *input_write = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_input_plain"));
    zend_add_parameter_attribute(input_write, 0, attribute, 0);
    zend_function *input_read = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_input_scalar"));
    zend_function *integer_read = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_bag_integer"));
    for (uint32_t i = 0; i < 3; ++i) {
        zend_add_parameter_attribute(parameter_value, i, attribute, 0);
        zend_add_parameter_attribute(input_read, i, attribute, 0);
        zend_add_parameter_attribute(integer_read, i, attribute, 0);
    }
    zend_function *matcher_run = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_matcher_run"));
    for (uint32_t i = 0; i < 3; ++i) {
        zend_add_parameter_attribute(matcher_run, i, attribute, 0);
    }
    zend_function *url_directory_entry = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_url_directory"));
    zend_function *url_suffix_entry = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_url_suffix"));
    for (uint32_t i = 0; i < 3; ++i) {
        zend_add_parameter_attribute(url_directory_entry, i, attribute, 0);
        zend_add_parameter_attribute(url_suffix_entry, i, attribute, 0);
    }
    zend_function *matcher_compare = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_matcher_compare"));
    zend_add_parameter_attribute(matcher_compare, 0, attribute, 0);
    zend_add_parameter_attribute(matcher_compare, 1, attribute, 0);
    zend_function *cache_target = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_cache_target"));
    zend_add_parameter_attribute(cache_target, 0, attribute, 0);
    zend_function *matcher_direct = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_matcher_direct"));
    zend_add_parameter_attribute(matcher_direct, 0, attribute, 0);
    zend_function *matcher_path = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_matcher_path"));
    zend_add_parameter_attribute(matcher_path, 0, attribute, 0);
    zend_add_parameter_attribute(matcher_path, 1, attribute, 0);
    zend_function *matcher_decode = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_matcher_decode"));
    zend_add_parameter_attribute(matcher_decode, 0, attribute, 0);
    zend_function *values = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_matcher_values"));
    for (uint32_t i = 0; i < 6; ++i) {
        zend_add_parameter_attribute(values, i, attribute, 0);
    }
    if (type == MODULE_PERSISTENT) {
        zend_hash_init(&expression_fields, 6, NULL, NULL, true);
        symfony_expression_shape(&expression_fields, true);
        if (HT_HAS_STATIC_KEYS_ONLY(&expression_fields)) {
            GC_ADD_FLAGS(&expression_fields, IS_ARRAY_IMMUTABLE);
        }
    }
    zend_string_release(attribute);
    return SUCCESS;
}
