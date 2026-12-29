//! The JSON text of a value, as json_encode() writes it with the flags of the
//! generated writers. PHP encodes the objects.
use crate::registry::{copy, insert, pending_exception};
use crate::values::{packed, visit_raw};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{ext_php_rs_zend_string_release, zend_fetch_function_str, zend_function};
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals, Function};
use std::cell::Cell;
use std::ffi::{CStr, c_char, c_int};
use std::sync::OnceLock;

unsafe extern "C" {
    fn zend_ini_long(name: *const c_char, length: usize, original: c_int) -> i64;
    fn zend_call_known_function(
        function: *mut zend_function,
        object: *mut ZendObject,
        class: *mut ClassEntry,
        result: *mut Zval,
        count: u32,
        arguments: *mut Zval,
        names: *mut ZendHashTable,
    );
    fn convert_to_object(value: *mut Zval);
    fn smart_str_append_double(
        output: *mut SmartString,
        value: f64,
        precision: c_int,
        zero_fraction: bool,
    );
    fn zend_gcvt(
        value: f64,
        digits: c_int,
        point: c_char,
        exponent: c_char,
        output: *mut c_char,
    ) -> *mut c_char;
    fn zend_throw_exception(
        class: *const ClassEntry,
        message: *const c_char,
        code: i64,
    ) -> *mut ZendObject;
    fn php_json_encode_ex(
        output: *mut SmartString,
        value: *mut Zval,
        flags: c_int,
        depth: i64,
    ) -> c_int;
    static php_json_exception_ce: *const ClassEntry;
}

/// JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES
/// | JSON_UNESCAPED_UNICODE
const FLAGS: i64 = 1 << 22 | 1 << 10 | 1 << 6 | 1 << 8;
const FORCE_OBJECT: i64 = 1 << 4;
const PRECISION: &CStr = c"serialize_precision";

pub(super) fn call(name: &str, arguments: Vec<&Zval>) -> PhpResult<Zval> {
    let function =
        Function::try_from_function(name).ok_or_else(|| PhpException::from("Missing function."))?;
    let result = function.try_call(arguments.into_iter().map(|value| value as _).collect());
    pending_exception()?;
    Ok(result?)
}

pub(super) fn long(value: i64) -> Zval {
    let mut result = Zval::new();
    result.set_long(value);
    result
}

pub(super) fn string(value: &[u8]) -> Zval {
    let mut result = Zval::new();
    result.set_zend_string(ZendStr::new(value, false));
    result
}

fn is_plain(byte: u8) -> bool {
    byte >= b' ' && byte != b'"' && byte != b'\\'
}

pub(crate) const ONES: u64 = u64::MAX / 255;
pub(crate) const HIGH: u64 = ONES << 7;

/// The high bits of the bytes to escape. A wrong one can only follow another.
#[inline(always)]
pub(crate) fn escaped(word: u64) -> u64 {
    let quote = word ^ (ONES * 0x22);
    let slash = word ^ (ONES * 0x5c);
    ((word.wrapping_sub(ONES * 0x20) & !word)
        | (quote.wrapping_sub(ONES) & !quote)
        | (slash.wrapping_sub(ONES) & !slash))
        & HIGH
}

/// The bytes of a text of at most eight ones, then letters.
#[inline(always)]
pub(crate) fn word(text: &[u8]) -> u64 {
    let filled = (ONES * u64::from(b'a')).checked_shl(8 * text.len() as u32);
    let length = text.len();
    let bytes = if let (Some(first), Some(last)) = (text.first_chunk(), text.last_chunk()) {
        u64::from(u32::from_le_bytes(*first))
            | u64::from(u32::from_le_bytes(*last)) << (8 * (length - 4))
    } else if let (Some(first), Some(last)) = (text.first(), text.last()) {
        u64::from(*first)
            | u64::from(text[length / 2]) << (8 * (length / 2))
            | u64::from(*last) << (8 * (length - 1))
    } else {
        0
    };
    bytes | filled.unwrap_or(0)
}

