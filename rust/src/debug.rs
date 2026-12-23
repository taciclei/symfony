use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::dispatcher_slots::DispatcherSlots;
use crate::registry::{
    array, contains, copy, entry_reference, get, insert, key_value, pending_exception,
};
use crate::values::{CheckedCall, Property, assign_key, pair};

const STACK: i64 = 0;
const ORPHANED: i64 = 1;
const DEPTH: i64 = 2;
const INFOS: i64 = 3;
const ORIGINALS: i64 = 4;
const REQUEST: i64 = 5;
const LOGGER: i64 = 6;

// Dispatchers, loggers and listeners can clone the traceable dispatcher.
// Release each property reference before calling them.
struct TraceState<'a>(DispatcherSlots<'a>);

impl TraceState<'_> {
    fn open(&self, slot: i64) -> PhpResult<Property> {
        self.0.open(slot)
    }

    fn read(&self, slot: i64) -> PhpResult<Zval> {
        Ok(copy(self.open(slot)?.value()))
    }
}

fn bucket(values: &mut Zval, name: &Zval) -> PhpResult<Zval> {
    if !contains(values, name)? {
        insert(values, name, Zval::new_array())?;
    }
    entry_reference(values, name)
}

fn event_bucket(values: &mut Zval, hash: &Zval, name: &Zval) -> PhpResult<Zval> {
    bucket(&mut bucket(values, hash)?, name)
}

fn field(value: &Zval, name: &str) -> PhpResult<Zval> {
    Ok(array(value)?.get(name).map(copy).unwrap_or_else(Zval::null))
}

fn list(values: &[&Zval]) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    for value in values {
        crate::listener_array(&mut result)?.push(copy(value))?;
    }
    Ok(result)
}

fn is_wrapped(value: &Zval) -> bool {
    value.object().is_some_and(|object| {
        object
            .get_class_name()
            .is_ok_and(|name| name == "Symfony\\Component\\EventDispatcher\\Debug\\WrappedListener")
    })
}

