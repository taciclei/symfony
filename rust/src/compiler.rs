use ext_php_rs::convert::{IntoZval, IntoZvalDyn};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{
    array, contains, copy, entry_reference, get, insert, key_value, pending_exception,
};
use crate::subscriber::read;
use crate::values::{CheckedCall, Property, assign_key, each};

mod inference;
mod ordering;
mod registration;

unsafe extern "C" {
    fn symfony_zend_cast_array(value: *mut Zval);
    fn symfony_zend_cast_string(value: *mut Zval);
    fn symfony_zend_array_key(value: *mut Zval, result: *mut Zval);
}

fn builtin(name: &str, arguments: Vec<&dyn IntoZvalDyn>) -> PhpResult<Zval> {
    Ok(name.into_zval(false)?.try_call(arguments)?)
}

fn callback(
    callbacks: &ZendHashTable,
    name: &str,
    arguments: Vec<&dyn IntoZvalDyn>,
) -> PhpResult<Zval> {
    Ok(callbacks
        .get(name)
        .ok_or_else(|| PhpException::from("Missing compiler callback."))?
        .try_call(arguments)?)
}

fn text(value: &str) -> PhpResult<Zval> {
    Ok(value.into_zval(false)?)
}
fn number(value: i64) -> PhpResult<Zval> {
    Ok(value.into_zval(false)?)
}
fn named(value: &Zval, name: &str) -> PhpResult<Zval> {
    read(value, text(name)?, true)
}
fn at(value: &Zval, index: i64) -> PhpResult<Zval> {
    read(value, number(index)?, false)
}
fn optional(value: &Zval, index: i64) -> PhpResult<Zval> {
    read(value, number(index)?, true)
}
fn or(value: Zval, fallback: impl FnOnce() -> PhpResult<Zval>) -> PhpResult<Zval> {
    if value.dereference().is_null() {
        fallback()
    } else {
        Ok(value)
    }
}
fn append(values: &mut Zval, value: Zval) -> PhpResult {
    crate::listener_array(values)?.push(value)?;
    pending_exception()
}
fn list(values: Vec<Zval>) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    for value in values {
        append(&mut result, value)?;
    }
    Ok(result)
}
fn cast_array(value: &Zval) -> PhpResult<Zval> {
    let mut result = copy(value);
    // SAFETY: Zend casts an owned zval with the same scalar and object rules as PHP.
    unsafe { symfony_zend_cast_array(&mut result) };
    pending_exception()?;
    Ok(result)
}
fn string(value: &Zval) -> PhpResult<Zval> {
    let mut result = copy(value);
    // SAFETY: The owned value roots the object during a possible __toString callback.
    unsafe { symfony_zend_cast_string(&mut result) };
    pending_exception()?;
    Ok(result)
}
fn array_key(value: &Zval) -> PhpResult<Zval> {
    if value.long().is_some() || value.is_string() {
        return Ok(copy(value));
    }
    let mut value = copy(value);
    let mut result = Zval::null();
    // SAFETY: Zend validates and converts a rooted key, including float-key diagnostics.
    unsafe { symfony_zend_array_key(&mut value, &mut result) };
    pending_exception()?;
    Ok(result)
}
fn put(values: &mut Zval, key: &Zval, value: &Zval) -> PhpResult {
    assign_key(values, &array_key(key)?, value)
}
fn push_key(values: &mut Zval, key: &Zval, value: Zval) -> PhpResult {
    let key = array_key(key)?;
    if !contains(values, &key)? {
        insert(values, &key, Zval::new_array())?;
    }
    let mut bucket = entry_reference(values, &key)?;
    append(&mut bucket, value)
}
fn union(left: &Zval, right: &Zval) -> PhpResult<Zval> {
    let mut result = copy(left);
    for (key, value) in array(right)?.iter() {
        let key = key_value(key)?;
        if get(&result, &key)?.is_none() {
            insert(&mut result, &key, copy(value))?;
        }
    }
    Ok(result)
}
fn constraints(params: &Zval) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    for direction in ["before", "after"] {
        let targets = cast_array(&named(params, direction)?)?;
        if targets.coerce_to_bool() {
            insert(&mut result, &text(direction)?, targets)?;
        }
    }
    Ok(result)
}
fn parameter(container: &Zval, name: &str) -> PhpResult<Zval> {
    if container
        .call_method("hasParameter", vec![&name])?
        .coerce_to_bool()
    {
        container.call_method("getParameter", vec![&name])
    } else {
        Ok(Zval::new_array())
    }
}

