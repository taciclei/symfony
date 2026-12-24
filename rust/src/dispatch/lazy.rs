use std::mem::MaybeUninit;

use ext_php_rs::convert::IntoZvalDyn;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::{ListenerRun, symfony_zend_event_callable, symfony_zend_event_invoke};
use crate::listener_array;
use crate::registry::{
    References, array, assign, contains, copy, entry_reference, insert, is_closure, is_lazy,
    resolve, sort_priorities,
};
use crate::values::{lookup_string, visit};

unsafe extern "C" {
    fn symfony_zend_event_closure(listener: &Zval, result: &mut Zval) -> bool;
    fn symfony_zend_event_converter(result: &mut Zval) -> bool;
    fn symfony_zend_event_wrapper(
        listener: &Zval,
        closure: &Zval,
        convert: &Zval,
        result: &mut Zval,
    );
    fn symfony_zend_event_unwrap(
        run: &ListenerRun,
        listener: &mut Zval,
        closure: &mut Zval,
        convert: &mut Zval,
    ) -> bool;
    fn symfony_zend_event_wrapped(run: &ListenerRun) -> bool;
    fn symfony_zend_append_reference(array: *mut Zval, result: *mut Zval);
    fn symfony_zend_reference(value: *mut Zval, result: *mut Zval);
    fn symfony_zend_event_direct(listener: &Zval) -> bool;
}

// The converted callable, as `$listener(...)` in the dispatcher's scope.
// PHP reports missing or inaccessible methods.
fn closure(listener: &Zval, convert: &Zval) -> PhpResult<Zval> {
    let mut result = Zval::null();
    // SAFETY: The listener is rooted. Zend initializes the result only on
    // success and runs no user code for a closure or a public method.
    if unsafe { symfony_zend_event_closure(listener.dereference(), &mut result) } {
        return Ok(result);
    }
    Ok(convert.try_call(vec![listener])?)
}

// PHP argument unpacking permits reference parameters. They modify copies
// of the wrapper's arguments, never the dispatcher's variables.
fn call_general(callable: &Zval, arguments: &[Zval]) -> PhpResult {
    let arguments: Vec<_> = arguments
        .iter()
        .map(|value| {
            let mut value = copy(value);
            let mut reference = Zval::null();
            // SAFETY: Both slots are local and receive counted references.
            unsafe { symfony_zend_reference(&mut value, &mut reference) };
            reference
        })
        .collect();
    callable.try_call(
        arguments
            .iter()
            .map(|value| value as &dyn IntoZvalDyn)
            .collect(),
    )?;
    Ok(())
}

fn call(callable: &Zval, arguments: *mut Zval) -> PhpResult {
    let mut run = MaybeUninit::uninit();
    // SAFETY: The caller owns the callable and three argument slots. Zend
    // fills the target only when it accepts all three by value.
    unsafe {
        if symfony_zend_event_callable(callable, run.as_mut_ptr()) {
            symfony_zend_event_invoke(arguments, run.assume_init_ref());
            return crate::registry::pending_exception();
        }
        call_general(callable, std::slice::from_raw_parts(arguments, 3))
    }
}

fn first_call(
    mut listener: Zval,
    mut slot: Zval,
    convert: &Zval,
    arguments: *mut Zval,
) -> PhpResult {
    if array(&listener)?.get_index(0).is_some_and(is_closure) {
        resolve(&mut listener)?;
    }
    let callable = closure(&listener, convert)?;
    assign(&mut slot, copy(&callable))?;
    drop(slot);
    drop(listener);
    call(&callable, arguments)
}

