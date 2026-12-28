use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::dispatcher_slots::DispatcherSlots;
use crate::registry::{contains, copy, entry_reference, get, insert};
use crate::values::{
    CheckedCall, Property, assign_key, call_closure, call_variadic, each, method_arguments, pair,
    temporary_reference,
};

unsafe extern "C" {
    fn symfony_zend_call_public(
        receiver: *const Zval,
        name: *const std::ffi::c_char,
        length: usize,
        count: u32,
        arguments: *mut Zval,
        result: *mut Zval,
    ) -> bool;
}

#[php_function]
pub fn symfony_rust_compiled_dispatch(
    properties: &ZendHashTable,
    arguments: &ZendHashTable,
    optimize: &Zval,
    stoppable: bool,
) -> PhpResult<Zval> {
    if properties.is_empty()
        && optimize.is_object()
        && let Some([event, name, dispatcher]) = crate::values::packed(arguments)
        && event.dereference().is_object()
        && name.dereference().is_string()
        && dispatcher.is_object()
        && crate::dispatch::invoke_compiled(optimize, event, name, dispatcher)
    {
        crate::registry::pending_exception()?;
        return Ok(copy(event));
    }
    let event = arguments
        .get_index(0)
        .ok_or_else(|| PhpException::from("Missing event."))?;
    let name = arguments
        .get_index(1)
        .ok_or_else(|| PhpException::from("Missing event name."))?;
    // A prepared plan has no property slots. PHP has already tested
    // propagation on the first item, before allocating the argument list.
    if properties.is_empty() {
        let dispatcher = arguments
            .get_index(2)
            .ok_or_else(|| PhpException::from("Missing compiled dispatcher."))?;
        let invoke = |listener: &Zval| -> PhpResult {
            // PHP passes $this to a reference parameter as a temporary copy.
            let dispatcher = &temporary_reference(dispatcher);
            // Retain the live reference containers for by-reference methods.
            if call_closure(
                listener,
                [
                    event.shallow_clone(),
                    name.shallow_clone(),
                    dispatcher.shallow_clone(),
                ],
            )?
            .is_none()
            {
                listener.try_call(vec![event, name, dispatcher])?;
            }
            Ok(())
        };
        if let Some(listeners) = optimize.array() {
            for (index, (_, listener)) in listeners.iter().enumerate() {
                if index != 0 && crate::propagation_stopped(event, stoppable)? {
                    break;
                }
                invoke(listener)?;
            }
        } else {
            invoke(optimize)?;
        }
        return Ok(copy(event));
    }
    // Earlier PHP adapters passed two property references and a builder.
    let dispatcher = Property::at(properties, 0)?;
    let optimized = Property::at(properties, 1)?;
    if !dispatcher.value().dereference().is_null() {
        return dispatcher
            .value()
            .call_method("dispatch", vec![event, name]);
    }
    let mut listeners = match get(optimized.value(), name)? {
        Some(listeners) => listeners,
        None => optimize.try_call(vec![name])?,
    };
    crate::symfony_rust_call_listeners(&mut listeners, arguments, stoppable)?;
    Ok(copy(event))
}

#[php_function]
pub fn symfony_rust_compiled_has(
    properties: DispatcherSlots<'_>,
    listeners: &ZendHashTable,
    name: &Zval,
) -> PhpResult<bool> {
    let dispatcher = copy(properties.open(0)?.value());
    if !dispatcher.is_null() {
        return Ok(dispatcher.call_method("hasListeners", vec![name])?.bool() == Some(true));
    }
    if name.dereference().is_null() {
        return Ok(!listeners.is_empty());
    }
    Ok(listeners
        .get(crate::registry::key(name)?)
        .is_some_and(Zval::coerce_to_bool))
}

#[php_function]
pub fn symfony_rust_compiled_delegate(
    properties: DispatcherSlots<'_>,
    method: &str,
    arguments: &ZendHashTable,
    thaw: &Zval,
) -> PhpResult<Zval> {
    let dispatcher = copy(properties.open(0)?.value());
    let target = if dispatcher.is_null() {
        thaw.try_call(vec![])?
    } else {
        dispatcher
    };
    method_arguments(&target, method, arguments)
}

#[php_function]
pub fn symfony_rust_compiled_shutdown(properties: &ZendHashTable) -> PhpResult {
    let mut services = Property::at(properties, 0)?;
    let mut optimized = Property::at(properties, 1)?;
    let mut dispatcher = Property::at(properties, 2)?;
    optimized.set(Zval::new_array())?;
    services.set(Zval::new_array())?;
    dispatcher.set(Zval::null())
}

#[php_function]
pub fn symfony_rust_compiled_service(
    properties: &ZendHashTable,
    locator: &Zval,
    id: &Zval,
) -> PhpResult<Zval> {
    // The first dispatch reads and stores the services itself.
    if properties.is_empty() {
        let (mut argument, mut service) = (copy(id), Zval::null());
        // SAFETY: The PHP frame roots the locator. Zend initializes the
        // result, also after an exception.
        let called = unsafe {
            symfony_zend_call_public(locator, c"get".as_ptr(), 3, 1, &mut argument, &mut service)
        };
        crate::registry::pending_exception()?;
        if called {
            return Ok(service);
        }
        return locator.call_method("get", vec![id]);
    }
    if let Some(service) = get(Property::open(properties, 0)?.value(), id)?
        && !service.dereference().is_null()
    {
        return Ok(service);
    }
    let service = locator.call_method("get", vec![id])?;
    assign_key(Property::open(properties, 0)?.value_mut(), id, &service)?;
    Ok(service)
}

