//! The documents of XmlEncoder. Rust reads and writes the regular ones, which
//! need no document tree. Whatever libxml could treat in another way is
//! refused before any effect, and PHP then handles the whole document.
use super::csv::{Memory, Text, float, integer, shortest_floats, string};
use super::{copy, find_bytes};
use crate::values::visit_raw;
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{Bucket, zend_hash_find, zend_hash_index_update, zend_hash_update};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use memchr::{memchr, memchr2, memchr3, memmem};
use std::ffi::{c_char, c_int};

unsafe extern "C" {
    fn zend_hash_real_init_mixed(table: *mut ZendHashTable);
    fn _is_numeric_string_ex(
        text: *const c_char,
        length: usize,
        integer: *mut i64,
        float: *mut f64,
        allow_errors: bool,
        overflow: *mut c_int,
        trailing: *mut bool,
    ) -> u8;
}

/// PHP and libxml have their own limits for deeper documents.
const MAX_DEPTH: usize = 128;
/// libxml reads longer spaces in several parts.
const MAX_BLANK: usize = 250;
const MAX_NAME: usize = 1000;
/// Where a document usually declares its namespaces.
const MAX_HEAD: usize = 512;
/// libxml refuses longer texts without another option.
const MAX_LENGTH: usize = 9_000_000;
/// The distance between two checks of the memory limit, and the memory that
/// one byte of a document can need.
const STEP: usize = 1 << 16;
const MEMORY_PER_BYTE: usize = 48;
/// `LIBXML_NONET | LIBXML_NOBLANKS`
const LOAD_OPTIONS: i64 = 2304;
const CDATA_PATTERN: &str = "/[<>&]/";
const CDATA: &[u8] = b"<![CDATA[";
const CDATA_END: &[u8] = b"]]>";

fn is_name_start(byte: u8) -> bool {
    byte.is_ascii_alphabetic() || byte == b'_'
}

fn is_name_byte(byte: u8) -> bool {
    byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'.' | b'-')
}

/// Whether this is an element name without a prefix, in ASCII.
fn is_name(name: &[u8]) -> bool {
    name.first().is_some_and(|first| is_name_start(*first))
        && name.iter().all(|byte| is_name_byte(*byte))
}

struct Options<'a> {
    context: &'a ZendHashTable,
    defaults: &'a ZendHashTable,
}

impl<'a> Options<'a> {
    /// `$context[$name] ?? $defaultContext[$name] ?? null`
    fn get(&self, name: &str) -> Option<&'a Zval> {
        [self.context, self.defaults]
            .into_iter()
            .filter_map(|options| find_bytes(options, name.as_bytes()))
            .find(|value| !value.is_null())
    }

    fn flag(&self, name: &str) -> Option<bool> {
        match self.get(name) {
            None => Some(false),
            Some(value) => value.bool(),
        }
    }

    /// Whether an option that Rust does not have is off.
    fn is_off(&self, name: &str) -> bool {
        self.flag(name) == Some(false)
    }

    fn is_empty(&self, name: &str) -> bool {
        self.get(name)
            .and_then(Zval::array)
            .is_some_and(ZendHashTable::is_empty)
    }
}

// Reading

/// The keys that a document repeats, such as the names of its elements.
struct Names {
    keys: Vec<Zval>,
}

impl Names {
    const SIZE: usize = 128;

    fn new() -> Self {
        Self {
            keys: std::iter::repeat_with(Zval::null)
                .take(Self::SIZE)
                .collect(),
        }
    }

    /// The key of an element, or of an attribute with its "@".
    fn get(&mut self, name: &[u8], attribute: bool) -> *mut ZendStr {
        let hash = name.iter().fold(usize::from(attribute), |hash, byte| {
            (hash ^ usize::from(*byte)).wrapping_mul(0x0100_0193)
        });
        let slot = &mut self.keys[(hash ^ hash >> 11) % Self::SIZE];
        let known = slot.zend_str().is_some_and(|key| {
            let key = key.as_bytes();
            if attribute {
                key.split_first() == Some((&b'@', name))
            } else {
                key == name
            }
        });
        if !known {
            let mut value = Zval::new();
            value.set_zend_string(if attribute {
                ZendStr::new([b"@", name].concat(), false)
            } else {
                ZendStr::new(name, false)
            });
            *slot = value;
        }
        // SAFETY: The slot holds a string.
        unsafe { slot.value.str_.cast() }
    }
}

/// How the parent of an element stores its value.
const KEYED: u32 = u32::MAX;

