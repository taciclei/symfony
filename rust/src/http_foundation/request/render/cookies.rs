use super::super::path::query::encode;
use crate::http_foundation::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};

fn entries(table: &ZendHashTable, mut visit: impl FnMut(&[u8], &Zval) -> Option<()>) -> Option<()> {
    if table.len() > 256 {
        return None;
    }
    if let Some(items) = packed(table) {
        for (index, value) in items.iter().enumerate() {
            visit(index.to_string().as_bytes(), value)?;
        }
    } else {
        for entry in dense_buckets(table)? {
            // SAFETY: The unmodified table holds each key alive and the
            // visitor only appends bytes. A null key denotes a numeric index.
            if let Some(key) = unsafe { entry.key.as_ref() } {
                visit(key.as_bytes(), &entry.val)?;
            } else {
                visit((entry.h as isize).to_string().as_bytes(), &entry.val)?;
            }
        }
    }
    Some(())
}

fn scalar(out: &mut Vec<u8>, value: &Zval, query: bool) -> Option<()> {
    if let Some(text) = value.zend_str() {
        let bytes = text.as_bytes();
        if bytes.len() > 65536 {
            return None;
        }
        if query {
            encode(out, bytes);
        } else {
            out.extend_from_slice(bytes);
        }
    } else if let Some(number) = value.long() {
        out.extend_from_slice(number.to_string().as_bytes());
    } else if value.is_true() {
        out.push(b'1');
    } else if value.is_false() {
        if query {
            out.push(b'0');
        }
    } else if !value.is_null() {
        // Keep float precision, resources, references and object conversion
        // under PHP control, including any resulting diagnostics.
        return None;
    }
    Some(())
}

// A scalar cookie is interpolated literally. Each array cookie has its own
// RFC 3986 query, including the empty string when all leaves are null.
fn nested(
    out: &mut Vec<u8>,
    key: &mut Vec<u8>,
    values: &ZendHashTable,
    depth: u8,
    first: &mut bool,
    budget: &mut usize,
) -> Option<()> {
    if depth == 8 {
        return None;
    }
    entries(values, |name, value| {
        *budget = budget.checked_sub(1)?;
        if value.is_null() {
            return Some(());
        }
        if name.len() > 1024 || out.len() > 1024 * 1024 {
            return None;
        }
        let original = key.len();
        key.extend_from_slice(b"%5B");
        encode(key, name);
        key.extend_from_slice(b"%5D");
        if let Some(children) = value.array() {
            nested(out, key, children, depth + 1, first, budget)?;
        } else {
            if !*first {
                out.extend_from_slice(b"; ");
            }
            *first = false;
            out.extend_from_slice(key);
            out.push(b'=');
            scalar(out, value, true)?;
        }
        key.truncate(original);
        Some(())
    })
}

pub(super) fn append(out: &mut Vec<u8>, cookies: &ZendHashTable) -> Option<()> {
    if cookies.is_empty() {
        return Some(());
    }
    out.extend_from_slice(b"Cookie: ");
    let mut first = true;
    let mut budget = 512;
    entries(cookies, |name, value| {
        if name.len() > 1024 || out.len() > 2 * 1024 * 1024 {
            return None;
        }
        if !first {
            out.extend_from_slice(b"; ");
        }
        first = false;
        if let Some(values) = value.array() {
            let mut key = Vec::new();
            encode(&mut key, name);
            nested(out, &mut key, values, 0, &mut true, &mut budget)?;
        } else {
            out.extend_from_slice(name);
            out.push(b'=');
            scalar(out, value, false)?;
        }
        Some(())
    })?;
    out.extend_from_slice(b"\r\n");
    Some(())
}
