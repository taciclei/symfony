//! The documents of CsvEncoder. Rust reads and writes regular ones in one pass.
//! Whatever PHP could treat in another way is refused before any effect.
use crate::values::visit_raw;
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    Bucket, zend_array_dup, zend_hash_index_update, zend_hash_update, zend_string,
};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use memchr::{memchr, memchr2, memchr3};
use std::collections::HashMap;
use std::ffi::{CStr, c_char, c_int};

unsafe extern "C" {
    /// `(string) $value`
    fn zval_get_string_func(value: *const Zval) -> *mut ZendStr;
    fn smart_str_erealloc(text: *mut SmartStr, length: usize);
    fn zend_memory_usage(real: bool) -> usize;
    fn zend_ini_string(name: *const c_char, length: usize, original: c_int) -> *const c_char;
    fn nl_langinfo(item: c_int) -> *const c_char;
    fn zend_ini_long(name: *const c_char, length: usize, original: c_int) -> i64;
    static zend_one_char_string: [*mut ZendStr; 256];
    static zend_empty_string: *mut ZendStr;
}

#[cfg(target_vendor = "apple")]
const CODESET: c_int = 0;
#[cfg(not(target_vendor = "apple"))]
const CODESET: c_int = 14;

const MEMORY_LIMIT: &CStr = c"memory_limit";
const PRECISION: &CStr = c"precision";
const BOM: &[u8] = b"\xEF\xBB\xBF";
const FORMULAS: &[u8] = b"=-+@\t\r\n";
/// The limits of CsvEncoder.
const MAX_HEADER_DEPTH: usize = 512;
const MAX_LEVELS_PER_BYTE: usize = 16;
const MAX_ARRAYS_PER_BYTE: usize = 4;
/// The size of a value and of its place in a table.
const CELL: usize = 64;
const MAX_SHORT_COLUMNS: usize = 1 << 16;
/// Deeper values are left to PHP, which can also overflow its stack.
const MAX_DEPTH: usize = 128;

fn byte(value: &Zval) -> Option<u8> {
    match value.dereference().zend_str()?.as_bytes() {
        [byte] => Some(*byte),
        _ => None,
    }
}

fn refuse(result: Option<Zval>) -> Zval {
    result.unwrap_or_else(Zval::null)
}

/// The bytes of a memory setting, or nothing without a limit.
fn quantity(setting: &[u8]) -> Option<usize> {
    let digits = setting.iter().take_while(|byte| byte.is_ascii_digit());
    let number = digits.fold(0_usize, |number, byte| {
        number
            .saturating_mul(10)
            .saturating_add(usize::from(byte - b'0'))
    });
    let shift = match setting.last()? {
        b'k' | b'K' => 10,
        b'm' | b'M' => 20,
        b'g' | b'G' => 30,
        _ => 0,
    };
    (setting[0] != b'-').then(|| number.saturating_mul(1 << shift))
}

/// Memory that PHP can still give. Rust stops before the end, because the
/// error of PHP would skip the release of its buffers.
pub(super) struct Memory(Option<usize>);

impl Memory {
    /// The largest unit that PHP asks from the system at once.
    const MARGIN: usize = 2 << 20;

    pub(super) fn new() -> Self {
        // SAFETY: The setting is a live text that is read at once.
        Self(unsafe {
            let setting = zend_ini_string(MEMORY_LIMIT.as_ptr(), MEMORY_LIMIT.count_bytes(), 0);
            if setting.is_null() {
                None
            } else {
                quantity(CStr::from_ptr(setting).to_bytes())
            }
        })
    }

    pub(super) fn has(&self, size: usize) -> bool {
        self.0.is_none_or(|limit| {
            // SAFETY: This only reads a counter of the current thread.
            let used = unsafe { zend_memory_usage(true) };
            used.saturating_add(size).saturating_add(Self::MARGIN) <= limit
        })
    }
}

/// The key that PHP uses for this text: an integer or the same text.
pub(super) fn integer(key: &[u8]) -> Option<i64> {
    let digits = key.strip_prefix(b"-").unwrap_or(key);
    let canonical = match digits {
        [b'0'] => key.len() == 1,
        [b'1'..=b'9', rest @ ..] => rest.len() < 19 && rest.iter().all(u8::is_ascii_digit),
        _ => false,
    };
    if !canonical {
        return None;
    }
    std::str::from_utf8(key).ok()?.parse().ok()
}

// Reading

#[derive(Clone, Copy)]
struct Field<'a> {
    text: &'a [u8],
    /// Whether the text still has doubled enclosures.
    doubled: bool,
    /// The only field of an empty line has a null value.
    missing: bool,
    /// What follows the enclosure, as it is.
    tail: &'a [u8],
}

struct Reader<'a> {
    data: &'a [u8],
    position: usize,
    delimiter: u8,
    enclosure: u8,
}

fn is_space(byte: u8) -> bool {
    matches!(byte, b' ' | b'\t'..=b'\r')
}

impl<'a> Reader<'a> {
    /// Where the field ends, and its text from this position.
    fn until(&self, start: usize) -> (usize, &'a [u8]) {
        let end = memchr2(self.delimiter, b'\n', &self.data[start..])
            .map_or(self.data.len(), |length| start + length);
        (end, self.trim(start, end))
    }