struct Reader<'a> {
    data: &'a [u8],
    position: usize,
    names: Names,
    /// The number of elements behind each entry of the open parents.
    counts: Vec<u32>,
    text: Vec<u8>,
    memory: Memory,
    checked: usize,
    as_collection: bool,
    casts: bool,
    hash: ZBox<ZendStr>,
    key: ZBox<ZendStr>,
}

fn new_table() -> ZBox<ZendHashTable> {
    let mut table = ZendHashTable::new();
    // SAFETY: The table is new and empty.
    unsafe { zend_hash_real_init_mixed(&raw mut *table) };
    table
}

fn array(table: ZBox<ZendHashTable>) -> Zval {
    let mut value = Zval::new();
    value.set_hashtable(table);
    value
}

/// Store a value under a key that is not a number.
fn set(table: &mut ZendHashTable, key: *mut ZendStr, value: Zval) -> *mut Zval {
    let mut value = std::mem::ManuallyDrop::new(value);
    // SAFETY: The table takes the value over and keeps its own reference to
    // the live key. A replaced value holds no object.
    unsafe { zend_hash_update(table, key, &raw mut *value) }
}

fn set_index(table: &mut ZendHashTable, index: u64, value: Zval) -> *mut Zval {
    let mut value = std::mem::ManuallyDrop::new(value);
    // SAFETY: As above.
    unsafe { zend_hash_index_update(table, index, &raw mut *value) }
}

/// Replace the value of an entry. Keep the collision chain that Zend stores
/// next to it.
fn replace(entry: &mut Zval, value: Zval) {
    let value = std::mem::ManuallyDrop::new(value);
    let mut old = Zval::null();
    old.value = std::mem::replace(&mut entry.value, value.value);
    old.u1 = std::mem::replace(&mut entry.u1, value.u1);
}

fn is_blank(text: &[u8]) -> bool {
    text.len() <= MAX_BLANK && text.iter().all(|byte| matches!(byte, b' ' | b'\n' | b'\t'))
}

/// Whether XML allows all the characters, and none is a carriage return.
fn is_regular(data: &[u8]) -> bool {
    let controls = data.iter().fold(false, |found, byte| {
        found | (*byte < b' ' && *byte != b'\n' && *byte != b'\t')
    });
    !controls
        && (data.is_ascii()
            || simdutf8::basic::from_utf8(data).is_ok()
                && memmem::find(data, b"\xEF\xBF\xBE").is_none()
                && memmem::find(data, b"\xEF\xBF\xBF").is_none())
}

/// The text without its references, or nothing if one is not standard.
fn unescape(text: &[u8], result: &mut Vec<u8>) -> Option<()> {
    result.clear();
    let mut rest = text;
    while let Some(start) = memchr(b'&', rest) {
        result.extend_from_slice(&rest[..start]);
        rest = &rest[start + 1..];
        let end = memchr(b';', &rest[..rest.len().min(12)])?;
        let name = &rest[..end];
        rest = &rest[end + 1..];
        result.push(match name {
            b"amp" => b'&',
            b"lt" => b'<',
            b"gt" => b'>',
            b"quot" => b'"',
            b"apos" => b'\'',
            _ => {
                let code = name.strip_prefix(b"#")?;
                let (digits, radix) = code.strip_prefix(b"x").map_or((code, 10), |hex| (hex, 16));
                if !digits.iter().all(u8::is_ascii_hexdigit) {
                    return None;
                }
                let code = u32::from_str_radix(std::str::from_utf8(digits).ok()?, radix).ok()?;
                let letter = char::from_u32(code)?;
                if code < 32 && !matches!(code, 9 | 10 | 13) || matches!(code, 0xFFFE | 0xFFFF) {
                    return None;
                }
                result.extend_from_slice(letter.encode_utf8(&mut [0; 4]).as_bytes());
                continue;
            }
        });
    }
    result.extend_from_slice(rest);
    Some(())
}

