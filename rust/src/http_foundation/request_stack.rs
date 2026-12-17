use super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

unsafe extern "C" {
    fn symfony_zend_stack_startup(module_type: i32, module_number: i32) -> i32;
}

// An absent main request on a nonempty stack needs PHP's scoped warning.
// The other two reads use null coalescing, including at a negative key.
#[repr(C)]
struct StackRead<'a> {
    value: Option<&'a Zval>,
    warn_if_missing: bool,
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_stack_read(
    requests: &ZendHashTable,
    packed: *const Zval,
    offset: i64,
) -> StackRead<'_> {
    let packed = if packed.is_null() || requests.nNumOfElements == 0 {
        None
    } else {
        // SAFETY: The bridge supplies the first slot only when the table
        // is dense and packed. No PHP callback runs before Zend copies
        // the result, so the slice shares the array's borrow.
        Some(unsafe { std::slice::from_raw_parts(packed, requests.nNumOfElements as usize) })
    };
    lookup(requests, packed, offset)
}

#[inline]
fn lookup<'a>(
    requests: &'a ZendHashTable,
    packed: Option<&'a [Zval]>,
    offset: i64,
) -> StackRead<'a> {
    let count = requests.nNumOfElements;
    let index = match offset {
        0 => 0,
        1 | 2 => i64::from(count) - offset,
        _ => {
            return StackRead {
                value: None,
                warn_if_missing: false,
            };
        }
    };

    let value = match packed {
        Some(values) => usize::try_from(index).ok().and_then(|i| values.get(i)),
        None if count == 0 => None,
        // Sparse, mixed and negative keys need the regular Zend lookup.
        None => requests.get_index(index),
    };
    StackRead {
        value,
        warn_if_missing: offset == 0 && count != 0 && value.is_none(),
    }
}

fn count(calls: &ZendHashTable) -> PhpResult<i64> {
    let requests = cb(calls, "requests", vec![])?;
    let count = i64::try_from(array(&requests)?.len())
        .map_err(|_| PhpException::from("Invalid request stack size."))?;
    drop(requests);
    pending_exception()?;
    Ok(count)
}

#[php_function]
pub fn symfony_rust_stack_initialize(
    requests: &ZendHashTable,
    slots: &ZendHashTable,
    push: &Zval,
) -> PhpResult {
    let mut current = Property::at(slots, 0)?;
    for (_, request) in requests.iter() {
        current.set(copy(request))?;
        push.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_stack_offset(offset: i64, calls: &ZendHashTable) -> PhpResult<Zval> {
    let position = count(calls)?
        .checked_sub(offset)
        .ok_or_else(|| PhpException::from("Invalid request stack offset."))?;
    cb(calls, "read", vec![&position])
}

#[php_function]
#[php(sensitive(requests))]
pub fn symfony_rust_stack_main(requests: &ZendHashTable) -> PhpResult<Zval> {
    let read = lookup(requests, None, 0);
    if read.warn_if_missing {
        return Ok(false.into_zval(false)?);
    }
    Ok(read.value.map_or_else(Zval::null, copy))
}

#[php_function]
pub fn symfony_rust_stack_nonempty(calls: &ZendHashTable) -> PhpResult<Zval> {
    if count(calls)? == 0 {
        return Ok(Zval::null());
    }
    cb(calls, "read", vec![])
}

#[php_function]
pub fn symfony_rust_stack_session(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult<Zval> {
    let position = count(calls)? - 1;
    cb(calls, "read", vec![&position])?;
    pending_exception()?;
    let current = Property::at(slots, 0)?;
    if !current.value().dereference().is_null() {
        let present = cb(calls, "has", vec![])?.coerce_to_bool();
        pending_exception()?;
        if present {
            return cb(calls, "session", vec![]);
        }
    }
    cb(calls, "missing", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .startup_function(symfony_zend_stack_startup)
        .function(wrap_function!(symfony_rust_stack_initialize))
        .function(wrap_function!(symfony_rust_stack_offset))
        .function(wrap_function!(symfony_rust_stack_main))
        .function(wrap_function!(symfony_rust_stack_nonempty))
        .function(wrap_function!(symfony_rust_stack_session))
}
