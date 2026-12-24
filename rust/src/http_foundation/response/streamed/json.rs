use std::cell::Cell;
use std::sync::LazyLock;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::ext_php_rs_executor_globals;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendStr, Zval};
use memchr::memmem;

use super::super::super::headers::{builtin, cb};
use super::super::super::internal::call_closure;
use super::super::{bytes, call_no_args};
use super::callback::Callback;
use super::walk;
use crate::registry::{array, copy, key_value, pending_exception};
use crate::subscriber::read;
use crate::values::{CheckedCall, Property, builtin_function, visit};

#[php_function]
pub fn symfony_rust_http_stream_json_type(headers: &Zval) -> PhpResult {
    if !headers
        .try_call(vec![])?
        .call_method("get", vec![&"Content-Type"])?
        .coerce_to_bool()
    {
        headers
            .try_call(vec![])?
            .call_method("set", vec![&"Content-Type", &"application/json"])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_json_start(
    options: i64,
    throw_flag: i64,
    numeric_flag: i64,
    stream: &Zval,
) -> PhpResult {
    let options = options | throw_flag;
    stream.try_call(vec![&options, &(options & !numeric_flag)])?;
    pending_exception()
}

unsafe extern "C" {
    fn symfony_zend_stream_echo(callback: *const Zval) -> bool;
    fn symfony_zend_stream_options(callback: *const Zval, key: bool, options: *mut i64) -> bool;
    fn symfony_zend_stream_write(text: *const u8, length: usize);
    fn symfony_zend_stream_encode(value: *const Zval, options: i64, key: bool) -> bool;
    fn symfony_zend_stream_quiet() -> bool;
    fn symfony_zend_plain_object(value: *const Zval) -> *const ZendHashTable;
}

const PRETTY_PRINT: i64 = 128;

// A row containing a placeholder can be split even when the placeholder
// follows an escaped quote. Invalid UTF-8 can also turn into a placeholder
// under JSON_INVALID_UTF8_IGNORE. Leave both to the original walk.
fn plain_string(bytes: &[u8], marker: &[u8]) -> bool {
    // A quote inside a JSON string is escaped. Only the closing quote
    // can immediately follow a literal marker in the encoded text.
    !bytes.ends_with(marker) && simdutf8::basic::from_utf8(bytes).is_ok()
}

fn scalar(value: &Zval) -> bool {
    value.is_null()
        || value.is_bool()
        || value.is_long()
        || value.double().is_some_and(f64::is_finite)
}

// Encoding a plain stdClass runs no PHP code. A serializer, a hook or a
// lazy object is excluded with its class. A cycle ends at the depth limit.
fn plain_object(value: &Zval, marker: &[u8], depth: usize) -> bool {
    // SAFETY: The value roots the object. The scan runs no PHP code, so its
    // property table cannot be replaced while it is borrowed.
    let properties = unsafe { symfony_zend_plain_object(value).as_ref() };
    properties.is_some_and(|table| plain_array::<true>(table, marker, depth))
}

fn plain_array<const OBJECTS: bool>(values: &ZendHashTable, marker: &[u8], depth: usize) -> bool {
    depth != 0
        && visit(values, |entry| {
            if entry
                .key
                .is_some_and(|key| !plain_string(key.as_bytes(), marker))
            {
                return false;
            }
            let value = entry.value;
            if value.is_reference() {
                return false;
            }
            if let Some(text) = value.zend_str() {
                return plain_string(text.as_bytes(), marker);
            }
            if let Some(nested) = value.array() {
                return plain_array::<OBJECTS>(nested, marker, depth - 1);
            }
            if OBJECTS && value.is_object() {
                return plain_object(value, marker, depth - 1);
            }
            scalar(value)
        })
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Row {
    Array,
    Value,
    // An array with stdClass leaves takes both PHP paths.
    Mixed,
}

impl Row {
    fn uses_builtins(self) -> bool {
        // Preparing an object row and emitting its leaves enter separate
        // PHP functions. Remember their checks independently for this request.
        let slot = match self {
            Self::Array => &ARRAY_BINDINGS,
            Self::Value => &VALUE_BINDINGS,
            Self::Mixed => &MIXED_BINDINGS,
        };
        let mut bindings = slot.get();
        let result = bindings.accepts(self);
        slot.set(bindings);
        result
    }

    fn resolve(self) -> bool {
        if self == Self::Mixed {
            return Self::Array.resolve() && Self::Value.resolve();
        }
        let ordinary = match self {
            Self::Array => builtin_function(
                r"symfony\component\httpfoundation\array_walk_recursive",
                "array_walk_recursive",
            ),
            Self::Value | Self::Mixed => builtin_function(
                r"symfony\component\httpfoundation\is_iterable",
                "is_iterable",
            ),
        };
        ordinary
            && builtin_function(
                r"symfony\component\httpfoundation\json_encode",
                "json_encode",
            )
    }
}

// A generator, key conversion or output handler can declare a namespaced
// function between rows. Keep only successful checks and invalidate them
// when the number of slots or functions changes. No PHP pointer is stored.
#[derive(Clone, Copy, Default)]
struct RowBindings {
    last: Option<(Row, u32, u32)>,
}

thread_local! {
    static ARRAY_BINDINGS: Cell<RowBindings> = const { Cell::new(RowBindings { last: None }) };
    static VALUE_BINDINGS: Cell<RowBindings> = const { Cell::new(RowBindings { last: None }) };
    static MIXED_BINDINGS: Cell<RowBindings> = const { Cell::new(RowBindings { last: None }) };
}

pub(in crate::http_foundation) fn reset_json_bindings() {
    ARRAY_BINDINGS.set(RowBindings::default());
    VALUE_BINDINGS.set(RowBindings::default());
    MIXED_BINDINGS.set(RowBindings::default());
}

impl RowBindings {
    fn accepts(&mut self, row: Row) -> bool {
        // SAFETY: Zend owns both tables on the executing PHP thread.
        // Read only the two counts with no callback or borrowed pointer
        // escaping this expression. A generator can add functions per row.
        let counts = unsafe {
            ext_php_rs_executor_globals()
                .as_ref()
                .and_then(|globals| globals.function_table.as_ref())
                .map(|table| (table.nNumUsed, table.nNumOfElements))
        };
        self.check(row, counts, Row::resolve)
    }

    fn check(
        &mut self,
        row: Row,
        counts: Option<(u32, u32)>,
        resolve: impl FnOnce(Row) -> bool,
    ) -> bool {
        let stamp = counts.map(|(slots, functions)| (row, slots, functions));
        if stamp.is_some() && self.last == stamp {
            return true;
        }
        let allowed = resolve(row);
        self.last = if allowed { stamp } else { None };
        allowed
    }
}

fn direct_row(value: &Zval, calls: &ZendHashTable) -> Option<Row> {
    let value = value.dereference();
    let Some(values) = value.array() else {
        return (scalar(value)
            || value.is_string()
            || value
                .object()
                .and_then(|object| object.get_class_entry().name())
                == Some("stdClass"))
        .then_some(Row::Value);
    };
    // Callback tables from the previous PHP adapter have no marker.
    let marker = calls.get("placeholder").and_then(Zval::zend_str)?;
    // No PHP calls while array slots are borrowed. Bound recursion even
    // for shared, deeply nested inputs. PHP still handles unusual layouts.
    plain_array::<false>(values, marker.as_bytes(), 16).then_some(Row::Array)
}

#[php_function]
pub fn symfony_rust_http_stream_json_data(data: &Zval, calls: &ZendHashTable) -> PhpResult {
    let operation = if data.dereference().is_array() {
        if direct_row(data, calls).is_some_and(Row::uses_builtins) {
            "encode"
        } else {
            "array"
        }
    } else if call_no_args(calls, "iterable")?.coerce_to_bool()
        && !builtin("is_a", vec![data, &"JsonSerializable"])?.coerce_to_bool()
    {
        "iterate"
    } else {
        "encode"
    };
    invoke(calls, operation)
}

// Collect ordinary object leaves in traversal order. Copy only the paths
// that need a marker, leaving the caller's array and its keys unchanged.
// A reference can publish an assignment (or throw) during the PHP walk.
// In that case discard this private copy and let PHP perform the whole walk.
fn project(data: &Zval, marker: &Zval, objects: &mut ZendHashTable, depth: usize) -> Option<Zval> {
    let depth = depth.checked_sub(1)?;
    let token = marker.zend_str()?.as_bytes();
    let mut body = copy(data);
    let complete = visit(data.array()?, |entry| {
        let value = entry.value;
        if value.is_reference()
            || entry.key.is_some_and(|key| key.as_bytes() == token)
            || value
                .zend_str()
                .is_some_and(|text| text.as_bytes() == token)
        {
            return false;
        }
        let replacement = if value.is_object() {
            if objects.push(copy(value)).is_err() {
                return false;
            }
            copy(marker)
        } else if value.is_array() {
            let before = objects.len();
            let Some(child) = project(value, marker, objects, depth) else {
                return false;
            };
            if before == objects.len() {
                return true;
            }
            child
        } else {
            return true;
        };
        let key = entry
            .key
            .map_or(ArrayKey::Long(entry.index as i64), ArrayKey::ZendString);
        let Some(slot) = crate::listener_array(&mut body)
            .ok()
            .and_then(|array| array.get_mut(key))
        else {
            return false;
        };
        // The original input roots every displaced value until the scan ends.
        *slot = replacement;
        true
    });
    complete.then_some(body)
}

#[php_function]
#[php(sensitive(data))]
pub fn symfony_rust_http_stream_json_prepare(data: &Zval, marker: &Zval) -> Option<Zval> {
    if !Row::Array.uses_builtins() {
        return None;
    }
    let mut objects = ZendHashTable::new();
    let body = project(data, marker, &mut objects, 16)?;
    let mut pair = ZendHashTable::with_capacity(2);
    pair.push(body).ok()?;
    pair.push(objects).ok()?;
    pair.into_zval(false).ok()
}

#[php_function]
pub fn symfony_rust_http_stream_json_leaf(
    key: &Zval,
    placeholder: &str,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let mut item = Property::at(slots, 0)?;
    if key.dereference().str() == Some(placeholder) {
        invoke(calls, "key")?;
    }
    if item.value().dereference().is_object() {
        invoke(calls, "item")?;
        item.set(placeholder.into_zval(false)?)?;
    } else if item.value().dereference().str() == Some(placeholder) {
        invoke(calls, "item")?;
    }
    Ok(())
}

fn fragments<'a>(encoded: &'a [u8], placeholder: &str) -> impl Iterator<Item = &'a [u8]> + use<'a> {
    // The shared searcher contains only Rust bytes. Custom markers are
    // quoted and owned by the iterator before the next PHP callback.
    static SYMFONY: LazyLock<memmem::Finder<'static>> =
        LazyLock::new(|| memmem::Finder::new(br#""__symfony_json__""#));
    let matches = match placeholder {
        "__symfony_json__" => SYMFONY.find_iter(encoded),
        _ => memmem::find_iter(encoded, &format!("\"{placeholder}\"")).into_owned(),
    };
    let width = placeholder.len() + 2;
    let mut start = 0;
    matches
        .chain(std::iter::once(encoded.len()))
        .map(move |end| {
            let part = &encoded[start..end];
            start = end + width;
            part
        })
}

fn fragment(bytes: &[u8]) -> Zval {
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(bytes, false));
    value
}

// Custom callback tables can return sparse keys or more values than there
// are fragments. Preserve Zend's offset handling and warnings in that case.
fn indexed_fragments(encoded: &[u8], placeholder: &str) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    let table = crate::listener_array(&mut result)?;
    for part in fragments(encoded, placeholder) {
        table.push(fragment(part))?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_http_stream_json_array(
    placeholder: &str,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    // Own the encoded string across callbacks, even if the encoder returned
    // a reference that a later object serializer can replace.
    let encoded = copy(&call_no_args(calls, "encode")?);
    let body = bytes(&encoded)?;
    let mut pieces = fragments(body, placeholder);
    let generators = copy(&call_no_args(calls, "generators")?);
    let mut current = Property::at(slots, 0)?;
    let writer = JsonWriter::new(calls);
    let mut indexed = None;
    let mut last = body;
    for (position, (index, generator)) in array(&generators)?.iter().enumerate() {
        current.set(copy(generator))?;
        let part = if indexed.is_none()
            && matches!(index, ArrayKey::Long(i) if i == position as i64)
            && let Some(piece) = pieces.next()
        {
            last = piece;
            fragment(piece)
        } else {
            let table = match &indexed {
                Some(table) => table,
                None => indexed.insert(indexed_fragments(body, placeholder)?),
            };
            read(table, key_value(index)?, false)?
        };
        writer.emit(&part)?;
        writer.send_value(current.value(), Row::uses_builtins)?;
    }
    drop(generators);
    pending_exception()?;
    // Extra markers can appear in the encoded input. Symfony always emits
    // the final fragment, including when the last insertion already used it.
    writer.emit(&fragment(pieces.last().unwrap_or(last)))
}

// Resolve stable slots once per traversal. Referenced callbacks keep
// their ordinary dynamic dispatch after a generator or handler runs.
struct JsonWriter<'a> {
    calls: &'a ZendHashTable,
    output: Option<Callback<'a>>,
    row: Option<Callback<'a>>,
    echo: bool,
    options: Option<i64>,
    key_options: Option<i64>,
}

// The adapter's own closures only echo a string or an encoded value. Read
// their captured flags once and write from Rust.
fn options(calls: &ZendHashTable, name: &str, key: bool) -> Option<i64> {
    let mut flags = 0;
    // SAFETY: The table roots the callback. Zend only reads its captures.
    unsafe { symfony_zend_stream_options(calls.get(name)?, key, &raw mut flags) }.then_some(flags)
}

fn quiet() -> bool {
    // SAFETY: Zend only reads the active output handler of this request.
    unsafe { symfony_zend_stream_quiet() }
}

// The value must not run PHP code. On failure nothing has been written.
fn encode(value: &Zval, flags: i64, key: bool) -> PhpResult<bool> {
    // SAFETY: The slot roots the value until the write has returned.
    let written = unsafe { symfony_zend_stream_encode(value, flags, key) };
    pending_exception()?;
    Ok(written)
}

impl<'a> JsonWriter<'a> {
    fn new(calls: &'a ZendHashTable) -> Self {
        Self {
            calls,
            output: calls.get("emit").and_then(Callback::bind),
            row: calls.get("row").and_then(Callback::bind),
            // SAFETY: As above, for a callback without captures.
            echo: calls
                .get("emit")
                .is_some_and(|emit| unsafe { symfony_zend_stream_echo(emit) }),
            options: options(calls, "row", false),
            key_options: options(calls, "key", true),
        }
    }

    fn key(&self, key: &Zval, accepts: impl FnOnce(Row) -> bool) -> PhpResult {
        let key = key.dereference();
        if let Some(flags) = self.key_options
            && (key.is_string() || key.is_long())
            && accepts(Row::Value)
        {
            let text = if key.is_string() {
                copy(key)
            } else {
                key.coerce_to_string()
                    .unwrap_or_default()
                    .into_zval(false)?
            };
            if encode(&text, flags, true)? {
                return Ok(());
            }
        }
        invoke(self.calls, "key")
    }

    // Write a row that needs no serializer. Rows with objects are one write
    // instead of several, so leave them to PHP if a handler can see chunks.
    fn write_row(&self, value: &Zval, accepts: &mut impl FnMut(Row) -> bool) -> PhpResult<bool> {
        let Some(flags) = self.options else {
            return Ok(false);
        };
        let value = value.dereference();
        let marker = || self.calls.get("placeholder").and_then(Zval::zend_str);
        let row = if let Some(values) = value.array() {
            let Some(marker) = marker() else {
                return Ok(false);
            };
            if plain_array::<false>(values, marker.as_bytes(), 16) {
                Row::Array
            } else if flags & PRETTY_PRINT == 0
                && quiet()
                && plain_array::<true>(values, marker.as_bytes(), 16)
            {
                Row::Mixed
            } else {
                return Ok(false);
            }
        } else if scalar(value)
            || value.is_string()
            // No marker applies. PHP encodes text ending with a quote.
            || (value.is_object() && plain_object(value, b"\"", 16))
        {
            Row::Value
        } else {
            return Ok(false);
        };
        Ok(accepts(row) && encode(value, flags, false)?)
    }

    fn emit(&self, part: &Zval) -> PhpResult {
        if self.echo
            && let Some(text) = part.zend_str()
        {
            let text = text.as_bytes();
            // SAFETY: The caller owns the string until the handler returns.
            unsafe { symfony_zend_stream_write(text.as_ptr(), text.len()) };
            return pending_exception();
        }
        if let Some(output) = &self.output {
            return output.call([copy(part)]);
        }
        if let Some(output) = self.calls.get("emit")
            && call_closure(output, [copy(part)])?.is_some()
        {
            return pending_exception();
        }
        cb(self.calls, "emit", vec![part])?;
        pending_exception()
    }

    // Key conversion and output can re-enter PHP. Read the live item only
    // after those callbacks and before advancing the iterator.
    fn send_value(&self, value: &Zval, mut accepts: impl FnMut(Row) -> bool) -> PhpResult {
        if self.write_row(value, &mut accepts)? {
            return Ok(());
        }
        if (self.row.is_some() || self.calls.get("row").is_some())
            && direct_row(value, self.calls).is_some_and(accepts)
        {
            if let Some(row) = &self.row {
                return row.call([]);
            }
            return invoke(self.calls, "row");
        }
        if value.array().is_some() && self.calls.get("array").is_some() {
            // We already checked the row. Avoid a second pass via streamData.
            invoke(self.calls, "array")
        } else {
            invoke(self.calls, "stream")
        }
    }
}

fn invoke(calls: &ZendHashTable, name: &str) -> PhpResult {
    call_no_args(calls, name)?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_json_iterable(
    iterable: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let mut item = Property::at(slots, 0)?;
    let mut key = Property::at(slots, 1)?;
    let writer = JsonWriter::new(calls);
    let mut bindings = RowBindings::default();
    let mut first = true;
    let mut map = false;
    let comma = ",".into_zval(false)?;
    walk::each(iterable, &mut item, Some(&mut key), |item, key| {
        let key = key.ok_or_else(|| PhpException::from("Missing stream key."))?;
        if first {
            first = false;
            map = key.value().dereference().long() != Some(0);
            writer.emit(&if map { "{" } else { "[" }.into_zval(false)?)?;
        } else {
            writer.emit(&comma)?;
        }
        if map {
            writer.key(key.value(), |row| bindings.accepts(row))?;
        }
        writer.send_value(item.value(), |row| bindings.accepts(row))
    })?;
    if first {
        writer.emit(&"[".into_zval(false)?)?;
    }
    writer.emit(&if map { "}" } else { "]" }.into_zval(false)?)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_stream_json_type))
        .function(wrap_function!(symfony_rust_http_stream_json_start))
        .function(wrap_function!(symfony_rust_http_stream_json_data))
        .function(wrap_function!(symfony_rust_http_stream_json_prepare))
        .function(wrap_function!(symfony_rust_http_stream_json_leaf))
        .function(wrap_function!(symfony_rust_http_stream_json_array))
        .function(wrap_function!(symfony_rust_http_stream_json_iterable))
}

#[cfg(test)]
mod tests {
    use super::{Row, RowBindings, fragments};

    #[test]
    fn a_new_request_resolves_both_row_kinds_even_with_identical_counts() {
        let stamp = Some((20, 18));
        for (slot, row) in [
            (&super::ARRAY_BINDINGS, Row::Array),
            (&super::VALUE_BINDINGS, Row::Value),
        ] {
            let mut cached = RowBindings::default();
            assert!(cached.check(row, stamp, |_| true));
            slot.set(cached);
            assert!(slot.get().check(row, stamp, |_| unreachable!()));
        }
        super::reset_json_bindings();
        assert!(
            !super::ARRAY_BINDINGS
                .get()
                .check(Row::Array, stamp, |_| false)
        );
        assert!(
            !super::VALUE_BINDINGS
                .get()
                .check(Row::Value, stamp, |_| false)
        );
    }

    #[test]
    fn only_reuse_successful_lookups_for_the_same_row_and_function_counts() {
        let mut bindings = RowBindings::default();
        let initial = Some((14, 12));
        assert!(bindings.check(Row::Array, initial, |_| true));
        assert!(bindings.check(Row::Array, initial, |_| unreachable!()));
        assert!(!bindings.check(Row::Value, initial, |_| false));
        assert!(bindings.check(Row::Value, initial, |_| true));
        assert!(!bindings.check(Row::Value, Some((15, 13)), |_| false));
        assert!(bindings.check(Row::Value, Some((15, 13)), |_| true));
        assert!(!bindings.check(Row::Value, Some((15, 12)), |_| false));
        assert!(bindings.check(Row::Value, None, |_| true));
        assert!(!bindings.check(Row::Value, None, |_| false));
    }

    #[test]
    fn the_default_marker_only_splits_quoted_values() {
        let body = br#"[1,"__symfony_json__",2]"#;
        let pieces: Vec<_> = fragments(body, "__symfony_json__").collect();
        assert_eq!(pieces, [b"[1,".as_slice(), b",2]"]);
        assert_eq!(
            fragments(b"__symfony_json__", "__symfony_json__").count(),
            1
        );
    }

    #[test]
    fn split_preserves_empty_fragments_and_binary_data() {
        let input = b"\"x\"\"x\"a\0\xff\"x\"";
        let pieces: Vec<_> = fragments(input, "x").collect();
        assert_eq!(pieces, [b"".as_slice(), b"", b"a\0\xff", b""]);
    }

    #[test]
    fn split_consumes_the_whole_marker_before_looking_for_the_next() {
        let pieces: Vec<_> = fragments(br#""x"x"x""#, "x").collect();
        assert_eq!(pieces, [b"".as_slice(), b"x", b""]);
    }

    #[test]
    fn split_uses_the_actual_last_fragment_even_after_an_extra_marker() {
        let mut pieces = fragments(br#"{"a":"x","b":"x"}"#, "x");
        assert_eq!(pieces.next(), Some(br#"{"a":"#.as_slice()));
        assert_eq!(pieces.last(), Some(b"}".as_slice()));
        assert_eq!(fragments(b"", "x").next(), Some(b"".as_slice()));
        assert_eq!(fragments(b"[]", "x").last(), Some(b"[]".as_slice()));
    }
}
