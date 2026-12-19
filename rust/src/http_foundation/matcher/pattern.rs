use super::super::internal::{Builtin, call_closure};
use super::{builtin, cached_global, cb, group, truth};
use crate::registry::{array, copy, key, pending_exception};
use crate::values::{Property, assign_key, declared_field as field};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
#[php(sensitive(regexp))]
pub fn symfony_rust_matcher_pattern(regexp: &Zval, host: bool) -> PhpResult<Zval> {
    let source = regexp
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a request matcher pattern."))?
        .as_bytes();
    // Router paths and attributes treat newlines as ordinary characters.
    let suffix: &[u8] = if host { b"}i" } else { b"}sD" };
    let mut bytes = Vec::with_capacity(source.len() + 1 + suffix.len());
    bytes.push(b'{');
    bytes.extend_from_slice(source);
    bytes.extend_from_slice(suffix);
    let mut result = Zval::null();
    result.set_binary(bytes);
    Ok(result)
}

// Keep only framed configuration strings in the PHP request. PCRE still
// processes every subject, including repeated invalid patterns and warnings.
#[php_function]
#[php(sensitive(regexp, slots))]
pub fn symfony_rust_matcher_cache(
    regexp: &Zval,
    host: bool,
    slots: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut cache = Property::at(slots, 0)?;
    cache_pattern(regexp, host, &mut cache)
}

fn cache_pattern(regexp: &Zval, host: bool, cache: &mut Property) -> PhpResult<Zval> {
    let pattern = symfony_rust_matcher_pattern(regexp, host)?;
    if pattern
        .zend_str()
        .is_some_and(|s| s.as_bytes().len() <= 4096)
    {
        if array(cache.value().dereference())?.len() >= 64 {
            cache.set(Zval::new_array())?;
        }
        assign_key(cache.value_mut(), regexp, &pattern)?;
    }
    Ok(pattern)
}

fn attribute_pattern(regexp: &Zval, cache: &mut Property) -> PhpResult<Zval> {
    let key = key(regexp)?;
    if let Some(value) = array(cache.value().dereference())?.get(key)
        && value.is_string()
    {
        return Ok(copy(value));
    }
    cache_pattern(regexp, false, cache)
}

#[php_function]
#[php(sensitive(rules, previous, frames, bag))]
pub fn symfony_rust_matcher_prepare(
    rules: &ZendHashTable,
    previous: &Zval,
    frames: &Zval,
    bag: &Zval,
) -> PhpResult<Zval> {
    // A lazy bag can replace itself or mutate a later rule on its first get.
    // SAFETY: This reads the flags of a live argument without invoking PHP.
    if unsafe { symfony_zend_is_lazy(bag.dereference()) } {
        return Ok(Zval::null());
    }
    // Value equality would allow fresh references into a plan prepared for
    // immutable strings. PHP arrays retain their identity until a COW write.
    if previous.array().is_some_and(|old| std::ptr::eq(old, rules)) && frames.is_array() {
        return Ok(copy(frames));
    }
    if rules.len() > 64 {
        return Ok(Zval::null());
    }
    let mut frames = ZendHashTable::with_capacity(rules.len() as u32);
    // Keep PHP string keys as Zend strings, including binary keys.
    let mut entries = rules.iter();
    while let Some((name, rule)) = entries.next_zval() {
        // Never retain objects or reference containers in a PHP static.
        if !rule.is_string()
            || rule.is_reference()
            || bytes_len(rule) > 4092
            || bytes_len(&name) > 4096
        {
            return Ok(Zval::null());
        }
        frames.insert(key(&name)?, symfony_rust_matcher_pattern(rule, false)?)?;
    }
    let mut result = Zval::null();
    result.set_hashtable(frames);
    Ok(result)
}

fn bytes_len(value: &Zval) -> usize {
    value.zend_str().map_or(0, |s| s.as_bytes().len())
}

