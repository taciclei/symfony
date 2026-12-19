use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{contains, copy, entry_reference, get, insert};
use crate::values::{
    CheckedCall, Property, assign_key, call_variadic, each, method_arguments, pair,
};

#[php_function]
pub fn symfony_rust_compiled_dispatch(
    properties: &ZendHashTable,
    arguments: &ZendHashTable,
    optimize: &Zval,
    stoppable: bool,
) -> PhpResult<Zval> {
    let dispatcher = Property::at(properties, 0)?;
    let optimized = Property::at(properties, 1)?;
    let event = arguments
        .get_index(0)
        .ok_or_else(|| PhpException::from("Missing event."))?;
    let name = arguments
        .get_index(1)
        .ok_or_else(|| PhpException::from("Missing event name."))?;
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
    properties: &ZendHashTable,
    listeners: &ZendHashTable,
    name: &Zval,
) -> PhpResult<bool> {
    let dispatcher = Property::at(properties, 0)?;
    if !dispatcher.value().dereference().is_null() {
        return Ok(dispatcher
            .value()
            .call_method("hasListeners", vec![name])?
            .bool()
            == Some(true));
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
    properties: &ZendHashTable,
    method: &str,
    arguments: &ZendHashTable,
    thaw: &Zval,
) -> PhpResult<Zval> {
    let dispatcher = Property::at(properties, 0)?;
    let target = if dispatcher.value().dereference().is_null() {
        thaw.try_call(vec![])?
    } else {
        copy(dispatcher.value())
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
    let mut services = Property::at(properties, 0)?;
    if let Some(service) = get(services.value(), id)?
        && !service.dereference().is_null()
    {
        return Ok(service);
    }
    let service = locator.call_method("get", vec![id])?;
    assign_key(services.value_mut(), id, &service)?;
    Ok(service)
}

#[php_function]
pub fn symfony_rust_compiled_call(
    properties: &ZendHashTable,
    name: &Zval,
    index: i64,
    service: &Zval,
    to_closure: &Zval,
    arguments: &ZendHashTable,
) -> PhpResult {
    let mut optimized = Property::at(properties, 0)?;
    let service = service.try_call(vec![])?;
    let callable = to_closure.try_call(vec![&service])?;
    // Reacquire the property after user code: a locator can call shutdown() while resolving this listener.
    if !contains(optimized.value(), name)? {
        insert(optimized.value_mut(), name, Zval::new_array())?;
    }
    let mut cache = entry_reference(optimized.value_mut(), name)?;
    assign_key(&mut cache, &index.into_zval(false)?, &callable)?;
    call_variadic(&callable, arguments)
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
        .function(wrap_function!(symfony_rust_compiled_dispatch))
        .function(wrap_function!(symfony_rust_compiled_has))
        .function(wrap_function!(symfony_rust_compiled_delegate))
        .function(wrap_function!(symfony_rust_compiled_shutdown))
        .function(wrap_function!(symfony_rust_compiled_service))
        .function(wrap_function!(symfony_rust_compiled_call))
        .function(wrap_function!(symfony_rust_compiled_optimize))
        .function(wrap_function!(symfony_rust_compiled_thaw))
}
