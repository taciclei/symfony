//! Entry selection for the HTTP cache store.

use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

type Lines<'a> = Vec<Option<&'a [u8]>>;
/// A header name and its lines.
type Row<'a> = (&'a [u8], Lines<'a>);

/// A cursor over the subset of the serialization format that the store writes.
struct Cursor<'a> {
    data: &'a [u8],
    at: usize,
}

impl<'a> Cursor<'a> {
    fn eat(&mut self, expected: &[u8]) -> Option<()> {
        self.data.get(self.at..)?.starts_with(expected).then(|| {
            self.at += expected.len();
        })
    }

    fn number(&mut self, end: u8) -> Option<usize> {
        let rest = self.data.get(self.at..)?;
        let length = rest.iter().take(20).position(|b| *b == end)?;
        let digits = &rest[..length];
        if digits.is_empty() || (digits.len() > 1 && digits[0] == b'0') {
            return None;
        }
        self.at += length + 1;
        digits.iter().try_fold(0usize, |n, b| {
            b.is_ascii_digit()
                .then(|| n.checked_mul(10)?.checked_add(usize::from(b - b'0')))?
        })
    }

    fn string(&mut self) -> Option<&'a [u8]> {
        self.eat(b"s:")?;
        let length = self.number(b':')?;
        self.eat(b"\"")?;
        let end = self.at.checked_add(length)?;
        let value = self.data.get(self.at..end)?;
        self.at = end;
        self.eat(b"\";")?;
        Some(value)
    }

    fn array(&mut self) -> Option<usize> {
        self.eat(b"a:")?;
        let length = self.number(b':')?;
        self.eat(b"{")?;
        Some(length)
    }

    /// A list of strings and nulls with keys ordered from zero.
    fn lines(&mut self) -> Option<Lines<'a>> {
        let length = self.array()?;
        let mut lines = Vec::new();
        for index in 0..length {
            self.eat(b"i:")?;
            if self.number(b';')? != index {
                return None;
            }
            lines.push(match self.eat(b"N;") {
                Some(()) => None,
                None => Some(self.string()?),
            });
        }
        self.eat(b"}")?;
        Some(lines)
    }

    /// Header rows by name. The status row is an integer in a list.
    fn headers(&mut self) -> Option<Vec<Row<'a>>> {
        let length = self.array()?;
        let mut rows = Vec::new();
        for _ in 0..length {
            let name = self.string()?;
            if name == b"X-Status" {
                self.eat(b"a:1:{i:0;i:")?;
                self.number(b';')?;
                self.eat(b"}")?;
            } else {
                rows.push((name, self.lines()?));
            }
        }
        self.eat(b"}")?;
        Some(rows)
    }
}

fn row<'a, 'b>(rows: &'b [Row<'a>], name: &[u8]) -> Option<&'b Lines<'a>> {
    rows.iter().find(|(key, _)| *key == name).map(|(_, v)| v)
}

/// The strict comparison of a live header list with a stored one.
fn same(live: Option<&Zval>, stored: Option<&Lines<'_>>) -> Option<bool> {
    let Some(live) = live else {
        return Some(stored.is_none());
    };
    let live = crate::values::packed(live.array().filter(|_| live.is_array())?)?;
    if live.iter().any(|v| !v.is_string() && !v.is_null()) {
        return None;
    }
    Some(stored.is_some_and(|stored| {
        live.len() == stored.len()
            && live
                .iter()
                .zip(stored)
                .all(|(a, b)| a.zend_str().map(ZendStr::as_bytes) == *b)
    }))
}

/// Applies the Vary header of a stored response, see RFC 9111, section 4.1.
fn matches(vary: &[Option<&[u8]>], live: &ZendHashTable, stored: &[Row<'_>]) -> Option<bool> {
    let vary: Option<Vec<_>> = vary.iter().copied().collect();
    let vary = vary?.join(&b", "[..]).to_ascii_lowercase();
    for name in vary.split(|b| matches!(b, b' ' | b'\t'..=b'\r' | b',')) {
        if name == b"*" {
            return Some(false);
        }
        // Empty pieces read a header without a name. Numeric names use integer keys.
        if name.is_empty() {
            continue;
        }
        if !name[0].is_ascii_alphabetic() {
            return None;
        }
        let name: Vec<_> = name
            .iter()
            .map(|b| if *b == b'_' { b'-' } else { *b })
            .collect();
        if !same(
            live.get(std::str::from_utf8(&name).ok()?),
            row(stored, &name),
        )? {
            return Some(false);
        }
    }
    Some(true)
}

/// The serialized entry that answers the request. The whole list is read, as
/// PHP ignores a damaged one.
fn select<'a>(data: &'a [u8], live: &ZendHashTable) -> Option<Option<&'a [u8]>> {
    if live.get("").is_some() {
        return None;
    }
    let mut cursor = Cursor { data, at: 0 };
    let mut found = None;
    let length = cursor.array()?;
    for index in 0..length {
        cursor.eat(b"i:")?;
        if cursor.number(b';')? != index {
            return None;
        }
        let start = cursor.at;
        cursor.eat(b"a:2:{i:0;")?;
        let request = cursor.headers()?;
        cursor.eat(b"i:1;")?;
        let response = cursor.headers()?;
        cursor.eat(b"}")?;
        if found.is_none() {
            let vary = row(&response, b"vary").map_or(&[][..], Vec::as_slice);
            if row(&request, b"").is_some() {
                return None;
            }
            if matches(vary, live, &request)? {
                found = Some(&data[start..cursor.at]);
            }
        }
    }
    cursor.eat(b"}")?;
    (cursor.at == data.len()).then_some(found)
}

/// Null leaves the metadata to PHP and false reports that no entry matches.
#[unsafe(no_mangle)]
extern "C" fn symfony_cached_entry(out: &mut Zval, data: &ZendStr, headers: &ZendHashTable) {
    match select(data.as_bytes(), headers) {
        Some(Some(entry)) => out.set_zend_string(ZendStr::new(entry, false)),
        Some(None) => out.set_bool(false),
        None => {}
    }
}

#[cfg(test)]
mod tests {
    use super::Cursor;

    fn lines(data: &[u8]) -> Option<Vec<Option<&[u8]>>> {
        let mut cursor = Cursor { data, at: 0 };
        cursor.lines().filter(|_| cursor.at == data.len())
    }

    #[test]
    fn lists_follow_the_written_format() {
        assert_eq!(
            lines(b"a:2:{i:0;s:3:\"a\";\";i:1;N;}"),
            Some(vec![Some(&b"a\";"[..]), None])
        );
        assert_eq!(lines(b"a:0:{}"), Some(vec![]));
        for data in [
            &b"a:1:{i:1;N;}"[..],
            b"a:1:{i:0;i:3;}",
            b"a:1:{i:0;s:4:\"abc\";}",
            b"a:1:{i:0;s:99999999999999999999:\"a\";}",
            b"a:01:{i:0;N;}",
            b"a:2:{i:0;N;}",
            b"a:1:{i:0;N;",
        ] {
            assert_eq!(lines(data), None);
        }
    }
}