/// Whether a text has bytes to escape, and bytes that are not ASCII.
#[inline(always)]
fn inspect(text: &[u8]) -> (bool, bool) {
    let (mut special, mut high) = (0, 0);
    let mut add = |word: u64| {
        special |= escaped(word);
        high |= word;
    };
    if let Some(last) = text.last_chunk() {
        for word in text.as_chunks().0 {
            add(u64::from_le_bytes(*word));
        }
        add(u64::from_le_bytes(*last));
    } else {
        add(word(text));
    }
    (special != 0, high & HIGH != 0)
}

/// The room for a short string or a number, with a separator.
const ROOM: usize = 32;

/// Write a string of at most 16 ASCII bytes, without any byte to escape.
///
/// # Safety
/// The output has ROOM bytes.
#[inline(always)]
unsafe fn put_short(at: *mut u8, text: &[u8]) -> Option<*mut u8> {
    let length = text.len();
    let (first, last, offset) = match (text.first_chunk(), text.last_chunk()) {
        (Some(first), Some(last)) if length <= 16 => (
            u64::from_le_bytes(*first),
            u64::from_le_bytes(*last),
            length - 8,
        ),
        (Some(_), _) => return None,
        _ => (word(text), word(text), 0),
    };
    if (first | last) & HIGH != 0 || escaped(first) | escaped(last) != 0 {
        return None;
    }
    // SAFETY: At most 24 bytes are written, in the room of the caller.
    unsafe {
        at.write(b'"');
        at.add(1 + offset).cast::<u64>().write_unaligned(last);
        at.add(1).cast::<u64>().write_unaligned(first);
        at.add(1 + length).write(b'"');
        Some(at.add(length + 2))
    }
}

/// Write a string between quotes, or nothing if it is not valid UTF-8.
pub(super) fn write_string(output: &mut Vec<u8>, text: &[u8]) -> bool {
    const HEX: &[u8; 16] = b"0123456789abcdef";
    let (special, high) = inspect(text);
    let mut terminators = false;
    if high {
        if simdutf8::basic::from_utf8(text).is_err() {
            return false;
        }
        // JavaScript refuses in a string two line terminators that start with
        // this byte.
        terminators = memchr::memchr(0xe2, text).is_some();
    }
    output.reserve(text.len() + 2);
    output.push(b'"');
    if !special && !terminators {
        output.extend_from_slice(text);
        output.push(b'"');
        return true;
    }
    let mut start = 0;
    let mut index = 0;
    while index < text.len() {
        if !terminators && let Some(word) = text[index..].first_chunk() {
            let found = escaped(u64::from_le_bytes(*word));
            index += found.trailing_zeros() as usize / 8;
            if found == 0 {
                continue;
            }
        }
        let byte = text[index];
        let terminator = byte == 0xe2 && matches!(text[index..], [_, 0x80, 0xa8 | 0xa9, ..]);
        if is_plain(byte) && !terminator {
            index += 1;
            continue;
        }
        output.extend_from_slice(&text[start..index]);
        let short = match byte {
            b'"' | b'\\' => byte,
            0x08 => b'b',
            0x0c => b'f',
            b'\n' => b'n',
            b'\r' => b'r',
            b'\t' => b't',
            _ => 0,
        };
        if terminator {
            output.extend_from_slice(b"\\u202");
            output.push(text[index + 2] - 0xa0 + b'0');
            index += 2;
        } else if short != 0 {
            output.extend_from_slice(&[b'\\', short]);
        } else {
            output.extend_from_slice(b"\\u00");
            output.push(HEX[usize::from(byte >> 4)]);
            output.push(HEX[usize::from(byte & 15)]);
        }
        index += 1;
        start = index;
    }
    output.extend_from_slice(&text[start..]);
    output.push(b'"');
    true
}

/// Write a number where it stays: a copy of digits that were just written is slow.
///
/// # Safety
/// The output has ROOM bytes.
#[inline(always)]
unsafe fn put_digits(at: *mut u8, mut value: u64) -> *mut u8 {
    let length = value.checked_ilog10().unwrap_or(0) as usize + 1;
    let mut index = length;
    #[allow(clippy::cast_possible_truncation)]
    // SAFETY: A number has at most 20 digits, and the index is one of them.
    unsafe {
        while value >= 10 {
            index -= 1;
            at.add(index).write((value % 10) as u8 + b'0');
            value /= 10;
        }
        at.write(value as u8 + b'0');
        at.add(length)
    }
}

