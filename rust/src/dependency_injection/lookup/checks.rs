//! Availability uses one alias before looking at the public service.
//! A declaration can satisfy has() but is never needed by initialized().
use std::ffi::c_char;
use std::ptr::{self, NonNull};

use ext_php_rs::ffi::{IS_FALSE, IS_TRUE, zend_class_entry, zend_execute_data, zend_throw_error};
use ext_php_rs::types::{ZendObject, Zval};

use super::{Bindings, CONTAINER, Operation, bindings, caller, store, table};
use crate::dependency_injection::{availability, entry, is_container};
use crate::values::protected_array_offset;

#[derive(Clone, Copy)]
pub(super) struct Layout {
    owner: NonNull<zend_class_entry>,
    aliases: usize,
    services: usize,
    files: usize,
    methods: usize,
}

#[cold]
unsafe fn bind(object: &ZendObject) -> Option<Layout> {
    let class = object.get_class_entry();
    let mut scope = class;
    while scope.name() != Some(CONTAINER) {
        scope = scope.parent()?;
    }
    let offset = |name| protected_array_offset(class, scope, name);
    let layout = Layout {
        owner: NonNull::new(object.ce)?,
        aliases: offset("aliases")?,
        services: offset("services")?,
        files: offset("fileMap")?,
        methods: offset("methodMap")?,
    };
    // SAFETY: Only the current executor can see the checked offsets.
    unsafe {
        store(Bindings {
            checks: Some(layout),
            ..bindings()
        })
    };
    Some(layout)
}

#[inline(always)]
unsafe fn state<const INITIALIZED: bool>(call: *mut zend_execute_data) -> Option<bool> {
    // SAFETY: Zend supplies the live method frame. Its argument count
    // guards the read of slot one immediately after the frame.
    let (owner, id) = unsafe {
        let owner = &(*call).This;
        if owner.u2.num_args == 0 || !owner.is_object() {
            return None;
        }
        let start = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());
        (owner, &*call.cast::<Zval>().add(start))
    };
    let object = owner.object()?;
    if !id.is_string() || object.is_lazy() {
        return None;
    }
    // SAFETY: The active executor owns the frame and its class metadata.
    let layout = unsafe {
        match bindings().checks {
            Some(layout) if layout.owner.as_ptr() == object.ce => layout,
            _ => bind(object)?,
        }
    };
    // SAFETY: bind validated the declaring class and all four slots.
    // A referenced or unset map goes back to the scoped PHP reader.
    let read = |offset| unsafe { table(owner, offset) };
    let alias = entry(read(layout.aliases)?, id);
    if alias.is_some_and(|value| !value.is_string()) {
        return None;
    }
    let services = read(layout.services)?;
    let stored = |key: &Zval| entry(services, key).is_some();
    if INITIALIZED {
        return Some(availability::available(
            id,
            alias,
            true,
            is_container,
            stored,
            |_| false,
        ));
    }
    let files = read(layout.files)?;
    let methods = read(layout.methods)?;
    Some(availability::available(
        id,
        alias,
        false,
        is_container,
        stored,
        |key| entry(files, key).is_some() || entry(methods, key).is_some(),
    ))
}

unsafe extern "C" {
    fn symfony_zend_scoped_availability(
        call: *mut zend_execute_data,
        result: *mut Zval,
        name: *const c_char,
        length: usize,
    );
}

#[inline(always)]
unsafe fn check<const INITIALIZED: bool>(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: The live call owns its receiver and arguments. state borrows
    // the maps only until it returns, before Zend may enter user code.
    if let Some(found) = unsafe { state::<INITIALIZED>(call) } {
        let mut value = Zval::new();
        value.u1.type_info = if found { IS_TRUE } else { IS_FALSE };
        // SAFETY: The return slot is uninitialized and owned by the caller.
        unsafe { result.write(value) };
    } else {
        let name = if INITIALIZED {
            c"initializedservicescoped"
        } else {
            c"hasservicescoped"
        };
        // SAFETY: Zend owns argument conversion, errors and invocation of
        // the private reader. No borrow of a PHP map crosses this call.
        unsafe {
            symfony_zend_scoped_availability(call, result, name.as_ptr(), name.count_bytes())
        };
    }
}

#[unsafe(export_name = "zim_ContainerAvailability_has")]
unsafe extern "C" fn has(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend dispatched the registered public has() method.
    unsafe { check::<false>(call, result) };
}

#[unsafe(export_name = "zim_ContainerAvailability_initialized")]
unsafe extern "C" fn initialized(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend dispatched the registered public initialized() method.
    unsafe { check::<true>(call, result) };
}

#[cold]
unsafe fn bind_method(frame: &zend_execute_data) -> Option<Operation> {
    let method = caller(frame, frame.This.object()?)?;
    if method.stable {
        // SAFETY: Only cache the active executor's original method pointer.
        let mut cache = unsafe { bindings() };
        match method.operation {
            Operation::Has => cache.has = frame.func,
            Operation::Initialized => cache.initialized = frame.func,
            Operation::Get => return None,
        }
        // SAFETY: No callback occurs between reading and updating the cache.
        unsafe { store(cache) };
    }
    Some(method.operation)
}

// The PHP adapter runs in the public method when the class was preloaded.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_container_available(result: *mut Zval, call: *mut zend_execute_data) {
    // SAFETY: The regular and frameless adapters supply the active caller
    // or null. Only a checked method may read the caller's argument.
    unsafe {
        if let Some(frame) = call.as_ref()
            && frame.This.is_object()
            && !frame.func.is_null()
        {
            let cache = bindings();
            if frame.func == cache.has {
                return has(call, result);
            }
            if frame.func == cache.initialized {
                return initialized(call, result);
            }
            match bind_method(frame) {
                Some(Operation::Has) => return has(call, result),
                Some(Operation::Initialized) => return initialized(call, result),
                Some(Operation::Get) | None => {}
            }
        }
        zend_throw_error(
            ptr::null_mut(),
            c"Expected a Symfony container availability check.".as_ptr(),
        );
    }
}
