use std::ffi::CStr;
use std::mem::MaybeUninit;

use ext_php_rs::ffi::{zend_arg_info, zend_function, zend_internal_arg_info};
use ext_php_rs::types::array::ArrayKey;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::copy;
use crate::values::{dense_buckets, packed};

use super::binding::{Binding, bind};

unsafe extern "C" {
    fn symfony_zend_argument_default(function: &zend_function, index: u32) -> *const Zval;
}

enum Names<'a> {
    User(&'a [zend_arg_info]),
    Internal(&'a [zend_internal_arg_info]),
}

impl Names<'_> {
    fn key(&self, index: u32) -> Option<ArrayKey<'_>> {
        match self {
            Self::User(names) => {
                // SAFETY: The function owns each non-null name for this call.
                let name = unsafe { names.get(index as usize)?.name.as_ref()? };
                Some(ArrayKey::ZendString(name))
            }
            Self::Internal(names) => {
                let name = names.get(index as usize)?.name;
                if name.is_null() {
                    return None;
                }
                // SAFETY: Internal arginfo names are NUL-terminated C strings.
                Some(ArrayKey::Str(
                    unsafe { CStr::from_ptr(name) }.to_str().ok()?,
                ))
            }
        }
    }
}

fn slice_value(value: &Zval) -> Zval {
    // PHP's array_slice detaches a reference when only its bucket owns it.
    // SAFETY: IS_REFERENCE selects ref_; the original table roots the reference.
    if value.is_reference() && unsafe { (*value.value.ref_).gc.refcount == 1 } {
        copy(value)
    } else {
        value.shallow_clone()
    }
}

fn tail(arguments: &ZendHashTable, dense: Option<&[Zval]>, offset: u32) -> Option<Zval> {
    let count = arguments.nNumOfElements.saturating_sub(offset);
    let mut result = ZendHashTable::with_capacity(count);
    if let Some(values) = dense {
        for value in values.get(offset as usize..).unwrap_or_default() {
            result.push(slice_value(value)).ok()?;
        }
    } else if let Some(entries) = dense_buckets(arguments) {
        for entry in entries.get(offset as usize..).unwrap_or_default() {
            let item = slice_value(&entry.val);
            // SAFETY: The unmodified input owns any non-null string key.
            match unsafe { entry.key.as_ref() } {
                Some(key) => result.insert(key, item),
                None => result.push(item),
            }
            .ok()?;
        }
    } else {
        // The offset counts entries in insertion order, even for sparse
        // arrays. Only the integer keys are renumbered.
        for (key, value) in arguments.iter().skip(offset as usize) {
            match key {
                ArrayKey::Long(_) => result.push(slice_value(value)),
                _ => result.insert(key, slice_value(value)),
            }
            .ok()?;
        }
    }
    let mut out = Zval::null();
    out.set_hashtable(result);
    Some(out)
}

fn named(
    function: &zend_function,
    names: Names<'_>,
    fixed: u32,
    required: u32,
    variadic: bool,
    arguments: &ZendHashTable,
) -> Option<Zval> {
    let dense = packed(arguments);
    let mut result = ZendHashTable::with_capacity(fixed + u32::from(variadic));
    for index in 0..fixed {
        let value = match dense {
            Some(values) => values.get(index as usize),
            None => arguments.get_index(i64::from(index)),
        };
        let binding = bind(index, required, value, || {
            // SAFETY: Only a literal owned by this live function can be
            // returned. Fall back before evaluating any PHP expressions.
            unsafe { symfony_zend_argument_default(function, index).as_ref() }
        });
        match binding {
            Binding::Value(value) => result.insert(names.key(index)?, copy(value)).ok()?,
            Binding::Skip => continue,
            Binding::Reflect => return None,
        }
    }
    if variadic {
        result
            .insert(names.key(fixed)?, tail(arguments, dense, fixed)?)
            .ok()?;
    }
    let mut out = Zval::null();
    out.set_hashtable(result);
    Some(out)
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_named_arguments(
    function: &zend_function,
    internal_names: bool,
    variadic: bool,
    arguments: &ZendHashTable,
    out: &mut MaybeUninit<Zval>,
) {
    // SAFETY: Both supported function layouts start with this common header.
    let info = unsafe { &function.common };
    let count = info.num_args as usize + usize::from(variadic);
    // SAFETY: Zend supplies one descriptor per parameter including the
    // variadic tail. The adapter checks arg_info and ZEND_ACC_USER_ARG_INFO.
    // No callbacks run while borrowing these descriptors or the arguments.
    let names = unsafe {
        if internal_names {
            Names::Internal(std::slice::from_raw_parts(info.arg_info.cast(), count))
        } else {
            Names::User(std::slice::from_raw_parts(info.arg_info, count))
        }
    };
    if let Some(value) = named(
        function,
        names,
        info.num_args,
        info.required_num_args,
        variadic,
        arguments,
    ) {
        out.write(value);
    }
}
