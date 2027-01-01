//! Read a JSON text as `json_decode()` does, without a copy of its values.
//!
//! A tree of values takes up to a hundred times the memory of a text such as
//! "[0,0,0]". This keeps the text and the place of each value, in 8 bytes.

use std::borrow::Cow;

use crate::input::Input;

/// PHP refuses more nested arrays and objects.
const DEPTH: usize = 511;
/// The container of a value that is not in another one.
const ROOT: u32 = u32::MAX;

/// A JSON text without errors.
pub(crate) struct Document<'a> {
    text: &'a str,
    /// The values in their order. In an object, a name goes before its value.
    values: Vec<Value>,
}

/// The first byte of the value in the text gives its type.
#[derive(Clone, Copy)]
struct Value {
    start: u32,
    /// Where a text or a number ends. For a list or an object, this is the
    /// index of the value after it, and of its container while it is read.
    end: u32,
}

impl<'a> Document<'a> {
    /// None if the text is not valid.
    pub(crate) fn new(text: &'a [u8]) -> Option<Self> {
        let text = std::str::from_utf8(text).ok()?;
        u32::try_from(text.len())
            .ok()
            .filter(|length| *length != ROOT)?;
        let mut reader = Reader {
            text: text.as_bytes(),
            at: 0,
            // Enough for most objects. A large list of numbers needs more.
            values: Vec::with_capacity(text.len() / 6 + 4),
        };
        reader.read()?;
        Some(Self {
            text,
            values: reader.values,
        })
    }

    pub(crate) fn root(&'a self) -> Input<'a> {
        self.input(0)
    }

    fn input(&'a self, index: u32) -> Input<'a> {
        let Value { start, end } = self.values[index as usize];
        let items = Items {
            document: self,
            at: index + 1,
            end,
        };
        match self.text.as_bytes()[start as usize] {
            b'{' => Input::Map(Names(items).into()),
            b'[' => Input::List(items.into()),
            b'"' => Input::Text(self.text(index)),
            b't' => Input::Bool(true),
            b'f' => Input::Bool(false),
            b'n' => Input::Null,
            _ => number(&self.text[start as usize..end as usize]),
        }
    }

    /// The text between the quotes, as it is written.
    fn raw(&'a self, index: u32) -> &'a str {
        let Value { start, end } = self.values[index as usize];
        &self.text[start as usize + 1..end as usize - 1]
    }

    fn text(&'a self, index: u32) -> Cow<'a, str> {
        let raw = self.raw(index);
        if raw.contains('\\') {
            Cow::Owned(unescape(raw))
        } else {
            Cow::Borrowed(raw)
        }
    }

    /// The index of the value after this one, in the same container.
    fn next(&self, index: u32) -> u32 {
        let Value { start, end } = self.values[index as usize];
        match self.text.as_bytes()[start as usize] {
            b'{' | b'[' => end,
            _ => index + 1,
        }
    }
}

/// The values of a list that are still to read.
#[derive(Clone)]
pub(crate) struct Items<'a> {
    document: &'a Document<'a>,
    at: u32,
    end: u32,
}

impl<'a> Iterator for Items<'a> {
    type Item = Input<'a>;

    fn next(&mut self) -> Option<Input<'a>> {
        (self.at < self.end).then(|| {
            let value = self.document.input(self.at);
            self.at = self.document.next(self.at);
            value
        })
    }
}

/// The names and the values of an object that are still to read.
#[derive(Clone)]
pub(crate) struct Names<'a>(Items<'a>);

impl<'a> Names<'a> {
    /// The last value of a name is the right one.
    pub(crate) fn last_value(&self, name: &str) -> Option<Input<'a>> {
        let Items {
            document,
            mut at,
            end,
        } = self.0;
        let mut found = None;
        while at < end {
            let raw = document.raw(at);
            if raw == name || (raw.contains('\\') && unescape(raw) == name) {
                found = Some(at + 1);
            }
            at = document.next(at + 1);
        }
        found.map(|index| document.input(index))
    }
}

impl<'a> Iterator for Names<'a> {
    type Item = (Cow<'a, str>, Input<'a>);

    fn next(&mut self) -> Option<Self::Item> {
        let name = self.0.at;
        (name < self.0.end).then(|| {
            self.0.at = self.0.document.next(name + 1);
            let document = self.0.document;
            (document.text(name), document.input(name + 1))
        })
    }
}

/// An integer that is too large is a float in PHP.
fn number(text: &str) -> Input<'static> {
    if text
        .bytes()
        .all(|byte| byte.is_ascii_digit() || byte == b'-')
        && let Ok(integer) = text.parse()
    {
        return Input::Integer(integer);
    }
    // Rust reads all the numbers of JSON, and gives the closest float.
    Input::Float(text.parse().unwrap_or(f64::NAN))
}

