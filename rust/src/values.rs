use ext_php_rs::convert::{IntoZval, IntoZvalDyn};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{
    Bucket, IS_ARRAY, IS_PTR, IS_UNDEF, MAY_BE_ANY, ZEND_ACC_PRIVATE, ZEND_ACC_PROTECTED,
    ZEND_ACC_STATIC, zend_class_entry, zend_fetch_function_str, zend_hash_str_find,
    zend_property_info,
};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use std::mem::offset_of;

use crate::registry::{array, copy, key_value, pending_exception};

/// HashTable::u.flags of a list without keys.
const HASH_FLAG_PACKED: u32 = 1 << 2;

mod known;
mod layout;
mod string_slot;
pub(crate) use known::{Functions, Known, find_dotted, functions};
pub(crate) use layout::{Layout, slot};
pub(crate) use string_slot::{Probe, probe_key, string_slot};

unsafe extern "C" {
    fn symfony_zend_call_closure(
        reader: *const Zval,
        count: u32,
        arguments: *mut Zval,
        result: *mut Zval,
    ) -> bool;
    fn symfony_zend_reference_entries(
        array: *const ZendHashTable,
        mixed: *mut *const Bucket,
    ) -> *const Zval;
    fn symfony_zend_dense_buckets(array: *const ZendHashTable) -> *const Bucket;
    fn symfony_zend_bag_find(parameters: *const ZendHashTable, name: *const Zval) -> *const Zval;
    fn symfony_zend_read_field(
        receiver: *const Zval,
        class_name: *const std::ffi::c_char,
        class_length: usize,
        name: *const std::ffi::c_char,
        length: usize,
    ) -> *const Zval;
    fn symfony_zend_assign_key(array: *mut Zval, key: *mut Zval, value: *mut Zval);
    fn symfony_zend_reference(value: *mut Zval, result: *mut Zval);
}

// Invoke a scoped PHP closure with a fixed number of stack arguments.
pub(crate) fn call_closure<const N: usize>(
    reader: &Zval,
    mut args: [Zval; N],
) -> PhpResult<Option<Zval>> {
    let reader = copy(reader);
    let mut result = Zval::null();
    // SAFETY: The reader, argument copies and return slot are individually
    // rooted across this synchronous call. Zend checks the closure type and
    // resolves the receiver and scope for this invocation only.
    let called =
        unsafe { symfony_zend_call_closure(&reader, N as u32, args.as_mut_ptr(), &mut result) };
    pending_exception()?;
    Ok(called.then_some(result))
}

// Borrow from the live table until Zend copies the result. A stored null
// is a value, including when it comes through a PHP reference.
#[inline]
pub(crate) fn lookup_string<'a>(values: &'a ZendHashTable, name: &Zval) -> Option<&'a Zval> {
    // SAFETY: The lookup cannot call PHP. It returns a slot rooted by
    // values or a null pointer for a missing key.
    unsafe { symfony_zend_bag_find(values, name).as_ref() }.map(Zval::dereference)
}

#[inline]
pub(crate) fn packed(array: &ZendHashTable) -> Option<&[Zval]> {
    if array.nNumUsed == 0 {
        return Some(&[]);
    }
    // SAFETY: The flags are always initialized. A packed table without holes
    // has nNumUsed contiguous, initialized zvals. The borrowed argument roots
    // all of them, and no callbacks run during traversal.
    unsafe {
        (array.u.flags & HASH_FLAG_PACKED != 0 && array.nNumUsed == array.nNumOfElements).then(
            || std::slice::from_raw_parts(array.__bindgen_anon_1.arPacked, array.nNumUsed as usize),
        )
    }
}

// No callbacks or mutations of the input are allowed during a borrowed scan.
pub(crate) fn dense_buckets(array: &ZendHashTable) -> Option<&[Bucket]> {
    if array.nNumUsed == 0 {
        return Some(&[]);
    }
    // SAFETY: The bridge rejects packed arrays and holes. The array roots
    // all keys and values for the lifetime of the returned slice.
    let start = unsafe { symfony_zend_dense_buckets(array) };
    if start.is_null() {
        return None;
    }
    // SAFETY: The mixed table has nNumUsed contiguous, initialized buckets.
    Some(unsafe { std::slice::from_raw_parts(start, array.nNumUsed as usize) })
}

