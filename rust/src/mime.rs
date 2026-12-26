//! The encoders of the Mime headers, for valid UTF-8. PHP keeps the other
//! charsets and the repair of broken text.
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendStr, Zval};

/// Longer lines than any header, to rule out overflows.
const MAX_LENGTH: i64 = 1_000_000;
/// The characters that PHP encodes at once: a line never splits them.
const GROUP: usize = 4;
const HEX: &[u8; 16] = b"0123456789ABCDEF";
const END: &[u8] = b"=0D=0A";

fn utf8<'a>(text: &'a Zval, charset: &Zval) -> Option<&'a str> {
    let charset = charset.dereference().zend_str()?.as_bytes();
    if !charset.eq_ignore_ascii_case(b"utf-8") && !charset.eq_ignore_ascii_case(b"utf8") {
        return None;
    }
    std::str::from_utf8(text.dereference().zend_str()?.as_bytes()).ok()
}

fn escape(output: &mut Vec<u8>, sign: u8, byte: u8) {
    output.extend([
        sign,
        HEX[usize::from(byte >> 4)],
        HEX[usize::from(byte & 15)],
    ]);
}

/// Take the next characters of the text.
fn group<'a>(text: &mut &'a str) -> Option<&'a [u8]> {
    if text.is_empty() {
        return None;
    }
    let end = text
        .char_indices()
        .nth(GROUP)
        .map_or(text.len(), |(index, _)| index);
    let (group, rest) = text.split_at(end);
    *text = rest;
    Some(group.as_bytes())
}

fn is_safe(byte: u8, header: bool) -> bool {
    if header {
        byte.is_ascii_alphanumeric() || matches!(byte, b' ' | b'!' | b'*' | b'+' | b'-' | b'/')
    } else {
        byte == b'\t' || (b' '..=b'~').contains(&byte) && byte != b'='
    }
}

/// QpEncoder::standardize(), then the replacements of QpMimeHeaderEncoder.
fn standardize(text: &[u8], header: bool) -> Vec<u8> {
    let mut output = Vec::with_capacity(text.len() + 2);
    let mut position = 0;
    while let Some(&byte) = text.get(position) {
        let rest = &text[position..];
        if rest.starts_with(END) {
            if let Some(space @ (b'\t' | b' ')) = output.last().copied() {
                output.pop();
                escape(&mut output, b'=', space);
            }
            output.extend(b"\r\n");
            position += END.len();
        } else {
            output.push(byte);
            position += 1;
        }
    }
    if let Some(space @ (b'\t' | b' ')) = output.last().copied() {
        output.pop();
        escape(&mut output, b'=', space);
    }
    if !header {
        return output;
    }
    let mut words = Vec::with_capacity(output.len());
    let mut position = 0;
    while let Some(&byte) = output.get(position) {
        let rest = &output[position..];
        if rest.starts_with(b"=20") {
            words.push(b'_');
            position += 3;
        } else if rest.starts_with(b"=\r\n") {
            words.extend(b"\r\n");
            position += 3;
        } else {
            words.push(if byte == b' ' { b'_' } else { byte });
            position += 1;
        }
    }
    words
}

fn quoted_printable(mut text: &str, first_offset: i64, max: i64, header: bool) -> Option<Vec<u8>> {
    if !(-MAX_LENGTH..=MAX_LENGTH).contains(&first_offset) {
        return None;
    }
    let max = if (1..=76).contains(&max) { max } else { 76 };
    let mut line_limit = max - first_offset;
    let mut length = 0;
    let mut output = Vec::with_capacity(text.len() * 2);
    let mut line_start = 0;
    while let Some(bytes) = group(&mut text) {
        let start = output.len();
        for &byte in bytes {
            if is_safe(byte, header) {
                output.push(byte);
            } else {
                escape(&mut output, b'=', byte);
            }
        }
        let encoded = &output[start..];
        let size = i64::try_from(encoded.len()).ok()?;
        // An encoded text of 4 characters can have two line ends.
        let ends = |window: &[u8]| window == END;
        let first = encoded.windows(END.len()).position(ends);
        let last = encoded.windows(END.len()).rposition(ends);
        let next = length + first.map_or(Some(size), |first| i64::try_from(first).ok())?;
        if start > line_start && next >= line_limit {
            output.splice(start..start, *b"=\r\n");
            line_start = start + 3;
            line_limit = max;
            length = 0;
        }
        length = match last {
            Some(last) => size - i64::try_from(last + END.len()).ok()?,
            None => length + size,
        };
    }
    Some(standardize(&output, header))
}

fn rfc2231(mut text: &str, first_offset: i64, max: i64) -> Option<Vec<u8>> {
    if !(-MAX_LENGTH..=MAX_LENGTH).contains(&first_offset) || max > MAX_LENGTH {
        return None;
    }
    let max = if max <= 0 { 75 } else { max };
    let mut line_limit = max - first_offset;
    let mut output = Vec::with_capacity(text.len() * 2);
    let mut line_start = 0;
    while let Some(bytes) = group(&mut text) {
        let start = output.len();
        for &byte in bytes {
            if byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_' | b'.' | b'~') {
                output.push(byte);
            } else {
                escape(&mut output, b'%', byte);
            }
        }
        if start > line_start && i64::try_from(output.len() - line_start).ok()? > line_limit {
            output.splice(start..start, *b"\r\n");
            line_start = start + 2;
            line_limit = max;
        }
    }
    Some(output)
}

