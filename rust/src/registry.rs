use ext_php_rs::boxed::ZBox;
use ext_php_rs::convert::{IntoZval, IntoZvalDyn};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::Bucket;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, PhpRef, ZendHashTable, ZendObject, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals, ce};

use crate::dispatcher_slots::DispatcherSlots;
use crate::listener_array;
use crate::values::{Property, lookup_string};

unsafe extern "C" {
    pub(crate) fn symfony_zend_has_exception() -> bool;
    fn symfony_zend_reference(value: *mut Zval, result: *mut Zval);
    fn symfony_zend_append_reference(array: *mut Zval, result: *mut Zval);
    fn symfony_zend_iter_init(array: *mut Zval) -> u32;
    fn symfony_zend_iter_next(
        iterator: u32,
        array: *mut Zval,
        key: *mut Zval,
        result: *mut Zval,
    ) -> bool;
    fn symfony_zend_iter_destroy(iterator: u32);
    fn symfony_zend_assign_index(array: *mut Zval, index: i64, value: *mut Zval);
    fn symfony_zend_assign(reference: *mut Zval, value: *mut Zval);
    fn symfony_zend_is_closure(value: *const Zval) -> bool;
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
    fn symfony_zend_sort(
        array: *mut Zval,
        compare: unsafe extern "C" fn(*const Bucket, *const Bucket) -> i32,
    );
}

pub(crate) fn pending_exception() -> PhpResult {
    // SAFETY: The bridge reads only this PHP thread's exception flag. No
    // reference to the executor globals or exception crosses the boundary.
    if unsafe { symfony_zend_has_exception() } {
        return Err(PhpException::from(
            "The listener operation threw an exception.",
        ));
    }
    Ok(())
}

/// Take the pending exception, as `catch (\Throwable)` does. exit() and the
/// destruction of a suspended fiber unwind PHP with an object that no code can
/// catch, throw or see: it stays in the engine, and the caller must stop.
#[cold]
pub(crate) fn caught() -> PhpResult<Option<ZBox<ZendObject>>> {
    // SAFETY: The executor keeps the pending exception, which has a class.
    let catchable = unsafe {
        ExecutorGlobals::get()
            .exception
            .as_ref()
            .is_none_or(|exception| (*exception.ce).instance_of(ce::throwable()))
    };
    if !catchable {
        pending_exception()?;
    }
    Ok(ExecutorGlobals::take_exception())
}

pub(crate) fn key(value: &Zval) -> PhpResult<ArrayKey<'_>> {
    if let Some(index) = value.long() {
        return Ok(ArrayKey::Long(index));
    }
    value
        .zend_str()
        .map(ArrayKey::from)
        .ok_or_else(|| PhpException::from("Invalid listener registry key."))
}

pub(crate) fn array(value: &Zval) -> PhpResult<&ZendHashTable> {
    value
        .array()
        .ok_or_else(|| PhpException::from("The listener registry must contain arrays."))
}

pub(crate) fn copy(value: &Zval) -> Zval {
    value.dereference().shallow_clone()
}

pub(crate) fn get(values: &Zval, name: &Zval) -> PhpResult<Option<Zval>> {
    Ok(array(values)?.get(key(name)?).map(copy))
}

pub(crate) fn contains(values: &Zval, name: &Zval) -> PhpResult<bool> {
    Ok(array(values)?
        .get(key(name)?)
        .is_some_and(|value| !value.dereference().is_null()))
}

pub(crate) fn nonempty(values: &Zval, name: &Zval) -> PhpResult<bool> {
    Ok(array(values)?
        .get(key(name)?)
        .and_then(Zval::array)
        .is_some_and(|value| !value.is_empty()))
}

pub(crate) fn remove(values: &mut Zval, name: &Zval) -> PhpResult<Option<Zval>> {
    Ok(listener_array(values)?.remove(key(name)?))
}

pub(crate) fn insert(values: &mut Zval, name: &Zval, value: Zval) -> PhpResult {
    // Keep the displaced value alive until the mutable table borrow has ended.
    let old = get(values, name)?;
    listener_array(values)?.insert(key(name)?, value)?;
    drop(old);
    pending_exception()
}