pub(crate) struct Entry<'a> {
    pub(crate) key: Option<&'a ZendStr>,
    pub(crate) index: u64,
    pub(crate) value: &'a Zval,
}

// The visitor must not modify the source or call user code while its
// buckets are borrowed. Stop at the first unsupported entry.
#[inline]
pub(crate) fn visit<'a>(source: &'a ZendHashTable, mut f: impl FnMut(Entry<'a>) -> bool) -> bool {
    visit_raw(source, |key, index, value| {
        f(Entry {
            // SAFETY: The source owns the key for the entire visit.
            key: unsafe { key.as_ref() },
            index,
            value,
        })
    })
}

// A caller retaining a Zend key needs its original pointer. Deriving the
// pointer from &ZendStr would make the reference count read-only to Rust.
#[inline]
pub(crate) fn visit_raw<'a>(
    source: &'a ZendHashTable,
    mut f: impl FnMut(*mut ZendStr, u64, &'a Zval) -> bool,
) -> bool {
    let mut mixed = std::ptr::null();
    // SAFETY: The bridge supplies one storage layout for this live array.
    // All callers keep the original table rooted during the scan.
    let packed = unsafe { symfony_zend_reference_entries(source, &mut mixed) };
    let holes = source.nNumUsed != source.nNumOfElements;
    for i in 0..source.nNumUsed as usize {
        // SAFETY: Each layout has nNumUsed slots. Inspect deleted entries
        // before borrowing any keys, since these may have been released.
        let (key, index, value) = unsafe {
            if packed.is_null() {
                let bucket = &*mixed.add(i);
                if holes && u32::from(bucket.val.u1.v.type_) == IS_UNDEF {
                    continue;
                }
                (bucket.key, bucket.h, &bucket.val)
            } else {
                let value = &*packed.add(i);
                if holes && u32::from(value.u1.v.type_) == IS_UNDEF {
                    continue;
                }
                (std::ptr::null_mut(), i as u64, value)
            }
        };
        if !f(key, index, value) {
            return false;
        }
    }
    true
}

pub(crate) fn builtin_function(local: &'static str, global: &'static str) -> bool {
    // SAFETY: Lowercase ASCII literals with their exact lengths. No function
    // pointer escapes this lookup or survives a call into userland.
    unsafe {
        zend_fetch_function_str(local.as_ptr().cast(), local.len()).is_null()
            && zend_fetch_function_str(global.as_ptr().cast(), global.len())
                .as_ref()
                .is_some_and(|f| matches!(f.function_type(), Ok(FunctionType::Internal)))
    }
}

// A cached offset is valid only on the exact class inspected here.
// The value still needs a type check on every read.
pub(crate) fn protected_array_offset(
    class: &zend_class_entry,
    scope: &zend_class_entry,
    name: &'static str,
) -> Option<usize> {
    property_offset(class, scope, name, SlotKind::ProtectedArray)
}

// Private properties can be shadowed by child classes. Look up the
// descriptor in its declaring scope, then check the actual receiver slot.
pub(crate) fn private_offset(
    class: &zend_class_entry,
    scope: &zend_class_entry,
    name: &'static str,
) -> Option<usize> {
    property_offset(class, scope, name, SlotKind::Private)
}

pub(crate) fn private_array_offset(
    class: &zend_class_entry,
    scope: &zend_class_entry,
    name: &'static str,
) -> Option<usize> {
    property_offset(class, scope, name, SlotKind::WritablePrivateArray)
}

pub(crate) fn typed_private_offset(
    class: &zend_class_entry,
    scope: &zend_class_entry,
    name: &'static str,
    mask: u32,
) -> Option<usize> {
    property_offset(class, scope, name, SlotKind::TypedPrivate(mask))
}

enum SlotKind {
    Private,
    TypedPrivate(u32),
    WritablePrivateArray,
    ProtectedArray,
}

