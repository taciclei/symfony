use crate::http_foundation::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};

// The longest key determines the padding even when that row has no values.
// Sorting borrowed names leaves both the order and cursor of the live bag alone.
pub(in crate::http_foundation) fn append(out: &mut Vec<u8>, headers: &ZendHashTable) -> Option<()> {
    with_cookies(out, headers, None)
}

pub(in crate::http_foundation) fn with_cookies(
    out: &mut Vec<u8>,
    headers: &ZendHashTable,
    cookies: Option<&ZendHashTable>,
) -> Option<()> {
    let cookies = cookies.filter(|map| !map.is_empty());
    let mut rows = if let Some(map) = cookies {
        if headers.get("set-cookie").is_some() {
            return None;
        }
        super::super::cookie::session::rows(map)?
    } else {
        Vec::new()
    };
    if headers.is_empty() && rows.is_empty() {
        return Some(());
    }
    let entries = dense_buckets(headers)?;
    if entries.len() > 256 {
        return None;
    }
    let mut fields = Vec::with_capacity(entries.len());
    let mut width = if rows.is_empty() {
        0
    } else {
        b"set-cookie".len()
    };
    for entry in entries {
        // SAFETY: The unmodified table roots every non-null key. No PHP
        // callbacks run until all of these borrows have ended.
        let name = unsafe { entry.key.as_ref()? }.as_bytes();
        // Non-numeric ASCII keys compare bytewise in ksort(SORT_REGULAR).
        if !name.first()?.is_ascii_alphabetic() || !name.is_ascii() || name.len() > 1024 {
            return None;
        }
        let values = packed(entry.val.array()?)?;
        width = width.max(name.len());
        fields.push((name, values));
    }
    fields.sort_unstable_by(|a, b| a.0.cmp(b.0));
    for (name, values) in fields {
        if !rows.is_empty() && name > b"set-cookie".as_slice() {
            append_cookies(out, width, &rows);
            rows.clear();
        }
        let start = out.len();
        for (index, value) in values.iter().enumerate() {
            let bytes = field_value(value)?;
            if out.len() + width + bytes.len() > 2 * 1024 * 1024 {
                return None;
            }
            if index == 0 {
                let mut initial = true;
                for &byte in name {
                    out.push(if initial {
                        byte.to_ascii_uppercase()
                    } else {
                        byte
                    });
                    initial = byte == b'-';
                }
                out.push(b':');
                out.resize(start + width + 2, b' ');
            } else {
                out.extend_from_within(start..start + width + 2);
            }
            out.extend_from_slice(bytes);
            out.extend_from_slice(b"\r\n");
        }
    }
    append_cookies(out, width, &rows);
    Some(())
}

fn append_cookies(out: &mut Vec<u8>, width: usize, rows: &[Vec<u8>]) {
    for row in rows {
        let start = out.len();
        out.extend_from_slice(b"Set-Cookie:");
        out.resize(start + width + 2, b' ');
        out.extend_from_slice(row);
        out.extend_from_slice(b"\r\n");
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_render_cookie_headers(
    headers: &ZendHashTable,
    cookies: &ZendHashTable,
    result: &mut std::mem::MaybeUninit<Zval>,
) {
    let mut out = Vec::new();
    if with_cookies(&mut out, headers, Some(cookies)).is_some() {
        let mut value = Zval::null();
        value.set_binary(out);
        result.write(value);
    }
}

fn field_value(value: &Zval) -> Option<&[u8]> {
    if value.is_null() {
        Some(b"")
    } else {
        Some(value.zend_str()?.as_bytes())
    }
}
