//! Common YAML documents, read in one pass. Returns null to PHP for all other
//! documents and for each error, so the original parser keeps its messages.

use std::borrow::Cow;

use ext_php_rs::boxed::ZBox;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendLong, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;

/// The depth that recursion allows here, whatever limit PHP receives.
const MAX_DEPTH: usize = 256;

enum Key<'a> {
    Name(&'a str),
    Index(ZendLong),
}

/// A line with content, without its indentation and its final spaces.
#[derive(Clone, Copy)]
struct Line<'a> {
    indent: usize,
    text: &'a str,
    /// An empty line or a comment comes before this line.
    apart: bool,
}

struct Document<'a> {
    /// The lines after the next one. None after the last line.
    rest: Option<&'a str>,
    /// The same before the next line was found, for a block of text.
    after: Option<&'a str>,
    next: Option<Line<'a>>,
    limit: usize,
    /// The caller accepts custom tags.
    tags: bool,
}

/// A plain or quoted scalar and the text that follows it.
type Read<'a> = (Zval, &'a str);

fn string(bytes: &[u8]) -> Zval {
    let mut value = Zval::new();
    value.set_zend_string(ZendStr::new(bytes, false));
    value
}

fn array(values: ZBox<ZendHashTable>) -> Zval {
    let mut value = Zval::new();
    value.set_hashtable(values);
    value
}

/// Returns the integer that PHP writes the same way.
fn integer(text: &str) -> Option<ZendLong> {
    let digits = text.strip_prefix('-').unwrap_or(text).as_bytes();
    let plain = (1..=18).contains(&digits.len())
        && digits.iter().all(u8::is_ascii_digit)
        && (digits[0] != b'0' || text == "0");
    plain.then(|| text.parse().ok())?
}

/// PHP stores a decimal string as an integer key.
fn key(text: &str) -> Option<Key<'_>> {
    if let Some(index) = integer(text) {
        return Some(Key::Index(index));
    }
    // Leave long numbers to Zend.
    let digits = text.strip_prefix('-').unwrap_or(text).as_bytes();
    (digits.len() < 19 || !digits.iter().all(u8::is_ascii_digit)).then_some(Key::Name(text))
}

/// Adds a new key. A duplicate is an error in PHP.
fn insert(values: &mut ZendHashTable, key: &Key<'_>, value: Zval) -> Option<()> {
    let key = || match key {
        Key::Name(name) => ArrayKey::Str(name),
        Key::Index(index) => ArrayKey::Long(*index),
    };
    if values.has_key(&key()) {
        return None;
    }
    values.insert(key(), value).ok()
}

/// Evaluates a plain scalar that is not empty.
fn evaluate(text: &str) -> Option<Zval> {
    let mut value = Zval::new();
    let same = |word: &str| text.eq_ignore_ascii_case(word);
    match text.as_bytes()[0] {
        b'n' | b'N' if same("null") => value.set_null(),
        b'~' if text.len() == 1 => value.set_null(),
        b't' | b'T' if same("true") => value.set_bool(true),
        b'f' | b'F' if same("false") => value.set_bool(false),
        b'+' | b'-' | b'.' | b'0'..=b'9' => return number(text),
        _ => return Some(string(text.as_bytes())),
    }
    Some(value)
}

fn number(text: &str) -> Option<Zval> {
    let mut value = Zval::new();
    match numeric(text)? {
        Number::Integer(number) => value.set_long(number),
        Number::Float(number) => value.set_double(number),
        Number::Text(text) => return Some(string(text.as_bytes())),
    }
    Some(value)
}

#[derive(Debug, PartialEq)]
enum Number<'a> {
    Integer(ZendLong),
    Float(f64),
    Text(Cow<'a, str>),
}