fn property_offset(
    class: &zend_class_entry,
    scope: &zend_class_entry,
    name: &'static str,
    property: SlotKind,
) -> Option<usize> {
    // Checked against the headers of the PHP used for this build.
    const READONLY: u32 = 1 << 7;
    let (declarations, visibility, required) = match property {
        SlotKind::Private => (scope, ZEND_ACC_PRIVATE, None),
        SlotKind::TypedPrivate(mask) => (scope, ZEND_ACC_PRIVATE, Some(mask)),
        SlotKind::WritablePrivateArray => (scope, ZEND_ACC_PRIVATE, Some(1 << IS_ARRAY)),
        SlotKind::ProtectedArray => (class, ZEND_ACC_PROTECTED, Some(1 << IS_ARRAY)),
    };
    let count = usize::try_from(class.default_properties_count).ok()?;
    // SAFETY: Read only this class's immutable property descriptors.
    // Check the slot and the original declaration before caching its offset.
    unsafe {
        let value = zend_hash_str_find(
            &declarations.properties_info,
            name.as_ptr().cast(),
            name.len(),
        )
        .as_ref()?;
        if u32::from(value.u1.v.type_) != IS_PTR {
            return None;
        }
        let prop = value.value.ptr.cast::<zend_property_info>().as_ref()?;
        let bytes = prop.offset as usize;
        let start = bytes.checked_sub(offset_of!(ZendObject, properties_table))?;
        if !std::ptr::eq(prop.ce, scope)
            || (matches!(property, SlotKind::WritablePrivateArray) && prop.flags & READONLY != 0)
            || required.is_some_and(|mask| prop.type_.type_mask & MAY_BE_ANY != mask)
            || !prop.hooks.is_null()
            || prop.flags & (visibility | ZEND_ACC_STATIC) != visibility
            || !start.is_multiple_of(size_of::<Zval>())
            || start / size_of::<Zval>() >= count
            || class.properties_info_table.is_null()
            || !std::ptr::eq(
                *class.properties_info_table.add(start / size_of::<Zval>()),
                prop,
            )
        {
            return None;
        }
        Some(bytes)
    }
}

pub(crate) fn declared_field<'a>(
    object: &'a Zval,
    class: &str,
    name: &'static str,
) -> Option<&'a Zval> {
    let owner = object.dereference();
    // SAFETY: The object owns the declared slot. Zend rejects lazy objects,
    // getters and missing slots. The borrow ends before any PHP callback.
    unsafe {
        symfony_zend_read_field(
            owner,
            class.as_ptr().cast(),
            class.len(),
            name.as_ptr().cast(),
            name.len(),
        )
        .as_ref()
    }
}

// Own the reference container, not a borrow into a property that a PHP callback can replace.
pub(crate) struct Property(Zval);

impl Property {
    pub(crate) fn from_slot(value: &Zval) -> Self {
        Self(value.shallow_clone())
    }

    pub(crate) fn at(properties: &ZendHashTable, index: i64) -> PhpResult<Self> {
        properties
            .get_index(index)
            .filter(|value| value.is_reference())
            .map(Self::from_slot)
            .ok_or_else(|| PhpException::from("Expected a PHP property reference."))
    }

    // A closure in the first slot returns the references. Arguments remain in
    // exception traces and active frames, where a reference would be shared by
    // clones of the object. Open it for one access and drop it before calling
    // PHP. An array of references is accepted from adapters of the same ABI.
    pub(crate) fn open(properties: &ZendHashTable, index: i64) -> PhpResult<Self> {
        match Self::slots(properties)? {
            Some(slots) => Self::at(crate::registry::array(&slots)?, index),
            None => Self::at(properties, index),
        }
    }

    pub(crate) fn slots(properties: &ZendHashTable) -> PhpResult<Option<Zval>> {
        match properties.get_index(0).filter(|slot| slot.is_object()) {
            Some(open) => Ok(Some(open.try_call(vec![])?)),
            None => Ok(None),
        }
    }

    pub(crate) fn into_reference(self) -> Zval {
        self.0
    }

    pub(crate) fn value(&self) -> &Zval {
        &self.0
    }

    pub(crate) fn value_mut(&mut self) -> &mut Zval {
        &mut self.0
    }