/// Replace the escape sequences of a text without errors.
fn unescape(raw: &str) -> String {
    let mut output = String::with_capacity(raw.len());
    let mut rest = raw;
    while let Some((before, after)) = rest.split_once('\\') {
        output.push_str(before);
        let kind = after.as_bytes().first();
        rest = after.get(1..).unwrap_or_default();
        output.push(match kind {
            Some(b'b') => '\x08',
            Some(b'f') => '\x0c',
            Some(b'n') => '\n',
            Some(b'r') => '\r',
            Some(b't') => '\t',
            Some(b'u') => {
                let unit = |text: &str| {
                    let digits = text.get(..4).unwrap_or_default();
                    u32::from_str_radix(digits, 16).unwrap_or(0)
                };
                let mut code = unit(rest);
                rest = rest.get(4..).unwrap_or_default();
                if (0xD800..0xDC00).contains(&code) {
                    // The reader has checked that the second half follows.
                    let low = unit(rest.get(2..).unwrap_or_default());
                    code = 0x10000 + ((code - 0xD800) << 10) + (low & 0x3FF);
                    rest = rest.get(6..).unwrap_or_default();
                }
                char::from_u32(code).unwrap_or(char::REPLACEMENT_CHARACTER)
            }
            // A quote or a slash.
            other => other.map_or('\\', |byte| char::from(*byte)),
        });
    }
    output + rest
}

struct Reader<'a> {
    text: &'a [u8],
    at: usize,
    values: Vec<Value>,
}

