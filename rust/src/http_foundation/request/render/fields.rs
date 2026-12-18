use crate::http_foundation::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};

// The longest key determines the padding even when that row has no values.
// Sorting borrowed names leaves both the order and cursor of the live bag alone.
pub(super) fn append(out: &mut Vec<u8>, headers: &ZendHashTable) -> Option<()> {
    if headers.is_empty() {
        return Some(());
    }
    let entries = dense_buckets(headers)?;
    if entries.len() > 256 {
        return None;
    }
    let mut fields = Vec::with_capacity(entries.len());
    let mut width = 0;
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
    Some(())
}

fn field_value(value: &Zval) -> Option<&[u8]> {
    if value.is_null() {
        Some(b"")
    } else {
        Some(value.zend_str()?.as_bytes())
    }
}