#[php_function]
pub fn symfony_rust_add_event_aliases(container: &Zval, properties: &ZendHashTable) -> PhpResult {
    for (index, name) in [
        "event_dispatcher.event_aliases",
        "event_dispatcher.hot_path_events",
        "event_dispatcher.no_preload_events",
    ]
    .iter()
    .enumerate()
    {
        let values = Property::at(properties, index as i64)?;
        if !values.value().coerce_to_bool() {
            continue;
        }
        let previous = parameter(container, name)?;
        let mut merged = builtin("array_merge", vec![&previous, values.value()])?;
        if index != 0 {
            merged = builtin("array_unique", vec![&merged])?;
            merged = builtin("array_values", vec![&merged])?;
        }
        container.call_method("setParameter", vec![name, &merged])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_compile_listeners(container: &Zval, callbacks: &ZendHashTable) -> PhpResult {
    let definitions =
        container.call_method("findTaggedServiceIds", vec![&"event_dispatcher.dispatcher"])?;
    'definitions: for (id, _) in array(&definitions)?.iter() {
        let id = key_value(id)?;
        let definition = container.call_method("getDefinition", vec![&id])?;
        if definition
            .call_method("isAbstract", vec![])?
            .coerce_to_bool()
        {
            continue;
        }
        let mut dispatcher = copy(&definition);
        loop {
            let inner = callback(callbacks, "inner", vec![&dispatcher])?;
            if inner.is_null() {
                break;
            }
            if !container
                .call_method("hasDefinition", vec![&inner])?
                .coerce_to_bool()
            {
                continue 'definitions;
            }
            dispatcher = container.call_method("getDefinition", vec![&inner])?;
            let calls = dispatcher.call_method("getMethodCalls", vec![])?;
            if calls.coerce_to_bool() {
                callback(
                    callbacks,
                    "inner_call",
                    vec![&id, &at(&at(&calls, 0)?, 0)?, &inner],
                )?;
                continue 'definitions;
            }
        }
        if dispatcher
            .call_method("getArguments", vec![])?
            .coerce_to_bool()
        {
            continue;
        }
        let class = dispatcher.call_method("getClass", vec![])?;
        let class = if class.coerce_to_bool() {
            container
                .call_method("getParameterBag", vec![])?
                .call_method("resolveValue", vec![&class])?
        } else {
            Zval::null()
        };
        if class.zend_str().map(|s| s.as_bytes())
            != Some(b"Symfony\\Component\\EventDispatcher\\EventDispatcher")
        {
            continue;
        }
        let mut listeners = Zval::new_array();
        let mut references = Zval::new_array();
        let calls = definition.call_method("getMethodCalls", vec![])?;
        for (_, call) in array(&calls)?.iter() {
            let method = at(call, 0)?;
            if method.zend_str().map(|s| s.as_bytes()) != Some(b"addListener") {
                callback(callbacks, "other_call", vec![&id, &method])?;
                continue 'definitions;
            }
            let arguments = at(call, 1)?;
            let event = optional(&arguments, 0)?;
            let listener = optional(&arguments, 1)?;
            if !event.is_string()
                || !listener.is_array()
                || !callback(callbacks, "lazy", vec![&optional(&listener, 0)?])?.coerce_to_bool()
                || !optional(&listener, 1)?.is_string()
            {
                callback(callbacks, "not_lazy", vec![&id])?;
                continue 'definitions;
            }
            let reference = at(&at(&listener, 0)?.call_method("getValues", vec![])?, 0)?;
            put(&mut references, &string(&reference)?, &reference)?;
            if !contains(&listeners, &event)? {
                insert(&mut listeners, &event, Zval::new_array())?;
            }
            let mut priorities = entry_reference(&mut listeners, &event)?;
            let priority = or(optional(&arguments, 2)?, || number(0))?;
            push_key(
                &mut priorities,
                &priority,
                list(vec![string(&reference)?, at(&listener, 1)?])?,
            )?;
        }
        if !listeners.coerce_to_bool() {
            continue;
        }
        let names: Vec<_> = array(&listeners)?
            .iter()
            .map(|(key, _)| key_value(key))
            .collect::<PhpResult<_>>()?;
        for name in names {
            let priorities = entry_reference(&mut listeners, &name)?;
            builtin("krsort", vec![&priorities])?;
        }
        dispatcher.call_method(
            "setClass",
            vec![&"Symfony\\Component\\EventDispatcher\\CompiledEventDispatcher"],
        )?;
        let locator = callback(callbacks, "locator", vec![&references])?;
        dispatcher.call_method("setArguments", vec![&list(vec![listeners, locator])?])?;
        definition.call_method("setMethodCalls", vec![&Zval::new_array()])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_extract_subscriber(
    properties: &ZendHashTable,
    subscriber: &Zval,
    typed_constraints: &Zval,
    iterate: &Zval,
) -> PhpResult {
    let mut listeners = Property::at(properties, 0)?;
    let declarations = subscriber.call_method("getSubscribedEvents", vec![])?;
    for (name, params) in array(&declarations)?.iter() {
        let name = key_value(name)?;
        let params = copy(params);
        if params.is_string() {
            append(
                listeners.value_mut(),
                list(vec![name, params, Zval::null(), Zval::new_array()])?,
            )?;
        } else if crate::subscriber::has_method(&params)? {
            let method = read(&params, text("method")?, false)?;
            let priority = named(&params, "priority")?;
            let constraints = typed_constraints.try_call(vec![&params])?;
            append(
                listeners.value_mut(),
                list(vec![name, method, priority, constraints])?,
            )?;
        } else if at(&params, 0)?.is_string() {
            append(
                listeners.value_mut(),
                list(vec![
                    name,
                    at(&params, 0)?,
                    optional(&params, 1)?,
                    Zval::new_array(),
                ])?,
            )?;
        } else {
            each(&params, iterate, |_, listener| {
                let method = or(named(&listener, "method")?, || at(&listener, 0))?;
                let priority = or(named(&listener, "priority")?, || optional(&listener, 1))?;
                let constraints = typed_constraints.try_call(vec![&listener])?;
                append(
                    listeners.value_mut(),
                    list(vec![copy(&name), method, priority, constraints])?,
                )
            })?;
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_compiler_constraints(params: &Zval) -> PhpResult<Zval> {
    constraints(params)
}

#[php_function]
pub fn symfony_rust_extract_events(
    properties: &ZendHashTable,
    declarations: &Zval,
) -> PhpResult<Zval> {
    let aliases = Property::at(properties, 0)?;
    let declarations = declarations.try_call(vec![])?;
    let mut events = Zval::new_array();
    for (name, params) in array(&declarations)?.iter() {
        let name = key_value(name)?;
        let name = or(read(aliases.value(), copy(&name), true)?, || Ok(name))?;
        put(&mut events, &name, params)?;
    }
    Ok(events)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = module
        .function(wrap_function!(symfony_rust_add_event_aliases))
        .function(wrap_function!(symfony_rust_compile_listeners))
        .function(wrap_function!(symfony_rust_extract_subscriber))
        .function(wrap_function!(symfony_rust_compiler_constraints))
        .function(wrap_function!(symfony_rust_extract_events));
    let module = registration::register(module);
    let module = inference::register(module);
    ordering::register(module)
}