    fn trim(&self, start: usize, end: usize) -> &'a [u8] {
        let text = &self.data[start..end];
        if self.data.get(end) == Some(&b'\n') {
            return text.strip_suffix(b"\r").unwrap_or(text);
        }
        text
    }

    /// Read the fields of one record. An empty line has none.
    /// Return false at the end.
    fn record(&mut self, fields: &mut Vec<Field<'a>>) -> bool {
        fields.clear();
        let data = self.data;
        let mut start = self.position;
        if start >= data.len() {
            return false;
        }
        if data[start] == b'\n' || data[start..].starts_with(b"\r\n") {
            self.position = start + if data[start] == b'\n' { 1 } else { 2 };
            return true;
        }
        loop {
            let mut first = start;
            while first < data.len()
                && data[first] != self.delimiter
                && data[first] != b'\n'
                && is_space(data[first])
            {
                first += 1;
            }
            let end = if data.get(first) == Some(&self.enclosure) {
                let text = first + 1;
                let mut end = text;
                let mut doubled = false;
                let closed = loop {
                    let Some(length) = memchr(self.enclosure, &data[end..]) else {
                        end = data.len();
                        break false;
                    };
                    end += length;
                    if data.get(end + 1) != Some(&self.enclosure) {
                        break true;
                    }
                    doubled = true;
                    end += 2;
                };
                // The last field can miss its second enclosure.
                let tail = end + usize::from(closed);
                let (next, after) = self.until(tail);
                fields.push(Field {
                    text: &data[text..end],
                    doubled,
                    missing: false,
                    tail: after,
                });
                next
            } else {
                let (end, _) = self.until(first);
                let text = self.trim(start, end);
                fields.push(Field {
                    text,
                    doubled: false,
                    missing: false,
                    tail: b"",
                });
                end
            };
            match data.get(end) {
                Some(&byte) if byte == self.delimiter => start = end + 1,
                Some(_) => {
                    self.position = end + 1;
                    return true;
                }
                None => {
                    self.position = end;
                    return true;
                }
            }
        }
    }

    fn cell(&self, field: Field) -> Zval {
        if field.missing {
            return Zval::null();
        }
        if field.doubled {
            let mut text = Vec::with_capacity(field.text.len());
            let mut rest = field.text;
            while let Some((&byte, next)) = rest.split_first() {
                text.push(byte);
                // The reader checked that each enclosure has its double.
                rest = if byte == self.enclosure {
                    &next[1..]
                } else {
                    next
                };
            }
            text.extend_from_slice(field.tail);
            return string(&text);
        }
        if !field.tail.is_empty() {
            return string(&[field.text, field.tail].concat());
        }
        string(field.text)
    }
}

pub(super) fn string(text: &[u8]) -> Zval {
    let mut result = Zval::new();
    // SAFETY: The engine keeps these strings as long as the process.
    let shared = unsafe {
        match text {
            [] => zend_empty_string,
            [byte] => zend_one_char_string[usize::from(*byte)],
            _ => {
                result.set_zend_string(ZendStr::new(text, false));
                return result;
            }
        }
    };
    result.value.str_ = shared.cast();
    result.u1.type_info = DataType::String.as_u32();
    result
}

#[derive(Clone, PartialEq, Eq, Hash)]
enum Key {
    Index(i64),
    Name(Vec<u8>),
}

impl Key {
    fn new(text: &[u8]) -> Self {
        integer(text).map_or_else(|| Self::Name(text.to_vec()), Self::Index)
    }
}

enum Slot {
    Column(usize),
    Level(Level),
}

/// One level of the array of a record, in the order of its keys.
struct Level {
    keys: HashMap<Key, usize>,
    names: Vec<Key>,
    slots: Vec<Slot>,
    /// An array with these keys and null values, unless the keys are 0, 1, 2…
    shape: Option<ZBox<ZendHashTable>>,
}

impl Level {
    fn new() -> Self {
        Self {
            keys: HashMap::new(),
            names: Vec::new(),
            slots: Vec::new(),
            shape: None,
        }
    }

    /// Return nothing if one header is the parent of another one.
    fn add(&mut self, path: &[Key], column: usize) -> Option<()> {
        let (key, rest) = path.split_first()?;
        let position = if let Some(&position) = self.keys.get(key) {
            position
        } else {
            self.keys.insert(key.clone(), self.slots.len());
            self.names.push(key.clone());
            self.slots.push(if rest.is_empty() {
                Slot::Column(column)
            } else {
                Slot::Level(Self::new())
            });
            self.slots.len() - 1
        };
        match &mut self.slots[position] {
            Slot::Column(last) if rest.is_empty() => *last = column,
            Slot::Level(level) if !rest.is_empty() => level.add(rest, column)?,
            _ => return None,
        }
        Some(())
    }

