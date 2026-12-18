use crate::http_foundation::request::{prepare, request_header};
use crate::values::builtin_function;
use ext_php_rs::types::Zval;
use std::mem::MaybeUninit;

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

pub(in super::super) fn ranges(raw: &str) -> Option<Vec<(&str, u16)>> {
    if raw.len() > 1024 {
        return None;
    }
    let mut items = Vec::new();
    if !raw.trim_matches([' ', '\t']).is_empty() {
        for field in raw.split(',') {
            if items.len() >= 32 {
                return None;
            }
            let mut parts = field.split(';');
            let name = parts.next()?.trim_matches([' ', '\t']);
            if name.is_empty()
                || !name
                    .bytes()
                    .all(|c| c.is_ascii_alphanumeric() || b"-._+*/".contains(&c))
            {
                return None;
            }
            // Canonical keys containing media parameters, duplicate ranges
            // and quoted values require the full AcceptHeader parse.
            if items.iter().any(|&(key, _)| key == name) {
                return None;
            }
            let weight = match parts.next() {
                None => 1000,
                Some(q) => quality(q.trim_matches([' ', '\t']).strip_prefix("q=")?)?,
            };
            if parts.next().is_some() {
                return None;
            }
            items.push((name, weight));
        }
    }
    Some(items)
}

pub(in super::super) fn ordered(raw: &str) -> Option<Vec<(&str, u16)>> {
    let mut items = ranges(raw)?;
    // A stable sort preserves the original item index for equal quality.
    items.sort_by_key(|&(_, weight)| std::cmp::Reverse(weight));
    Some(items)
}

fn parse(raw: &str) -> Option<Zval> {
    let items = ordered(raw)?;
    let mut result = Zval::new_array();
    let array = crate::listener_array(&mut result).ok()?;
    for (name, _) in items {
        array.push(prepare::string(name.as_bytes())).ok()?;
    }
    Some(result)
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
