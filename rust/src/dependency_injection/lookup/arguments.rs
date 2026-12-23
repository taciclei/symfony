//! Resolve the compact rows generated for Argument\ServiceLocator. PHP
//! retains the public method so the parent iterator can call it under OPcache.
use std::mem::{ManuallyDrop, MaybeUninit};
use std::ptr::{self, NonNull};

use ext_php_rs::ffi::{
    IS_OBJECT_EX, ZEND_ACC_FAKE_CLOSURE, ZEND_ACC_FINAL, ZEND_ACC_PROTECTED, ZEND_USER_FUNCTION,
    zend_class_entry, zend_execute_data, zend_function, zend_throw_error,
};
use ext_php_rs::types::{ZendObject, Zval};

use super::callback::{self, Callback};
use super::{Bindings, bindings, direct, stable_method, store, table};
use crate::dependency_injection::locator::{self, Registry, Row, Target};
use crate::dependency_injection::{entry, is_container};
use crate::values::{packed, private_offset};

const LOCATOR: &str = r"Symfony\Component\DependencyInjection\Argument\ServiceLocator";

#[derive(Clone, Copy)]
pub(super) struct Layout {
    owner: NonNull<zend_class_entry>,
    method: *mut zend_function,
    map: usize,
    factory: usize,
}

#[cold]
unsafe fn bind(frame: &zend_execute_data, object: &ZendObject) -> Option<Layout> {
    // SAFETY: The active caller keeps its method and declaring class alive.
    let (method, scope) = unsafe {
        let method = &frame.func.as_ref()?.common;
        (method, method.scope.as_ref()?)
    };
    if scope.name()? != LOCATOR || !object.instance_of(scope) {
        return None;
    }
    let class = object.get_class_entry();
    let layout = Layout {
        owner: NonNull::from(class),
        method: frame.func,
        map: private_offset(class, scope, "serviceMap")?,
        factory: private_offset(class, scope, "factory")?,
    };
    // A first-class callable can be released and its address reused.
    if stable_method(method.fn_flags) {
        // SAFETY: Only immutable offsets from this request's class table
        // survive the lookup. No object, closure or argument is retained.
        unsafe {
            store(Bindings {
                locator: Some(layout),
                ..bindings()
            });
        }
    }
    Some(layout)
}

fn generated(flags: u32, name: &[u8]) -> bool {
    const FLAGS: u32 = ZEND_ACC_FAKE_CLOSURE | ZEND_ACC_FINAL | ZEND_ACC_PROTECTED;
    flags & FLAGS == FLAGS && name == b"getService"
}

// A custom closure may accept exactly the same four arguments. Only
// Container::getService can bypass invocation for an existing instance.
#[inline(always)]
unsafe fn cached(call: &Callback, args: &[Zval; 4]) -> Option<Zval> {
    // SAFETY: The locator still owns the closure and its receiver. This
    // temporary ZVAL_OBJ borrows that receiver without transferring it.
    let (owner, scope) = unsafe {
        let method = &call.handler().common;
        if call.receiver().is_null()
            || !generated(method.fn_flags, method.function_name.as_ref()?.as_bytes())
        {
            return None;
        }
        let mut owner = ManuallyDrop::new(Zval::new());
        owner.value.obj = call.receiver();
        owner.u1.type_info = IS_OBJECT_EX;
        (owner, method.scope)
    };
    let [registry, id, method, load] = args;
    let registry = match registry.zend_str().map(|name| name.as_bytes()) {
        Some(b"services") => Registry::Public,
        Some(b"privates") => Registry::Private,
        None if registry.is_false() => Registry::Unshared,
        _ => return None,
    };
    if !id.is_string()
        || !(method.is_null() || method.is_string())
        || !(load.is_bool() || load.is_string())
    {
        return None;
    }
    // SAFETY: Both tables belong to the still-rooted closure receiver.
    // The scope and layout are validated before accessing either slot.
    let (public, private) = unsafe { direct::registries(&owner, scope)? };
    match locator::resolve(
        registry,
        is_container(id),
        load.is_string(),
        !method.is_null(),
        |key| {
            let map = match key {
                Registry::Public => public,
                Registry::Private => private,
                Registry::Unshared => return None,
            };
            entry(map, id)
        },
    ) {
        Target::Invoke => None,
        Target::Container => Some(owner.shallow_clone()),
        Target::Absent => Some(Zval::new()),
        Target::Shared(instance) => Some(instance.shallow_clone()),
    }
}

enum Action {
    Return(Zval),
    Invoke(Callback, *const Zval, usize),
}