    /// Prepare the shapes, and return the number of nested levels.
    fn prepare(&mut self) -> Option<usize> {
        let sequential = self
            .names
            .iter()
            .enumerate()
            .all(|(position, name)| *name == Key::Index(position as i64));
        if !sequential {
            let mut shape = ZendHashTable::with_capacity(u32::try_from(self.names.len()).ok()?);
            for name in &self.names {
                let mut value = Zval::null();
                // SAFETY: The table is new. It copies the null value and
                // keeps its own reference to the key.
                unsafe {
                    match name {
                        Key::Index(index) => {
                            zend_hash_index_update(
                                &raw mut *shape,
                                index.cast_unsigned(),
                                &raw mut value,
                            );
                        }
                        Key::Name(name) => {
                            let mut name = ZendStr::new(name, false);
                            zend_hash_update(&raw mut *shape, &raw mut *name, &raw mut value);
                        }
                    }
                }
            }
            self.shape = Some(shape);
        }
        let mut levels = 0;
        for slot in &mut self.slots {
            if let Slot::Level(level) = slot {
                levels += 1 + level.prepare()?;
            }
        }
        Some(levels)
    }

    /// Fill the first keys of a level without nested ones.
    fn fill_first(&self, reader: &Reader, fields: &[Field]) -> Option<Zval> {
        let mut table = ZendHashTable::with_capacity(u32::try_from(fields.len()).ok()?);
        if let Some(shape) = &self.shape {
            let mut next = fields.iter();
            visit_raw(shape, |key, index, _| {
                let Some(field) = next.next() else {
                    return false;
                };
                let mut value = std::mem::ManuallyDrop::new(reader.cell(*field));
                // SAFETY: The table takes the value over and keeps its own
                // reference to the key, which the shape owns.
                unsafe {
                    if key.is_null() {
                        zend_hash_index_update(&raw mut *table, index, &raw mut *value);
                    } else {
                        zend_hash_update(&raw mut *table, key, &raw mut *value);
                    }
                }
                true
            });
        } else {
            for field in fields {
                table.push(reader.cell(*field)).ok()?;
            }
        }
        let mut result = Zval::new();
        result.set_hashtable(table);
        Some(result)
    }

    fn fill(&self, reader: &Reader, fields: &[Field]) -> Option<Zval> {
        let value = |slot: &Slot| match slot {
            Slot::Column(column) => Some(reader.cell(fields[*column])),
            Slot::Level(level) => level.fill(reader, fields),
        };
        let table = if let Some(shape) = &self.shape {
            // SAFETY: The copy has one bucket for each name, without a hole,
            // because nothing was removed from the shape.
            let copy = unsafe { ZBox::from_raw(zend_array_dup(&raw const **shape)) };
            if is_packed(&copy) || copy.nNumUsed as usize != self.slots.len() {
                let mut copy = copy;
                for (name, slot) in self.names.iter().zip(&self.slots) {
                    let Key::Index(index) = name else {
                        return None;
                    };
                    copy.insert_at_index(*index, value(slot)?).ok()?;
                }
                copy
            } else {
                // SAFETY: The mixed table is new and has one bucket for each slot.
                let buckets: &mut [Bucket] = unsafe {
                    std::slice::from_raw_parts_mut(copy.__bindgen_anon_1.arData, self.slots.len())
                };
                for (bucket, slot) in buckets.iter_mut().zip(&self.slots) {
                    // The null value of the shape needs no release. Keep the
                    // collision chain that Zend stores next to the value.
                    let value = std::mem::ManuallyDrop::new(value(slot)?);
                    bucket.val.value = value.value;
                    bucket.val.u1 = value.u1;
                }
                copy
            }
        } else {
            let mut table = ZendHashTable::with_capacity(u32::try_from(self.slots.len()).ok()?);
            for slot in &self.slots {
                table.push(value(slot)?).ok()?;
            }
            table
        };
        let mut result = Zval::new();
        result.set_hashtable(table);
        Some(result)
    }
}

fn is_packed(table: &ZendHashTable) -> bool {
    // SAFETY: Both members of the union are plain integers.
    unsafe { table.u.flags & PACKED != 0 }
}

/// The array that the first columns fill.
struct Template {
    columns: usize,
    root: Level,
    /// The sum of the depths of the headers.
    levels: usize,
    arrays: usize,
    /// Whether each header has its own key at the first level.
    is_flat: bool,
}

impl Template {
    fn new(headers: &[Vec<Key>], columns: usize) -> Option<Self> {
        let mut root = Level::new();
        for (column, path) in headers[..columns].iter().enumerate() {
            root.add(path, column)?;
        }
        let arrays = root.prepare()?;
        Some(Self {
            is_flat: arrays == 0 && root.slots.len() == columns,
            columns,
            root,
            levels: headers[..columns].iter().map(Vec::len).sum(),
            arrays,
        })
    }
}

/// Whether PHP reads this text byte by byte with the same result.
fn is_regular(data: &[u8]) -> bool {
    if !data.is_ascii() {
        // SAFETY: The result is a static or a thread-local text.
        let charset = unsafe {
            let charset = nl_langinfo(CODESET);
            !charset.is_null() && CStr::from_ptr(charset).to_bytes() == b"UTF-8"
        };
        if !charset || simdutf8::basic::from_utf8(data).is_err() {
            return false;
        }
    }
    // PHP removes a carriage return before a delimiter, and an old setting
    // ends the lines there.
    memchr::memchr_iter(b'\r', data).all(|position| data.get(position + 1) == Some(&b'\n'))
}

