use crate::http_foundation::request::request_header;
use crate::values::builtin_function;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::mem::MaybeUninit;

mod media;

#[unsafe(no_mangle)]
extern "C" fn symfony_accept_builtins() -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
        };
    }
    standard!("array_keys")
        && standard!("array_map")
        && standard!("array_shift")
        && standard!("preg_match_all")
        && standard!("preg_quote")
        && standard!("preg_replace")
        && standard!("preg_match")
        && standard!("substr")
        && standard!("array_change_key_case")
        && standard!("addcslashes")
        && standard!("trim")
        && standard!("strtolower")
        && standard!("ksort")
        && standard!("uasort")
        && standard!("implode")
        && standard!("strval")
}

// Compare the RFC quality range in thousandths. Nonstandard PHP float
// spellings stay with AcceptHeaderItem, including all its diagnostics.
fn quality(text: &str) -> Option<u16> {
    let (whole, digits) = text.split_once('.').unwrap_or((text, ""));
    if digits.len() > 3 {
        return None;
    }
    let mut value = match whole {
        "0" => 0,
        "1" => 1000,
        _ => return None,
    };
    for (digit, weight) in digits.bytes().zip([100, 10, 1]) {
        if !digit.is_ascii_digit() {
            return None;
        }
        value += u16::from(digit - b'0') * weight;
    }
    (value <= 1000).then_some(value)
}

fn is_token(c: u8) -> bool {
    c.is_ascii_alphanumeric() || b"-._+*/".contains(&c)
}

// A simple field holds at most 32 ranges. Keep borrowed slices on the
// stack until the entire field has passed validation.
#[derive(Default)]
pub(in super::super) struct Ranges<'a> {
    entries: [(&'a str, u16); 32],
}

impl<'a> Ranges<'a> {
    pub(in super::super) fn parse(&mut self, raw: &'a str) -> Option<&mut [(&'a str, u16)]> {
        if raw.len() > 1024 {
            return None;
        }
        let mut len = 0;
        if !raw.trim_matches([' ', '\t']).is_empty() {
            for field in raw.split(',') {
                if len == self.entries.len() {
                    return None;
                }
                let mut parts = field.split(';');
                let name = parts.next()?.trim_matches([' ', '\t']);
                if name.is_empty() || !name.bytes().all(is_token) {
                    return None;
                }
                let weight = match parts.next() {
                    None => 1000,
                    Some(q) => quality(q.trim_matches([' ', '\t']).strip_prefix("q=")?)?,
                };
                if parts.next().is_some() {
                    return None;
                }
                // AcceptHeader replaces a duplicate with its last occurrence,
                // including the index used to break ties.
                if let Some(pos) = self.entries[..len].iter().position(|&(key, _)| key == name) {
                    self.entries.copy_within(pos + 1..len, pos);
                    len -= 1;
                }
                self.entries[len] = (name, weight);
                len += 1;
            }
        }
        Some(&mut self.entries[..len])
    }

    pub(in super::super) fn ordered(&mut self, raw: &'a str) -> Option<&[(&'a str, u16)]> {
        let items = self.parse(raw)?;
        // A stable sort preserves the original item index for equal quality.
        items.sort_by_key(|&(_, weight)| std::cmp::Reverse(weight));
        Some(items)
    }
}

unsafe extern "C" {
    fn symfony_zend_accept_append(list: &mut ZendHashTable, bytes: *const u8, len: usize);
}

fn publish<T: AsRef<str>>(items: &[(T, u16)]) -> Zval {
    let mut list = ZendHashTable::with_capacity(items.len() as u32);
    for (name, _) in items {
        let name = name.as_ref();
        // SAFETY: Zend copies or reuses the bytes during this call. The
        // new list has no references outside the current frame.
        unsafe { symfony_zend_accept_append(&mut list, name.as_ptr(), name.len()) };
    }
    let mut result = Zval::null();
    result.set_hashtable(list);
    result
}

fn parse(raw: &str) -> Option<Zval> {
    if let Some(items) = Ranges::default().ordered(raw) {
        return Some(publish(items));
    }
    Some(publish(&media::ordered(raw)?))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_accept_read(
    result: &mut MaybeUninit<Zval>,
    request: &Zval,
    key: &Zval,
) -> bool {
    let list = match key.dereference().str() {
        Some("accept") => AcceptList::ContentType,
        Some("accept-encoding") => AcceptList::Encoding,
        Some("accept-charset") => AcceptList::Charset,
        _ => return false,
    };
    symfony_request_accept(request, list, result)
}

#[repr(u8)]
enum AcceptList {
    Charset,
    Encoding,
    ContentType,
}

// The public getters and the general PHP helper use the same parser. The
// native getters already know the key, even when the stored list is empty.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_accept(
    request: &Zval,
    list: AcceptList,
    result: &mut MaybeUninit<Zval>,
) -> bool {
    let name = match list {
        AcceptList::Charset => "accept-charset",
        AcceptList::Encoding => "accept-encoding",
        AcceptList::ContentType => "accept",
    };
    let raw = match request_header(request, name) {
        Some(Some(value)) if value.is_string() => value.str(),
        Some(None) | Some(Some(_)) => Some(""),
        None => None,
    };
    let Some(values) = raw.and_then(parse) else {
        return false;
    };
    result.write(values);
    true
}

#[cfg(test)]
mod tests {
    use super::{Ranges, media};

    #[test]
    fn duplicates_take_the_last_quality_and_position() {
        let mut ranges = Ranges::default();
        assert_eq!(
            ranges.ordered("a,b,c;q=0.25,a;q=0.25"),
            Some([("b", 1000), ("c", 250), ("a", 250)].as_slice())
        );
        assert_eq!(ranges.ordered(" \t "), Some([].as_slice()));
        assert!(ranges.ordered("text/plain;q=1.1").is_none());
    }

    #[test]
    fn plain_and_extended_lists_agree() {
        for raw in [
            "a,b,a",
            "0,01,0",
            "text/html;q=0.7, */*;q=1.000, image/*;q=0.70",
        ] {
            let extended = media::ordered(raw).unwrap();
            let expected: Vec<_> = extended.iter().map(|(key, q)| (key.as_ref(), *q)).collect();
            assert_eq!(Ranges::default().ordered(raw), Some(expected.as_slice()));
        }
    }
}
