//! A setter may replace its receiver. The runtime and the dumper must
//! agree on when the instance can be shared, even for sparse call lists.
use crate::values::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};

struct Calls<K, V> {
    replacement: Option<K>,
    last: Option<V>,
}

impl<K, V> Calls<K, V> {
    fn new() -> Self {
        Self {
            replacement: None,
            last: None,
        }
    }

    fn visit(&mut self, key: K, value: V, replaces: bool) {
        if replaces {
            self.replacement = Some(key);
        }
        self.last = Some(value);
    }
}

fn wither_flag(row: &Zval) -> Option<bool> {
    let fields = row.dereference().array()?;
    let Some(value) = fields.get_index(2) else {
        return Some(false);
    };
    let value = value.dereference();
    if let Some(flag) = value.bool() {
        return Some(flag);
    }
    if value.is_null() {
        return Some(false);
    }
    if let Some(number) = value.long() {
        return Some(number != 0);
    }
    if let Some(number) = value.double() {
        return Some(number != 0.0);
    }
    if let Some(text) = value.zend_str() {
        return Some(!matches!(text.as_bytes(), b"" | b"0"));
    }
    value.array().map(|items| !items.is_empty())
}

fn scan(calls: &ZendHashTable) -> Option<Calls<Zval, &Zval>> {
    if let Some(rows) = packed(calls) {
        let mut result = Calls::new();
        for (i, row) in rows.iter().enumerate() {
            result.visit(i, row.dereference(), wither_flag(row)?);
        }
        return Some(Calls {
            replacement: result.replacement.map(|i| {
                let mut key = Zval::new();
                key.set_long(i as i64);
                key
            }),
            last: result.last,
        });
    }
    let mut result = Calls::new();
    let mut entries = calls.iter();
    for _ in 0..calls.len() {
        let (key, row) = entries.next_zval()?;
        result.visit(key, row.dereference(), wither_flag(row)?);
    }
    Some(result)
}

pub(super) fn instance_calls(calls: &ZendHashTable) -> Option<(bool, *const Zval)> {
    let result = scan(calls)?;
    let last = result.last.map_or(std::ptr::null(), std::ptr::from_ref);
    Some((result.replacement.is_some(), last))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_runtime_withers(out: &mut Zval, calls: &ZendHashTable) {
    // Validate every row. ArrayAccess can run application code, so a
    // malformed row requires the original forward traversal, even at the end.
    let Some(Calls {
        replacement,
        last: Some(last),
    }) = scan(calls)
    else {
        return;
    };
    let mut pair = ZendHashTable::with_capacity(2);
    if pair.push(replacement.unwrap_or_else(Zval::null)).is_ok()
        && pair.push(last.shallow_clone()).is_ok()
    {
        out.set_hashtable(pair);
    }
}

#[repr(u8)]
#[derive(Debug, PartialEq)]
enum Arguments {
    Dynamic,
    Literal,
    Text,
    Resolve,
    Named,
}

fn classify(call: &ZendHashTable) -> Option<Arguments> {
    let [method, args, ..] = packed(call)? else {
        return None;
    };
    if !method.is_string() || args.is_reference() {
        return None;
    }
    classify_values(packed(args.array()?)?.iter(), true)
}

fn classify_values<'a>(values: impl Iterator<Item = &'a Zval>, setter: bool) -> Option<Arguments> {
    let mut kind = Arguments::Literal;
    for value in values {
        if value.is_reference() {
            return None;
        }
        if let Some(text) = value.zend_str() {
            if memchr::memchr(b'%', text.as_bytes()).is_some() {
                if !setter {
                    return None;
                }
                kind = Arguments::Resolve;
            } else if kind == Arguments::Literal {
                kind = Arguments::Text;
            }
        } else if setter && value.is_object() {
            let mut behavior = 0;
            let mut typed = false;
            // SAFETY: Each argument remains rooted by the call. Reject
            // overrides and both conditional behaviors before skipping
            // either of the two PHP traversals.
            unsafe { super::symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref()? };
            if matches!(behavior, 3 | 4) {
                return None;
            }
            kind = Arguments::Resolve;
        } else if !value.is_null() && !value.is_scalar() {
            return None;
        }
    }
    Some(kind)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_runtime_arguments(args: &ZendHashTable) -> u8 {
    direct_arguments(args).unwrap_or(Arguments::Dynamic) as u8
}

fn direct_arguments(args: &ZendHashTable) -> Option<Arguments> {
    // resolveValue rebuilds arrays with a fresh cursor and next index.
    if args.nInternalPointer != 0 {
        return None;
    }
    if let Some(values) = packed(args) {
        if args.nNextFreeElement != i64::from(args.nNumUsed)
            && !(values.is_empty() && args.nNextFreeElement == i64::MIN)
        {
            return None;
        }
        return classify_values(values.iter(), false);
    }
    if args.nNextFreeElement != i64::MIN && args.nNextFreeElement != 0 {
        return None;
    }
    let entries = dense_buckets(args)?;
    for entry in entries {
        // SAFETY: The original argument table roots the dense buckets.
        let name = unsafe { entry.key.as_ref()? }.as_bytes();
        if !literal_key(name) {
            return None;
        }
    }
    match classify_values(entries.iter().map(|entry| &entry.val), false)? {
        Arguments::Literal => Some(Arguments::Named),
        other => Some(other),
    }
}

fn literal_key(name: &[u8]) -> bool {
    // A numeric string from an extension may become an integer on write.
    !matches!(name.first(), Some(b'0'..=b'9' | b'-')) && super::percent(name).is_none()
}

#[unsafe(no_mangle)]
extern "C" fn symfony_runtime_setter(call: &ZendHashTable) -> u8 {
    classify(call).unwrap_or(Arguments::Dynamic) as u8
}

#[cfg(test)]
mod tests {
    use super::{Calls, literal_key};

    #[test]
    fn names_are_checked_before_the_constructor_prefix_is_removed() {
        for key in [b"int $name".as_slice(), b"$0", b"", b"plain"] {
            assert!(literal_key(key));
        }
        for key in [b"%class% $id".as_slice(), b"$%name%", b"7", b"-1"] {
            assert!(!literal_key(key));
        }
    }

    #[test]
    fn the_last_replacement_and_the_final_row_are_independent() {
        for mask in 0u32..256 {
            let mut calls = Calls::new();
            for i in 0..8 {
                calls.visit(20 - i, i, mask & (1 << i) != 0);
            }
            let expected = (0..8).rev().find(|i| mask & (1 << i) != 0);
            assert_eq!(expected.map(|i| 20 - i), calls.replacement);
            assert_eq!(Some(7), calls.last);
        }
    }
}