/// # Safety
/// The output has ROOM bytes.
#[inline(always)]
unsafe fn put_long(at: *mut u8, value: i64) -> *mut u8 {
    // SAFETY: The caller gives the room for a sign and 19 digits.
    unsafe {
        at.write(b'-');
        put_digits(at.add(usize::from(value < 0)), value.unsigned_abs())
    }
}

/// Give a room at the end of the output, and keep what is written there.
#[inline(always)]
fn put<T>(output: &mut Vec<u8>, write: impl FnOnce(*mut u8) -> (*mut u8, T)) -> T {
    output.reserve(ROOM);
    let length = output.len();
    // SAFETY: Each writer stays in its room, and returns the end of its bytes.
    unsafe {
        let start = output.as_mut_ptr().add(length);
        let (end, result) = write(start);
        output.set_len(length + end.offset_from_unsigned(start));
        result
    }
}

pub(crate) fn write_long(output: &mut Vec<u8>, value: i64) {
    // SAFETY: There is a room.
    put(output, |at| (unsafe { put_long(at, value) }, ()));
}

/// Write a number of at most two decimals and 15 digits. They are its shortest
/// form, since all the numbers of 15 digits are different.
fn write_decimal(output: &mut Vec<u8>, value: f64) -> bool {
    let hundredths = (value * 100.0).round();
    if !(1.0..1e15).contains(&hundredths.abs()) || hundredths / 100.0 != value {
        return false;
    }
    #[allow(clippy::cast_possible_truncation, clippy::cast_sign_loss)]
    let hundredths = hundredths.abs() as u64;
    #[allow(clippy::cast_possible_truncation)]
    let decimals = (hundredths % 100) as u8;
    put(output, |at| {
        // SAFETY: A sign, 13 digits, a point and two digits fit in the room.
        unsafe {
            at.write(b'-');
            let at = put_digits(at.add(usize::from(value < 0.0)), hundredths / 100);
            at.cast::<[u8; 3]>()
                .write([b'.', b'0' + decimals / 10, b'0' + decimals % 10]);
            (at.add(2 + usize::from(!decimals.is_multiple_of(10))), ())
        }
    });
    true
}

/// The current value of serialize_precision.
pub(crate) fn precision() -> i64 {
    // SAFETY: The name is a literal with its exact length.
    unsafe { zend_ini_long(PRECISION.as_ptr(), PRECISION.count_bytes(), 0) }
}

#[repr(C)]
struct SmartString {
    text: *mut ZendStr,
    capacity: usize,
}

/// Whether an array is a JSON list, as array_is_list() tells.
pub(crate) fn is_list(array: &ZendHashTable) -> bool {
    let mut next = 0;
    packed(array).is_some()
        || visit_raw(array, |key, index, _| {
            let expected = key.is_null() && index == next;
            next += 1;
            expected
        })
}

/// What stops an array, with the codes and the messages of json_encode().
#[derive(Clone, Copy, PartialEq)]
enum Failure {
    /// PHP encodes the objects.
    Object = 0,
    /// PHP finds the error of an array beyond the limit.
    Deep = -1,
    Depth = 1,
    Text = 5,
    Recursion = 6,
    Number = 7,
    Type = 8,
}

impl Failure {
    /// Why a scalar value is refused.
    fn of(value: &Zval) -> Self {
        if value.is_string() {
            Self::Text
        } else if value.is_double() {
            Self::Number
        } else if value.is_object() {
            Self::Object
        } else {
            Self::Type
        }
    }

    /// Throw the exception of json_encode().
    #[cold]
    fn throw(self) -> PhpException {
        let message = match self {
            Self::Text => c"Malformed UTF-8 characters, possibly incorrectly encoded",
            Self::Recursion => c"Recursion detected",
            Self::Number => c"Inf and NaN cannot be JSON encoded",
            Self::Type => c"Type is not supported",
            Self::Object | Self::Deep | Self::Depth => c"Maximum stack depth exceeded",
        };
        // SAFETY: The class of the JSON extension always exists, and the engine
        // copies the text.
        unsafe { zend_throw_exception(php_json_exception_ce, message.as_ptr(), self as i64) };
        PhpException::from("")
    }
}