fn header(path: &[u8], separator: &[u8], column: usize) -> Option<Vec<Key>> {
    let mut keys = Vec::new();
    let mut rest = path;
    let finder = memchr::memmem::Finder::new(separator);
    loop {
        let (key, next) = match finder.find(rest) {
            Some(position) => (&rest[..position], Some(&rest[position + separator.len()..])),
            None => (rest, None),
        };
        keys.push(if key.is_empty() {
            Key::Index(i64::try_from(column).ok()?)
        } else {
            Key::new(key)
        });
        if keys.len() > MAX_DEPTH.min(MAX_HEADER_DEPTH) {
            return None;
        }
        match next {
            Some(next) => rest = next,
            None => return Some(keys),
        }
    }
}

fn decode(
    data: &Zval,
    delimiter: &Zval,
    enclosure: &Zval,
    separator: &Zval,
    names: Option<&ZendHashTable>,
) -> Option<Zval> {
    let data = data.dereference().zend_str()?.as_bytes();
    let (delimiter, enclosure) = (byte(delimiter)?, byte(enclosure)?);
    let separator = separator.dereference().zend_str()?.as_bytes();
    if separator.is_empty()
        || delimiter == enclosure
        || !delimiter.is_ascii()
        || !enclosure.is_ascii()
        || matches!(delimiter, b'\r' | b'\n')
        || is_space(enclosure)
        || !is_regular(data)
    {
        return None;
    }
    let mut reader = Reader {
        data: data.strip_prefix(BOM).unwrap_or(data),
        position: 0,
        delimiter,
        enclosure,
    };
    let mut fields = Vec::new();
    let mut empty_lines = 0_usize;
    let mut more = reader.record(&mut fields);
    while more && fields.is_empty() {
        empty_lines += 1;
        more = reader.record(&mut fields);
    }
    let skips_empty = fields.len() > 1;
    // PHP makes a header of an empty line before a single column.
    if !skips_empty && empty_lines > 0 {
        return None;
    }
    let mut rows = ZendHashTable::new();
    let mut headers: Vec<Vec<Key>> = Vec::new();
    let mut full = None;
    // The templates of the shorter records.
    let mut short: HashMap<usize, Template> = HashMap::new();
    let mut short_columns = 0;
    let memory = Memory::new();
    let mut read = 0;
    let (mut levels, mut arrays) = (
        MAX_LEVELS_PER_BYTE * data.len(),
        MAX_ARRAYS_PER_BYTE * data.len(),
    );
    while more {
        if fields.is_empty() {
            if skips_empty {
                more = reader.record(&mut fields);
                continue;
            }
            fields.push(Field {
                text: b"",
                doubled: false,
                missing: true,
                tail: b"",
            });
        }
        // PHP needs at least as much, and reports the error itself.
        let size = 2 * (reader.position - read) + CELL * fields.len();
        read = reader.position;
        if !memory.has(size) {
            return None;
        }
        let template = if let Some(full) = &full {
            let full: &Template = full;
            if fields.len() >= full.columns {
                full
            } else if full.is_flat {
                levels = levels.checked_sub(fields.len())?;
                rows.push(full.root.fill_first(&reader, &fields)?).ok()?;
                more = reader.record(&mut fields);
                continue;
            } else {
                if !short.contains_key(&fields.len()) {
                    if short_columns > MAX_SHORT_COLUMNS {
                        short.clear();
                        short_columns = 0;
                    }
                    short_columns += fields.len();
                    short.insert(fields.len(), Template::new(&headers, fields.len())?);
                }
                short.get(&fields.len())?
            }
        } else {
            for (column, field) in fields.iter().enumerate() {
                headers.push(match names {
                    None => header(
                        reader.cell(*field).zend_str()?.as_bytes(),
                        separator,
                        column,
                    )?,
                    Some(names) => match names.get_index(i64::try_from(column).ok()?) {
                        Some(name) => {
                            header(name.dereference().zend_str()?.as_bytes(), separator, column)?
                        }
                        None => vec![Key::Index(i64::try_from(column).ok()?)],
                    },
                });
            }
            full = Some(Template::new(&headers, headers.len())?);
            if names.is_none() {
                more = reader.record(&mut fields);
                continue;
            }
            full.as_ref()?
        };
        levels = levels.checked_sub(template.levels)?;
        arrays = arrays.checked_sub(template.arrays)?;
        rows.push(template.root.fill(&reader, &fields)?).ok()?;
        more = reader.record(&mut fields);
    }
    let mut result = Zval::new();
    result.set_hashtable(rows);
    Some(result)
}

/// Read a document into the list of its records, or return null if PHP has to
/// do it. Without names, the first record has the headers.
#[php_function]
pub fn symfony_rust_csv_decode(
    data: &Zval,
    delimiter: &Zval,
    enclosure: &Zval,
    separator: &Zval,
    names: Option<&ZendHashTable>,
) -> Zval {
    refuse(decode(data, delimiter, enclosure, separator, names))
}

// Writing

/// The columns in the order of their discovery, and their place in the document.
struct Columns {
    names: Vec<Vec<u8>>,
    known: HashMap<Vec<u8>, usize>,
    order: Vec<usize>,
}