/// Reads a scalar that starts with a digit, a sign or a dot, in the order of
/// Inline::evaluateScalar(). Dates and large integers are left to PHP.
fn numeric(text: &str) -> Option<Number<'_>> {
    if let Some(number) = integer(text) {
        return Some(Number::Integer(number));
    }
    let unsigned = text.strip_prefix(['+', '-']).unwrap_or(text);
    if let Some(digits) = unsigned.strip_prefix("0o")
        && let Some(number) = radix(digits, 8, 20)
    {
        return Some(Number::Integer(if text.starts_with('-') {
            -number
        } else {
            number
        }));
    }
    let first = unsigned.bytes().next().is_some_and(|b| b.is_ascii_digit());
    if first && unsigned.bytes().all(|b| b.is_ascii_digit() || b == b'_') {
        let digits = text.strip_prefix('+').unwrap_or(text).replace('_', "");
        // PHP keeps a string that the integer does not give back.
        return (digits.len() <= 18).then(|| match integer(&digits) {
            Some(number) => Number::Integer(number),
            None => Number::Text(digits.into()),
        });
    }
    if let Some(digits) = text.strip_prefix("0x")
        && let Some(number) = radix(digits, 16, 15)
    {
        return Some(Number::Integer(number));
    }
    let float = |b: u8| b.is_ascii_digit() || matches!(b, b'.' | b'e' | b'E' | b'+' | b'-');
    if text.bytes().all(float)
        && let Ok(number) = text.parse()
    {
        return Some(Number::Float(number));
    }
    if text.eq_ignore_ascii_case(".inf") {
        return Some(Number::Float(f64::INFINITY));
    }
    if text.eq_ignore_ascii_case("-.inf") {
        return Some(Number::Float(f64::NEG_INFINITY));
    }
    if text.eq_ignore_ascii_case(".nan") {
        return Some(Number::Float(f64::NAN));
    }
    let bytes = text.as_bytes();
    let date = bytes.get(4) == Some(&b'-') && bytes[..4].iter().all(u8::is_ascii_digit);
    // Without a separator, no other form of a number is left.
    let other = text.starts_with("0x") || unsigned.starts_with("0o") || first && text.contains('_');
    (!date && !other).then(|| Number::Text(text.into()))
}

/// Digits with separators. PHP converts a longer number to a float.
fn radix(digits: &str, base: u32, limit: usize) -> Option<ZendLong> {
    let mut number = 0;
    let mut count = 0;
    for byte in digits.bytes().filter(|byte| *byte != b'_') {
        number = number * ZendLong::from(base) + ZendLong::from(char::from(byte).to_digit(base)?);
        count += 1;
        if count > limit {
            return None;
        }
    }
    (count > 0).then_some(number)
}

/// Reports the characters that give a plain scalar another meaning.
fn reserved(byte: u8) -> bool {
    matches!(
        byte,
        b'!' | b'&'
            | b'*'
            | b'|'
            | b'>'
            | b'%'
            | b'@'
            | b'`'
            | b'?'
            | b':'
            | b','
            | b'['
            | b']'
            | b'{'
            | b'}'
            | b'#'
            | b'"'
            | b'\''
    )
}

/// Tells whether the line belongs to a block sequence.
fn item(text: &str) -> bool {
    text == "-" || text.starts_with("- ")
}

fn starts_plain(text: &str) -> bool {
    text.bytes().next().is_some_and(|first| !reserved(first)) && !item(text)
}

fn quoted(text: &str) -> Option<(Cow<'_, str>, &str)> {
    let quote = text.as_bytes()[0];
    let inner = &text[1..];
    if quote == b'\'' {
        let end = inner.find('\'')?;
        let mut rest = &inner[end + 1..];
        if !rest.starts_with('\'') {
            return Some((inner[..end].into(), rest));
        }
        // Two quotes are one quote of the text.
        let mut output = inner[..end].to_owned();
        while let Some(more) = rest.strip_prefix('\'') {
            let end = more.find('\'')?;
            output.push('\'');
            output.push_str(&more[..end]);
            rest = &more[end + 1..];
        }
        return Some((output.into(), rest));
    }
    let end = inner.find(['"', '\\'])?;
    if inner.as_bytes()[end] == b'"' {
        return Some((inner[..end].into(), &inner[end + 1..]));
    }
    let mut output = String::with_capacity(inner.len().min(256));
    let mut rest = inner;
    loop {
        let at = rest.find(['"', '\\'])?;
        output.push_str(&rest[..at]);
        if rest.as_bytes()[at] == b'"' {
            return Some((output.into(), &rest[at + 1..]));
        }
        let (character, size) = escaped(&rest[at + 1..])?;
        output.push(character);
        rest = &rest[at + 1 + size..];
    }
}