// Return the displaced value. Its destructor may run PHP code.
fn replace(values: &mut Zval, name: &Zval, value: Zval) -> PhpResult<Option<Zval>> {
    let old = get(values, name)?;
    listener_array(values)?.insert(key(name)?, value)?;
    Ok(old)
}

pub(crate) fn entry_reference(values: &mut Zval, name: &Zval) -> PhpResult<Zval> {
    let value = listener_array(values)?
        .get_mut(key(name)?)
        .ok_or_else(|| PhpException::from("Missing listener registry entry."))?;
    let mut reference = Zval::null();
    // SAFETY: Zend owns both the reference and its contents; no table borrow escapes.
    unsafe { symfony_zend_reference(value, &mut reference) };
    Ok(reference)
}

pub(crate) struct References {
    array: Zval,
    iterator: u32,
}

impl References {
    pub(crate) fn new(mut value: Zval) -> PhpResult<Self> {
        array(&value)?;
        // SAFETY: The owned zval is a Zend reference, so mutations during callbacks remain visible.
        let iterator = unsafe { symfony_zend_iter_init(&mut value) };
        Ok(Self {
            array: value,
            iterator,
        })
    }

    pub(crate) fn next(&mut self) -> PhpResult<Option<(Zval, Zval)>> {
        array(&self.array)?;
        let mut key = Zval::null();
        let mut value = Zval::null();
        // SAFETY: The bridge copies the key and reference before PHP can reallocate the table.
        if unsafe { symfony_zend_iter_next(self.iterator, &mut self.array, &mut key, &mut value) } {
            Ok(Some((key, value)))
        } else {
            Ok(None)
        }
    }
}

impl Drop for References {
    fn drop(&mut self) {
        // SAFETY: The iterator index belongs to this cursor, including on exceptional exits.
        unsafe { symfony_zend_iter_destroy(self.iterator) };
    }
}

// Factories and destructors can clone the dispatcher. Keep this open only
// between PHP calls, or the clone shares the properties of its original.
struct State {
    listeners: Zval,
    sorted: Zval,
    removed: Zval,
}

impl State {
    fn open(properties: &DispatcherSlots<'_>) -> PhpResult<Self> {
        let slots = match properties {
            DispatcherSlots::Adapter(values) => Property::slots(values)?,
            DispatcherSlots::Live { .. } => None,
        };
        let reference = |index| -> PhpResult<Zval> {
            let value = match &slots {
                Some(slots) => Property::at(array(slots)?, index)?,
                None => properties.open(index)?,
            }
            .into_reference();
            array(&value)?;
            Ok(value)
        };
        Ok(Self {
            listeners: reference(0)?,
            sorted: reference(1)?,
            removed: reference(2)?,
        })
    }

    fn sort(mut self, properties: &DispatcherSlots<'_>, name: &Zval) -> PhpResult<Zval> {
        let removed = remove(&mut self.removed, name)?.unwrap_or_else(Zval::null);
        loop {
            let mut priorities = entry_reference(&mut self.listeners, name)?;
            sort_priorities(&mut priorities)?;
            let previous = replace(&mut self.sorted, name, Zval::new_array())?;
            drop(self);
            drop(previous);
            pending_exception()?;
            let mut sorted = Zval::new_array();
            let mut groups = priorities.shallow_clone();
            let mut buckets = References::new(priorities)?;
            let mut bucket = Zval::null();
            let mut listener = Zval::null();
            while let Some((priority, next_bucket)) = buckets.next()? {
                bucket = next_bucket;
                let mut listeners = References::new(bucket.shallow_clone())?;
                while let Some((index, next_listener)) = listeners.next()? {
                    listener = next_listener;
                    if is_lazy(&listener) {
                        resolve(&mut listener)?;
                        if removed_matches(&removed, &listener)? {
                            drop(remove(&mut bucket, &index)?);
                            continue;
                        }
                    }
                    listener_array(&mut sorted)?.push(copy(&listener))?;
                }
                if array(&bucket)?.is_empty() {
                    drop(remove(&mut groups, &priority)?);
                }
            }
            drop(buckets);
            drop(bucket);
            drop(listener);
            pending_exception()?;
            self = Self::open(properties)?;
            if contains(&self.sorted, name)? {
                let previous = replace(&mut self.sorted, name, copy(&sorted))?;
                drop(self);
                drop(previous);
                pending_exception()?;
                return Ok(sorted);
            }
        }
    }
}