/// The value of an attribute, as XmlEncoder::parseXmlAttributes() converts it.
/// PHP reads one byte after the number, which cannot be a part of it.
fn cast(ended: &[u8]) -> Option<Zval> {
    let (_, text) = ended.split_last()?;
    let mut result = Zval::new();
    let first = *text.first().unwrap_or(&b'a');
    if !(first.is_ascii_digit() || matches!(first, b'+' | b'-' | b'.' | b' ' | b'\t'..=b'\r')) {
        return Some(string(text));
    }
    let (mut whole, mut decimal) = (0, 0.0);
    // SAFETY: The text, the byte after it and both results outlive the call.
    let kind = unsafe {
        _is_numeric_string_ex(
            text.as_ptr().cast(),
            text.len(),
            &raw mut whole,
            &raw mut decimal,
            false,
            std::ptr::null_mut(),
            std::ptr::null_mut(),
        )
    };
    if kind == 0 || first == b'0' && text.get(1).is_some_and(|next| *next != b'.') {
        return Some(string(text));
    }
    if text.iter().any(u8::is_ascii_whitespace) || text.contains(&0x0B) {
        return None;
    }
    let digits = text.strip_prefix(b"-").or(text.strip_prefix(b"+"));
    if kind != DataType::Long.as_u32() as u8 {
        // PHP reads the lowest integer as a float, but its filter does not.
        if let Some(lowest) = integer(text) {
            result.set_long(lowest);
        } else {
            result.set_double(decimal);
        }
    } else if digits.is_some_and(|digits| digits[0] == b'0') {
        // The filter of PHP has special cases for signed zeros.
        return None;
    } else {
        result.set_long(whole);
    }
    Some(result)
}

impl<'a> Reader<'a> {
    fn skip(&mut self) -> usize {
        let start = self.position;
        while matches!(self.data.get(self.position), Some(b' ' | b'\n' | b'\t')) {
            self.position += 1;
        }
        self.position - start
    }

    fn eat(&mut self, text: &[u8]) -> Option<()> {
        self.data[self.position..].starts_with(text).then(|| {
            self.position += text.len();
        })
    }