/// Whether json_encode() stops at a malformed key, as it does since PHP 8.5.13.
/// The previous versions go on, and report the last error. Ask PHP only once.
#[cold]
pub(crate) fn stops_at_key() -> bool {
    static STOPS: OnceLock<bool> = OnceLock::new();
    *STOPS.get_or_init(|| {
        let mut number = Zval::new();
        number.set_double(f64::NAN);
        let mut array = Zval::new();
        array.set_hashtable(ZendHashTable::new());
        insert(&mut array, &string(b"\xff"), number).is_ok()
            && call("json_encode", vec![&array, &long(FLAGS)]).is_err()
            && ExecutorGlobals::take_exception()
                .and_then(|error| error.try_call_method("getCode", vec![]).ok()?.long())
                == Some(Failure::Text as i64)
    })
}

/// The arrays that contain the current one.
struct Path<'a> {
    array: *const ZendHashTable,
    parent: Option<&'a Path<'a>>,
}

pub(crate) struct Encoder {
    /// Whether PHP code may have run.
    pub(super) called: bool,
    /// Forgotten when PHP code can change the setting.
    pub(crate) precision: Option<i64>,
    /// json_encode()
    function: Option<*mut zend_function>,
    /// Where PHP writes the long decimal numbers.
    number: SmartString,
    failure: Option<Failure>,
    /// The array whose error PHP finds.
    deep: Option<Zval>,
    /// Whether an array was found by reference, so that it can contain itself.
    linked: bool,
}

impl Default for Encoder {
    fn default() -> Self {
        Self {
            called: false,
            precision: None,
            function: None,
            number: SmartString {
                text: std::ptr::null_mut(),
                capacity: 0,
            },
            failure: None,
            deep: None,
            linked: false,
        }
    }
}

impl Drop for Encoder {
    fn drop(&mut self) {
        if !self.number.text.is_null() {
            // SAFETY: The encoder owns this text.
            unsafe { ext_php_rs_zend_string_release(self.number.text) };
        }
    }
}

/// Whether an exception comes from the JSON extension, or extends its class.
pub(crate) fn is_json_exception(class: &ClassEntry) -> bool {
    // SAFETY: The class of the JSON extension always exists.
    unsafe { php_json_exception_ce.as_ref() }.is_some_and(|parent| class.instance_of(parent))
}

impl Encoder {
    /// Forget the last error, as json_encode() does when it succeeds.
    pub(crate) fn clear_error(&mut self) {
        let mut value = Zval::null();
        // SAFETY: The engine writes a short text in the one that it allocated.
        unsafe {
            if let Some(text) = self.number.text.as_mut() {
                text.len = 0;
            }
            php_json_encode_ex(&raw mut self.number, &raw mut value, 0, 1);
        }
    }

    /// Let PHP encode a value, or refuse it.
    #[cold]
    fn delegate(
        &mut self,
        output: &mut Vec<u8>,
        value: &Zval,
        depth: i64,
        force: bool,
        object: bool,
    ) -> PhpResult {
        let flags = FLAGS | if force { FORCE_OBJECT } else { 0 };
        let mut value = copy(value);
        if object {
            // SAFETY: The value is owned, and is an array.
            unsafe { convert_to_object(&raw mut value) };
        }
        let function = *self.function.get_or_insert_with(|| {
            // SAFETY: The name is a literal with its exact length.
            unsafe { zend_fetch_function_str(c"json_encode".as_ptr(), 11) }
        });
        if function.is_null() {
            return Err(PhpException::from("Missing function."));
        }
        let mut arguments = [value, long(flags), long(depth)];
        let mut text = Zval::null();
        // SAFETY: The function lives as long as the process, or as the request.
        // The arguments are owned, and the result starts as a valid value.
        unsafe {
            zend_call_known_function(
                function,
                std::ptr::null_mut(),
                std::ptr::null_mut(),
                &raw mut text,
                3,
                arguments.as_mut_ptr(),
                std::ptr::null_mut(),
            );
        }
        pending_exception()?;
        self.precision = None;
        self.called = true;
        let text = text
            .zend_str()
            .ok_or_else(|| PhpException::from("Missing JSON text."))?;
        output.extend_from_slice(text.as_bytes());
        Ok(())
    }