pub(crate) fn is_closure(value: &Zval) -> bool {
    // SAFETY: Closure is final and has a dedicated Zend class entry.
    unsafe { symfony_zend_is_closure(value) }
}

fn listener_array_shape(value: &Zval) -> bool {
    value.array().is_some_and(|value| {
        value.len() <= 2
            && value
                .get_index(0)
                .is_some_and(|first| !first.dereference().is_null())
    })
}

pub(crate) fn is_lazy(value: &Zval) -> bool {
    listener_array_shape(value)
        && value
            .array()
            .and_then(|value| value.get_index(0))
            .is_some_and(is_closure)
}

pub(crate) fn resolve(value: &mut Zval) -> PhpResult {
    let resolved = {
        let factory = copy(
            array(value)?
                .get_index(0)
                .ok_or_else(|| PhpException::from("Missing listener factory."))?,
        );
        factory.try_call(vec![])?
    };
    assign_index(value, 0, resolved)?;
    if array(value)?
        .get_index(1)
        .is_none_or(|method| method.dereference().is_null())
    {
        assign_index(value, 1, "__invoke".into_zval(false)?)?;
    }
    Ok(())
}

fn assign_index(array: &mut Zval, index: i64, mut value: Zval) -> PhpResult {
    listener_array(array)?;
    // SAFETY: Zend assignment enforces typed PHP references and handles destructor callbacks.
    unsafe { symfony_zend_assign_index(array, index, &mut value) };
    pending_exception()
}

pub(crate) fn matches(left: &Zval, right: &Zval) -> PhpResult<bool> {
    let identical = left.dereference().is_identical(right.dereference());
    let equal = if identical {
        true
    } else if is_closure(right) {
        // SAFETY: Both operands stay rooted; Closure comparison cannot call user code.
        unsafe { symfony_zend_compare(left, right) == 0 }
    } else {
        false
    };
    pending_exception()?;
    Ok(equal)
}

fn removed_matches(removed: &Zval, listener: &Zval) -> PhpResult<bool> {
    if removed.dereference().is_null() {
        return Ok(false);
    }
    let values = array(listener)?;
    let object = copy(
        values
            .get_index(0)
            .ok_or_else(|| PhpException::from("Missing listener object."))?,
    );
    let method = copy(
        values
            .get_index(1)
            .ok_or_else(|| PhpException::from("Missing listener method."))?,
    );
    if removed
        .try_call_method("offsetExists", vec![&object])?
        .bool()
        != Some(true)
    {
        return Ok(false);
    }
    let methods = removed.try_call_method("offsetGet", vec![&object])?;
    contains(&methods, &method)
}

unsafe extern "C" fn priority_compare(left: *const Bucket, right: *const Bucket) -> i32 {
    // SAFETY: Zend supplies live buckets. Registry priorities are PHP integers. Comparing avoids overflow at PHP_INT_MIN/MAX.
    let (left, right) = unsafe { ((*left).h as i64, (*right).h as i64) };
    right.cmp(&left) as i32
}

pub(crate) fn sort_priorities(value: &mut Zval) -> PhpResult {
    array(value)?;
    // SAFETY: The array is live and the comparator cannot call PHP. Zend keeps active foreach cursors consistent when this table is reordered.
    unsafe { symfony_zend_sort(value, priority_compare) };
    Ok(())
}

#[php_function]
pub fn symfony_rust_sort_priorities(mut priorities: PhpRef<'_>) -> PhpResult {
    sort_priorities(&mut priorities)
}

#[php_function]
pub fn symfony_rust_sort_listeners(
    properties: DispatcherSlots<'_>,
    event_name: &Zval,
) -> PhpResult {
    State::open(&properties)?.sort(&properties, event_name)?;
    Ok(())
}