impl Columns {
    fn add(&mut self, name: &[u8]) -> usize {
        if let Some(&column) = self.known.get(name) {
            return column;
        }
        self.names.push(name.to_vec());
        self.known.insert(name.to_vec(), self.names.len() - 1);
        self.names.len() - 1
    }
}

/// HASH_FLAG_PACKED
const PACKED: u32 = 1 << 2;

struct Row<'a> {
    /// The column of each value, after the last value of the previous row.
    cells: Vec<(usize, &'a Zval)>,
}

struct Writer<'a> {
    columns: Columns,
    separator: &'a [u8],
    path: Vec<u8>,
    rows: Vec<Row<'a>>,
    /// The last row that has a value in each column.
    seen: Vec<usize>,
}

/// Whether Rust can write all these values. PHP then has nothing to redo.
fn is_supported(source: &ZendHashTable, depth: usize) -> bool {
    depth <= MAX_DEPTH
        && visit_raw(source, |_, _, value| {
            let value = value.dereference();
            match value.get_type() {
                DataType::Array => value
                    .array()
                    .is_some_and(|nested| is_supported(nested, depth + 1)),
                DataType::Null
                | DataType::True
                | DataType::False
                | DataType::Long
                | DataType::String => true,
                // PHP warns about each conversion of this value.
                DataType::Double => value.double().is_some_and(|value| !value.is_nan()),
                _ => false,
            }
        })
}

impl<'a> Writer<'a> {
    fn flatten(&mut self, source: &'a ZendHashTable, row: &mut Row<'a>) -> bool {
        let start = self.path.len();
        visit_raw(source, |key, index, value| {
            let value = value.dereference();
            let nested = value.array();
            let mut digits = itoa::Buffer::new();
            // SAFETY: The source owns its key during the visit.
            let key = match unsafe { key.as_ref() } {
                Some(key) => key.as_bytes(),
                None => digits.format(index.cast_signed()).as_bytes(),
            };
            if let Some(nested) = nested {
                self.path.extend_from_slice(key);
                self.path.extend_from_slice(self.separator);
                let done = self.flatten(nested, row);
                self.path.truncate(start);
                return done;
            }
            // Most rows have the keys of the previous one.
            let position = row.cells.len();
            let expected = self
                .rows
                .last()
                .and_then(|previous| previous.cells.get(position))
                .map(|cell| cell.0);
            let column = if start == 0 {
                match expected {
                    Some(column) if self.columns.names[column] == key => column,
                    _ => self.columns.add(key),
                }
            } else {
                self.path.extend_from_slice(key);
                let column = match expected {
                    Some(column) if self.columns.names[column] == self.path => column,
                    _ => self.columns.add(&self.path),
                };
                self.path.truncate(start);
                column
            };
            let current = self.rows.len() + 1;
            if column >= self.seen.len() {
                self.seen.resize(column + 1, 0);
            }
            // A nested value can replace the one of a key with a separator.
            let unique = self.seen[column] != current;
            self.seen[column] = current;
            row.cells.push((column, value));
            unique
        })
    }
}

/// The place of each column, as CsvEncoder::extractHeaders() finds it.
fn extract(rows: &[Row], count: usize) -> Vec<usize> {
    let mut order: Vec<usize> = Vec::with_capacity(count);
    let mut known = vec![false; count];
    for row in rows {
        if order.len() == count {
            break;
        }
        let mut previous: Option<usize> = None;
        for &(column, _) in &row.cells {
            if !known[column] {
                known[column] = true;
                let place = previous
                    .and_then(|previous| order.iter().rposition(|&other| other == previous))
                    .map_or(order.len(), |place| place + 1);
                order.insert(place, column);
            }
            previous = Some(column);
        }
    }
    order
}

/// `smart_str`
#[repr(C)]
struct SmartStr {
    string: *mut zend_string,
    capacity: usize,
}

/// A string that PHP owns from its first byte, so its size counts for the
/// memory limit and the result needs no second copy.
pub(super) struct Text {
    buffer: SmartStr,
    length: usize,
    memory: Memory,
    /// Whether PHP has no memory left for the text, which is then incomplete.
    pub(super) failed: bool,
}

impl Text {
    pub(super) fn new(size: usize) -> Self {
        let mut text = Self {
            buffer: SmartStr {
                string: std::ptr::null_mut(),
                capacity: 0,
            },
            length: 0,
            memory: Memory::new(),
            failed: false,
        };
        text.grow(size);
        text
    }

    #[cold]
    fn grow(&mut self, size: usize) {
        let needed = self.length.saturating_add(size);
        let larger = needed.saturating_add(needed / 2);
        // PHP takes small blocks from the memory that it already has.
        if self.failed || larger > 1 << 18 && !self.memory.has(larger) {
            self.failed = true;
            return;
        }
        // SAFETY: The buffer is empty or holds a string that this value owns.
        // PHP keeps the first len bytes, and stops if it has no memory.
        unsafe {
            if let Some(string) = self.buffer.string.as_mut() {
                string.len = self.length;
            }
            smart_str_erealloc(&raw mut self.buffer, larger);
        }
    }

