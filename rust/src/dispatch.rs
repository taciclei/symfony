use std::ffi::c_void;
use std::mem::MaybeUninit;
use std::ptr;

use ext_php_rs::convert::{FromZvalMut, IntoZval};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::zend_function;
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendEmptyArray, ZendHashTable, Zval};

use crate::registry::{array, copy, get, nonempty};
use crate::values::{CheckedCall, lookup_string};

mod compiled;
mod direct;
mod lazy;

pub(crate) use direct::{symfony_event_add as add, symfony_event_remove as remove};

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
    #[link_name = "symfony_zend_route_map_observed"]
    fn execution_observed() -> bool;
    fn symfony_zend_event_callable(listener: &Zval, run: *mut ListenerRun) -> bool;
    fn symfony_zend_event_stopped(
        event: *const Zval,
        check: *mut zend_function,
        offset: u32,
    ) -> bool;
    fn symfony_zend_event_invoke(arguments: *mut Zval, target: &ListenerRun) -> bool;
}

// Mirrors symfony_listener_run in zend_bridge.c. The target is a borrowed
// closure or public method with by-value arguments and a stable handler.
// A zero count marks a reference, which must be read again when reached.
#[repr(C)]
struct ListenerRun {
    handler: *mut zend_function,
    context: *mut c_void,
    flags: u32,
    count: u32,
}

// A compiled single listener has already passed the propagation check.
// Keep the event and name references available for the general call until
// Zend has verified that this particular closure takes all inputs by value.
pub(crate) fn invoke_compiled(
    listener: &Zval,
    event: &Zval,
    name: &Zval,
    dispatcher: &Zval,
) -> bool {
    let mut run = MaybeUninit::uninit();
    // SAFETY: The flag check is read-only. The listener remains rooted
    // by the PHP call. Zend fills run only for supported user closures.
    unsafe {
        if execution_observed() || !symfony_zend_event_callable(listener, run.as_mut_ptr()) {
            return false;
        }
        let mut arguments = [copy(event), copy(name), copy(dispatcher)];
        // Zend copies the three rooted values into its own frame. Once
        // started, even a throwing listener must never be called again.
        symfony_zend_event_invoke(arguments.as_mut_ptr(), run.assume_init_ref());
    }
    true
}

// A reference may be rebound by a callback. Only direct occurrences of
// the same closure can share a resolved handler and receiver.
fn same_listener(a: &Zval, b: &Zval) -> bool {
    a.is_object()
        && b.is_object()
        && a.object()
            .zip(b.object())
            .is_some_and(|(x, y)| ptr::eq(x, y))
}

fn resolve<'a>(
    listeners: &[Zval],
    storage: &'a mut [MaybeUninit<ListenerRun>],
) -> Option<&'a [ListenerRun]> {
    let mut used = 0;
    for group in listeners.chunk_by(same_listener) {
        let slot = storage.get_mut(used)?;
        // SAFETY: The bridge fills one complete entry on success. Its
        // pointers stay valid for the lifetime of the pinned PHP array.
        unsafe {
            if !symfony_zend_event_callable(group[0].dereference(), slot.as_mut_ptr()) {
                return None;
            }
            slot.assume_init_mut().count = if group[0].is_reference() {
                0
            } else {
                group.len() as u32
            };
        }
        used += 1;
    }
    // SAFETY: Only the initialized prefix is exposed.
    Some(unsafe { storage[..used].assume_init_ref() })
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_event_run(
    listeners: *const Zval,
    runs: *mut MaybeUninit<ListenerRun>,
    count: u32,
    arguments: *mut Zval,
    check: *mut zend_function,
    offset: u32,
) -> bool {
    // SAFETY: Zend supplies count dense entries, equally sized scratch
    // storage and three rooted arguments.
    unsafe { traverse::<false>(listeners, runs, count, arguments, check, offset) }
}

// CompiledEventDispatcher has already checked propagation for the first
// listener. A custom check must not run twice.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_event_continue(
    listeners: *const Zval,
    runs: *mut MaybeUninit<ListenerRun>,
    count: u32,
    arguments: *mut Zval,
    check: *mut zend_function,
    offset: u32,
) -> bool {
    // SAFETY: Same contract as symfony_event_run.
    unsafe { traverse::<true>(listeners, runs, count, arguments, check, offset) }
}