// OPcache reads the return type. The first dispatch returns a boolean from
// the same function, see compiled_call_direct in zend_bridge.c.
#[php_function]
pub fn symfony_rust_compiled_call(
    properties: &ZendHashTable,
    name: &Zval,
    index: i64,
    service: &Zval,
    to_closure: &Zval,
    arguments: &ZendHashTable,
) -> PhpResult<Option<bool>> {
    let service = service.try_call(vec![])?;
    let callable = to_closure.try_call(vec![&service])?;
    if let Some(store) = properties.get_index(0).filter(|slot| slot.is_object()) {
        store.try_call(vec![&callable])?;
    } else {
        // Earlier adapters supplied a property reference directly.
        store_listener(properties, name, index, &callable, false)?;
    }
    call_variadic(&callable, arguments)?;
    Ok(None)
}

// Publish only after the locator returned. A listener may observe or
// reset a clone during invocation, so release all property references
// before calling it. Preserve sparse lists rebuilt after shutdown.
#[php_function]
pub fn symfony_rust_compiled_store(
    properties: &ZendHashTable,
    name: &Zval,
    index: i64,
    callable: &Zval,
) -> PhpResult {
    // A generator can dispatch the partially built list between yields.
    // Only collapse a complete, single-row array from the compiled map.
    let direct = index == 0
        && properties
            .get_index(1)
            .and_then(Zval::array)
            .and_then(|map| crate::values::lookup_string(map, name))
            .and_then(Zval::array)
            .filter(|groups| groups.len() == 1)
            .and_then(|groups| groups.iter().next())
            .and_then(|(_, group)| group.array())
            .is_some_and(|group| group.len() == 1);
    store_listener(properties, name, index, callable, direct)
}

fn store_listener(
    properties: &ZendHashTable,
    name: &Zval,
    index: i64,
    callable: &Zval,
    direct: bool,
) -> PhpResult {
    let mut optimized = Property::at(properties, 0)?;
    let previous = get(optimized.value(), name)?;
    if direct
        && previous.as_ref().is_some_and(|value| {
            value.is_object()
                || value
                    .array()
                    .is_some_and(|list| list.len() == 1 && list.get_index(0).is_some())
        })
    {
        return assign_key(optimized.value_mut(), name, callable);
    }
    if let Some(single) = previous.filter(Zval::is_object) {
        let mut list = Zval::new_array();
        crate::listener_array(&mut list)?.push(single)?;
        insert(optimized.value_mut(), name, list)?;
    } else if !contains(optimized.value(), name)? {
        insert(optimized.value_mut(), name, Zval::new_array())?;
    }
    let mut cache = entry_reference(optimized.value_mut(), name)?;
    assign_key(&mut cache, &index.into_zval(false)?, callable)
}

#[php_function]
pub fn symfony_rust_compiled_optimize(
    properties: &ZendHashTable,
    listeners: &Zval,
    name: &Zval,
    make_lazy: &Zval,
    iterate: &Zval,
) -> PhpResult<Zval> {
    let mut optimized = Property::at(properties, 0)?;
    insert(optimized.value_mut(), name, Zval::new_array())?;
    let groups = get(listeners, name)?
        .filter(|value| !value.dereference().is_null())
        .unwrap_or_else(Zval::new_array);
    let mut index = 0_i64;
    each(&groups, iterate, |_, listeners| {
        each(&listeners, iterate, |_, row| {
            let (id, method) = pair(&row)?;
            let listener = make_lazy.try_call(vec![&id, &method, &index])?;
            if !contains(optimized.value(), name)? {
                insert(optimized.value_mut(), name, Zval::new_array())?;
            }
            let mut cache = entry_reference(optimized.value_mut(), name)?;
            assign_key(&mut cache, &index.into_zval(false)?, &listener)?;
            index += 1;
            Ok(())
        })
    })?;
    get(optimized.value(), name)?
        .ok_or_else(|| PhpException::from("Missing compiled listener cache."))
}

#[php_function]
pub fn symfony_rust_compiled_thaw(
    properties: &ZendHashTable,
    listeners: &Zval,
    create: &Zval,
    make_lazy: &Zval,
    iterate: &Zval,
) -> PhpResult<Zval> {
    let mut dispatcher = Property::at(properties, 0)?;
    let mut optimized = Property::at(properties, 1)?;
    dispatcher.set(create.try_call(vec![])?)?;
    optimized.set(Zval::new_array())?;
    each(listeners, iterate, |name, groups| {
        each(&groups, iterate, |priority, listeners| {
            each(&listeners, iterate, |_, row| {
                let (id, method) = pair(&row)?;
                let factory = make_lazy.try_call(vec![&id])?;
                let mut listener = Zval::new_array();
                crate::listener_array(&mut listener)?.push(factory)?;
                crate::listener_array(&mut listener)?.push(method)?;
                dispatcher
                    .value()
                    .call_method("addListener", vec![&name, &listener, &priority])?;
                Ok(())
            })
        })
    })?;
    Ok(copy(dispatcher.value()))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .constant(("SYMFONY_RUST_COMPILED_FRAME", true, Default::default()))
        .function(wrap_function!(symfony_rust_compiled_dispatch))
        .function(wrap_function!(symfony_rust_compiled_store))
        .function(wrap_function!(symfony_rust_compiled_has))
        .function(wrap_function!(symfony_rust_compiled_delegate))
        .function(wrap_function!(symfony_rust_compiled_shutdown))
        .function(wrap_function!(symfony_rust_compiled_service))
        .function(wrap_function!(symfony_rust_compiled_call))
        .function(wrap_function!(symfony_rust_compiled_optimize))
        .function(wrap_function!(symfony_rust_compiled_thaw))
}
