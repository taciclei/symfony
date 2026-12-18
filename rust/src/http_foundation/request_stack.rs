use super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::Function;
use std::cell::Cell;

unsafe extern "C" {
    fn symfony_zend_session_slot(request: &Zval) -> *const Zval;
    fn symfony_zend_stack_take(
        field: *mut Zval,
        index: u32,
        rewind: bool,
        result: *mut Zval,
    ) -> bool;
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

// Appending to an empty stack can share the input until the first write
// only if the resulting keys, next index and cursor are identical. A
// reference or unexpected value requires typed push() in the original order.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_stack_can_seed(
    target: &ZendHashTable,
    source: &ZendHashTable,
    packed: *const Zval,
) -> bool {
    if target.nNumOfElements != 0
        || !matches!(target.nNextFreeElement, i64::MIN | 0)
        || packed.is_null()
        || source.nNumOfElements == 0
        || source.nInternalPointer != 0
        || source.nNextFreeElement != i64::from(source.nNumOfElements)
    {
        return false;
    }
    // SAFETY: The bridge supplies only a dense packed array. No PHP
    // callbacks run and the input zval roots all elements during the scan.
    let values = unsafe { std::slice::from_raw_parts(packed, source.nNumOfElements as usize) };
    values.iter().all(|value| {
        value.is_object()
            && value
                .object()
                .and_then(|object| object.get_class_entry().name())
                == Some("Symfony\\Component\\HttpFoundation\\Request")
    })
}

// PHP resolves array_pop at its first nonempty call, even when a local
// override is declared later. Retain the decision, never a Zend pointer.
thread_local! {
    static BUILTIN_POP: Cell<Option<bool>> = const { Cell::new(None) };
}

pub(super) fn reset_stack_resolution() {
    BUILTIN_POP.set(None);
}

fn builtin_pop() -> bool {
    if let Some(builtin) = BUILTIN_POP.get() {
        return builtin;
    }
    let builtin = Function::try_from_function("symfony\\component\\httpfoundation\\array_pop")
        .is_none()
        && Function::try_from_function("array_pop")
            .is_some_and(|f| matches!(f.function_type(), Ok(FunctionType::Internal)));
    BUILTIN_POP.set(Some(builtin));
    builtin
}

// An explicit false from the bridge asks PHP to use the scoped operation.
// A successful empty read leaves the engine's null return value unchanged.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_stack_pop(field: *mut Zval, result: *mut Zval) -> bool {
    // SAFETY: Zend supplies the live property array. The immutable borrow
    // ends before any mutation or transfer of the selected value.
    let Some(requests_view) = (unsafe { &*field }).array() else {
        return false;
    };
    if requests_view.nNumOfElements == 0 {
        return true;
    }
    let Some(index) = requests_view.nNumUsed.checked_sub(1) else {
        return false;
    };
    if !builtin_pop() {
        return false;
    }
    let rewind = symfony_stack_rewind(i64::from(index), requests_view.nNextFreeElement);

    // SAFETY: The bridge separates shared storage before moving the last
    // object. It rechecks mixed buckets after any compaction.
    unsafe { symfony_zend_stack_take(field, index, rewind, result) }
}

// PHP reuses the deleted integer key only if the next append would
// immediately follow it. String keys never affect the next index.
#[unsafe(no_mangle)]
extern "C" fn symfony_stack_rewind(key: i64, next: i64) -> bool {
    key.checked_add(1) == Some(next)
}

// The four nullable Request methods share a return slot. Use the same
// lookup and removal rules as the PHP adapters under OPcache preload.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_stack_method(
    field: *mut Zval,
    offset: i64,
    result: *mut Zval,
) -> bool {
    if offset == -1 {
        // SAFETY: The bridge supplies the writable array slot and a distinct
        // null result. No borrow of its entries survives the removal.
        return unsafe { symfony_stack_pop(field, result) };
    }
    // SAFETY: Zend holds the stack and field alive until this call returns.
    let Some(requests) = (unsafe { &*field }).array() else {
        return false;
    };
    // SAFETY: The packed view comes from this table. No callback or write
    // occurs between selecting the slot and copying the return value.
    let selected = unsafe {
        symfony_stack_read(
            requests,
            super::symfony_zend_packed_values(requests),
            offset,
        )
    };
    if selected.warn_if_missing {
        return false;
    }
    if let Some(value) = selected.value {
        // SAFETY: The result is a separate, initialized null zval.
        unsafe { result.write(copy(value)) };
    }
    true
}

// A missing entry or session is final. A virtual or uninitialized
// property requires the scoped reader. For a deferred session, keep the
// selected request alive across PHP callbacks even if they pop the stack.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_stack_session_target(
    requests: &ZendHashTable,
    packed: *const Zval,
) -> super::request::SessionTarget<'_> {
    // SAFETY: The bridge borrows the same packed storage as the stack readers.
    let Some(request) = (unsafe { symfony_stack_read(requests, packed, 1) }).value else {
        return super::request::SessionTarget::MISSING;
    };
    // SAFETY: The stack roots this receiver through the return value copy.
    let Some(field) = (unsafe { symfony_zend_session_slot(request).as_ref() }) else {
        return super::request::SessionTarget::SCOPED;
    };
    let mut target = super::request::session_target(field);
    if target.deferred {
        target.value = Some(request.dereference());
    }
    target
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
    if calls.get("builtin").is_some() && builtin_pop() {
        return cb(calls, "builtin", vec![]);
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
        .function(wrap_function!(symfony_rust_stack_initialize))
        .function(wrap_function!(symfony_rust_stack_offset))
        .function(wrap_function!(symfony_rust_stack_main))
        .function(wrap_function!(symfony_rust_stack_nonempty))
        .function(wrap_function!(symfony_rust_stack_session))
}