    pub(super) fn extend(&mut self, bytes: &[u8]) {
        if self.buffer.capacity - self.length < bytes.len() {
            self.grow(bytes.len());
            if self.failed {
                return;
            }
        }
        // SAFETY: The capacity excludes the last null byte, and the bytes
        // come from another string.
        unsafe {
            let start = (&raw mut (*self.buffer.string).val).cast::<u8>();
            start
                .add(self.length)
                .copy_from_nonoverlapping(bytes.as_ptr(), bytes.len());
        }
        self.length += bytes.len();
    }

    pub(super) fn push(&mut self, byte: u8) {
        self.extend(&[byte]);
    }

    /// Write each enclosure of the text twice.
    fn extend_doubled(&mut self, text: &[u8], enclosure: u8) {
        let first = memchr(enclosure, text).unwrap_or(text.len());
        self.extend(&text[..first]);
        for part in text[first..].chunks(1 << 12) {
            if self.buffer.capacity - self.length < 2 * part.len() {
                self.grow(2 * part.len());
                if self.failed {
                    return;
                }
            }
            // SAFETY: Each byte takes at most two bytes of the capacity that
            // was just checked, and the bytes come from another string.
            unsafe {
                let start = (&raw mut (*self.buffer.string).val).cast::<u8>();
                let mut end = start.add(self.length);
                for &byte in part {
                    end.write(byte);
                    end.add(1).write(byte);
                    end = end.add(1 + usize::from(byte == enclosure));
                }
                self.length = end.offset_from_unsigned(start);
            }
        }
    }

    fn as_bytes(&self) -> &[u8] {
        if self.buffer.string.is_null() {
            return &[];
        }
        // SAFETY: These bytes were written by extend().
        unsafe {
            std::slice::from_raw_parts((&raw const (*self.buffer.string).val).cast(), self.length)
        }
    }

    pub(super) fn finish(mut self) -> Option<Zval> {
        if self.failed {
            return None;
        }
        let spare = self.buffer.capacity - self.length;
        if self.length < 2
            || spare > self.length / 8 && (self.length < 1 << 18 || self.memory.has(self.length))
        {
            return Some(string(self.as_bytes()));
        }
        let mut result = Zval::new();
        // SAFETY: The value leaves its only reference to the result. The
        // capacity has one more byte for the null.
        unsafe {
            let text = std::mem::replace(&mut self.buffer.string, std::ptr::null_mut());
            (*text).len = self.length;
            (&raw mut (*text).val)
                .cast::<u8>()
                .add(self.length)
                .write(0);
            result.set_zend_string(ZBox::from_raw(text));
        }
        Some(result)
    }
}

impl Drop for Text {
    fn drop(&mut self) {
        if !self.buffer.string.is_null() {
            // SAFETY: The buffer still owns its only reference.
            drop(unsafe { ZBox::<ZendStr>::from_raw(self.buffer.string) });
        }
    }
}

struct Output {
    text: Text,
    delimiter: u8,
    enclosure: u8,
    formulas: bool,
    /// Whether PHP writes the shortest decimals.
    short_floats: bool,
}

/// The text of a number with at most three decimals, as PHP writes it.
fn decimal(value: f64, digits: &mut itoa::Buffer) -> Option<Vec<u8>> {
    let scaled = (value * 1000.0).round();
    // The closest float to a decimal of 12 digits has no other short text.
    #[allow(clippy::float_cmp)]
    if value == 0.0 || scaled.abs() >= 1e12 || scaled / 1000.0 != value {
        return None;
    }
    #[allow(clippy::cast_possible_truncation)]
    let scaled = scaled as i64;
    let mut text = Vec::with_capacity(16);
    if scaled < 0 {
        text.push(b'-');
    }
    let scaled = scaled.unsigned_abs();
    text.extend_from_slice(digits.format(scaled / 1000).as_bytes());
    let rest = scaled % 1000;
    if rest > 0 {
        text.push(b'.');
        for power in [100, 10, 1] {
            text.push(b'0' + (rest / power % 10) as u8);
        }
        while text.last() == Some(&b'0') {
            text.pop();
        }
    }
    Some(text)
}

/// Whether decimal() writes floats with the setting of PHP.
pub(super) fn shortest_floats() -> bool {
    // SAFETY: The name is a static text with its exact length.
    let precision = unsafe { zend_ini_long(PRECISION.as_ptr(), PRECISION.count_bytes(), 0) };
    matches!(precision, -1 | 12..=15)
}

/// Write a float as PHP converts it to a string.
pub(super) fn float(value: &Zval, short: bool, output: &mut Text) -> Option<()> {
    if short && let Some(text) = decimal(value.double()?, &mut itoa::Buffer::new()) {
        output.extend(&text);
        return Some(());
    }
    // SAFETY: The conversion of a float returns a new string.
    let text = unsafe { ZBox::from_raw(zval_get_string_func(value)) };
    output.extend(text.as_bytes());
    Some(())
}

impl Output {
    fn field(&mut self, text: &[u8]) {
        let quote = self.formulas && text.first().is_some_and(|first| FORMULAS.contains(first));
        let enclosed = memchr3(self.delimiter, self.enclosure, b' ', text).is_some()
            || memchr3(b'\n', b'\r', b'\t', text).is_some()
            || quote && (self.delimiter == b'\'' || self.enclosure == b'\'');
        if !enclosed {
            if quote {
                self.text.push(b'\'');
            }
            self.text.extend(text);
            return;
        }
        self.text.push(self.enclosure);
        if quote {
            if self.enclosure == b'\'' {
                self.text.push(b'\'');
            }
            self.text.push(b'\'');
        }
        self.text.extend_doubled(text, self.enclosure);
        self.text.push(self.enclosure);
    }