/// The character that follows a backslash, and the length of its sequence. PHP
/// reports the unknown ones, and writes the halves of a surrogate pair.
fn escaped(text: &str) -> Option<(char, usize)> {
    let digits = match *text.as_bytes().first()? {
        b'0' => return Some(('\0', 1)),
        b'a' => return Some(('\x07', 1)),
        b'b' => return Some(('\x08', 1)),
        b't' => return Some(('\t', 1)),
        b'n' => return Some(('\n', 1)),
        b'v' => return Some(('\x0B', 1)),
        b'f' => return Some(('\x0C', 1)),
        b'r' => return Some(('\r', 1)),
        b'e' => return Some(('\x1B', 1)),
        byte @ (b' ' | b'"' | b'/' | b'\\') => return Some((char::from(byte), 1)),
        b'N' => return Some(('\u{85}', 1)),
        b'_' => return Some(('\u{A0}', 1)),
        b'L' => return Some(('\u{2028}', 1)),
        b'P' => return Some(('\u{2029}', 1)),
        b'x' => 2,
        b'u' => 4,
        b'U' => 8,
        _ => return None,
    };
    let code = text.get(1..=digits)?;
    if !code.bytes().all(|byte| byte.is_ascii_hexdigit()) {
        return None;
    }
    let character = char::from_u32(u32::from_str_radix(code, 16).ok()?)?;
    Some((character, 1 + digits))
}

/// Accepts nothing or a comment after a value.
fn ends(rest: &str) -> Option<()> {
    let text = rest.trim_start_matches(' ');
    (text.is_empty() || (text.len() < rest.len() && text.starts_with('#'))).then_some(())
}

/// Reads a key and its colon. The remaining text starts after the colon. PHP
/// ends a plain key at its first colon in a flow mapping, and rejects "a:b: 1".
fn name(text: &str, flow: bool) -> Option<(Cow<'_, str>, bool, &str)> {
    if matches!(text.as_bytes().first()?, b'"' | b'\'') {
        let (name, rest) = quoted(text)?;
        return Some((name, true, rest.strip_prefix(':')?));
    }
    if !starts_plain(text) {
        return None;
    }
    let bytes = text.as_bytes();
    let last = |at: usize| bytes.get(at + 1).is_none_or(|b| *b == b' ');
    if !flow {
        // A plain key can contain spaces, such as "Interface $name".
        let end = memchr::memchr_iter(b':', bytes).find(|at| last(*at))?;
        let plain = text[..end].trim_end_matches(' ');
        return (plain != "<<" && !plain.contains(" #"))
            .then(|| (plain.into(), false, &text[end + 1..]));
    }
    let end = (0..bytes.len()).find(|at| matches!(bytes[*at], b' ' | b':'))?;
    if !last(end) {
        return None;
    }
    let plain = &text[..end];
    let odd = |b| {
        matches!(
            b,
            b'"' | b'\'' | b'[' | b']' | b'{' | b'}' | b',' | b'#' | b'&' | b'*' | b'!'
        )
    };
    // A plain "<<" merges another mapping.
    (bytes[end] == b':' && plain != "<<" && !plain.bytes().any(odd))
        .then(|| (plain.into(), false, &text[end + 1..]))
}

/// A plain key must keep its text, or be an integer.
fn plain_key(text: &str) -> Option<Key<'_>> {
    let value = evaluate(text)?;
    if text.as_bytes()[0].is_ascii_alphabetic() {
        return value.is_string().then_some(Key::Name(text));
    }
    // PHP writes some numbers in another way, such as 0x10 or 1_000.
    let same = value.is_long() && integer(text).is_some()
        || value
            .zend_str()
            .is_some_and(|value| value.as_bytes() == text.as_bytes());
    same.then(|| key(text))?
}

/// Splits a custom tag from its value. PHP handles the built-in tags.
fn tag(text: &str) -> Option<(&str, &str)> {
    let end = text.find(' ').unwrap_or(text.len());
    let name = text[..end].strip_prefix('!')?;
    let valid = |b: u8| b.is_ascii_alphanumeric() || matches!(b, b'_' | b'.' | b'/' | b':' | b'-');
    (!name.is_empty() && name.bytes().all(valid) && name != "str" && !name.starts_with("php/"))
        .then(|| (name, text[end..].trim_start_matches(' ')))
}

