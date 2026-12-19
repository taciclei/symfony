use std::mem::MaybeUninit;
use std::ptr;

use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{zend_fcall_info, zend_fcall_info_cache, zend_function};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, copy, get, nonempty};
use crate::values::{CheckedCall, Property, lookup_string};

#[unsafe(no_mangle)]
extern "C" fn symfony_event_snapshot<'a>(
    registry: &'a ZendHashTable,
    name: &Zval,
    cache: &'a ZendHashTable,
    empty: &'a Zval,
) -> Option<&'a Zval> {
    let Some(groups) = lookup_string(registry, name) else {
        return Some(empty);
    };
    if groups.array()?.is_empty() {
        return Some(empty);
    }
    lookup_string(cache, name).filter(|value| value.is_array())
}

// Only answer from the registry when there is no deferred removal to resolve.
#[repr(i32)]
enum Presence {
    Scoped = -1,
    Missing = 0,
    Present = 1,
}

#[unsafe(no_mangle)]
extern "C" fn symfony_event_present(
    registry: &ZendHashTable,
    name: &Zval,
    removed: &ZendHashTable,
) -> Presence {
    let Some(groups) = lookup_string(registry, name) else {
        return Presence::Missing;
    };
    match groups.array() {
        None => Presence::Scoped,
        Some(groups) if groups.is_empty() => Presence::Missing,
        Some(_) if removed.is_empty() || lookup_string(removed, name).is_none_or(Zval::is_null) => {
            Presence::Present
        }
        Some(_) => Presence::Scoped,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_event_ready<'a>(
    registry: &'a ZendHashTable,
    name: &Zval,
    cache: &'a ZendHashTable,
    empty: &'a Zval,
) -> Option<&'a Zval> {
    if let Some(value) = lookup_string(cache, name) {
        return value.is_array().then_some(value);
    }
    match lookup_string(registry, name) {
        None => Some(empty),
        Some(groups) if groups.array()?.is_empty() => Some(empty),
        _ => None,
    }
}

unsafe extern "C" {
    fn symfony_zend_event_calls(
        listeners: *const Zval,
        count: u32,
        calls: *mut zend_fcall_info_cache,
    ) -> bool;
    fn symfony_zend_event_stopped(
        event: *const Zval,
        check: *mut zend_function,
        offset: u32,
    ) -> bool;
    fn symfony_zend_event_invoke(
        frame: *mut zend_fcall_info,
        target: *mut zend_fcall_info_cache,
    ) -> bool;
}

// Zend owns a packed snapshot and the three argument slots until we return.
// Decline incompatible callables before executing any user code. The loop
// cannot be restarted once a propagation check or a listener has run.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_event_run(
    listeners: *const Zval,
    count: u32,
    arguments: *mut Zval,
    check: *mut zend_function,
    offset: u32,
) -> bool {
    let mut calls = [MaybeUninit::<zend_fcall_info_cache>::uninit(); 32];
    let Some(calls) = calls.get_mut(..count as usize) else {
        return false;
    };
    // SAFETY: The caller pins count packed entries and all three arguments.
    // The bridge fills every handler, receiver and scope before any callback.
    // Ownership stays with the immutable snapshot for this traversal.
    unsafe {
        if !symfony_zend_event_calls(listeners, count, calls.as_mut_ptr().cast()) {
            return false;
        }
        // The three positional arguments stay rooted for the entire dispatch.
        // Each traversal, including nested dispatches, has its own frame.
        let mut frame = zend_fcall_info {
            size: size_of::<zend_fcall_info>(),
            function_name: Zval::new(),
            retval: ptr::null_mut(),
            params: arguments,
            object: ptr::null_mut(),
            param_count: 3,
            named_params: ptr::null_mut(),
        };
        for call in calls {
            if !check.is_null() && symfony_zend_event_stopped(arguments, check, offset) {
                break;
            }
            if !symfony_zend_event_invoke(&mut frame, call.assume_init_mut()) {
                break;
            }
        }
    }
    true
}

#[php_function]
pub fn symfony_rust_dispatch(
    properties: &ZendHashTable,
    optimized: &ZendHashTable,
    dispatcher: &Zval,
    event: &Zval,
    name: &Zval,
    optimize: &Zval,
    call: &Zval,
) -> PhpResult<Zval> {
    let listeners = if optimized.is_empty() {
        dispatcher.call_method("getListeners", vec![name])?
    } else {
        let cache = Property::at(optimized, 0)?;
        match get(cache.value(), name)? {
            Some(listeners) => listeners,
            None => {
                let registry = Property::at(properties, 0)?;
                if nonempty(registry.value(), name)? {
                    optimize.try_call(vec![name])?
                } else {
                    Zval::new_array()
                }
            }
        }
    };
    if !array(&listeners)?.is_empty() {
        call.try_call(vec![&listeners, name, event])?;
    }
    Ok(copy(event))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_dispatch))
}
