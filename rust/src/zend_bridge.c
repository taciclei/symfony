#include <php.h>
#if PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80600 && (defined(HAVE_BUNDLED_PCRE) || __has_include(<pcre2.h>))
# include <Zend/zend_observer.h>
# include <ext/standard/basic_functions.h>
# include <ext/pcre/php_pcre.h>
# define SYMFONY_HAS_PCRE_CACHE 1
#endif
#include <Zend/zend_attributes.h>
#include <Zend/zend_closures.h>
#include <Zend/zend_execute.h>
#include <Zend/zend_frameless_function.h>
#include <Zend/zend_lazy_objects.h>

/* Zend macros are kept here; listener policy and traversal live in Rust. */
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

/* Read an array entry and its counterpart without creating a temporary PHP
 * key. Both returned values own their references across the next Zend call. */
bool symfony_zend_next_pair(const HashTable *source, const HashTable *other,
    uint32_t *position, zval *left, zval *right)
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
        ZVAL_COPY_DEREF(left, value);
        if (match) {
            ZVAL_COPY_DEREF(right, match);
        } else {
            ZVAL_NULL(right);
        }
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
bool symfony_zend_match_cached(zval *pattern, zval *subject, zval *result)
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
    php_pcre_match_impl(compiled, Z_STR_P(subject), result, NULL, false, 0, 0);
    php_pcre_pce_decref(compiled);
    return true;
#else
    (void) pattern;
    (void) subject;
    (void) result;
    return false;
#endif
}

/* Only skip a successful, bounded PCRE call when this cannot hide an
 * earlier error, a configured resource limit or an execution observer. */
bool symfony_zend_pcre_defaults(void)
{
#ifdef SYMFONY_HAS_PCRE_CACHE
    return !ZEND_OBSERVER_ENABLED && !zend_execute_internal
        && PCRE_G(error_code) == PHP_PCRE_NO_ERROR
        && PCRE_G(backtrack_limit) == 1000000 && PCRE_G(recursion_limit) == 100000;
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

static zend_always_inline void symfony_stack_select(zval *result, HashTable *requests, zend_long offset)
{
    symfony_stack_read_t read = symfony_stack_read(requests, symfony_zend_packed_values(requests), offset);
    if (read.value) {
        ZVAL_COPY_DEREF(result, (zval *) read.value);
    } else if (read.warn_if_missing) {
        ZVAL_FALSE(result);
    } else {
        ZVAL_NULL(result);
    }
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

static ZEND_FRAMELESS_FUNCTION(symfony_rust_stack_lookup, 2)
{
    zval *requests;
    zend_long offset;

    Z_FLF_PARAM_ARRAY(1, requests);
    Z_FLF_PARAM_LONG(2, offset);
    symfony_stack_select(return_value, Z_ARRVAL_P(requests), offset);
flf_clean:
    return;
}

static const zend_frameless_function_info stack_lookup_direct[] = {
    {(void *) ZEND_FRAMELESS_FUNCTION_NAME(symfony_rust_stack_lookup, 2), 2},
    {0}
};

int symfony_zend_stack_startup(int type, int module_number)
{
    /* A module loaded by dl() can disappear before the next request.
     * Only permanent handlers may be embedded in cached opcodes. */
    const zend_function_entry entries[] = {
        ZEND_RAW_FENTRY("symfony_rust_stack_lookup", zif_symfony_rust_stack_lookup,
            stack_lookup_args, 0, type == MODULE_PERSISTENT ? stack_lookup_direct : NULL, NULL)
        ZEND_FE_END
    };
    (void) module_number;
    if (zend_register_functions(NULL, entries, NULL, type) == FAILURE) {
        return FAILURE;
    }
    zend_function *lookup = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("symfony_rust_stack_lookup"));
    zend_string *attribute = zend_string_init_interned(ZEND_STRL("SensitiveParameter"), true);
    zend_add_parameter_attribute(lookup, 0, attribute, 0);
    zend_string_release(attribute);
    return SUCCESS;
}