fn tagged(name: &str, value: Zval) -> Option<Zval> {
    let class = ClassEntry::try_find("Symfony\\Component\\Yaml\\Tag\\TaggedValue")?;
    let object = ZendObject::new(class);
    object
        .try_call_method("__construct", vec![&name, &value])
        .ok()?;
    object.into_zval(false).ok()
}

/// A character that has no meaning for YAML in a flow collection.
fn unmarked(byte: u8) -> bool {
    byte.is_ascii_alphanumeric()
        || matches!(
            byte,
            b' ' | b'_'
                | b'-'
                | b'.'
                | b'/'
                | b'+'
                | b'@'
                | b'%'
                | b'('
                | b')'
                | b'$'
                | b'\\'
                | b'?'
                | b'='
        )
}

fn flow(text: &str, depth: usize, tags: bool) -> Option<Read<'_>> {
    if depth == 0 {
        return None;
    }
    let mapping = text.as_bytes()[0] == b'{';
    let close = if mapping { '}' } else { ']' };
    let mut values = ZendHashTable::new();
    let mut rest = text[1..].trim_start_matches(' ');
    loop {
        if let Some(rest) = rest.strip_prefix(close) {
            return Some((array(values), rest));
        }
        let mut entry = None;
        if mapping {
            let (text, quoted, after) = name(rest, true)?;
            entry = Some((text, quoted));
            rest = after.trim_start_matches(' ');
        }
        let label = if rest.starts_with('!') {
            let (label, after) = tag(rest).filter(|_| tags)?;
            rest = after;
            Some(label)
        } else {
            None
        };
        let (value, after) = match rest.as_bytes().first()? {
            b'[' | b'{' => flow(rest, depth - 1, tags)?,
            b'"' | b'\'' => {
                let (text, after) = quoted(rest)?;
                // PHP looks for the end of a tagged value without reading its
                // quotes first, so it refuses some marks inside them.
                let inside = &rest[1..rest.len() - after.len() - 1];
                if label.is_some() && !inside.bytes().all(unmarked) {
                    return None;
                }
                (string(text.as_bytes()), after)
            }
            _ => {
                let end = rest.find([',', close])?;
                let text = rest[..end].trim_end_matches(' ');
                if !starts_plain(text)
                    || text.ends_with(':')
                    || text.contains(": ")
                    || text.contains(['"', '\'', '[', ']', '{', '}'])
                    // PHP rejects ":#", where it does not see a comment.
                    || text.contains('#') && (text.contains(" #") || text.contains(":#"))
                    || text.contains(' ')
                        && [" !", " &", " *"].iter().any(|mark| text.contains(mark))
                {
                    return None;
                }
                // PHP keeps the text of a plain scalar after a tag here.
                let value = if label.is_some() {
                    string(text.as_bytes())
                } else {
                    evaluate(text)?
                };
                (value, &rest[end..])
            }
        };
        let value = match label {
            Some(label) => tagged(label, value)?,
            None => value,
        };
        match &entry {
            Some((text, quoted)) => {
                let key = if *quoted {
                    key(text)?
                } else {
                    plain_key(text)?
                };
                insert(&mut values, &key, value)?;
            }
            None => values.push(value).ok()?,
        }
        rest = after.trim_start_matches(' ');
        if let Some(after) = rest.strip_prefix(',') {
            rest = after.trim_start_matches(' ');
        } else if !rest.starts_with(close) {
            return None;
        }
    }
}

fn take_line<'a>(rest: &mut Option<&'a str>) -> Option<&'a str> {
    let text = (*rest)?;
    let (line, others) = match memchr::memchr(b'\n', text.as_bytes()) {
        Some(end) => (&text[..end], Some(&text[end + 1..])),
        None => (text, None),
    };
    *rest = others;
    Some(line)
}

/// Joins the lines of a block of text, as `Parser::parseBlockScalar()` does.
fn join(lines: &[&str], folded: bool) -> String {
    let size = lines.iter().map(|line| line.len() + 1).sum();
    let mut text = String::with_capacity(size);
    // Whether the last line with text starts with a space.
    let mut indented = None;
    let mut blank = true;
    for (index, line) in lines.iter().enumerate() {
        if !folded {
            if index > 0 {
                text.push('\n');
            }
        } else if line.is_empty() {
            text.push('\n');
            blank = true;
            continue;
        } else if line.starts_with(' ') {
            if indented.is_some() {
                text.push('\n');
            }
            indented = Some(true);
        } else {
            if indented == Some(true) {
                text.push('\n');
            } else if !blank {
                text.push(' ');
            }
            indented = Some(false);
        }
        blank = false;
        text.push_str(line);
    }
    text
}