/// The lines of a header, like AbstractHeader::tokensToString().
struct Lines {
    output: Vec<u8>,
    start: usize,
    limit: i64,
    is_first: bool,
}

impl Lines {
    fn token(&mut self, token: &[u8], suffix: &[u8]) {
        let length = self.output.len() - self.start;
        let size = token.len() + suffix.len();
        let is_long = i64::try_from(length + size).map_or(true, |size| size > self.limit);
        if !self.is_first && is_long && length > 0 {
            self.end_line();
        }
        self.output.extend(token);
        self.output.extend(suffix);
        self.is_first = false;
    }

    fn end_line(&mut self) {
        self.output.extend(b"\r\n");
        self.start = self.output.len();
        self.is_first = false;
    }

    /// AbstractHeader::generateTokenLines(), with a suffix for the last token.
    fn tokens(&mut self, mut text: &[u8], suffix: &[u8]) {
        while let Some(end) = text.windows(2).position(|window| window == b"\r\n") {
            self.token(&text[..end], b"");
            self.end_line();
            text = &text[end + 2..];
        }
        self.token(text, suffix);
    }
}

fn header(name: &Zval, body: &Zval, parameters: &Zval, limit: i64) -> Option<Vec<u8>> {
    let name = name.dereference().zend_str()?.as_bytes();
    let mut body = body.dereference().zend_str()?.as_bytes();
    let parameters = parameters.dereference().array()?;
    let mut lines = Lines {
        output: Vec::with_capacity(name.len() + body.len() + 64 * (1 + parameters.len())),
        start: 0,
        limit,
        is_first: true,
    };
    lines.output.extend(name);
    lines.output.extend(b": ");
    let separator = |is_last: bool| if is_last { &b""[..] } else { &b";"[..] };
    // Each space starts a token. PHP has an empty one before a first space.
    let mut searched = 0;
    while let Some(space) = body[searched..]
        .iter()
        .position(|byte| matches!(byte, b' ' | b'\t'))
    {
        lines.tokens(&body[..searched + space], b"");
        body = &body[searched + space..];
        searched = 1;
    }
    let count = parameters.len();
    lines.tokens(body, separator(count == 0));
    for (index, parameter) in parameters.values().enumerate() {
        let parameter = parameter.dereference().zend_str()?.as_bytes();
        let mut text = Vec::with_capacity(parameter.len() + 1);
        text.push(b' ');
        text.extend(parameter);
        lines.tokens(&text, separator(index + 1 == count));
    }
    Some(lines.output)
}

/// Return a whole header in lines of the wanted length. Each parameter stays
/// on its line. Return null for values that are not strings.
#[php_function]
pub fn symfony_rust_mime_header(name: &Zval, body: &Zval, parameters: &Zval, limit: i64) -> Zval {
    text(header(name, body, parameters, limit))
}

/// Tell whether AbstractHeader::tokenNeedsEncoding() is false for each word.
#[php_function]
pub fn symfony_rust_mime_plain(text: &Zval) -> bool {
    let text = text.dereference().zend_str();
    text.is_some_and(|text| {
        text.as_bytes()
            .iter()
            .all(|byte| matches!(byte, b'\t' | b' '..=b'~'))
    })
}

fn text(bytes: Option<Vec<u8>>) -> Zval {
    let mut value = Zval::new();
    if let Some(bytes) = bytes {
        value.set_zend_string(ZendStr::new(bytes, false));
    }
    value
}

/// Encode a text like QpEncoder, or like QpMimeHeaderEncoder for a header.
/// Return null for the texts that PHP has to encode.
#[php_function]
pub fn symfony_rust_mime_qp(
    string: &Zval,
    charset: &Zval,
    first_offset: i64,
    max: i64,
    header: bool,
) -> Zval {
    text(
        utf8(string, charset)
            .and_then(|string| quoted_printable(string, first_offset, max, header)),
    )
}

/// Encode a text like Rfc2231Encoder, or return null.
#[php_function]
pub fn symfony_rust_mime_parameter(
    string: &Zval,
    charset: &Zval,
    first_offset: i64,
    max: i64,
) -> Zval {
    text(utf8(string, charset).and_then(|string| rfc2231(string, first_offset, max)))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_mime_header))
        .function(wrap_function!(symfony_rust_mime_plain))
        .function(wrap_function!(symfony_rust_mime_qp))
        .function(wrap_function!(symfony_rust_mime_parameter))
}

#[cfg(test)]
mod tests {
    use super::{quoted_printable, rfc2231};

    #[test]
    fn spaces_before_a_line_end_are_encoded() {
        let encode = |text, header| {
            String::from_utf8(quoted_printable(text, 0, 0, header).unwrap()).unwrap()
        };
        assert_eq!("a=20\r\n=09\r\nb=20", encode("a \r\n\t\r\nb ", false));
        assert_eq!("_=C3=A9_=3D_", encode(" é = ", true));
        assert_eq!("", encode("", true));
    }

    #[test]
    fn lines_break_between_groups() {
        assert_eq!(
            b"abcd=\r\nefgh=\r\nijkl".to_vec(),
            quoted_printable("abcdefghijkl", 2, 6, false).unwrap()
        );
        assert_eq!(
            b"abcd\r\nefgh\r\n%C3%A9".to_vec(),
            rfc2231("abcdefghé", 4, 6).unwrap()
        );
        assert!(rfc2231("a", i64::MIN, 6).is_none());
    }
}