#[php_function]
pub fn symfony_rust_get_listeners(
    properties: DispatcherSlots<'_>,
    event_name: &Zval,
) -> PhpResult<Zval> {
    let state = State::open(&properties)?;
    if !event_name.dereference().is_null() {
        if !nonempty(&state.listeners, event_name)? {
            return Ok(Zval::new_array());
        }
        if contains(&state.sorted, event_name)? {
            return Ok(get(&state.sorted, event_name)?.unwrap_or_else(Zval::new_array));
        }
        return state.sort(&properties, event_name);
    }
    let snapshot = copy(&state.listeners);
    drop(state);
    let mut current = Zval::null();
    for (name, value) in array(&snapshot)?.iter() {
        current = copy(value);
        let name = key_value(name)?;
        let state = State::open(&properties)?;
        if !contains(&state.sorted, &name)? {
            state.sort(&properties, &name)?;
        }
    }
    drop(current);
    let sorted = copy(&State::open(&properties)?.sorted);
    let mut result = Zval::new_array();
    for (name, listeners) in array(&sorted)?.iter() {
        if !array(listeners)?.is_empty() {
            listener_array(&mut result)?.insert(name, copy(listeners))?;
        }
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_has_listeners(
    properties: DispatcherSlots<'_>,
    event_name: &Zval,
    dispatcher: &Zval,
) -> PhpResult<bool> {
    let state = State::open(&properties)?;
    if !event_name.dereference().is_null() {
        if !nonempty(&state.listeners, event_name)? {
            return Ok(false);
        }
        if contains(&state.removed, event_name)? {
            state.sort(&properties, event_name)?;
        }
        return nonempty(&State::open(&properties)?.listeners, event_name);
    }
    let names = array(&state.listeners)?
        .iter()
        .map(|(name, _)| key_value(name))
        .collect::<Result<Vec<_>, _>>()?;
    drop(state);
    for name in names {
        let name = if let Some(index) = name.long() {
            index.to_string().into_zval(false)?
        } else {
            name
        };
        if dispatcher
            .try_call_method("hasListeners", vec![&name])?
            .bool()
            == Some(true)
        {
            return Ok(true);
        }
    }
    Ok(false)
}

unsafe extern "C" {
    fn symfony_zend_listener_next(
        list: *const ZendHashTable,
        index: *mut u32,
        key: *mut i64,
    ) -> *const Zval;
}

#[inline]
fn next_entry<'a>(list: &'a ZendHashTable, index: &mut u32) -> Option<(i64, &'a Zval)> {
    let mut key = 0;
    // SAFETY: This reads one slot from the borrowed table without invoking PHP,
    // creating references or retaining the key and cursor pointers.
    unsafe { symfony_zend_listener_next(list, index, &mut key).as_ref() }
        .map(|entry| (key, entry.dereference()))
}

// Lazy factories and deferred removals need the general traversal. This
// borrowed one handles only comparisons which cannot enter user code.
#[unsafe(no_mangle)]
extern "C" fn symfony_event_priority(
    registry: &ZendHashTable,
    name: &Zval,
    removed: &ZendHashTable,
    needle: &Zval,
    result: &mut Zval,
) -> bool {
    if needle.is_array() && is_lazy(needle) {
        return false;
    }
    let Some(groups) = lookup_string(registry, name) else {
        return true;
    };
    if !removed.is_empty() && lookup_string(removed, name).is_some_and(|v| !v.is_null()) {
        return false;
    }
    let Some(groups) = groups.array() else {
        return false;
    };
    let closure = is_closure(needle);
    let mut bucket = 0;
    while let Some((priority, list)) = next_entry(groups, &mut bucket) {
        let Some(list) = list.array() else {
            return false;
        };
        let mut cursor = 0;
        while let Some((_, item)) = next_entry(list, &mut cursor) {
            let hit = if item.is_identical(needle) {
                true
            } else if closure && is_closure(item) {
                match matches(item, needle) {
                    Ok(found) => found,
                    // Zend already has an exception. Never retry a failed comparison.
                    Err(_) => return true,
                }
            } else if needle.is_array() && is_lazy(item) {
                return false;
            } else {
                false
            };
            if hit {
                result.set_long(priority);
                return true;
            }
        }
        if cursor == u32::MAX {
            return false;
        }
    }
    bucket != u32::MAX
}

#[php_function]
pub fn symfony_rust_get_listener_priority(
    properties: DispatcherSlots<'_>,
    event_name: &Zval,
    needle: &Zval,
) -> PhpResult<Option<i64>> {
    let state = State::open(&properties)?;
    if !nonempty(&state.listeners, event_name)? {
        return Ok(None);
    }
    if contains(&state.removed, event_name)? {
        state.sort(&properties, event_name)?;
    } else {
        drop(state);
    }
    let mut needle = copy(needle);
    if is_lazy(&needle) {
        resolve(&mut needle)?;
    }
    let priorities = entry_reference(&mut State::open(&properties)?.listeners, event_name)?;
    let mut buckets = References::new(priorities)?;
    let mut bucket = Zval::null();
    let mut listener = Zval::null();
    while let Some((priority, next_bucket)) = buckets.next()? {
        bucket = next_bucket;
        let mut listeners = References::new(bucket.shallow_clone())?;
        while let Some((_, next_listener)) = listeners.next()? {
            listener = next_listener;
            if needle.array().is_some()
                && !listener.dereference().is_identical(&needle)
                && is_lazy(&listener)
            {
                resolve(&mut listener)?;
            }
            if matches(&listener, &needle)? {
                return Ok(priority.long());
            }
        }
    }
    drop(buckets);
    drop(bucket);
    drop(listener);
    Ok(None)
}

#[php_function]
pub fn symfony_rust_remove_listener(
    properties: DispatcherSlots<'_>,
    event_name: &Zval,
    needle: &Zval,
    invalidate: &Zval,
) -> PhpResult {
    let mut state = State::open(&properties)?;
    if !nonempty(&state.listeners, event_name)? {
        return Ok(());
    }
    let mut needle = copy(needle);
    let is_array = listener_array_shape(&needle);
    if is_lazy(&needle) {
        drop(state);
        resolve(&mut needle)?;
        state = State::open(&properties)?;
    }
    let mut lazy = false;
    let priorities = entry_reference(&mut state.listeners, event_name)?;
    drop(state);
    let mut groups = priorities.shallow_clone();
    let mut buckets = References::new(priorities)?;
    let mut bucket = Zval::null();
    let mut listener = Zval::null();
    while let Some((priority, next_bucket)) = buckets.next()? {
        bucket = next_bucket;
        let mut listeners = References::new(bucket.shallow_clone())?;
        while let Some((index, next_listener)) = listeners.next()? {
            listener = next_listener;
            if is_lazy(&listener) {
                lazy = true;
                continue;
            }
            if matches(&listener, &needle)? {
                drop(remove(&mut bucket, &index)?);
                invalidate.try_call(vec![])?;
            }
        }
        if array(&bucket)?.is_empty() {
            drop(remove(&mut groups, &priority)?);
        }
    }
    drop(buckets);
    if lazy && is_array {
        let object = copy(
            array(&needle)?
                .get_index(0)
                .ok_or_else(|| PhpException::from("Missing listener object."))?,
        );
        if object.object().is_some() {
            let removed =
                if let Some(removed) = get(&State::open(&properties)?.removed, event_name)? {
                    removed
                } else {
                    let map = ClassEntry::try_find("WeakMap")
                        .ok_or_else(|| PhpException::from("WeakMap is unavailable."))?
                        .new()
                        .into_zval(false)?;
                    insert(
                        &mut State::open(&properties)?.removed,
                        event_name,
                        copy(&map),
                    )?;
                    map
                };
            let mut methods = if removed
                .try_call_method("offsetExists", vec![&object])?
                .bool()
                == Some(true)
            {
                removed.try_call_method("offsetGet", vec![&object])?
            } else {
                Zval::new_array()
            };
            let method = match array(&needle)?.get_index(1) {
                Some(method) if method.dereference().is_string() => copy(method),
                _ => "__invoke".into_zval(false)?,
            };
            insert(&mut methods, &method, true.into_zval(false)?)?;
            removed.try_call_method("offsetSet", vec![&object, &methods])?;
        }
    }
    drop(bucket);
    drop(listener);
    pending_exception()
}

pub(crate) fn assign(reference: &mut Zval, mut value: Zval) -> PhpResult {
    // SAFETY: Both zvals stay rooted. Zend preserves the reference container and validates any typed reference before replacing its value.
    unsafe { symfony_zend_assign(reference, &mut value) };
    pending_exception()
}

fn cache_reference(optimized: &mut Zval, event_name: &Zval) -> PhpResult<Zval> {
    if !contains(optimized, event_name)? {
        insert(optimized, event_name, Zval::new_array())?;
    }
    entry_reference(optimized, event_name)
}

#[php_function]
pub fn symfony_rust_optimize_listeners(
    properties: DispatcherSlots<'_>,
    event_name: &Zval,
    make_lazy: &Zval,
    to_closure: &Zval,
) -> PhpResult<Zval> {
    let state = State::open(&properties)?;
    if contains(&state.removed, event_name)? {
        state.sort(&properties, event_name)?;
    } else {
        drop(state);
    }
    let mut priorities = entry_reference(&mut State::open(&properties)?.listeners, event_name)?;
    sort_priorities(&mut priorities)?;
    insert(
        properties.open(3)?.value_mut(),
        event_name,
        Zval::new_array(),
    )?;
    let mut buckets = References::new(priorities)?;
    while let Some((_, bucket)) = buckets.next()? {
        let mut listeners = References::new(bucket)?;
        while let Some((_, listener)) = listeners.next()? {
            if is_lazy(&listener) {
                let mut cache = cache_reference(properties.open(3)?.value_mut(), event_name)?;
                let mut slot = Zval::null();
                // SAFETY: The cache is a rooted Zend array. The bridge returns an owned reference to the appended slot, including for an initially empty table.
                unsafe { symfony_zend_append_reference(&mut cache, &mut slot) };
                pending_exception()?;
                drop(cache);
                let wrapper = make_lazy.try_call(vec![&listener, &slot])?;
                assign(&mut slot, wrapper)?;
            } else {
                // WrappedListener is final; keep its identity without triggering class autoloading.
                let wrapped = listener.object().is_some_and(|object| {
                    object.get_class_name().is_ok_and(|name| {
                        name == "Symfony\\Component\\EventDispatcher\\Debug\\WrappedListener"
                    })
                });
                let callable = if wrapped {
                    copy(&listener)
                } else {
                    to_closure.try_call(vec![&listener])?
                };
                let mut cache = cache_reference(properties.open(3)?.value_mut(), event_name)?;
                listener_array(&mut cache)?.push(callable)?;
            }
        }
    }
    get(properties.open(3)?.value(), event_name)?
        .ok_or_else(|| PhpException::from("Missing optimized listener cache."))
}

#[php_function]
pub fn symfony_rust_call_lazy_listener(
    references: &ZendHashTable,
    arguments: &ZendHashTable,
    to_closure: &Zval,
) -> PhpResult {
    // Own the Zend reference handles, never a mutable Rust borrow of their contents across a PHP callback.
    let reference = |index| -> PhpResult<Zval> {
        references
            .get_index(index)
            .filter(|value| value.is_reference())
            .map(Zval::shallow_clone)
            .ok_or_else(|| PhpException::from("Expected lazy listener references."))
    };
    let mut listener = reference(0)?;
    let mut closure = reference(1)?;
    if array(&listener)?.get_index(0).is_some_and(is_closure) {
        resolve(&mut listener)?;
    }
    let callable = to_closure.try_call(vec![&listener])?;
    assign(&mut closure, copy(&callable))?;
    let arguments: Vec<_> = arguments
        .iter()
        .map(|(_, value)| {
            let mut value = copy(value);
            let mut reference = Zval::null();
            // SAFETY: PHP argument unpacking permits reference parameters. These references own copies of the wrapper's by-value variadic arguments, not the dispatcher's variables.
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

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_get_listeners))
        .function(wrap_function!(symfony_rust_has_listeners))
        .function(wrap_function!(symfony_rust_get_listener_priority))
        .function(wrap_function!(symfony_rust_remove_listener))
        .function(wrap_function!(symfony_rust_sort_listeners))
        .function(wrap_function!(symfony_rust_sort_priorities))
        .function(wrap_function!(symfony_rust_optimize_listeners))
        .function(wrap_function!(symfony_rust_call_lazy_listener))
}

pub(crate) fn key_value(key: ArrayKey<'_>) -> PhpResult<Zval> {
    Ok(match key {
        ArrayKey::Long(index) => index.into_zval(false)?,
        ArrayKey::String(name) => name.into_zval(false)?,
        ArrayKey::Str(name) => name.into_zval(false)?,
        ArrayKey::ZendString(name) => {
            let mut value = Zval::null();
            value.set_zend_string(name.to_owned());
            value
        }
    })
}