impl<'a> Document<'a> {
    fn new(text: &'a str, limit: usize, tags: bool) -> Option<Self> {
        let mut document = Self {
            rest: Some(text),
            after: None,
            next: None,
            limit,
            tags,
        };
        document.advance()?;
        Some(document)
    }

    fn advance(&mut self) -> Option<()> {
        let mut apart = false;
        self.next = None;
        self.after = self.rest;
        while let Some(line) = take_line(&mut self.rest) {
            let text = line.trim_start_matches(' ');
            if text.is_empty() || text.starts_with('#') {
                apart = true;
                continue;
            }
            let indent = line.len() - text.len();
            // Document markers
            if indent == 0 && (text.starts_with("---") || text.starts_with("...")) {
                return None;
            }
            self.next = Some(Line {
                indent,
                text: text.trim_end_matches(' '),
                apart,
            });
            break;
        }
        Some(())
    }

    /// A scalar continues on the next line when that line is more indented.
    fn single(&self, indent: usize) -> Option<()> {
        self.next
            .is_none_or(|next| next.indent <= indent)
            .then_some(())
    }

    fn block(&mut self, depth: usize) -> Option<Zval> {
        let line = self.next?;
        if item(line.text) {
            self.sequence(line.indent, depth)
        } else if line.text.starts_with(['[', '{']) {
            // A flow collection must be alone in its block.
            self.advance()?;
            if line.indent > 0 {
                self.single(line.indent - 1)?;
            } else if self.next.is_some() {
                return None;
            }
            self.value(line.text, line.indent, depth, false)
        } else {
            self.advance()?;
            self.mapping(line.indent, line.text, depth)
        }
    }

    fn sequence(&mut self, indent: usize, depth: usize) -> Option<Zval> {
        if depth >= self.limit {
            return None;
        }
        let mut values = ZendHashTable::new();
        while let Some(line) = self.next
            && line.indent == indent
            && let Some(item) = line.text.strip_prefix("- ")
        {
            let text = item.trim_start_matches(' ');
            // PHP reads this item as a nested block, even for a number.
            if text.starts_with('-') {
                return None;
            }
            self.advance()?;
            let value = if name(text, false).is_some() {
                let inner = indent + line.text.len() - text.len();
                self.mapping(inner, text, depth + 1)?
            } else {
                // PHP looks for a key in the whole item, even in the comment of the
                // header of a block of text.
                if (starts_plain(text) || text.starts_with(['|', '>']))
                    && (text.contains(": ") || text.ends_with(':'))
                {
                    return None;
                }
                self.value(text, indent, depth, false)?
            };
            values.push(value).ok()?;
        }
        self.single(indent)?;
        Some(array(values))
    }

    /// Reads the entries that follow `text`, the first one.
    fn mapping(&mut self, indent: usize, text: &'a str, depth: usize) -> Option<Zval> {
        if depth >= self.limit {
            return None;
        }
        let mut values = ZendHashTable::new();
        let mut text = text;
        loop {
            let (label, quoted, rest) = name(text, false)?;
            let value = rest.trim_start_matches(' ');
            if !value.is_empty() && value.len() == rest.len() {
                return None;
            }
            let value = if value.is_empty() || value.starts_with('#') {
                self.nested(indent, depth)?
            } else {
                self.value(value, indent, depth, true)?
            };
            let key = if quoted {
                key(&label)?
            } else {
                plain_key(&label)?
            };
            insert(&mut values, &key, value)?;

            match self.next {
                Some(next) if next.indent == indent && !item(next.text) => {
                    text = next.text;
                    self.advance()?;
                }
                Some(next) if next.indent >= indent => return None,
                _ => return Some(array(values)),
            }
        }
    }

    fn nested(&mut self, indent: usize, depth: usize) -> Option<Zval> {
        match self.next {
            Some(next) if next.indent > indent => self.block(depth + 1),
            // A sequence can have the indentation of its key.
            Some(next) if next.indent == indent && item(next.text) => {
                (!next.apart).then(|| self.block(depth + 1))?
            }
            _ => {
                let mut value = Zval::new();
                value.set_null();
                Some(value)
            }
        }
    }