unsafe extern "C" {
    fn symfony_zend_fill_template(
        shape: *const ZendHashTable,
        head: *const Zval,
        tail: *const ZendHashTable,
        count: u32,
        result: *mut Zval,
    ) -> bool;
    fn symfony_zend_is_lazy(value: *const Zval) -> bool;
    fn symfony_zend_next_pair(
        source: *const ZendHashTable,
        other: *const ZendHashTable,
        position: *mut u32,
        left: *mut Zval,
        right: *mut Zval,
    ) -> bool;
}

// Call once per live rule. Zend skips holes and returns false without
// populating either slot for an absent or non-string attribute.
#[inline]
pub(super) fn next_pair(
    frames: &ZendHashTable,
    attributes: &ZendHashTable,
    position: &mut u32,
) -> Option<(Zval, Zval)> {
    use std::mem::ManuallyDrop;
    let mut pattern = ManuallyDrop::new(Zval::new());
    let mut value = ManuallyDrop::new(Zval::new());
    // SAFETY: Both arrays are rooted. The helper bounds the cursor and
    // writes owned copies to distinct slots without invoking PHP.
    if !unsafe { symfony_zend_next_pair(frames, attributes, position, &mut *pattern, &mut *value) }
    {
        return None;
    }
    Some((
        ManuallyDrop::into_inner(pattern),
        ManuallyDrop::into_inner(value),
    ))
}

// A different rule array might contain live references even when it compares
// equal. Return null for a miss, the prepared frames for virtual reads, or
// the result for an ordinary request and bag.
#[php_function]
#[php(sensitive(rules, previous, frames, request))]
pub fn symfony_rust_matcher_cached(
    rules: &ZendHashTable,
    previous: &ZendHashTable,
    frames: &Zval,
    request: &Zval,
) -> PhpResult<Zval> {
    if !std::ptr::eq(rules, previous) {
        return Ok(Zval::null());
    }
    let raw = field(
        request,
        r"Symfony\Component\HttpFoundation\Request",
        "attributes",
    )
    .and_then(|bag| {
        field(
            bag,
            r"Symfony\Component\HttpFoundation\ParameterBag",
            "parameters",
        )
    });
    let Some(values) = raw else {
        return Ok(copy(frames));
    };
    // Own the array across PCRE calls. A warning handler may replace the bag.
    let attributes = copy(values);
    let matched = symfony_rust_matcher_attribute_map(array(frames)?, array(&attributes)?)?;
    Ok(matched.into_zval(false)?)
}

#[php_function]
#[php(sensitive(frames, attributes))]
pub fn symfony_rust_matcher_attribute_map(
    frames: &ZendHashTable,
    attributes: &ZendHashTable,
) -> PhpResult<bool> {
    let preg = Builtin::matcher().ok_or_else(|| PhpException::from("Missing PHP matcher."))?;
    let mut position = 0;
    for _ in 0..frames.len() {
        let Some((pattern, value)) = next_pair(frames, attributes, &mut position) else {
            return Ok(false);
        };
        if !preg.matches(pattern, value)? {
            return Ok(false);
        }
    }
    Ok(true)
}

fn read_inputs<const N: usize>(reader: &Zval, args: [Zval; N]) -> PhpResult<Zval> {
    call_closure(reader, args)?
        .ok_or_else(|| PhpException::from("Expected a request matcher reader."))
}