    pub(crate) fn set(&mut self, value: Zval) -> PhpResult {
        crate::registry::assign(&mut self.0, value)
    }
}

pub(crate) fn assign_key(array: &mut Zval, key: &Zval, value: &Zval) -> PhpResult {
    crate::listener_array(array)?;
    crate::registry::key(key)?;
    let mut key = copy(key);
    let mut value = copy(value);
    // SAFETY: The array reference and operands are rooted. Zend performs typed-reference assignment and copy-on-write before any destructor runs.
    unsafe { symfony_zend_assign_key(array, &mut key, &mut value) };
    pending_exception()
}

pub(crate) fn call_arguments(callable: &Zval, arguments: &ZendHashTable) -> PhpResult<Zval> {
    Ok(callable.try_call(
        arguments
            .iter()
            .map(|(_, arg)| arg as &dyn IntoZvalDyn)
            .collect(),
    )?)
}

pub(crate) fn method_arguments(
    target: &Zval,
    method: &str,
    arguments: &ZendHashTable,
) -> PhpResult<Zval> {
    target.call_method(
        method,
        arguments
            .iter()
            .map(|(_, arg)| arg as &dyn IntoZvalDyn)
            .collect(),
    )
}

pub(crate) fn temporary_reference(value: &Zval) -> Zval {
    let mut value = copy(value);
    let mut reference = Zval::null();
    // SAFETY: Both slots are local and receive counted references.
    unsafe { symfony_zend_reference(&mut value, &mut reference) };
    reference
}

pub(crate) fn call_variadic(callable: &Zval, arguments: &ZendHashTable) -> PhpResult {
    let values: Vec<_> = arguments
        .iter()
        // Argument unpacking passes references to copies of the arguments.
        .map(|(_, value)| temporary_reference(value))
        .collect();
    callable.try_call(
        values
            .iter()
            .map(|value| value as &dyn IntoZvalDyn)
            .collect(),
    )?;
    Ok(())
}

pub(crate) fn each(
    values: &Zval,
    iterate: &Zval,
    mut visit: impl FnMut(Zval, Zval) -> PhpResult,
) -> PhpResult {
    if let Some(values) = values.array() {
        for (key, value) in values.iter() {
            visit(key_value(key)?, copy(value))?;
        }
        return Ok(());
    }
    // PHP supplies only the iteration scope and engine warnings for non-array input.
    let mut generator = iterate.try_call(vec![values])?;
    let cursor = crate::OwnedIterator(
        generator
            .traversable()
            .ok_or_else(|| PhpException::from("Missing map iterator."))?,
    );
    if !cursor.0.rewind() {
        return Err(PhpException::from("Unable to rewind the map iterator."));
    }
    while cursor.0.valid() {
        let key = cursor
            .0
            .get_current_key()
            .ok_or_else(|| PhpException::from("Missing map key."))?;
        let value = copy(
            cursor
                .0
                .get_current_data()
                .ok_or_else(|| PhpException::from("Missing map value."))?,
        );
        visit(key, value)?;
        if !cursor.0.move_forward() {
            return Err(PhpException::from("Unable to advance the map iterator."));
        }
    }
    pending_exception()
}

pub(crate) fn pair(row: &Zval) -> PhpResult<(Zval, Zval)> {
    Ok((
        crate::subscriber::read(row, 0_i64.into_zval(false)?, false)?,
        crate::subscriber::read(row, 1_i64.into_zval(false)?, false)?,
    ))
}

pub(crate) fn empty(value: &Zval) -> PhpResult<bool> {
    Ok(array(value)?.is_empty())
}

pub(crate) trait CheckedCall {
    fn call_method(&self, method: &str, arguments: Vec<&dyn IntoZvalDyn>) -> PhpResult<Zval>;
}

impl CheckedCall for Zval {
    fn call_method(&self, method: &str, arguments: Vec<&dyn IntoZvalDyn>) -> PhpResult<Zval> {
        let result = self.try_call_method(method, arguments)?;
        // ext-php-rs method calls can return an undefined zval with a pending PHP exception.
        pending_exception()?;
        Ok(result)
    }
}