    /// Write a finite number, whose zero fraction can be left out.
    pub(crate) fn double(&mut self, output: &mut Vec<u8>, value: f64, zero_fraction: bool) {
        let precision = *self.precision.get_or_insert_with(precision);
        if precision == -1 && write_decimal(output, value) {
            if !zero_fraction && output.ends_with(b".0") {
                output.truncate(output.len() - 2);
            }
            return;
        }
        if precision == 0 {
            // The function below replaces this precision by one digit.
            let mut text = [0; 64];
            // SAFETY: The text of one digit and an exponent is short.
            let text = unsafe {
                zend_gcvt(value, 0, b'.' as c_char, b'e' as c_char, text.as_mut_ptr());
                CStr::from_ptr(text.as_ptr())
            };
            output.extend_from_slice(text.to_bytes());
            if zero_fraction && !text.to_bytes().contains(&b'.') {
                output.extend_from_slice(b".0");
            }
            return;
        }
        // SAFETY: The engine allocates the text, whose bytes are then copied.
        unsafe {
            if let Some(text) = self.number.text.as_mut() {
                text.len = 0;
            }
            #[allow(clippy::cast_possible_truncation)]
            smart_str_append_double(
                &raw mut self.number,
                value,
                precision as c_int,
                zero_fraction,
            );
            if let Some(text) = self.number.text.as_ref() {
                // json_encode() writes the exponent in lower case.
                output.extend(text.as_bytes().iter().map(u8::to_ascii_lowercase));
            }
        }
    }

    /// Write a scalar value, or refuse it.
    #[inline]
    pub(super) fn scalar(&mut self, output: &mut Vec<u8>, value: &Zval) -> bool {
        if let Some(text) = value.zend_str() {
            return write_string(output, text.as_bytes());
        }
        if let Some(number) = value.long() {
            write_long(output, number);
        } else if let Some(number) = value.double() {
            if !number.is_finite() {
                return false;
            }
            self.double(output, number, true);
        } else if let Some(value) = value.bool() {
            output.extend_from_slice(if value { b"true" } else { b"false" });
        } else if value.is_null() {
            output.extend_from_slice(b"null");
        } else {
            return false;
        }
        true
    }

    /// Throw the error of a scalar value that was refused.
    #[cold]
    pub(super) fn error(value: &Zval) -> PhpException {
        Failure::of(value).throw()
    }

    /// Write a value. The depth is the number of levels that it can have. An
    /// array becomes an object when asked, with all its arrays if forced.
    ///
    /// PHP encodes the whole array if it contains an object, and then all the
    /// next arrays of the same source, for which `plain` is false.
    pub(super) fn value(
        &mut self,
        output: &mut Vec<u8>,
        value: &Zval,
        depth: i64,
        (force, object): (bool, bool),
        plain: &Cell<bool>,
    ) -> PhpResult {
        if self.scalar(output, value) {
            return Ok(());
        }
        let Some(array) = value.array() else {
            return match Failure::of(value) {
                Failure::Object => self.delegate(output, value, depth, force, false),
                failure => Err(failure.throw()),
            };
        };
        if array.is_empty() || plain.get() {
            let start = output.len();
            self.failure = None;
            self.linked = false;
            self.array(output, value, array, depth, (force, object), None);
            match self.failure {
                None => return Ok(()),
                Some(Failure::Object) => output.truncate(start),
                Some(failure) => {
                    if let Some(deep) = self.deep.take() {
                        self.delegate(output, &deep, 0, force, false)?;
                    }
                    return Err(failure.throw());
                }
            }
        }
        self.delegate(output, value, depth, force, object)?;
        plain.set(false);
        Ok(())
    }