    fn value(&mut self, value: &Zval) -> Option<()> {
        match value.get_type() {
            DataType::Null => (),
            DataType::False => self.field(b"0"),
            DataType::True => self.field(b"1"),
            DataType::Long => {
                let mut digits = itoa::Buffer::new();
                self.field(digits.format(value.long()?).as_bytes());
            }
            DataType::Double => {
                if self.short_floats
                    && let Some(text) = decimal(value.double()?, &mut itoa::Buffer::new())
                {
                    self.field(&text);
                    return Some(());
                }
                // SAFETY: The conversion of a float returns a new string.
                let text = unsafe { ZBox::from_raw(zval_get_string_func(value)) };
                self.field(text.as_bytes());
            }
            _ => self.field(value.zend_str()?.as_bytes()),
        }
        Some(())
    }
}

fn name(value: &Zval) -> Option<Vec<u8>> {
    let value = value.dereference();
    if let Some(index) = value.long() {
        return Some(index.to_string().into_bytes());
    }
    Some(value.zend_str()?.as_bytes().to_vec())
}

struct Options<'a> {
    delimiter: u8,
    enclosure: u8,
    separator: &'a [u8],
    headers: &'a ZendHashTable,
    formulas: bool,
    bom: bool,
    end_of_line: &'a [u8],
    header_row: bool,
}

fn encode(data: &ZendHashTable, options: &Options) -> Option<Zval> {
    if !is_supported(data, 0) {
        return None;
    }
    let mut writer = Writer {
        columns: Columns {
            names: Vec::new(),
            known: HashMap::new(),
            order: Vec::new(),
        },
        separator: options.separator,
        path: Vec::new(),
        rows: Vec::with_capacity(data.nNumOfElements as usize),
        seen: Vec::new(),
    };
    let mut next = 0;
    let collection = visit_raw(data, |key, index, value| {
        let expected = key.is_null() && index == next;
        next += 1;
        expected && value.dereference().is_array()
    });
    let mut width = 0;
    let mut add = |source| {
        let mut row = Row {
            cells: Vec::with_capacity(width),
        };
        if !writer.flatten(source, &mut row) {
            return false;
        }
        width = row.cells.len();
        writer.rows.push(row);
        true
    };
    let complete = if data.is_empty() || !collection {
        add(data)
    } else {
        visit_raw(data, |_, _, value| {
            // PHP would also change the variable behind a shared reference.
            if value.is_reference() && is_shared(value) {
                return false;
            }
            value.dereference().array().is_some_and(&mut add)
        })
    };
    if !complete {
        return None;
    }
    let Writer {
        mut columns, rows, ..
    } = writer;
    let discovered = columns.names.len();
    // The labels of the first line, then the column of each place.
    let mut labels = Vec::new();
    let mut first_place = true;
    let mut position = 0;
    let list = visit_raw(options.headers, |key, index, _| {
        first_place = key.is_null() && index == position;
        position += 1;
        first_place
    });
    if list {
        let mut asked = vec![false; discovered];
        for value in options.headers.values() {
            let name = name(value)?;
            let column = columns.add(&name);
            labels.push(name);
            // A repeated header has one column, at its first place.
            asked.resize(columns.names.len(), false);
            if !asked[column] {
                asked[column] = true;
                columns.order.push(column);
            }
        }
        for column in extract(&rows, discovered) {
            if !asked[column] {
                labels.push(columns.names[column].clone());
                columns.order.push(column);
            }
        }
    } else {
        let mut known = true;
        visit_raw(options.headers, |key, index, value| {
            // SAFETY: The headers own their key during the visit.
            labels.push(match unsafe { key.as_ref() } {
                Some(key) => key.as_bytes().to_vec(),
                None => index.cast_signed().to_string().into_bytes(),
            });
            match name(value) {
                Some(name) => {
                    let column = columns.add(&name);
                    columns.order.push(column);
                }
                None => known = false,
            }
            known
        });
        if !known {
            return None;
        }
    }
    let mut output = Output {
        text: Text::new(
            rows.len()
                .saturating_mul(columns.order.len())
                .saturating_mul(8)
                .min(1 << 20),
        ),
        delimiter: options.delimiter,
        enclosure: options.enclosure,
        formulas: options.formulas,
        short_floats: shortest_floats(),
    };
    if options.bom {
        output.text.extend(BOM);
    }
    if options.header_row {
        for (place, label) in labels.iter().enumerate() {
            if place > 0 {
                output.text.push(output.delimiter);
            }
            output.field(label);
        }
        output.text.extend(options.end_of_line);
    }
    let mut cells: Vec<Option<&Zval>> = vec![None; columns.names.len()];
    for row in &rows {
        let in_order = row.cells.len() == columns.order.len()
            && row
                .cells
                .iter()
                .zip(&columns.order)
                .all(|((column, _), expected)| column == expected);
        if in_order {
            for (place, (_, value)) in row.cells.iter().enumerate() {
                if place > 0 {
                    output.text.push(output.delimiter);
                }
                output.value(value)?;
            }
        } else {
            for &(column, value) in &row.cells {
                cells[column] = Some(value);
            }
            for (place, &column) in columns.order.iter().enumerate() {
                if place > 0 {
                    output.text.push(output.delimiter);
                }
                if let Some(value) = cells[column] {
                    output.value(value)?;
                }
            }
            for &(column, _) in &row.cells {
                cells[column] = None;
            }
        }
        output.text.extend(options.end_of_line);
        if output.text.failed {
            return None;
        }
    }
    // PHP refuses to add the mark to another encoding.
    if options.bom && simdutf8::basic::from_utf8(output.text.as_bytes()).is_err() {
        return None;
    }
    output.text.finish()
}