impl Reader<'_> {
    fn peek(&self) -> Option<u8> {
        self.text.get(self.at).copied()
    }

    /// Go to the first byte that is not a blank.
    fn blank(&mut self) -> Option<u8> {
        while let Some(b' ' | b'\n' | b'\r' | b'\t') = self.peek() {
            self.at += 1;
        }
        self.peek()
    }

    fn accept(&mut self, byte: u8) -> Option<()> {
        (self.peek()? == byte).then(|| self.at += 1)
    }

    fn push(&mut self, start: usize, end: u32) {
        // The length of the text is below the limit of this type.
        self.values.push(Value {
            start: start as u32,
            end,
        });
    }

    /// Read the whole text. There is no recursion: a client chooses the depth.
    fn read(&mut self) -> Option<()> {
        let mut container = ROOT;
        let mut depth = 0;
        loop {
            let first = self.blank()?;
            let start = self.at;
            if matches!(first, b'{' | b'[') {
                depth += 1;
                if depth > DEPTH {
                    return None;
                }
                let index = self.values.len() as u32;
                self.push(start, container);
                container = index;
                self.at += 1;
                // The codes of the brackets that open and close differ by 2.
                if self.blank()? != first + 2 {
                    if first == b'{' {
                        self.name()?;
                    }
                    continue;
                }
            } else {
                match first {
                    b'"' => self.string()?,
                    b't' => self.word(b"true")?,
                    b'f' => self.word(b"false")?,
                    b'n' => self.word(b"null")?,
                    _ => self.number()?,
                }
                self.push(start, self.at as u32);
            }
            // What follows a value: another one, or the end of its containers.
            loop {
                let next = self.blank();
                if container == ROOT {
                    return next.is_none().then_some(());
                }
                self.at += 1;
                let Value { start, end: parent } = self.values[container as usize];
                let object = self.text[start as usize] == b'{';
                match (next?, object) {
                    (b',', true) => {
                        self.name()?;
                        break;
                    }
                    (b',', false) => break,
                    (b'}', true) | (b']', false) => {
                        self.values[container as usize].end = self.values.len() as u32;
                        container = parent;
                        depth -= 1;
                    }
                    _ => return None,
                }
            }
        }
    }

    /// The name of a value, with its colon.
    fn name(&mut self) -> Option<()> {
        self.blank();
        let start = self.at;
        self.string()?;
        self.push(start, self.at as u32);
        self.blank();
        self.accept(b':')
    }

    fn word(&mut self, word: &[u8]) -> Option<()> {
        self.text[self.at..].starts_with(word).then(|| {
            self.at += word.len();
        })
    }

    fn string(&mut self) -> Option<()> {
        self.accept(b'"')?;
        loop {
            let special = |byte: &u8| matches!(byte, b'"' | b'\\' | 0..=0x1F);
            let rest = &self.text[self.at..];
            self.at += rest.iter().position(special)?;
            match self.peek()? {
                b'"' => {
                    self.at += 1;
                    return Some(());
                }
                b'\\' => self.escape()?,
                _ => return None,
            }
        }
    }

    fn escape(&mut self) -> Option<()> {
        self.at += 2;
        match self.text.get(self.at - 1)? {
            b'"' | b'\\' | b'/' | b'b' | b'f' | b'n' | b'r' | b't' => Some(()),
            b'u' => match self.unit()? {
                // The two halves of a character that needs more than 16 bits.
                0xD800..0xDC00 => {
                    self.accept(b'\\')?;
                    self.accept(b'u')?;
                    matches!(self.unit()?, 0xDC00..0xE000).then_some(())
                }
                0xDC00..0xE000 => None,
                _ => Some(()),
            },
            _ => None,
        }
    }

    /// The four digits after `\u`.
    fn unit(&mut self) -> Option<u32> {
        let digits = self.text.get(self.at..self.at + 4)?;
        self.at += 4;
        digits.iter().try_fold(0, |unit, digit| {
            Some(unit * 16 + char::from(*digit).to_digit(16)?)
        })
    }

    fn number(&mut self) -> Option<()> {
        let _ = self.accept(b'-');
        if self.accept(b'0').is_none() {
            self.digits()?;
        }
        if self.accept(b'.').is_some() {
            self.digits()?;
        }
        if let Some(b'e' | b'E') = self.peek() {
            self.at += 1;
            if let Some(b'+' | b'-') = self.peek() {
                self.at += 1;
            }
            self.digits()?;
        }
        Some(())
    }

    /// One digit at least.
    fn digits(&mut self) -> Option<()> {
        let start = self.at;
        while self.peek().is_some_and(|byte| byte.is_ascii_digit()) {
            self.at += 1;
        }
        (self.at > start).then_some(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::input::tests::show;

    fn read(text: &str) -> Option<String> {
        Document::new(text.as_bytes()).map(|document| show(document.root()))
    }

    #[test]
    fn values_are_the_ones_of_php() {
        // php -r 'var_dump(json_decode($argv[1], true));'
        for (text, expected) in [
            ("-0", "0"),
            ("-0.0", "-0.0"),
            (" [1,\t2.5 , 1E+2]\n", "[1,2.5,100.0]"),
            ("9223372036854775807", "9223372036854775807"),
            ("9223372036854775808", "9.223372036854776e18"),
            ("1e400", "inf"),
            ("[[],{},[[]]]", "[[],{},[[]]]"),
            (r#"{"a":{"b":[1]},"a":2}"#, r#"{"a":{"b":[1]},"a":2}"#),
            (r#""\ud83d\ude00\u00e9\/\n\"\\u""#, r#""😀é/\n\"\\u""#),
            ("[true,false,null,\"\"]", "[true,false,null,\"\"]"),
        ] {
            assert_eq!(read(text).as_deref(), Some(expected), "{text}");
        }
    }

    #[test]
    fn wrong_texts_are_refused() {
        for text in [
            "",
            " ",
            "TRUE",
            "tru",
            "01",
            "-",
            "+1",
            "1.",
            ".5",
            "1e",
            "1 2",
            "1\0",
            "[1,]",
            "[1 2]",
            "[1}",
            "[",
            "]",
            "{",
            "{\"a\"}",
            "{\"a\":1,}",
            "{\"a\" 1}",
            "{1:2}",
            "{,}",
            "\"a",
            "\"\n\"",
            "\"\\",
            r#""\x""#,
            r#""\u00""#,
            r#""\ud800""#,
            r#""\ud800\u0041""#,
            r#""\udc00""#,
            "\u{feff}1",
        ] {
            assert_eq!(read(text), None, "{text}");
        }
        assert!(Document::new(b"\"\xff\"").is_none());
    }

    #[test]
    fn the_depth_has_a_limit() {
        let nested = |depth| "[".repeat(depth) + &"]".repeat(depth);
        assert!(read(&nested(DEPTH)).is_some());
        assert!(read(&nested(DEPTH + 1)).is_none());
        assert!(read(&"[".repeat(1_000_000)).is_none());
    }

    #[test]
    fn the_last_value_of_a_name_wins() {
        let document = Document::new(br#"{"a":1,"b":[{"a":2}],"\u0061":3,"c":4}"#).unwrap();
        let Input::Map(mut map) = document.root() else {
            panic!()
        };
        let mut find = |name| map.remove(name).map(show);
        assert_eq!(find("a").as_deref(), Some("3"));
        assert_eq!(find("b").as_deref(), Some("[{\"a\":2}]"));
        assert_eq!(find("d"), None);
    }
}