    fn value(&mut self, text: &str, indent: usize, depth: usize, entry: bool) -> Option<Zval> {
        if text.starts_with(['|', '>']) {
            return self.text(text, indent);
        }
        if !text.starts_with('!') {
            return self.scalar(text, indent, depth);
        }
        let (label, rest) = tag(text).filter(|_| self.tags)?;
        let value = if !rest.is_empty() && !rest.starts_with('#') {
            // PHP reads this item of a sequence as a nested block.
            self.scalar(rest, indent, depth + usize::from(!entry))?
        } else if self.next.is_some_and(|next| {
            next.indent > indent || (entry && next.indent == indent && item(next.text))
        }) {
            self.nested(indent, depth)?
        } else {
            string(b"")
        };
        tagged(label, value)
    }

    /// Reads the block of text that follows its header. PHP reads the headers
    /// that give an indentation.
    fn text(&mut self, header: &str, indent: usize) -> Option<Zval> {
        let (keep, strip) = (header[1..].starts_with('+'), header[1..].starts_with('-'));
        ends(&header[1 + usize::from(keep || strip)..])?;
        let mut rest = self.after;
        let mut lines = Vec::new();
        let mut margin = None;
        loop {
            self.rest = rest;
            let Some(line) = take_line(&mut rest) else {
                break;
            };
            let spaces = line.len() - line.trim_start_matches(' ').len();
            if spaces == line.len() {
                lines.push(margin.and_then(|margin| line.get(margin..)).unwrap_or(""));
                continue;
            }
            // A nested parser receives this comment with another indentation.
            if spaces < indent && line[spaces..].starts_with('#') {
                return None;
            }
            if spaces <= indent || margin.is_some_and(|margin| spaces < margin) {
                break;
            }
            lines.push(&line[*margin.get_or_insert(spaces)..]);
        }
        // The last line of the document has no line break.
        if self.rest.is_some() {
            lines.push("");
        }
        self.advance()?;
        self.single(indent)?;
        if margin.is_none() {
            let breaks = if keep {
                lines.len().saturating_sub(1)
            } else {
                0
            };
            return Some(string("\n".repeat(breaks).as_bytes()));
        }
        let text = join(&lines, header.starts_with('>'));
        let end = text.trim_end_matches('\n').len();
        Some(string(match (keep, strip) {
            (true, _) => text.as_bytes(),
            (_, true) => &text.as_bytes()[..end],
            _ => &text.as_bytes()[..text.len().min(end + 1)],
        }))
    }

    fn scalar(&self, text: &str, indent: usize, depth: usize) -> Option<Zval> {
        self.single(indent)?;
        let (value, rest) = match text.as_bytes().first()? {
            b'[' | b'{' => flow(text, self.limit.checked_sub(depth + 1)?, self.tags)?,
            b'"' | b'\'' => {
                let (text, rest) = quoted(text)?;
                (string(text.as_bytes()), rest)
            }
            _ => {
                let plain = text.find(" #").map_or(text, |end| &text[..end]);
                let plain = plain.trim_end_matches(' ');
                if !starts_plain(plain) || plain.ends_with(':') || plain.contains(": ") {
                    return None;
                }
                (evaluate(plain)?, "")
            }
        };
        ends(rest)?;
        Some(value)
    }
}

/// Finds a value that only the original parser reads: an anchor, an alias or a
/// tag of PHP. The rest of the document would be read for
/// nothing. A quote or a comment before it leaves the decision to the reader.
fn elsewhere(text: &str) -> bool {
    let bytes = text.as_bytes();
    refused(bytes, memchr::memchr3_iter(b'&', b'*', b'!', bytes))
}

fn refused(bytes: &[u8], mut marks: impl Iterator<Item = usize>) -> bool {
    // A quote or a comment also comes before every later mark of its line, so
    // each line is read once, whatever its number of marks.
    let mut next = 2;
    marks.any(|at| {
        if at < next || bytes[at - 1] != b' ' || !matches!(bytes[at - 2], b':' | b'-') {
            return false;
        }
        let rest = &bytes[at + 1..];
        if bytes[at] == b'!' && !rest.starts_with(b"!") && !rest.starts_with(b"php/") {
            return false;
        }
        let start = memchr::memrchr(b'\n', &bytes[..at]).map_or(0, |end| end + 1);
        if memchr::memchr3(b'"', b'\'', b'#', &bytes[start..at]).is_none() {
            return true;
        }
        next = memchr::memchr(b'\n', rest).map_or(bytes.len(), |end| at + 1 + end);
        false
    })
}