    fn name(&mut self) -> Option<&'a [u8]> {
        let rest = &self.data[self.position..];
        let length = rest.iter().position(|byte| !is_name_byte(*byte))?;
        self.position += length;
        (length > 0 && length <= MAX_NAME && is_name_start(rest[0])).then(|| &rest[..length])
    }

    /// The text up to the next markup.
    fn until_markup(&mut self) -> Option<&'a [u8]> {
        let rest = &self.data[self.position..];
        let length = memchr(b'<', rest)?;
        self.position += length;
        Some(&rest[..length])
    }

    fn string(&mut self, text: &[u8]) -> Option<Zval> {
        if memchr(b'&', text).is_none() {
            return Some(string(text));
        }
        unescape(text, &mut self.text)?;
        Some(string(&self.text))
    }

    fn attributes(&mut self) -> Option<(Option<ZBox<ZendHashTable>>, bool)> {
        let mut table: Option<ZBox<ZendHashTable>> = None;
        loop {
            let spaces = self.skip();
            match self.data.get(self.position)? {
                b'>' => {
                    self.position += 1;
                    return Some((table, true));
                }
                b'/' => {
                    self.eat(b"/>")?;
                    return Some((table, false));
                }
                _ if spaces == 0 => return None,
                _ => (),
            }
            let name = self.name()?;
            self.skip();
            self.eat(b"=")?;
            self.skip();
            let quote = *self.data.get(self.position)?;
            if !matches!(quote, b'"' | b'\'') || name == b"xmlns" {
                return None;
            }
            let rest = &self.data[self.position + 1..];
            let text = &rest[..memchr(quote, rest)?];
            self.position += text.len() + 2;
            // libxml changes these spaces.
            if memchr3(b'<', b'\n', b'\t', text).is_some() {
                return None;
            }
            let value = if self.casts {
                if memchr(b'&', text).is_some() {
                    unescape(text, &mut self.text)?;
                    self.text.push(0);
                    cast(&self.text)?
                } else {
                    // The quote ends the text.
                    cast(&rest[..=text.len()])?
                }
            } else {
                self.string(text)?
            };
            let key = self.names.get(name, true);
            let table = table.get_or_insert_with(new_table);
            // SAFETY: The table and the key are live.
            if !unsafe { zend_hash_find(&raw const **table, key) }.is_null() {
                return None;
            }
            set(table, key, value);
        }
    }

    /// Read the element whose name starts here.
    fn element(&mut self, depth: usize) -> Option<(&'a [u8], Zval)> {
        if depth > MAX_DEPTH {
            return None;
        }
        if self.position >= self.checked {
            self.checked = self.position + STEP;
            let size = (self.data.len() - self.position).min(STEP);
            if !self.memory.has(MEMORY_PER_BYTE * size) {
                return None;
            }
        }
        let name = self.name()?;
        let (attributes, has_content) = self.attributes()?;
        let value = if has_content {
            let value = self.content(depth)?;
            self.eat(b"</")?;
            self.eat(name)?;
            self.skip();
            self.eat(b">")?;
            value
        } else {
            string(b"")
        };
        let Some(mut attributes) = attributes else {
            return Some((name, value));
        };
        if let Some(children) = value.array() {
            visit_raw(children, |key, index, child| {
                if key.is_null() {
                    set_index(&mut attributes, index, copy(child));
                } else {
                    set(&mut attributes, key, copy(child));
                }
                true
            });
        } else {
            set(&mut attributes, &raw mut *self.hash, value);
        }
        Some((name, array(attributes)))
    }

    /// Read a text, or elements between spaces, up to the end of the parent.
    fn content(&mut self, depth: usize) -> Option<Zval> {
        let text = self.until_markup()?;
        match self.data.get(self.position + 1)? {
            b'/' => {
                if memchr(b'>', text).is_some() && memmem::find(text, CDATA_END).is_some() {
                    return None;
                }
                return self.string(text);
            }
            b'!' if text.is_empty() => {
                self.eat(CDATA)?;
                let rest = &self.data[self.position..];
                let length = memmem::find(rest, CDATA_END)?;
                self.position += length + CDATA_END.len();
                // Several parts become several nodes.
                return (length > 0 && self.data[self.position..].starts_with(b"</"))
                    .then(|| string(&rest[..length]));
            }
            _ if !is_blank(text) => return None,
            _ => (),
        }
        let mut table = new_table();
        let start = self.counts.len();
        loop {
            self.position += 1;
            let (name, value) = self.element(depth + 1)?;
            self.add(&mut table, start, name, value)?;
            if !is_blank(self.until_markup()?) {
                return None;
            }
            if self.data.get(self.position + 1) == Some(&b'/') {
                self.counts.truncate(start);
                return Some(array(table));
            }
        }
    }

    fn add(
        &mut self,
        table: &mut ZendHashTable,
        start: usize,
        name: &[u8],
        value: Zval,
    ) -> Option<()> {
        if name == b"item"
            && let Some(item) = value.array()
            // SAFETY: The table and the key are live.
            && let Some(key) = unsafe { zend_hash_find(item, &raw mut *self.key).as_ref() }
        {
            let text = (item.len() == 2)
                // SAFETY: As above.
                .then(|| unsafe { zend_hash_find(item, &raw mut *self.hash).as_ref() })
                .flatten();
            let content = text.map_or_else(|| copy(&value), copy);
            let slot = match key.get_type() {
                DataType::Long => set_index(table, key.long()?.cast_unsigned(), content),
                DataType::String => {
                    let bytes = key.zend_str()?.as_bytes();
                    // These could replace the attributes of the parent.
                    if matches!(bytes.first(), Some(b'@' | b'#')) {
                        return None;
                    }
                    match integer(bytes) {
                        Some(index) => set_index(table, index.cast_unsigned(), content),
                        // SAFETY: The attribute is a live string.
                        None => set(table, unsafe { key.value.str_.cast() }, content),
                    }
                }
                // PHP warns about the conversion of other keys.
                _ => return None,
            };
            self.count(table, start, slot, KEYED);
            return Some(());
        }
        let key = self.names.get(name, false);
        // SAFETY: The table and the key are live.
        let known = unsafe { zend_hash_find(table, key).as_mut() };
        let Some(known) = known else {
            let value = if self.as_collection {
                let mut list = ZendHashTable::with_capacity(8);
                list.push(value).ok()?;
                array(list)
            } else {
                value
            };
            let slot = set(table, key, value);
            self.count(table, start, slot, 1);
            return Some(());
        };
        let position = start + position(table, known);
        match self.counts[position] {
            KEYED => return None,
            1 if !self.as_collection => {
                let mut list = ZendHashTable::with_capacity(8);
                list.push(copy(known)).ok()?;
                list.push(value).ok()?;
                replace(known, array(list));
            }
            _ => known.array_mut()?.push(value).ok()?,
        }
        self.counts[position] = 2;
        Some(())
    }

    fn count(&mut self, table: &ZendHashTable, start: usize, slot: *const Zval, count: u32) {
        let position = start + position(table, slot);
        if position >= self.counts.len() {
            self.counts.resize(position + 1, 0);
        }
        self.counts[position] = count;
    }
}

/// The place of an entry. Nothing is removed from these tables, so that it
/// stays the same when they grow.
fn position(table: &ZendHashTable, slot: *const Zval) -> usize {
    // SAFETY: These tables always have buckets, which start with their value.
    let first = unsafe { table.__bindgen_anon_1.arData };
    (slot.addr() - first.addr()) / size_of::<Bucket>()
}

