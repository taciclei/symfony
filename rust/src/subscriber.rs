use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};
use ext_php_rs::zend::ExecutorGlobals;

unsafe extern "C" {
    fn symfony_zend_read_offset(value: *mut Zval, key: *mut Zval, result: *mut Zval, silent: bool);
    fn symfony_zend_isset_string(value: *mut Zval, key: *mut Zval) -> bool;
    fn symfony_zend_array_cast_nonempty(value: *mut Zval) -> bool;
}

fn pending_exception() -> PhpResult {
    if ExecutorGlobals::has_exception() {
        return Err(PhpException::from(
            "The subscriber operation threw an exception.",
        ));
    }
    Ok(())
}

fn copy(value: &Zval) -> Zval {
    value.dereference().shallow_clone()
}

fn array(value: &Zval) -> PhpResult<&ZendHashTable> {
    value
        .array()
        .ok_or_else(|| PhpException::from("Expected subscriber declarations."))
}

pub(crate) fn read(value: &Zval, mut key: Zval, silent: bool) -> PhpResult<Zval> {
    let mut value = copy(value);
    let mut result = Zval::null();
    // SAFETY: Owned zvals keep the container and key alive across ArrayAccess callbacks. Zend implements offset warnings and null coalescing.
    unsafe { symfony_zend_read_offset(&mut value, &mut key, &mut result, silent) };
    pending_exception()?;
    Ok(result)
}

fn named(value: &Zval, key: &str, silent: bool) -> PhpResult<Zval> {
    read(value, key.into_zval(false)?, silent)
}

fn indexed(value: &Zval, key: i64, silent: bool) -> PhpResult<Zval> {
    read(value, key.into_zval(false)?, silent)
}

pub(crate) fn has_method(value: &Zval) -> PhpResult<bool> {
    let mut value = copy(value);
    let mut key = "method".into_zval(false)?;
    // SAFETY: The key is a non-numeric PHP string. The container stays rooted if an ArrayAccess implementation runs user code.
    let result = unsafe { symfony_zend_isset_string(&mut value, &mut key) };
    pending_exception()?;
    Ok(result)
}

fn event_name(key: ArrayKey<'_>) -> PhpResult<Zval> {
    Ok(match key {
        ArrayKey::Long(index) => index.into_zval(false)?,
        ArrayKey::String(name) => name.into_zval(false)?,
        ArrayKey::Str(name) => name.into_zval(false)?,
        ArrayKey::ZendString(name) => {
            let mut result = Zval::null();
            result.set_zend_string(name.to_owned());
            result
        }
    })
}

fn callable(subscriber: &Zval, method: Zval) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    let values = crate::listener_array(&mut result)?;
    values.push(copy(subscriber))?;
    values.push(copy(&method))?;
    Ok(result)
}

fn method(params: &Zval) -> PhpResult<Zval> {
    let method = named(params, "method", true)?;
    if !method.dereference().is_null() {
        return Ok(method);
    }
    indexed(params, 0, false)
}

fn priority(
    params: &Zval,
    positional: bool,
    subscriber: &Zval,
    name: &Zval,
    default_priority: &Zval,
) -> PhpResult<Zval> {
    let named = named(params, "priority", true)?;
    if !named.dereference().is_null() {
        return Ok(named);
    }
    if positional {
        let priority = indexed(params, 1, true)?;
        if !priority.dereference().is_null() {
            return Ok(priority);
        }
    }
    Ok(default_priority.try_call(vec![subscriber, name, params])?)
}

fn each_row(params: &Zval, iterate: &Zval, mut visit: impl FnMut(&Zval) -> PhpResult) -> PhpResult {
    if let Some(rows) = params.array() {
        for (_, row) in rows.iter() {
            visit(&copy(row))?;
        }
        return Ok(());
    }
    // PHP keeps object iteration in the dispatcher's scope, including hooks and warnings for invalid scalar groups.
    let mut generator = iterate.try_call(vec![params])?;
    let cursor = crate::OwnedIterator(
        generator
            .traversable()
            .ok_or_else(|| PhpException::from("Missing subscriber iterator."))?,
    );
    if !cursor.0.rewind() {
        return Err(PhpException::from(
            "Unable to rewind subscriber declarations.",
        ));
    }
    let mut current = None;
    while cursor.0.valid() {
        let row = cursor
            .0
            .get_current_data()
            .ok_or_else(|| PhpException::from("Missing subscriber declaration."))?;
        drop(current.replace(copy(row)));
        if let Some(row) = current.as_ref() {
            visit(row)?;
        }
        if !cursor.0.move_forward() {
            return Err(PhpException::from(
                "Unable to advance subscriber declarations.",
            ));
        }
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_add_subscriber(
    dispatcher: &Zval,
    subscriber: &Zval,
    default_priority: &Zval,
    iterate: &Zval,
) -> PhpResult {
    let declarations = copy(&subscriber.try_call_method("getSubscribedEvents", vec![])?);
    for (key, params) in array(&declarations)?.iter() {
        let name = event_name(key)?;
        let params = copy(params);
        if params.is_string() {
            let listener = callable(subscriber, params)?;
            dispatcher.try_call_method("addListener", vec![&name, &listener])?;
        } else if has_method(&params)? {
            let listener = callable(subscriber, named(&params, "method", false)?)?;
            let priority = priority(&params, false, subscriber, &name, default_priority)?;
            dispatcher.try_call_method("addListener", vec![&name, &listener, &priority])?;
        } else if indexed(&params, 0, false)?.dereference().is_string() {
            let listener = callable(subscriber, indexed(&params, 0, false)?)?;
            let mut priority = indexed(&params, 1, true)?;
            if priority.dereference().is_null() {
                priority = 0_i64.into_zval(false)?;
            }
            dispatcher.try_call_method("addListener", vec![&name, &listener, &priority])?;
        } else {
            each_row(&params, iterate, |row| {
                let listener = callable(subscriber, method(row)?)?;
                let priority = priority(row, true, subscriber, &name, default_priority)?;
                dispatcher.try_call_method("addListener", vec![&name, &listener, &priority])?;
                Ok(())
            })?;
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_remove_subscriber(dispatcher: &Zval, subscriber: &Zval) -> PhpResult {
    let declarations = copy(&subscriber.try_call_method("getSubscribedEvents", vec![])?);
    for (key, params) in array(&declarations)?.iter() {
        let name = event_name(key)?;
        let params = copy(params);
        if params.is_array()
            && !has_method(&params)?
            && indexed(&params, 0, false)?.array().is_some()
        {
            for (_, row) in array(&params)?.iter() {
                let row = copy(row);
                let listener = callable(subscriber, method(&row)?)?;
                dispatcher.try_call_method("removeListener", vec![&name, &listener])?;
            }
        } else {
            let method = if params.is_string() {
                params
            } else {
                method(&params)?
            };
            let listener = callable(subscriber, method)?;
            dispatcher.try_call_method("removeListener", vec![&name, &listener])?;
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_subscriber_has_constraints(params: &ZendHashTable) -> PhpResult<bool> {
    for name in ["before", "after"] {
        if let Some(value) = params.get(name) {
            let mut value = copy(value);
            // SAFETY: Converting an owned copy reproduces PHP's array cast, including scalar false/zero and object properties, without changing the declaration.
            let nonempty = unsafe { symfony_zend_array_cast_nonempty(&mut value) };
            pending_exception()?;
            if nonempty {
                return Ok(true);
            }
        }
    }
    Ok(false)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_add_subscriber))
        .function(wrap_function!(symfony_rust_remove_subscriber))
        .function(wrap_function!(symfony_rust_subscriber_has_constraints))
}
