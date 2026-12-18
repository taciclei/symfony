use std::borrow::Cow;

fn hex(c: u8) -> Option<u8> {
    match c {
        b'0'..=b'9' => Some(c - b'0'),
        b'a'..=b'f' => Some(c - b'a' + 10),
        b'A'..=b'F' => Some(c - b'A' + 10),
        _ => None,
    }
}

// Decode raw path bytes in place. Unlike query parameters, '+' is literal.
// The bridge supplies the writable copy starting at the first percent sign.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_matcher_decode(data: *mut u8, len: usize) -> usize {
    // SAFETY: The caller owns a fresh string and passes its initialized
    // suffix. Each step writes at most as many bytes as it consumes.
    let bytes = unsafe { std::slice::from_raw_parts_mut(data, len) };
    let mut read = 0;
    let mut write = 0;
    while read < len {
        let c = bytes[read];
        read += 1;
        bytes[write] = if c == b'%'
            && let [h, l, ..] = &bytes[read..]
            && let (Some(high), Some(low)) = (hex(*h), hex(*l))
        {
            read += 2;
            high * 16 + low
        } else {
            c
        };
        write += 1;
    }
    write
}

// For ordinary request parameters. The bridge checks input limits, the
// separator and PHP's active input handler before selecting this reader.
fn decode(raw: &[u8]) -> Cow<'_, [u8]> {
    let Some(offset) = raw.iter().position(|c| matches!(c, b'%' | b'+')) else {
        return Cow::Borrowed(raw);
    };
    let mut result = Vec::with_capacity(raw.len());
    result.extend_from_slice(&raw[..offset]);
    let mut tail = &raw[offset..];
    while let Some((&c, rest)) = tail.split_first() {
        tail = rest;
        if c == b'%'
            && let [h, l, remaining @ ..] = rest
            && let (Some(high), Some(low)) = (hex(*h), hex(*l))
        {
            result.push(high * 16 + low);
            tail = remaining;
        } else {
            result.push(if c == b'+' { b' ' } else { c });
        }
    }
    Cow::Owned(result)
}

pub(in crate::http_foundation) fn encode(target: &mut Vec<u8>, value: &[u8]) {
    const HEX: &[u8] = b"0123456789ABCDEF";
    for &byte in value {
        if byte.is_ascii_alphanumeric() || matches!(byte, b'~' | b'-' | b'_' | b'.') {
            target.push(byte);
        } else {
            target.extend_from_slice(&[b'%', HEX[(byte >> 4) as usize], HEX[(byte & 15) as usize]]);
        }
    }
}

struct Field<'a> {
    key: Cow<'a, [u8]>,
    value: &'a [u8],
    append: bool,
}

// The narrow path accepts flat scalar keys, duplicates and flat [] lists.
// Keep numeric sorting and mixed or nested bracket syntax with parse_str.
pub(super) fn normalize(raw: &[u8], limit: usize) -> Option<Vec<u8>> {
    if raw.len() > 8192 || raw.contains(&0) {
        return None;
    }
    let mut items = Vec::<Field>::with_capacity(4);
    for (n, pair) in raw.split(|&c| c == b'&').enumerate() {
        if n >= limit.min(48) {
            return None;
        }
        let (key, value) = match pair.iter().position(|&b| b == b'=') {
            Some(i) => (&pair[..i], &pair[i + 1..]),
            None => (pair, &[][..]),
        };
        let mut key = decode(key);
        if key.is_empty() {
            continue;
        }
        if !key[0].is_ascii_alphabetic() || key.contains(&0) {
            return None;
        }
        let append = key.ends_with(b"[]");
        if append {
            let len = key.len() - 2;
            match &mut key {
                Cow::Borrowed(s) => *s = &s[..len],
                Cow::Owned(v) => v.truncate(len),
            };
        }
        if key.contains(&b'[') {
            return None;
        }
        items.push(Field { key, value, append });
    }
    items.sort_by(|a, b| a.key.cmp(&b.key));
    let mut result = Vec::with_capacity(raw.len() + 16);
    let mut index: u8 = 0;
    for (i, item) in items.iter().enumerate() {
        let next = items.get(i + 1).filter(|next| next.key == item.key);
        if let Some(next) = next {
            if item.append != next.append {
                return None;
            }
            if !item.append {
                continue;
            }
        }
        if !result.is_empty() {
            result.push(b'&');
        }
        encode(&mut result, &item.key);
        if item.append {
            result.extend_from_slice(b"%5B");
            if index > 9 {
                result.push(b'0' + index / 10);
            }
            result.push(b'0' + index % 10);
            result.extend_from_slice(b"%5D");
        }
        index = if next.is_some() { index + 1 } else { 0 };
        result.push(b'=');
        encode(&mut result, &decode(item.value));
    }
    Some(result)
}