/// The start of the root element, after a usual declaration.
fn declaration(data: &[u8]) -> Option<usize> {
    let Some(rest) = data.strip_prefix(b"<?xml version=\"1.0\"") else {
        return (data.get(1) != Some(&b'?')).then_some(0);
    };
    let mut rest = rest;
    if let Some(encoding) = rest.strip_prefix(b" encoding=\"") {
        if !encoding.get(..6)?.eq_ignore_ascii_case(b"UTF-8\"") {
            return None;
        }
        rest = &encoding[6..];
    }
    for standalone in [&b" standalone=\"yes\""[..], b" standalone=\"no\""] {
        rest = rest.strip_prefix(standalone).unwrap_or(rest);
    }
    let rest = rest.strip_prefix(b"?>")?;
    let spaces = rest
        .iter()
        .take_while(|byte| matches!(byte, b' ' | b'\n' | b'\t'))
        .count();
    Some(data.len() - rest.len() + spaces)
}

/// Whether the document ends with its root element. A cut one does not.
fn is_complete(data: &[u8]) -> bool {
    let data = data.trim_ascii_end();
    if data.ends_with(b"/>") {
        return true;
    }
    let length = data
        .iter()
        .skip(1)
        .take_while(|byte| is_name_byte(**byte))
        .count();
    data.strip_suffix(b">")
        .map(<[u8]>::trim_ascii_end)
        .and_then(|data| data.strip_suffix(&data[1..=length]))
        .is_some_and(|data| data.ends_with(b"</"))
}

fn decode(data: &Zval, options: &Options) -> Option<Zval> {
    let data = data.dereference().zend_str()?.as_bytes();
    let ignored = options.get("decoder_ignored_node_types")?.array()?;
    // XML_PI_NODE and XML_COMMENT_NODE, which Rust does not read.
    let is_default = ignored.len() == 2
        && ignored.get_index(0).and_then(Zval::long) == Some(7)
        && ignored.get_index(1).and_then(Zval::long) == Some(8);
    if data.len() > MAX_LENGTH
        || !is_default
        || options.get("load_options")?.long() != Some(LOAD_OPTIONS)
        || !options.is_empty("force_collection")
    {
        return None;
    }
    let start = declaration(data)?;
    // These are the usual reasons to leave a document to PHP.
    let head = &data[..data.len().min(MAX_HEAD)];
    if memmem::find(head, b"xmlns").is_some() || !is_complete(&data[start..]) {
        return None;
    }
    // A comment is often at the end, so do not read the elements before it.
    if data.get(start) != Some(&b'<') || !is_regular(data) || memmem::find(data, b"<!--").is_some()
    {
        return None;
    }
    let mut reader = Reader {
        data,
        position: start + 1,
        names: Names::new(),
        counts: Vec::new(),
        text: Vec::new(),
        memory: Memory::new(),
        checked: 0,
        as_collection: options.flag("as_collection")?,
        casts: options.flag("xml_type_cast_attributes")?,
        hash: ZendStr::new("#", false),
        key: ZendStr::new("@key", false),
    };
    let (_, value) = reader.element(0)?;
    reader.skip();
    (reader.position == data.len()).then_some(value)
}

/// Read a document as XmlEncoder does, or return null if PHP has to do it.
#[php_function]
pub fn symfony_rust_xml_decode(
    data: &Zval,
    context: &ZendHashTable,
    defaults: &ZendHashTable,
) -> Zval {
    decode(data, &Options { context, defaults }).unwrap_or_else(Zval::null)
}

// Writing

struct Writer<'a> {
    text: Text,
    /// Whether the document declares UTF-8. Otherwise it has references.
    is_utf8: bool,
    cdata: bool,
    remove_empty: bool,
    /// The texts of true and false.
    booleans: [&'a [u8]; 2],
    short_floats: bool,
}

/// Whether XML allows all the characters of a text, and all versions of libxml
/// write them in the same way.
fn is_writable(text: &[u8]) -> bool {
    is_regular(text) && memchr(0x7F, text).is_none()
}

/// Whether Rust knows all the keys and types. PHP then rarely has to start
/// again after a part of the document.
fn is_supported(source: &ZendHashTable, depth: usize) -> bool {
    depth <= MAX_DEPTH
        && visit_raw(source, |key, _, value| {
            // SAFETY: The source owns its key during the visit.
            let is_known = unsafe { key.as_ref() }.is_none_or(|key| {
                let key = key.as_bytes();
                // PHP and libxml know more names than these.
                !key.iter().any(|&byte| byte == b':' || byte >= 0x80)
                    && !matches!(key, b"#comment" | b"@xmlns")
            });
            let value = value.dereference();
            is_known
                && match value.get_type() {
                    DataType::Array => value
                        .array()
                        .is_some_and(|nested| is_supported(nested, depth + 1)),
                    DataType::Null
                    | DataType::True
                    | DataType::False
                    | DataType::Long
                    | DataType::Double
                    | DataType::String => true,
                    _ => false,
                }
        })
}