fn is_shared(value: &Zval) -> bool {
    // SAFETY: The caller checked that the value is a live reference.
    unsafe { (*value.value.ref_).gc.refcount > 1 }
}

/// Write the rows of a document, or return null if PHP has to do it.
#[php_function]
#[allow(clippy::too_many_arguments)]
pub fn symfony_rust_csv_encode(
    data: &ZendHashTable,
    delimiter: &Zval,
    enclosure: &Zval,
    separator: &Zval,
    headers: &ZendHashTable,
    formulas: &Zval,
    bom: &Zval,
    end_of_line: &Zval,
    header_row: bool,
) -> Zval {
    let options = || {
        Some(Options {
            delimiter: byte(delimiter)?,
            enclosure: byte(enclosure)?,
            separator: separator.dereference().zend_str()?.as_bytes(),
            headers,
            formulas: formulas.dereference().bool()?,
            bom: bom.dereference().bool()?,
            end_of_line: end_of_line.dereference().zend_str()?.as_bytes(),
            header_row,
        })
    };
    refuse(options().and_then(|options| encode(data, &options)))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_csv_decode))
        .function(wrap_function!(symfony_rust_csv_encode))
}

#[cfg(test)]
mod tests {
    use super::{Field, Reader, decimal, integer, quantity};

    fn read(data: &[u8]) -> Vec<Vec<String>> {
        let mut reader = Reader {
            data,
            position: 0,
            delimiter: b',',
            enclosure: b'"',
        };
        let (mut fields, mut rows): (Vec<Field>, _) = (Vec::new(), Vec::new());
        while reader.record(&mut fields) {
            let text = |field: &Field| {
                let mark = if field.doubled { "2:" } else { "" };
                let text = [mark.as_bytes(), field.text, field.tail].concat();
                String::from_utf8(text).unwrap()
            };
            rows.push(fields.iter().map(text).collect());
        }
        rows
    }

    #[test]
    fn records_end_with_a_line_or_the_document() {
        assert!(read(b"").is_empty());
        assert_eq!(
            vec![vec!["a", "b"], vec![], vec!["", ""]],
            read(b"a,b\r\n\n,")
        );
        assert_eq!(vec![vec!["a\nb", " c"]], read(b"  \"a\nb\", c"));
        assert_eq!(vec![vec!["2:a\"\""]], read(b"\"a\"\"\""));
    }

    #[test]
    fn irregular_enclosures_keep_the_text() {
        assert_eq!(vec![vec!["a\r\n"]], read(b"\"a\r\n"));
        assert_eq!(vec![vec!["ab\"", "c"]], read(b"\"a\"b\",c\r\n"));
        assert_eq!(vec![vec!["2:a\"\""]], read(b"\"a\"\""));
        assert_eq!(vec![vec!["a\"b\""]], read(b"a\"b\""));
    }

    #[test]
    fn memory_settings_have_units() {
        assert_eq!(Some(134_217_728), quantity(b"128M"));
        assert_eq!(Some(2 << 30), quantity(b"2g"));
        assert_eq!(Some(1000), quantity(b"1000"));
        assert_eq!(None, quantity(b"-1"));
        assert_eq!(None, quantity(b""));
    }

    #[test]
    fn keys_are_integers_as_in_php() {
        assert_eq!(Some(-12), integer(b"-12"));
        assert_eq!(Some(0), integer(b"0"));
        assert_eq!(Some(i64::MAX), integer(b"9223372036854775807"));
        assert_eq!(Some(i64::MIN), integer(b"-9223372036854775808"));
        for key in [
            "",
            "-",
            "-0",
            "01",
            "1a",
            "9223372036854775808",
            "-9223372036854775809",
        ] {
            assert_eq!(None, integer(key.as_bytes()), "{key}");
        }
    }

    #[test]
    fn short_decimals_have_one_text() {
        let text = |value| decimal(value, &mut itoa::Buffer::new());
        assert_eq!(Some(b"1.5".to_vec()), text(1.5));
        assert_eq!(Some(b"-0.001".to_vec()), text(-0.001));
        assert_eq!(Some(b"120".to_vec()), text(120.0));
        assert_eq!(Some(b"999999999.999".to_vec()), text(999_999_999.999));
        for value in [0.0, -0.0, 0.1 + 0.2, 1e12, f64::INFINITY, f64::NAN, 0.0001] {
            assert_eq!(None, text(value), "{value}");
        }
    }
}