#[php_function]
pub fn symfony_rust_debug_pre_process(
    properties: DispatcherSlots<'_>,
    dispatcher: &Zval,
    name: &Zval,
    wrap: &Zval,
    track: &Zval,
) -> PhpResult<Zval> {
    let state = TraceState(properties);
    let depth = get(&state.read(DEPTH)?, name)?
        .and_then(|value| value.long())
        .unwrap_or(0);
    let depth = depth
        .checked_add(1)
        .ok_or_else(|| PhpException::from("Dispatch depth overflow."))?
        .into_zval(false)?;
    assign_key(state.open(DEPTH)?.value_mut(), name, &depth)?;
    if !dispatcher
        .call_method("hasListeners", vec![name])?
        .coerce_to_bool()
    {
        let mut events = bucket(state.open(ORPHANED)?.value_mut(), &state.read(REQUEST)?)?;
        crate::listener_array(&mut events)?.push(copy(name))?;
        return Ok(Zval::new_array());
    }
    let listeners = dispatcher.call_method("getListeners", vec![name])?;
    let mut result = Zval::new_array();
    for (_, listener) in array(&listeners)?.iter() {
        let original = if is_wrapped(listener) {
            listener.call_method("getWrappedListener", vec![])?
        } else {
            copy(listener)
        };
        let wrapped = wrap.try_call(vec![&original])?;
        crate::listener_array(&mut result)?.push(copy(&wrapped))?;
        let info = list(&[name, &state.read(REQUEST)?])?;
        track.try_call(vec![&wrapped, &info])?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_debug_collect(
    properties: DispatcherSlots<'_>,
    listener: &Zval,
    name: &Zval,
) -> PhpResult {
    let state = TraceState(properties);
    let original = listener.call_method("getWrappedListener", vec![])?;
    let requests =
        get(&state.read(ORIGINALS)?, &state.read(REQUEST)?)?.unwrap_or_else(Zval::new_array);
    let originals = get(&requests, name)?.unwrap_or_else(Zval::new_array);
    let mut found = None;
    for (index, value) in array(&originals)?.iter() {
        if value.dereference().is_identical(original.dereference()) {
            found = Some(key_value(index)?);
            break;
        }
    }
    if let Some(index) = found {
        let mut infos = event_bucket(state.open(INFOS)?.value_mut(), &state.read(REQUEST)?, name)?;
        let mut entry = entry_reference(&mut infos, &index)?;
        let count = field(&entry, "count")?.long().unwrap_or(0);
        let count = count
            .checked_add(1)
            .ok_or_else(|| PhpException::from("Listener count overflow."))?
            .into_zval(false)?;
        assign_key(&mut entry, &"count".into_zval(false)?, &count)?;
    } else {
        let mut originals = event_bucket(
            state.open(ORIGINALS)?.value_mut(),
            &state.read(REQUEST)?,
            name,
        )?;
        crate::listener_array(&mut originals)?.push(original)?;
        let info = listener.call_method("getInfo", vec![name])?;
        let mut entry = Zval::new_array();
        crate::listener_array(&mut entry)?.insert("info", info)?;
        crate::listener_array(&mut entry)?.insert("count", 1_i64)?;
        let mut infos = event_bucket(state.open(INFOS)?.value_mut(), &state.read(REQUEST)?, name)?;
        crate::listener_array(&mut infos)?.push(entry)?;
    }
    Ok(())
}

fn log(logger: &Zval, message: &str, context: &Zval) -> PhpResult {
    if !logger.is_null() {
        logger.call_method("debug", vec![&message, context])?;
    }
    Ok(())
}

fn detach(state: &TraceState, listener: &Zval) -> PhpResult {
    let stack = state.read(STACK)?;
    if !stack.is_null() {
        stack.call_method("offsetUnset", vec![listener])?;
    }
    Ok(())
}

fn walk(mut iterator: Zval, mut visit: impl FnMut(&Zval) -> PhpResult) -> PhpResult {
    let cursor = crate::OwnedIterator(
        iterator
            .traversable()
            .ok_or_else(|| PhpException::from("Missing debug iterator."))?,
    );
    if !cursor.0.rewind() {
        return Err(PhpException::from("Unable to rewind debug iterator."));
    }
    while cursor.0.valid() {
        let row = copy(
            cursor
                .0
                .get_current_data()
                .ok_or_else(|| PhpException::from("Missing debug entry."))?,
        );
        visit(&row)?;
        if !cursor.0.move_forward() {
            return Err(PhpException::from("Unable to advance debug iterator."));
        }
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_debug_post_process(
    properties: DispatcherSlots<'_>,
    name: &Zval,
    listeners: &ZendHashTable,
    collect: &Zval,
    iterate_stack: &Zval,
) -> PhpResult {
    let state = TraceState(properties);
    let logger = state.read(LOGGER)?;
    if state.read(STACK)?.is_null() {
        return Ok(());
    }
    let depth = get(&state.read(DEPTH)?, name)?
        .and_then(|value| value.long())
        .unwrap_or(1);
    let depth = depth
        .checked_sub(1)
        .ok_or_else(|| PhpException::from("Dispatch depth underflow."))?;
    assign_key(
        state.open(DEPTH)?.value_mut(),
        name,
        &depth.into_zval(false)?,
    )?;
    let mut skipped = false;
    for (_, listener) in listeners.iter() {
        let mut context = Zval::new_array();
        if !logger.is_null() {
            crate::listener_array(&mut context)?.insert("event", copy(name))?;
            crate::listener_array(&mut context)?
                .insert("listener", listener.call_method("getPretty", vec![])?)?;
        }
        if listener.call_method("wasCalled", vec![])?.coerce_to_bool() {
            log(
                &logger,
                "Notified event \"{event}\" to listener \"{listener}\".",
                &context,
            )?;
            collect.try_call(vec![listener, name])?;
        }
        detach(&state, listener)?;
        if skipped {
            log(
                &logger,
                "Listener \"{listener}\" was not called for event \"{event}\".",
                &context,
            )?;
        }
        if listener
            .call_method("stoppedPropagation", vec![])?
            .coerce_to_bool()
        {
            log(
                &logger,
                "Listener \"{listener}\" stopped propagation of the event \"{event}\".",
                &context,
            )?;
            skipped = true;
        }
    }
    let depth = crate::subscriber::read(&state.read(DEPTH)?, copy(name), false)?;
    if depth.long().unwrap_or(0) > 0 {
        return Ok(());
    }
    let mut stale = Zval::new_array();
    walk(iterate_stack.try_call(vec![])?, |row| {
        let (listener, event) = pair(row)?;
        if event.dereference().is_identical(name.dereference()) {
            crate::listener_array(&mut stale)?.push(listener)?;
        }
        Ok(())
    })?;
    for (_, listener) in array(&stale)?.iter() {
        if listener.call_method("wasCalled", vec![])?.coerce_to_bool() {
            collect.try_call(vec![listener, name])?;
        }
        detach(&state, listener)?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_debug_called(infos: &ZendHashTable, hash: &Zval) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    for (request, events) in infos.iter() {
        if !hash.dereference().is_null() && !key_value(request)?.is_identical(hash.dereference()) {
            continue;
        }
        for (_, entries) in array(events)?.iter() {
            for (_, entry) in array(entries)?.iter() {
                let info = field(entry, "info")?;
                let count = field(entry, "count")?.long().unwrap_or(0);
                for _ in 0..count {
                    crate::listener_array(&mut result)?.push(copy(&info))?;
                }
            }
        }
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_debug_orphaned(orphaned: &ZendHashTable, hash: &Zval) -> PhpResult<Zval> {
    if !hash.dereference().is_null() {
        return Ok(orphaned
            .get(crate::registry::key(hash)?)
            .map(copy)
            .unwrap_or_else(Zval::new_array));
    }
    let mut result = Zval::new_array();
    for (_, events) in orphaned.iter() {
        for (_, event) in array(events)?.iter() {
            crate::listener_array(&mut result)?.push(copy(event))?;
        }
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_debug_flatten(listeners: &ZendHashTable, priorities: bool) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    for (event, listeners) in listeners.iter() {
        let event = key_value(event)?;
        if priorities {
            for (priority, listeners) in array(listeners)?.iter() {
                let priority = key_value(priority)?;
                for (_, listener) in array(listeners)?.iter() {
                    let mut entries = bucket(&mut result, &event)?;
                    crate::listener_array(&mut entries)?.push(list(&[listener, &priority])?)?;
                }
            }
        } else {
            for (_, listener) in array(listeners)?.iter() {
                let mut entries = bucket(&mut result, &event)?;
                crate::listener_array(&mut entries)?.push(list(&[listener, &Zval::null()])?)?;
            }
        }
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_debug_not_called(
    listeners: &ZendHashTable,
    originals: &ZendHashTable,
    hash: &Zval,
    wrap: &Zval,
) -> PhpResult<Zval> {
    let mut called = Vec::new();
    for (request, events) in originals.iter() {
        if !hash.dereference().is_null() && !key_value(request)?.is_identical(hash.dereference()) {
            continue;
        }
        for (_, entries) in array(events)?.iter() {
            for (_, listener) in array(entries)?.iter() {
                called.push(copy(listener));
            }
        }
    }
    let mut reports = Vec::new();
    for (event, listeners) in listeners.iter() {
        let event = key_value(event)?;
        for (_, row) in array(listeners)?.iter() {
            let (listener, priority) = pair(row)?;
            if called
                .iter()
                .any(|called| called.dereference().is_identical(listener.dereference()))
            {
                continue;
            }
            let listener = if is_wrapped(&listener) {
                listener
            } else {
                wrap.try_call(vec![&listener, &priority])?
            };
            let info = listener.call_method("getInfo", vec![&event])?;
            let name = field(&info, "event")?
                .zend_str()
                .ok_or_else(|| PhpException::from("Missing report event name."))?
                .as_bytes()
                .to_vec();
            let priority = field(&info, "priority")?.long();
            reports.push((reports.len() as i64, name, priority, info));
        }
    }
    // Stable ordering matches uasort: absent priorities precede integers, then integers descend. Original keys survive sorting.
    reports.sort_by(|a, b| {
        a.1.cmp(&b.1).then_with(|| match (a.2, b.2) {
            (Some(a), Some(b)) => b.cmp(&a),
            (None, Some(_)) => std::cmp::Ordering::Less,
            (Some(_), None) => std::cmp::Ordering::Greater,
            (None, None) => std::cmp::Ordering::Equal,
        })
    });
    let mut result = Zval::new_array();
    for (index, _, _, info) in reports {
        crate::listener_array(&mut result)?.insert(index, info)?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_debug_reset(properties: DispatcherSlots<'_>) -> PhpResult {
    let state = TraceState(properties);
    state.open(STACK)?.set(Zval::null())?;
    state.open(ORPHANED)?.set(Zval::new_array())?;
    state.open(REQUEST)?.set(0_i64.into_zval(false)?)?;
    state.open(DEPTH)?.set(Zval::new_array())?;
    state.open(INFOS)?.set(Zval::new_array())?;
    state.open(ORIGINALS)?.set(Zval::new_array())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_debug_pre_process))
        .function(wrap_function!(symfony_rust_debug_collect))
        .function(wrap_function!(symfony_rust_debug_post_process))
        .function(wrap_function!(symfony_rust_debug_called))
        .function(wrap_function!(symfony_rust_debug_orphaned))
        .function(wrap_function!(symfony_rust_debug_flatten))
        .function(wrap_function!(symfony_rust_debug_not_called))
        .function(wrap_function!(symfony_rust_debug_reset))
}