#[inline(always)]
unsafe fn select(frame: &zend_execute_data, id: &Zval, layout: Option<Layout>) -> Option<Action> {
    let object = frame.This.object()?;
    if object.is_lazy() {
        return None;
    }
    let layout = match layout {
        Some(layout) => layout,
        // SAFETY: The active get() frame owns this receiver and method.
        None => unsafe { bind(frame, object)? },
    };
    // SAFETY: The checked map belongs to this frame's receiver.
    let map = unsafe { table(&frame.This, layout.map)? };
    let values = packed(entry(map, id)?.array()?)?;
    let args = match locator::row(values) {
        Row::Inline(value) => return Some(Action::Return(value.dereference().shallow_clone())),
        Row::Invoke(args @ [a, b, c, d])
            if !(a.is_reference() | b.is_reference() | c.is_reference() | d.is_reference()) =>
        {
            args
        }
        Row::Invoke(args) if args.len() < 4 && !args.iter().any(Zval::is_reference) => args,
        _ => return None,
    };
    // SAFETY: bind verified the private declaration and its storage.
    let factory = unsafe { &*frame.This.value.obj.byte_add(layout.factory).cast::<Zval>() };
    let call = Callback::bind(factory, |kind, flags, quick| {
        callback::compatible(kind, flags, quick, args.len())
    })?;
    if let Ok(tuple) = args.try_into()
        // SAFETY: The frame and live factory still own all four values.
        && let Some(value) = unsafe { cached(&call, tuple) }
    {
        return Some(Action::Return(value));
    }
    Some(Action::Invoke(call, args.as_ptr(), args.len()))
}

unsafe extern "C" {
    fn symfony_zend_scoped_locator(result: *mut Zval, frame: *mut zend_execute_data, id: *mut Zval);
}

#[inline(always)]
unsafe fn invoke(call: Callback, args: *const Zval, count: usize, result: *mut Zval) {
    let mut params = MaybeUninit::<[Zval; 4]>::uninit();
    let slots = params.as_mut_ptr().cast::<Zval>();
    // SAFETY: select checked two to four contiguous, by-value
    // slots. Zend copies them into its call frame before a fiber
    // can suspend or a callback can replace the locator.
    unsafe {
        // Use fixed-size copies for these small rows.
        match count {
            4 => ptr::copy_nonoverlapping(args, slots, 4),
            3 => ptr::copy_nonoverlapping(args, slots, 3),
            _ => ptr::copy_nonoverlapping(args, slots, 2),
        }
        call.invoke(result, count as u32, slots);
        if (*result).is_reference() {
            *result = (*result).dereference().shallow_clone();
        }
    }
}

#[inline(always)]
unsafe fn resolve(
    frame: *mut zend_execute_data,
    id: *mut Zval,
    result: *mut Zval,
    layout: Option<Layout>,
) {
    // SAFETY: The checked frame and identifier remain live. End all
    // borrows of the locator and the row before calling user code.
    match unsafe { select(&*frame, &*id, layout) } {
        // SAFETY: Zend supplied a fresh return slot.
        Some(Action::Return(value)) => unsafe { result.write(value) },
        Some(Action::Invoke(call, args, count)) => {
            // SAFETY: The selected argument slots are still rooted.
            unsafe { invoke(call, args, count, result) }
        }
        // SAFETY: The PHP reader verifies its declaring class. It handles
        // lazy objects, missing keys and ordinary PHP argument unpacking.
        None => unsafe { symfony_zend_scoped_locator(result, frame, id) },
    }
}

#[cold]
unsafe fn is_get(frame: &zend_execute_data) -> bool {
    // SAFETY: The caller is currently executing this function.
    unsafe {
        frame.func.as_ref().is_some_and(|method| {
            u32::from(method.type_) == ZEND_USER_FUNCTION
                && method
                    .common
                    .function_name
                    .as_ref()
                    .is_some_and(|name| name.as_bytes() == b"get")
        })
    }
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_locator_service(result: *mut Zval, frame: *mut zend_execute_data) {
    const FIRST: usize = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());
    // SAFETY: Zend supplies either the active caller or null. Only read
    // the first slot when the caller actually received an argument.
    unsafe {
        if let Some(caller) = frame.as_ref()
            && caller.This.is_object()
            && caller.This.u2.num_args != 0
        {
            let id = frame.cast::<Zval>().add(FIRST);
            // The executor cannot replace an ordinary PHP method in a
            // linked class. Temporary functions are never cached by bind.
            let layout = bindings().locator.filter(|layout| {
                layout.method == caller.func && layout.owner.as_ptr() == (*caller.This.value.obj).ce
            });
            if (*id).is_string() && (layout.is_some() || is_get(caller)) {
                return resolve(frame, id, result, layout);
            }
        }
        zend_throw_error(
            ptr::null_mut(),
            c"Expected a Symfony argument locator lookup.".as_ptr(),
        );
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn require_the_original_final_get_service_callable() {
        let flags = ZEND_ACC_FAKE_CLOSURE | ZEND_ACC_FINAL | ZEND_ACC_PROTECTED;
        assert!(generated(flags, b"getService"));
        for bit in [ZEND_ACC_FAKE_CLOSURE, ZEND_ACC_FINAL, ZEND_ACC_PROTECTED] {
            assert!(!generated(flags ^ bit, b"getService"));
        }
        assert!(!generated(flags, b"getService\0"));
        assert!(!generated(flags, b"get"));
    }
}