fn entity(byte: u8) -> &'static [u8] {
    match byte {
        b'<' => b"&lt;",
        b'>' => b"&gt;",
        b'&' => b"&amp;",
        _ => b"&quot;",
    }
}

fn has_only_integer_keys(table: &ZendHashTable) -> bool {
    visit_raw(table, |key, _, _| key.is_null())
}

impl Writer<'_> {
    fn escape(&mut self, text: &[u8], in_attribute: bool) -> Option<()> {
        if !is_writable(text) || in_attribute && memchr2(b'\n', b'\t', text).is_some() {
            return None;
        }
        if !self.is_utf8 && !text.is_ascii() {
            self.references(text, in_attribute);
            return Some(());
        }
        let mut rest = text;
        loop {
            let next = if in_attribute {
                rest.iter()
                    .position(|byte| matches!(byte, b'<' | b'>' | b'&' | b'"'))
            } else {
                memchr3(b'<', b'>', b'&', rest)
            };
            let Some(next) = next else {
                self.text.extend(rest);
                return Some(());
            };
            self.text.extend(&rest[..next]);
            self.text.extend(entity(rest[next]));
            rest = &rest[next + 1..];
        }
    }

    /// Write a valid text whose other characters have numbers.
    fn references(&mut self, text: &[u8], in_attribute: bool) {
        // One character takes at most ten bytes.
        let mut buffer = [0; 512];
        let mut length = 0;
        let mut code = 0;
        for (position, &byte) in text.iter().enumerate() {
            if length > buffer.len() - 10 {
                self.text.extend(&buffer[..length]);
                length = 0;
            }
            match byte {
                b'<' | b'>' | b'&' | b'"' if byte != b'"' || in_attribute => {
                    let entity = entity(byte);
                    buffer[length..length + entity.len()].copy_from_slice(entity);
                    length += entity.len();
                }
                ..0x80 => {
                    buffer[length] = byte;
                    length += 1;
                }
                0xC0.. => {
                    code = u32::from(match byte {
                        ..=0xDF => byte & 0x1F,
                        0xE0..=0xEF => byte & 0x0F,
                        _ => byte & 0x07,
                    });
                }
                _ => {
                    code = code << 6 | u32::from(byte & 0x3F);
                    // The next byte tells whether the character ends here.
                    if !matches!(text.get(position + 1), Some(0x80..0xC0)) {
                        buffer[length..length + 3].copy_from_slice(b"&#x");
                        length += 3;
                        for digit in (0..=code.ilog2() / 4).rev() {
                            buffer[length] =
                                b"0123456789ABCDEF"[(code >> (4 * digit) & 0xF) as usize];
                            length += 1;
                        }
                        buffer[length] = b';';
                        length += 1;
                    }
                }
            }
        }
        self.text.extend(&buffer[..length]);
    }

    fn cdata(&mut self, text: &[u8]) -> Option<()> {
        if !is_writable(text) {
            return None;
        }
        self.text.extend(CDATA);
        let mut rest = text;
        while let Some(position) = memmem::find(rest, CDATA_END) {
            self.text.extend(&rest[..position + 2]);
            self.text.extend(CDATA_END);
            self.text.extend(CDATA);
            rest = &rest[position + 2..];
        }
        self.text.extend(rest);
        self.text.extend(CDATA_END);
        Some(())
    }

    /// Write a value that is not an array. Refuse what is not a scalar.
    fn scalar(&mut self, value: &Zval, in_attribute: bool) -> Option<()> {
        match value.get_type() {
            DataType::True | DataType::False => {
                let text = self.booleans[usize::from(value.bool() == Some(false))];
                self.escape(text, in_attribute)?;
            }
            DataType::Long => {
                let mut digits = itoa::Buffer::new();
                self.text.extend(digits.format(value.long()?).as_bytes());
            }
            DataType::Double => {
                if value.double()?.is_nan() {
                    return None;
                }
                float(value, self.short_floats, &mut self.text)?;
            }
            DataType::String => {
                let text = value.zend_str()?.as_bytes();
                if self.cdata && !in_attribute && memchr3(b'<', b'>', b'&', text).is_some() {
                    self.cdata(text)?;
                } else {
                    self.escape(text, in_attribute)?;
                }
            }
            _ => return None,
        }
        Some(())
    }

    fn attribute(&mut self, name: &[u8], value: &Zval) -> Option<()> {
        self.text.push(b' ');
        self.text.extend(name);
        self.text.extend(b"=\"");
        self.scalar(value, true)?;
        self.text.push(b'"');
        Some(())
    }

    fn node(&mut self, name: &[u8], key: Option<&[u8]>, value: &Zval, depth: usize) -> Option<()> {
        if depth > MAX_DEPTH || self.text.failed {
            return None;
        }
        self.text.push(b'<');
        self.text.extend(name);
        if let Some(key) = key {
            self.text.extend(b" key=\"");
            self.escape(key, true)?;
            self.text.push(b'"');
        }
        let value = value.dereference();
        let has_content = if let Some(children) = value.array() {
            self.attributes(children, key.is_some())?;
            self.children(children, depth)?
        } else if value.is_null() {
            false
        } else {
            self.text.push(b'>');
            self.scalar(value, false)?;
            true
        };
        if has_content {
            self.text.extend(b"</");
            self.text.extend(name);
            self.text.push(b'>');
        } else {
            self.text.extend(b"/>");
        }
        Some(())
    }

    fn attributes(&mut self, source: &ZendHashTable, has_key: bool) -> Option<()> {
        let done = visit_raw(source, |key, _, value| {
            // SAFETY: The source owns its key during the visit.
            let Some(name) =
                unsafe { key.as_ref() }.and_then(|key| key.as_bytes().strip_prefix(b"@"))
            else {
                return true;
            };
            // PHP makes an element of a name that is not valid.
            !is_name(name)
                || !(has_key && name == b"key")
                    && self.attribute(name, value.dereference()).is_some()
        });
        done.then_some(())
    }

    /// Return whether the element has a content.
    fn children(&mut self, source: &ZendHashTable, depth: usize) -> Option<bool> {
        let mut is_open = false;
        let done = visit_raw(source, |key, index, value| {
            let value = value.dereference();
            // SAFETY: The source owns its key during the visit.
            let Some(key) = (unsafe { key.as_ref() }) else {
                self.open(&mut is_open);
                let mut digits = itoa::Buffer::new();
                let key = digits.format(index.cast_signed()).as_bytes();
                return self.node(b"item", Some(key), value, depth + 1).is_some();
            };
            let key = key.as_bytes();
            if is_name(key) {
                if value.is_null() && self.remove_empty {
                    return true;
                }
                self.open(&mut is_open);
                if let Some(list) = value.array()
                    && !list.is_empty()
                    && has_only_integer_keys(list)
                {
                    return visit_raw(list, |_, _, item| {
                        self.node(key, None, item, depth + 1).is_some()
                    });
                }
                return self.node(key, None, value, depth + 1).is_some();
            }
            match key {
                b"#" => {
                    if value.is_null() {
                        return true;
                    }
                    self.open(&mut is_open);
                    self.scalar(value, false).is_some()
                }
                [b'@', name @ ..] if is_name(name) => true,
                _ => {
                    self.open(&mut is_open);
                    self.node(b"item", Some(key), value, depth + 1).is_some()
                }
            }
        });
        done.then_some(is_open)
    }

    fn open(&mut self, is_open: &mut bool) {
        if !*is_open {
            self.text.push(b'>');
            *is_open = true;
        }
    }
}