// Even with constant string rules, a virtual getter can replace the bag
// between keys. Keep the read in the loop and stop on the first failure.
fn virtual_attributes(state: &ZendHashTable) -> PhpResult<bool> {
    let entry = |index| {
        state
            .get_index(index)
            .ok_or_else(|| PhpException::from("Missing attribute reader input."))
    };
    let request = entry(0)?;
    let read = entry(1)?;
    let prepared = entry(2)?;
    let frames = array(prepared)?;
    // Only immutable prepared rules reach the batched reader. Give Zend a
    // snapshot of the plan, never a snapshot of the bag. Each getter must
    // still run immediately before its PCRE call, including on reentry.
    if frames.len() > 1
        && let Some(batch) = state.get_index(3)
    {
        let result = read_inputs(batch, [copy(request), copy(prepared)])?;
        return Ok(result.coerce_to_bool());
    }
    let preg = Builtin::matcher().ok_or_else(|| PhpException::from("Missing PHP matcher."))?;
    let mut entries = frames.iter();
    while let Some((key, frame)) = entries.next_zval() {
        if !frame.is_string() {
            return Ok(false);
        }
        let value = read_inputs(read, [copy(request), key])?;
        if !preg.matches(copy(frame), copy(&value))? {
            return Ok(false);
        }
    }
    Ok(true)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_matcher_attributes(slots: &ZendHashTable) -> PhpResult<bool> {
    if slots.len() == 1 {
        return virtual_attributes(array(&group(slots, 0)?)?);
    }
    let owned = group(slots, 0)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let source = state
        .get(0)
        .ok_or_else(|| PhpException::from("Missing attribute patterns."))?;
    let mut regexp = Property::at(state, 1)?;
    let mut attribute = Property::at(state, 2)?;
    let mut frames = slots
        .get_index(3)
        .map(|_| Property::at(slots, 3))
        .transpose()?;
    let mut preg = None;
    let mut entries = array(source)?.iter();
    while let Some((key, value)) = entries.next_zval() {
        regexp.set(copy(value))?;
        attribute.set(copy(&cb(calls, "get", vec![&key])?))?;
        pending_exception()?;
        if !attribute.value().dereference().is_string() {
            return Ok(false);
        }

        // Resolve preg_match before any user conversion of the current rule.
        if !cached_global(slots, "preg_match")? {
            if !truth(calls, "compare")? {
                return Ok(false);
            }
            continue;
        }
        let pattern = if regexp.value().dereference().is_string() {
            match &mut frames {
                Some(cache) => attribute_pattern(regexp.value(), cache)?,
                None => symfony_rust_matcher_pattern(regexp.value(), false)?,
            }
        } else {
            symfony_rust_matcher_pattern(&cb(calls, "cast", vec![])?, false)?
        };
        let subject = copy(attribute.value());
        let function = preg.get_or_insert_with(Builtin::matcher);
        let matched = if let Some(function) = function {
            function.matches(pattern, subject)?
        } else {
            builtin("preg_match", vec![&pattern, &subject])?.coerce_to_bool()
        };
        pending_exception()?;
        if !matched {
            return Ok(false);
        }
    }
    Ok(true)
}

const FIELDS: [&str; 6] = ["request", "method", "path", "host", "ip", "attributes"];

unsafe extern "C" {
    fn symfony_zend_matcher_site(request: &Zval) -> bool;
    fn symfony_zend_matcher_remember(request: &Zval, direct: bool);
    fn symfony_zend_returns_value(receiver: &Zval, name: *const u8, length: usize) -> bool;
    fn symfony_zend_expression_key(
        fields: &mut ZendHashTable,
        name: *const u8,
        length: usize,
        persistent: bool,
    );
}

fn by_value(request: &Zval) -> bool {
    crate::values::builtin_function(
        r"symfony\component\httpfoundation\requestmatcher\rawurldecode",
        "rawurldecode",
    ) && ["getmethod", "getpathinfo", "gethost", "getclientip"]
        .iter()
        .all(|name| {
            // SAFETY: Class metadata and the lowercase literal are borrowed for
            // a single lookup. No getter is called and no method pointer escapes.
            unsafe { symfony_zend_returns_value(request, name.as_ptr(), name.len()) }
        })
}

// Only remember class metadata after the first real call has resolved
// rawurldecode in the matcher's namespace. Never retain a request or a URL.
#[php_function]
#[php(sensitive(modes, request))]
pub fn symfony_rust_matcher_reader_modes(modes: &ZendHashTable, request: &Zval) -> PhpResult<Zval> {
    const LIMIT: usize = 16;
    let mut next = if modes.len() >= LIMIT {
        ZendHashTable::with_capacity(LIMIT as u32)
    } else {
        modes.to_owned()
    };
    if let Some(name) = request
        .object()
        .and_then(|object| object.get_class_entry().name())
    {
        next.insert(name, by_value(request))?;
    }
    let mut result = Zval::null();
    result.set_hashtable(next);
    Ok(result)
}

// Zend owns the layout. It contains only field names and empty slots.
// The callback reader and the direct calls use the same insertion order.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_expression_shape(fields: &mut ZendHashTable, persistent: bool) {
    for name in FIELDS {
        // SAFETY: The bridge supplies a new, empty array with the stated
        // lifetime. This function inserts distinct literal keys and no objects.
        unsafe { symfony_zend_expression_key(fields, name.as_ptr(), name.len(), persistent) };
    }
}

