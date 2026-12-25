use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};
use ext_php_rs::zend::ExecutorGlobals;

unsafe extern "C" {
    fn symfony_zend_read_offset(value: *mut Zval, key: *mut Zval, result: *mut Zval, silent: bool);
    fn symfony_zend_isset_string(value: *mut Zval, key: *mut Zval) -> bool;
    fn symfony_zend_array_cast_nonempty(value: *mut Zval) -> bool;
    fn symfony_zend_event_declarations(subscriber: *const Zval, result: *mut Zval) -> bool;
    fn symfony_zend_event_registry(
        receiver: *const Zval,
        name: *const std::ffi::c_char,
        length: usize,
        slots: *mut *mut Zval,
    ) -> bool;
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

pub(crate) fn event_name(key: ArrayKey<'_>) -> PhpResult<Zval> {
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

fn declarations(subscriber: &Zval) -> PhpResult<Zval> {
    let mut result = Zval::null();
    // SAFETY: The PHP call roots the subscriber. Zend initializes the result.
    if unsafe { symfony_zend_event_declarations(subscriber.dereference(), &mut result) } {
        pending_exception()?;
        return Ok(copy(&result));
    }
    Ok(copy(
        &subscriber.try_call_method("getSubscribedEvents", vec![])?,
    ))
}

type Row<'a> = (&'a Zval, i64);

// Return the method and priority of the usual array forms. A missing
// method, another type or a before/after key keeps the general path.
fn row(params: &ZendHashTable, nested: bool) -> Option<Row<'_>> {
    let field = |value: Option<&'_ Zval>| value.is_some_and(|value| !value.dereference().is_null());
    let integer = |value: &Zval| value.dereference().long();
    if field(params.get("method")) {
        let method = params.get("method")?.dereference();
        let priority = match params.get("priority") {
            Some(priority) => integer(priority)?,
            None if nested && field(params.get_index(1)) => integer(params.get_index(1)?)?,
            None if params.get("before").is_none() && params.get("after").is_none() => 0,
            None => return None,
        };
        return method.is_string().then_some((method, priority));
    }
    let method = params.get_index(0)?.dereference();
    if !method.is_string() || (nested && params.get("priority").is_some()) {
        return None;
    }
    let priority = match params.get_index(1) {
        Some(priority) => integer(priority)?,
        None if nested && (params.get("before").is_some() || params.get("after").is_some()) => {
            return None;
        }
        None => 0,
    };
    Some((method, priority))
}

fn rows(params: &Zval) -> Option<Vec<Row<'_>>> {
    if params.is_string() {
        return Some(vec![(params, 0)]);
    }
    let params = params.array()?;
    if params.get("method").is_some() || !params.get_index(0)?.dereference().is_array() {
        return Some(vec![row(params, false)?]);
    }
    params
        .values()
        .map(|item| row(item.dereference().array()?, true))
        .collect()
}

fn registry(dispatcher: &Zval, name: &Zval, method: &std::ffi::CStr) -> Option<[*mut Zval; 3]> {
    let mut slots = [std::ptr::null_mut(); 3];
    // SAFETY: The bridge fills the slots of the rooted dispatcher.
    (name.is_string()
        && unsafe {
            symfony_zend_event_registry(
                dispatcher.dereference(),
                method.as_ptr(),
                method.count_bytes(),
                slots.as_mut_ptr(),
            )
        })
    .then_some(slots)
}

fn remove_listener(dispatcher: &Zval, name: &Zval, listener: &Zval) -> PhpResult {
    if let Some([listeners, sorted, optimized]) = registry(dispatcher, name, c"removelistener") {
        // SAFETY: The dispatcher roots three distinct slots. The function
        // releases the removed values after its last write.
        let removed = unsafe {
            crate::dispatch::remove(
                &mut *listeners,
                &mut *sorted,
                &mut *optimized,
                name,
                listener,
            )
        };
        pending_exception()?;
        if removed {
            return Ok(());
        }
    }
    dispatcher.try_call_method("removeListener", vec![name, listener])?;
    Ok(())
}

// Write to the registry as addListener() does. False means that nothing
// was added, so that the caller can call the PHP method.
fn register_rows(
    dispatcher: &Zval,
    subscriber: &Zval,
    name: &Zval,
    params: &Zval,
) -> PhpResult<bool> {
    let Some(slots) = registry(dispatcher, name, c"addlistener") else {
        return Ok(false);
    };
    let Some(rows) = rows(params) else {
        return Ok(false);
    };
    for (position, (method, priority)) in rows.into_iter().enumerate() {
        let listener = callable(subscriber, copy(method))?;
        // SAFETY: Each borrow ends before a destructor can run.
        if !unsafe { crate::dispatch::add(&mut *slots[0], name, &listener, priority) } {
            pending_exception()?;
            if position == 0 {
                return Ok(false);
            }
            return Err(PhpException::from("Invalid listener registry."));
        }
        for slot in &slots[1..] {
            // SAFETY: As above. A subclass leaves the optimized list unset.
            let cache = unsafe { &mut **slot };
            if cache
                .dereference()
                .array()
                .is_some_and(|cache| crate::values::lookup_string(cache, name).is_some())
            {
                drop(crate::registry::remove(cache, name)?);
                pending_exception()?;
            }
        }
    }
    Ok(true)
}

#[php_function]
pub fn symfony_rust_add_subscriber(
    dispatcher: &Zval,
    subscriber: &Zval,
    default_priority: &Zval,
    iterate: &Zval,
) -> PhpResult {
    let declarations = declarations(subscriber)?;
    for (key, params) in array(&declarations)?.iter() {
        // PHP can reject the arguments of the previous declaration.
        pending_exception()?;
        let name = event_name(key)?;
        let params = copy(params);
        if register_rows(dispatcher, subscriber, &name, &params)? {
            continue;
        }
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
    let declarations = declarations(subscriber)?;
    for (key, params) in array(&declarations)?.iter() {
        // PHP can reject the arguments of the previous declaration.
        pending_exception()?;
        let name = event_name(key)?;
        let params = copy(params);
        if params.is_array()
            && !has_method(&params)?
            && indexed(&params, 0, false)?.array().is_some()
        {
            for (_, row) in array(&params)?.iter() {
                let row = copy(row);
                let listener = callable(subscriber, method(&row)?)?;
                remove_listener(dispatcher, &name, &listener)?;
            }
        } else {
            let method = if params.is_string() {
                params
            } else {
                method(&params)?
            };
            let listener = callable(subscriber, method)?;
            remove_listener(dispatcher, &name, &listener)?;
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