fn encode(data: &Zval, options: &Options) -> Option<Zval> {
    let source = data.array()?;
    if !options.is_off("xml_format_output") || !is_supported(source, 0) {
        return None;
    }
    let is_simple = [
        "ignore_empty_attributes",
        "preserve_numeric_keys",
        "cdata_wrapping_name_pattern",
        "xml_version",
        "xml_standalone",
    ]
    .into_iter()
    .all(|name| options.is_off(name))
        && options.is_empty("encoder_ignored_node_types")
        && options.get("save_options")?.long() == Some(0)
        && options.get("cdata_wrapping_pattern")?.str() == Some(CDATA_PATTERN);
    let root = options.get("xml_root_node_name")?.zend_str()?.as_bytes();
    let encoding = match options.get("xml_encoding") {
        None => None,
        Some(encoding) => {
            let encoding = encoding.zend_str()?.as_bytes();
            if !matches!(encoding, b"UTF-8" | b"utf-8") {
                return None;
            }
            Some(encoding)
        }
    };
    if !is_simple || !is_name(root) {
        return None;
    }
    let name = b"xml_boolean_repr";
    let booleans =
        find_bytes(options.context, name).or_else(|| find_bytes(options.defaults, name))?;
    let booleans = if booleans.is_null() {
        [&b"1"[..], b"0"]
    } else {
        let list = booleans.array().filter(|list| list.len() == 2)?;
        let mut next = 0;
        let in_order = visit_raw(list, |key, index, _| {
            next += 1;
            key.is_null() && index + 1 == next
        });
        if !in_order {
            return None;
        }
        let text = |index| {
            let text = list.get_index(index)?.zend_str()?.as_bytes();
            (!text.is_empty()).then_some(text)
        };
        [text(0)?, text(1)?]
    };
    let mut writer = Writer {
        text: Text::new(source.len().saturating_mul(64).clamp(128, 1 << 16)),
        is_utf8: encoding.is_some(),
        cdata: options.flag("cdata_wrapping")?,
        remove_empty: options.flag("remove_empty_tags")?,
        booleans,
        short_floats: shortest_floats(),
    };
    writer.text.extend(b"<?xml version=\"1.0\"");
    if let Some(encoding) = encoding {
        writer.text.extend(b" encoding=\"");
        writer.text.extend(encoding);
        writer.text.push(b'"');
    }
    writer.text.extend(b"?>\n");
    writer.node(root, None, data, 0)?;
    writer.text.push(b'\n');
    writer.text.finish()
}