#[inline(always)]
unsafe fn traverse<const CHECKED: bool>(
    listeners: *const Zval,
    runs: *mut MaybeUninit<ListenerRun>,
    count: u32,
    arguments: *mut Zval,
    check: *mut zend_function,
    offset: u32,
) -> bool {
    // SAFETY: The callers forward the pointers supplied by Zend. No user
    // code runs during resolve.
    unsafe {
        let listeners = std::slice::from_raw_parts(listeners, count as usize);
        let storage = std::slice::from_raw_parts_mut(runs, count as usize);
        let Some(calls) = resolve(listeners, storage) else {
            return false;
        };
        let mut checked = CHECKED;
        let mut stopped = || {
            if CHECKED && std::mem::take(&mut checked) {
                return false;
            }
            !check.is_null() && symfony_zend_event_stopped(arguments, check, offset)
        };
        // Propagation and exceptions apply to each registration separately.
        // Once a callback has run the dispatch must never be retried.
        let mut position = 0;
        for call in calls {
            if call.count == 0 {
                if stopped() || !lazy::invoke(&listeners[position], arguments) {
                    return true;
                }
                position += 1;
                continue;
            }
            position += call.count as usize;
            for _ in 0..call.count {
                if stopped() || !symfony_zend_event_invoke(arguments, call) {
                    return true;
                }
            }
        }
    }
    true
}

// PHP passes one-element arrays by value. Holding a whole registry or
// optimized cache in the call frame would pin unrelated lazy wrappers in
// exception traces. Read the selected event, then release both snapshots
// before the first callback (including an optimizer or a virtual read).
pub(crate) struct DispatchSnapshot(Zval);

impl<'a> FromZvalMut<'a> for DispatchSnapshot {
    const TYPE: DataType = DataType::Array;

    fn from_zval_mut(value: &'a mut Zval) -> Option<Self> {
        let table = value.array()?;
        if value.is_array()
            && !table.is_immutable()
            && table.gc.refcount == 1
            && table.len() == 1
            && table.get_index(0).is_some_and(Zval::is_array)
        {
            let empty = ZendEmptyArray.into_zval(false).ok()?;
            return Some(Self(std::mem::replace(value, empty)));
        }
        Some(Self(copy(value)))
    }
}

impl DispatchSnapshot {
    fn read(&self) -> PhpResult<&Zval> {
        array(&self.0)?
            .get_index(0)
            .map(Zval::dereference)
            .ok_or_else(|| PhpException::from("Missing dispatcher snapshot."))
    }
}

// Own an argument and clear it in the call frame. An exception trace
// would otherwise extend the lifetime of the dispatcher.
pub(crate) struct Released(Zval);

impl<'a> FromZvalMut<'a> for Released {
    const TYPE: DataType = DataType::Mixed;

    fn from_zval_mut(value: &'a mut Zval) -> Option<Self> {
        if value.is_reference() {
            return Some(Self(copy(value)));
        }
        Some(Self(std::mem::replace(value, Zval::null())))
    }
}

#[php_function]
pub fn symfony_rust_dispatch(
    properties: DispatchSnapshot,
    optimized: DispatchSnapshot,
    dispatcher: Released,
    event: &Zval,
    name: &Zval,
    optimize: Released,
    call: Released,
) -> PhpResult<Zval> {
    let (Released(dispatcher), Released(optimize), Released(call)) = (dispatcher, optimize, call);
    let scoped = array(&optimized.0)?.is_empty();
    let cached = if scoped {
        None
    } else {
        get(optimized.read()?, name)?
    };
    let prepare = !scoped && cached.is_none() && nonempty(properties.read()?, name)?;
    drop(properties);
    drop(optimized);
    crate::registry::pending_exception()?;
    let listeners = if scoped {
        dispatcher.call_method("getListeners", vec![name])?
    } else if let Some(listeners) = cached {
        listeners
    } else if prepare {
        optimize.try_call(vec![name])?
    } else {
        return Ok(copy(event));
    };
    if !array(&listeners)?.is_empty() {
        call.try_call(vec![&listeners, name, event])?;
    }
    Ok(copy(event))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_dispatch))
}