    /// Write an array until an error stops json_encode(). No PHP code runs.
    fn array(
        &mut self,
        output: &mut Vec<u8>,
        value: &Zval,
        array: &ZendHashTable,
        depth: i64,
        (force, object): (bool, bool),
        parent: Option<&Path>,
    ) -> bool {
        let object = force || object || !is_list(array);
        if array.is_empty() {
            output.extend_from_slice(if object { b"{}" } else { b"[]" });
            if depth <= 0 {
                self.failure = Some(Failure::Depth);
            }
            return depth > 0;
        }
        let path = Path { array, parent };
        if self.linked {
            let mut above = parent;
            while let Some(path) = above {
                if std::ptr::eq(path.array, array) {
                    self.failure = Some(Failure::Recursion);
                    return false;
                }
                above = path.parent;
            }
        }
        if depth <= 0 {
            // The error of an entry comes before the one of its array.
            self.failure = Some(if self.linked {
                Failure::Object
            } else {
                self.deep = Some(copy(value));
                Failure::Deep
            });
            return false;
        }
        output.push(if object { b'{' } else { b'[' });
        let complete = visit_raw(array, |key, index, value| {
            if object {
                // SAFETY: The array owns its keys during the visit, and there is
                // a room.
                let short = put(output, |at| unsafe {
                    let end = match key.as_ref() {
                        Some(key) => put_short(at, key.as_bytes()),
                        None => {
                            at.write(b'"');
                            let at = put_long(at.add(1), index.cast_signed());
                            at.write(b'"');
                            Some(at.add(1))
                        }
                    };
                    end.map_or((at, false), |at| {
                        at.write(b':');
                        (at.add(1), true)
                    })
                });
                if !short {
                    // SAFETY: Only a text can be refused above.
                    if !write_string(output, unsafe { &*key }.as_bytes()) {
                        self.failure = Some(Failure::Text);
                        if stops_at_key() {
                            return false;
                        }
                    }
                    output.push(b':');
                }
            }
            // SAFETY: There is a room.
            let short = put(output, |at| unsafe {
                let end = if let Some(number) = value.long() {
                    Some(put_long(at, number))
                } else {
                    value
                        .zend_str()
                        .and_then(|text| put_short(at, text.as_bytes()))
                };
                end.map_or((at, false), |at| {
                    at.write(b',');
                    (at.add(1), true)
                })
            });
            if short {
                return true;
            }
            let item = value.dereference();
            if !self.scalar(output, item) {
                if let Some(array) = item.array() {
                    self.linked |= value.is_reference();
                    if !self.array(output, item, array, depth - 1, (force, false), Some(&path)) {
                        return false;
                    }
                } else {
                    self.failure = Some(Failure::of(item));
                    // PHP goes on after an infinite number.
                    if self.failure != Some(Failure::Number) {
                        return false;
                    }
                }
            }
            output.push(b',');
            true
        });
        if let Some(last) = output.last_mut() {
            *last = if object { b'}' } else { b']' };
        }
        complete
    }
}

#[cfg(test)]
mod tests {
    use super::{write_decimal, write_string};

    #[test]
    fn strings_keep_their_escapes() {
        for (text, expected) in [
            ("", r#""""#),
            ("a/é\u{7f}", "\"a/é\u{7f}\""),
            (
                "\u{2027}\u{2028}\u{2029}\u{202a}",
                "\"\u{2027}\\u2028\\u2029\u{202a}\"",
            ),
            (
                "0123456789abcdef\"\\\u{8}\u{c}\n\r\t\u{1f}\0é",
                "\"0123456789abcdef\\\"\\\\\\b\\f\\n\\r\\t\\u001f\\u0000é\"",
            ),
        ] {
            let mut output = Vec::new();
            assert!(write_string(&mut output, text.as_bytes()));
            assert_eq!(expected.as_bytes(), output);
        }
        for text in [&b"\xff"[..], b"0123456789abcdef\xe2\x80", b"\xed\xa0\x80"] {
            let mut output = Vec::new();
            assert!(!write_string(&mut output, text) && output.is_empty());
        }
    }

    #[test]
    fn short_decimals_are_exact() {
        for (number, expected) in [
            (19.9, "19.9"),
            (-0.05, "-0.05"),
            (100.0, "100.0"),
            (1234.56, "1234.56"),
        ] {
            let mut output = Vec::new();
            assert!(write_decimal(&mut output, number));
            assert_eq!(expected.as_bytes(), output);
        }
        for number in [0.0, -0.0, 0.001, 1.005, 1e15, f64::NAN, f64::INFINITY] {
            assert!(!write_decimal(&mut Vec::new(), number));
        }
    }
}