#[php_function]
pub fn symfony_rust_matcher_context_shape() -> PhpResult<Zval> {
    let mut shape = ZendHashTable::with_capacity(FIELDS.len() as u32);
    for name in FIELDS {
        shape.insert(name, Zval::null())?;
    }
    let mut result = Zval::null();
    result.set_hashtable(shape);
    Ok(result)
}

#[php_function]
#[php(sensitive(slots, current))]
pub fn symfony_rust_matcher_context(
    slots: &ZendHashTable,
    current: Option<&Zval>,
) -> PhpResult<Zval> {
    // The current request travels separately from the reader and field names.
    // Older callers pass either a flat tuple or a reference to its state.
    let owned;
    let (request, read, shape) = if let Some(request) = current {
        (request, slots.get_index(0), slots.get_index(1))
    } else {
        let state = if slots.get_index(0).is_some_and(Zval::is_object) {
            slots
        } else {
            owned = group(slots, 0)?;
            array(&owned)?
        };
        let request = state
            .get_index(0)
            .ok_or_else(|| PhpException::from("Missing expression request."))?;
        (request, state.get_index(1), slots.get_index(2))
    };
    let read = read.ok_or_else(|| PhpException::from("Missing expression reader."))?;
    let inputs = read_inputs(read, [copy(request)])?;
    let inputs = array(&inputs)?;
    // Bind only after the actual reader has resolved rawurldecode. An
    // exception or a direct call to this helper leaves the class cold.
    if current.is_some()
        && request.is_object()
        // SAFETY: Zend inspects the active caller without invoking PHP.
        && unsafe { symfony_zend_matcher_site(request) }
    {
        let direct = by_value(request);
        // SAFETY: The live request roots its class for this PHP request.
        // Only the class entry is kept, never the object or its fields.
        unsafe { symfony_zend_matcher_remember(request, direct) };
    }
    let mut context = Zval::null();
    if let Some(shape) = shape.and_then(Zval::array) {
        // SAFETY: All inputs stay rooted throughout the callback-free copy.
        // Zend validates the layouts and fills only a fresh, null-valued map.
        if unsafe {
            symfony_zend_fill_template(shape, request, inputs, FIELDS.len() as u32, &mut context)
        } {
            return Ok(context);
        }
    }
    // Older callers supply a reader and request without a template.
    let mut values = ZendHashTable::with_capacity(FIELDS.len() as u32);
    values.insert(FIELDS[0], copy(request))?;
    for (index, name) in FIELDS[1..].iter().enumerate() {
        let value = inputs
            .get_index(index as i64)
            .ok_or_else(|| PhpException::from("Missing expression input."))?;
        values.insert(*name, copy(value))?;
    }
    context.set_hashtable(values);
    Ok(context)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_matcher_pattern))
        .function(wrap_function!(symfony_rust_matcher_cache))
        .function(wrap_function!(symfony_rust_matcher_prepare))
        .function(wrap_function!(symfony_rust_matcher_cached))
        .function(wrap_function!(symfony_rust_matcher_attribute_map))
        .function(wrap_function!(symfony_rust_matcher_attributes))
        .function(wrap_function!(symfony_rust_matcher_reader_modes))
        .function(wrap_function!(symfony_rust_matcher_context_shape))
        .function(wrap_function!(symfony_rust_matcher_context))
}