// The slot of a lazy listener holds its wrapper until the first call. An
// earlier callback may already have replaced it. Report whether the
// dispatch can continue. Zend keeps the exception otherwise.
pub(super) fn invoke(slot: &Zval, arguments: *mut Zval) -> bool {
    let mut run = MaybeUninit::uninit();
    // SAFETY: The slot is rooted by the pinned list. Zend holds the closure
    // for the duration of its own frame, even if the slot is replaced.
    unsafe {
        if symfony_zend_event_callable(slot.dereference(), run.as_mut_ptr())
            && !symfony_zend_event_wrapped(run.assume_init_ref())
        {
            return symfony_zend_event_invoke(arguments, run.assume_init_ref());
        }
    }
    invoke_general(copy(slot), arguments)
}

fn invoke_general(callable: Zval, arguments: *mut Zval) -> bool {
    let mut run = MaybeUninit::uninit();
    let (mut listener, mut closure, mut convert) = (Zval::null(), Zval::null(), Zval::null());
    // SAFETY: The owned callable roots the target. The bridge fills all
    // three handles with counted values before reporting a wrapper.
    let first = unsafe {
        symfony_zend_event_callable(&callable, run.as_mut_ptr())
            && symfony_zend_event_unwrap(
                run.assume_init_ref(),
                &mut listener,
                &mut closure,
                &mut convert,
            )
    };
    let result = if first {
        first_call(listener, closure, &convert, arguments)
    } else {
        call(&callable, arguments)
    };
    match result {
        Ok(()) => true,
        Err(error) => {
            if crate::registry::pending_exception().is_ok() {
                // The error did not come from PHP. Never drop it silently.
                error.throw();
            }
            false
        }
    }
}

// Accept only listeners whose conversion cannot enter user code. Nothing
// is modified before the whole registration has been checked.
fn supported(groups: &ZendHashTable) -> bool {
    visit(groups, |group| {
        group.value.dereference().array().is_some_and(|listeners| {
            visit(listeners, |entry| {
                let listener = entry.value.dereference();
                // SAFETY: The borrowed listener is only inspected.
                is_lazy(listener) || unsafe { symfony_zend_event_direct(listener) }
            })
        })
    })
}

fn build(registry: &mut Zval, cache: &mut Zval, name: &Zval, convert: &Zval) -> PhpResult {
    let mut priorities = entry_reference(registry, name)?;
    if array(&priorities)?.len() > 1 {
        sort_priorities(&mut priorities)?;
    }
    let mut optimized = Zval::new_array();
    let mut buckets = References::new(priorities)?;
    while let Some((_, bucket)) = buckets.next()? {
        let mut listeners = References::new(bucket)?;
        while let Some((_, listener)) = listeners.next()? {
            if is_lazy(&listener) {
                let mut slot = Zval::null();
                let mut wrapper = Zval::null();
                // SAFETY: Every handle is an owned local. The bridge copies
                // the two references and the converter into the new closure.
                unsafe {
                    symfony_zend_append_reference(&mut optimized, &mut slot);
                    symfony_zend_event_wrapper(&listener, &slot, convert, &mut wrapper);
                }
                assign(&mut slot, wrapper)?;
            } else {
                let callable = closure(&listener, convert)?;
                listener_array(&mut optimized)?.push(callable)?;
            }
        }
    }
    insert(cache, name, optimized)
}

// Build the same cache as optimizeListeners() before the first dispatch.
#[unsafe(no_mangle)]
extern "C" fn symfony_event_optimize(
    registry: &mut Zval,
    cache: &mut Zval,
    removed: &Zval,
    name: &Zval,
) -> bool {
    if contains(removed, name).unwrap_or(true)
        || cache
            .array()
            .is_none_or(|cache| lookup_string(cache, name).is_some())
        || !registry
            .array()
            .and_then(|registry| lookup_string(registry, name)?.array())
            .is_some_and(supported)
    {
        return false;
    }
    let mut convert = Zval::null();
    // SAFETY: The bridge verifies the declared lambdas before creating one.
    if !unsafe { symfony_zend_event_converter(&mut convert) } {
        return false;
    }
    build(registry, cache, name, &convert).is_ok()
}
