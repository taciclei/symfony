//! Common YAML documents, read in one pass. Returns null to PHP for all other
//! documents and for each error, so the original parser keeps its messages.

use ext_php_rs::boxed::ZBox;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendLong, ZendStr, Zval};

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
    lines: std::str::Split<'a, char>,
    next: Option<Line<'a>>,
    limit: usize,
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
    if let Some(number) = integer(text) {
        value.set_long(number);
        return Some(value);
    }
    let unsigned = text.strip_prefix('-').unwrap_or(text);
    if let Some((whole, fraction)) = unsigned.split_once('.')
        && !whole.is_empty()
        && !fraction.is_empty()
        && text.len() < 18
        && unsigned.bytes().all(|b| b.is_ascii_digit() || b == b'.')
        && !fraction.contains('.')
    {
        value.set_double(text.parse::<f64>().ok()?);
        return Some(value);
    }
    // Dates, exponents, other bases, separators and special floats.
    let special = |b: u8| {
        b.is_ascii_hexdigit()
            || matches!(b, b'+' | b'-' | b'.' | b'_' | b':' | b' ' | b'x' | b'X')
            || matches!(
                b,
                b'o' | b'O' | b't' | b'T' | b'z' | b'Z' | b'i' | b'I' | b'n' | b'N'
            )
    };
    (!text.bytes().all(special)).then(|| string(text.as_bytes()))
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

fn quoted(text: &str) -> Option<(std::borrow::Cow<'_, str>, &str)> {
    let quote = text.as_bytes()[0];
    let inner = &text[1..];
    if quote == b'\'' {
        let end = inner.find('\'')?;
        let rest = &inner[end + 1..];
        // Leave doubled quotes to PHP.
        return (!rest.starts_with('\'')).then_some((inner[..end].into(), rest));
    }
    let end = inner.find(['"', '\\'])?;
    if inner.as_bytes()[end] == b'"' {
        return Some((inner[..end].into(), &inner[end + 1..]));
    }
    let mut output = String::with_capacity(inner.len());
    let mut rest = inner;
    loop {
        let at = rest.find(['"', '\\'])?;
        output.push_str(&rest[..at]);
        if rest.as_bytes()[at] == b'"' {
            return Some((output.into(), &rest[at + 1..]));
        }
        output.push(match rest.as_bytes().get(at + 1)? {
            b'\\' => '\\',
            b'"' => '"',
            b'n' => '\n',
            _ => return None,
        });
        rest = &rest[at + 2..];
    }
}

/// Accepts nothing or a comment after a value.
fn ends(rest: &str) -> Option<()> {
    let text = rest.trim_start_matches(' ');
    (text.is_empty() || (text.len() < rest.len() && text.starts_with('#'))).then_some(())
}

/// Reads a key and its colon. The remaining text starts after the colon.
fn name(text: &str) -> Option<(std::borrow::Cow<'_, str>, bool, &str)> {
    if matches!(text.as_bytes().first()?, b'"' | b'\'') {
        let (name, rest) = quoted(text)?;
        return Some((name, true, rest.strip_prefix(':')?));
    }
    if !starts_plain(text) {
        return None;
    }
    let bytes = text.as_bytes();
    let end = (0..bytes.len()).find(|at| {
        bytes[*at] == b' ' || (bytes[*at] == b':' && bytes.get(at + 1).is_none_or(|b| *b == b' '))
    })?;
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
    if value.is_string() || value.is_long() {
        key(text)
    } else {
        None
    }
}

fn flow(text: &str, depth: usize) -> Option<Read<'_>> {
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
            let (text, quoted, after) = name(rest)?;
            entry = Some((text, quoted));
            rest = after.trim_start_matches(' ');
        }
        let (value, after) = match rest.as_bytes().first()? {
            b'[' | b'{' => flow(rest, depth - 1)?,
            b'"' | b'\'' => {
                let (text, rest) = quoted(rest)?;
                (string(text.as_bytes()), rest)
            }
            _ => {
                let end = rest.find([',', close])?;
                let text = rest[..end].trim_end_matches(' ');
                if !starts_plain(text)
                    || text.ends_with(':')
                    || text.contains(": ")
                    || text
                        .bytes()
                        .any(|b| reserved(b) && !matches!(b, b':' | b'%' | b'@' | b'?'))
                {
                    return None;
                }
                (evaluate(text)?, &rest[end..])
            }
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

impl<'a> Document<'a> {
    fn new(text: &'a str, limit: usize) -> Option<Self> {
        let mut document = Self {
            lines: text.split('\n'),
            next: None,
            limit,
        };
        document.advance()?;
        Some(document)
    }

    fn advance(&mut self) -> Option<()> {
        let mut apart = false;
        self.next = None;
        for line in self.lines.by_ref() {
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
            let value = if name(text).is_some() {
                let inner = indent + line.text.len() - text.len();
                self.mapping(inner, text, depth + 1)?
            } else {
                // PHP looks for a key in the whole item.
                if starts_plain(text) && (text.contains(": ") || text.ends_with(':')) {
                    return None;
                }
                self.value(text, indent, depth)?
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
            let (label, quoted, rest) = name(text)?;
            let value = rest.trim_start_matches(' ');
            if !value.is_empty() && value.len() == rest.len() {
                return None;
            }
            let value = if value.is_empty() || value.starts_with('#') {
                self.nested(indent, depth)?
            } else {
                self.value(value, indent, depth)?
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

    fn value(&self, text: &str, indent: usize, depth: usize) -> Option<Zval> {
        self.single(indent)?;
        let (value, rest) = match text.as_bytes().first()? {
            b'[' | b'{' => flow(text, self.limit.checked_sub(depth + 1)?)?,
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

#[php_function]
pub fn symfony_rust_yaml_document(yaml: &Zval, limit: ZendLong) -> Option<Zval> {
    let text = yaml.zend_str()?.as_bytes();
    // PHP treats tabs, line endings and control characters in several ways.
    if text.iter().any(|byte| *byte < b' ' && *byte != b'\n') {
        return None;
    }
    let text = simdutf8::basic::from_utf8(text).ok()?;
    if text.starts_with('\u{feff}') {
        return None;
    }
    let limit = usize::try_from(limit).ok()?.min(MAX_DEPTH);
    let mut document = Document::new(text, limit)?;
    if document.next?.indent != 0 {
        return None;
    }
    let value = document.block(0)?;
    document.next.is_none().then_some(value)
}

pub(crate) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_yaml_document))
}