#[php_function]
pub fn symfony_rust_yaml_document(yaml: &Zval, limit: ZendLong, tags: bool) -> Option<Zval> {
    let text = yaml.zend_str()?.as_bytes();
    // PHP treats tabs, line endings and control characters in several ways.
    // Read whole blocks, which the compiler turns into vector instructions.
    // The scan for other marks only pays off in a long document.
    let long = text.len() >= 128;
    if !long && text.iter().any(|byte| *byte < b' ' && *byte != b'\n') {
        return None;
    }
    let mut marked = false;
    for block in text.chunks(256).filter(|_| long) {
        let mut control = false;
        for byte in block {
            control |= (*byte < b' ') & (*byte != b'\n');
            marked |= (*byte == b'&') | (*byte == b'*') | (*byte == b'!');
        }
        if control {
            return None;
        }
    }
    let text = simdutf8::basic::from_utf8(text).ok()?;
    if text.starts_with('\u{feff}') {
        return None;
    }
    let limit = usize::try_from(limit).ok()?.min(MAX_DEPTH);
    let mut document = Document::new(text.strip_prefix("---\n").unwrap_or(text), limit, tags)?;
    if document.next?.indent != 0 || (marked && elsewhere(text)) {
        return None;
    }
    let value = document.block(0)?;
    document.next.is_none().then_some(value)
}

pub(crate) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_yaml_document))
}

#[cfg(test)]
mod tests {
    use super::{Number, elsewhere, numeric};

    #[test]
    fn values_of_the_original_parser_are_found() {
        for text in [
            "a: &x 1",
            "a:\n  - *x",
            "a: !php/const B",
            "a: !!str 1",
            "'b': 1\na: &x 1",
            "'b': &x\na: &x 1",
            "b: 'x: & - *'\n- *x",
        ] {
            assert!(elsewhere(text), "{text}");
        }
    }

    #[test]
    fn numbers_follow_the_order_of_the_original_parser() {
        let text = |text: &str| Some(Number::Text(text.to_owned().into()));
        for (source, expected) in [
            ("12", Some(Number::Integer(12))),
            ("+12", Some(Number::Integer(12))),
            ("-1_000", Some(Number::Integer(-1000))),
            ("0644", text("0644")),
            ("-0", text("-0")),
            ("0_7", text("07")),
            ("0o644", Some(Number::Integer(420))),
            ("-0o1_0", Some(Number::Integer(-8))),
            ("0x1F", Some(Number::Integer(31))),
            ("-0x1F", text("-0x1F")),
            ("1.5", Some(Number::Float(1.5))),
            ("1.", Some(Number::Float(1.0))),
            ("+.5", Some(Number::Float(0.5))),
            ("1e3", Some(Number::Float(1000.0))),
            ("1e999", Some(Number::Float(f64::INFINITY))),
            ("-.INF", Some(Number::Float(f64::NEG_INFINITY))),
            ("+.inf", text("+.inf")),
            ("1.2.3", text("1.2.3")),
            ("127.0.0.1", text("127.0.0.1")),
            ("12:30", text("12:30")),
            ("5e", text("5e")),
            (".", text(".")),
            ("+inf", text("+inf")),
            ("2020-01-01", None),
            ("2020-1", None),
            ("1_0.5", None),
            ("0x", None),
            ("0o8", None),
            ("1234567890123456789", None),
        ] {
            assert_eq!(numeric(source), expected, "{source}");
        }
        assert!(matches!(numeric(".NaN"), Some(Number::Float(value)) if value.is_nan()));
    }

    #[test]
    fn quotes_comments_and_text_are_left_to_the_reader() {
        for text in [
            "a: b",
            "a: |\n  b",
            "- >-\n  b",
            "a: b & c * d | e > f",
            "a: \"b: &c\"",
            "a: 'b: |'",
            "# a: *b",
            "a: b # c: |",
            "a: !tag b",
            "&",
            " *",
        ] {
            assert!(!elsewhere(text), "{text}");
        }
    }
}