/// Write an array as XmlEncoder does, or return null if PHP has to do it.
#[php_function]
pub fn symfony_rust_xml_encode(
    data: &Zval,
    context: &ZendHashTable,
    defaults: &ZendHashTable,
) -> Zval {
    encode(data.dereference(), &Options { context, defaults }).unwrap_or_else(Zval::null)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_xml_decode))
        .function(wrap_function!(symfony_rust_xml_encode))
}

#[cfg(test)]
mod tests {
    use super::{declaration, is_complete, is_name, is_regular, unescape};

    fn text(source: &str) -> Option<String> {
        let mut result = Vec::new();
        unescape(source.as_bytes(), &mut result)?;
        String::from_utf8(result).ok()
    }

    #[test]
    fn only_standard_references_have_a_text() {
        assert_eq!(Some("a<b>&\"'".into()), text("a&lt;b&gt;&amp;&quot;&apos;"));
        assert_eq!(Some("é€\r".into()), text("&#233;&#x20AC;&#13;"));
        assert_eq!(Some("&lt;".into()), text("&amp;lt;"));
        for source in [
            "&",
            "&;",
            "&#;",
            "&#x;",
            "&nbsp;",
            "&#0;",
            "&#xD800;",
            "&#xFFFE;",
            "&#+5;",
            "&#X41;",
            "&lt",
            "&#1114112;",
        ] {
            assert_eq!(None, text(source), "{source}");
        }
    }

    #[test]
    fn names_have_no_prefix() {
        for name in ["a", "_1", "a-b.c"] {
            assert!(is_name(name.as_bytes()), "{name}");
        }
        for name in ["", "1", "-a", "a:b", "a b", "é", "@a", "#"] {
            assert!(!is_name(name.as_bytes()), "{name}");
        }
    }

    #[test]
    fn declarations_are_usual_ones() {
        assert_eq!(Some(0), declaration(b"<a/>"));
        assert_eq!(Some(22), declaration(b"<?xml version=\"1.0\"?>\n<a/>"));
        assert_eq!(
            Some(38),
            declaration(b"<?xml version=\"1.0\" encoding=\"utf-8\"?><a/>")
        );
        assert_eq!(None, declaration(b"<?xml version=\"1.1\"?><a/>"));
        assert_eq!(
            None,
            declaration(b"<?xml version=\"1.0\" encoding=\"UTF-16\"?><a/>")
        );
        assert_eq!(None, declaration(b"<?php ?><a/>"));
    }

    #[test]
    fn complete_documents_end_with_their_root() {
        for document in ["<a/>", "<a></a>", "<ab c=\"1\">x</ab >\n"] {
            assert!(is_complete(document.as_bytes()), "{document}");
        }
        for document in ["<", "<a>", "<a><b></b>", "<ab></b", "<a></a", "<a>x"] {
            assert!(!is_complete(document.as_bytes()), "{document}");
        }
    }

    #[test]
    fn other_characters_go_to_php() {
        assert!(is_regular("a\n\té".as_bytes()));
        for text in [&b"\r"[..], b"\0", b"\x1F", b"\xFF", b"\xEF\xBF\xBE"] {
            assert!(!is_regular(text));
        }
    }
}
