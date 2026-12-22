//! Dummy values for configuration validation. No environment reads.
//! Walk default chains once, from left to right. Updating an existing
//! string key keeps its original position, like PHP array unpacking.

use super::{symfony_zend_export_insert, symfony_zend_inherit_write, symfony_zend_path_fragment};
use crate::values::{builtin_function, dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};

const SEARCH: i64 = 1;
const PREFIX: i64 = 2;
const TYPE: i64 = 4;
const DEFAULT: i64 = 8;

#[unsafe(no_mangle)]
extern "C" fn symfony_placeholder_bindings(mut bound: i64) -> i64 {
    macro_rules! builtin {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\compiler\", $name),
                $name,
            )
        };
    }
    if bound & SEARCH == 0 || !builtin!("strpos") {
        return 0;
    }
    if bound & PREFIX != 0 && !builtin!("substr") {
        bound &= !PREFIX;
    }
    if bound & TYPE != 0 && !builtin!("get_debug_type") {
        bound &= !TYPE;
    }
    if bound & DEFAULT != 0
        && !(builtin!("explode") && builtin!("array_shift") && builtin!("implode"))
    {
        bound &= !DEFAULT;
    }
    bound
}

// A fresh ParameterBag copies these values without conversion. Keep the
// constructor for references, possible numeric names and non-scalar objects.
#[unsafe(no_mangle)]
extern "C" fn symfony_placeholder_parameters(parameters: &ZendHashTable) -> bool {
    if !builtin_function(
        r"symfony\component\dependencyinjection\parameterbag\is_numeric",
        "is_numeric",
    ) {
        return false;
    }
    dense_buckets(parameters).is_some_and(|entries| {
        entries.iter().all(|item| {
            // SAFETY: The parameter table owns each non-integer key.
            let Some(key) = (unsafe { item.key.as_ref() }) else {
                return false;
            };
            let value = &item.val;
            !matches!(
                key.as_bytes().first(),
                Some(b'0'..=b'9' | b'+' | b'-' | b'.' | b' ' | 9..=13)
            ) && !value.is_reference()
                && (value.is_array()
                    || value.is_null()
                    || value.is_string()
                    || value.is_long()
                    || value.is_double()
                    || value.is_bool())
        })
    })
}

fn parts(input: &[u8]) -> Option<(&[u8], &[u8])> {
    let i = input.iter().position(|&c| c == b':')?;
    Some((&input[..i], &input[i + 1..]))
}

enum Source<'a> {
    Raw(&'a [u8]),
    Processor(&'a [u8]),
}

fn walk<'a>(mut env: &'a [u8], mut add: impl FnMut(&'a [u8]) -> Option<()>) -> Option<Source<'a>> {
    while let Some((prefix, rest)) = parts(env) {
        if prefix != b"default" {
            return Some(Source::Processor(prefix));
        }
        let (name, next) = parts(rest).unwrap_or((rest, b""));
        add(name)?;
        env = next;
    }
    Some(Source::Raw(env))
}

fn lookup<'a>(table: &'a ZendHashTable, key: &[u8]) -> Option<&'a Zval> {
    // SAFETY: The table roots the slot. The key is borrowed only during lookup.
    unsafe { symfony_zend_path_fragment(table, key.as_ptr(), key.len()).as_ref() }
}

fn put(table: &mut ZendHashTable, key: &[u8], value: &Zval) {
    // SAFETY: Zend copies the key and value into a private, fresh result.
    unsafe { symfony_zend_export_insert(table, key.as_ptr(), key.len(), value) }
}

struct Inputs<'a> {
    parameters: &'a ZendHashTable,
    types: &'a ZendHashTable,
    fixtures: &'a ZendHashTable,
    empty: &'a Zval,
    bound: i64,
}

impl Inputs<'_> {
    fn parameter(&self, values: &mut ZendHashTable, key: &[u8]) -> Option<()> {
        let value = lookup(self.parameters, key).unwrap_or(self.empty);
        if value.is_reference() || (!value.is_null() && self.bound & TYPE == 0) {
            return None;
        }
        let name: &[u8] = if value.is_null() || value.is_string() {
            b"string"
        } else if value.is_long() {
            b"int"
        } else if value.is_bool() {
            b"bool"
        } else if value.is_double() {
            b"float"
        } else if value.is_array() {
            b"array"
        } else {
            // PHP supplies the class name for enum cases.
            return None;
        };
        put(values, name, value);
        Some(())
    }

    fn processor(&self, values: &mut ZendHashTable, prefix: &[u8]) -> Option<()> {
        if self.bound & PREFIX == 0 {
            return None;
        }
        let Some(types) = lookup(self.types, prefix) else {
            put(values, b"string", self.empty);
            return Some(());
        };
        if types.is_reference() {
            return None;
        }
        for entry in packed(types.array()?)? {
            if entry.is_reference() {
                return None;
            }
            let name = entry.zend_str()?.as_bytes();
            // Numeric keys are renumbered by PHP when unpacked after a default.
            if matches!(name.first(), Some(b'-' | b'0'..=b'9')) {
                return None;
            }
            let null = Zval::new();
            let fixture = lookup(self.fixtures, name).unwrap_or(&null);
            if fixture.is_reference() {
                return None;
            }
            put(values, name, fixture);
        }
        Some(())
    }

    fn row(&self, env: &[u8], key: &mut Vec<u8>) -> Option<Zval> {
        let mut values = ZendHashTable::with_capacity(4);
        let source = walk(env, |name| {
            if self.bound & (DEFAULT | PREFIX) != DEFAULT | PREFIX {
                return None;
            }
            self.parameter(&mut values, name)
        })?;
        match source {
            Source::Raw(name) => {
                key.clear();
                key.extend_from_slice(b"env(");
                key.extend_from_slice(name);
                key.push(b')');
                self.parameter(&mut values, key)?;
            }
            Source::Processor(prefix) => self.processor(&mut values, prefix)?,
        }
        let mut row = Zval::new();
        row.set_hashtable(values);
        Some(row)
    }
}

fn batch(
    out: &mut Zval,
    groups: &ZendHashTable,
    context: &ZendHashTable,
    bound: i64,
) -> Option<()> {
    let [parameters, types, fixtures] = packed(context)? else {
        return None;
    };
    if bound & SEARCH == 0
        || parameters.is_reference()
        || types.is_reference()
        || fixtures.is_reference()
    {
        return None;
    }
    let fixtures = fixtures.array()?;
    let empty = lookup(fixtures, b"string")?;
    if empty.is_reference() || !empty.zend_str()?.as_bytes().is_empty() {
        return None;
    }
    let input = Inputs {
        parameters: parameters.array()?,
        types: types.array()?,
        fixtures,
        empty,
        bound,
    };
    let entries = dense_buckets(groups)?;
    let mut result = ZendHashTable::with_capacity(groups.nNumOfElements);
    let mut key = Vec::new();
    // One processor often covers many variables. Zend separates the shared
    // row on write. A default chain always gets its own ordered result.
    let mut last: Option<(&[u8], Zval)> = None;
    for item in entries {
        // SAFETY: The input owns each key until the call returns.
        let Some(name) = (unsafe { item.key.as_ref() }) else {
            continue;
        };
        let env = name.as_bytes();
        let fresh;
        let value = if let Some((prefix, _)) = parts(env)
            && prefix != b"default"
        {
            if last.as_ref().is_none_or(|(cached, _)| *cached != prefix) {
                let mut values = ZendHashTable::with_capacity(4);
                if input.processor(&mut values, prefix).is_none() {
                    continue;
                }
                let mut row = Zval::new();
                row.set_hashtable(values);
                last = Some((prefix, row));
            }
            &last.as_ref()?.1
        } else {
            let Some(row) = input.row(env, &mut key) else {
                continue;
            };
            fresh = row;
            &fresh
        };
        // SAFETY: No callbacks run during the scan. Zend increments the row's
        // reference count before its local owner is dropped.
        if !unsafe { symfony_zend_inherit_write(&mut *result, item.key, item.h, false, value) } {
            return None;
        }
    }
    out.set_hashtable(result);
    Some(())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_placeholder_values(
    out: &mut Zval,
    groups: &ZendHashTable,
    context: &ZendHashTable,
    bound: i64,
) {
    let _ = batch(out, groups, context, bound);
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_default_consumes_the_next_prefix() {
        let mut names = Vec::new();
        let tail = walk(b"default:a:default::int:default:b:X", |s| {
            names.push(s);
            Some(())
        });
        assert_eq!(names, [b"a".as_slice(), b""]);
        assert!(matches!(tail, Some(Source::Processor(b"int"))));
    }

    #[test]
    fn accepts_binary_names_and_a_missing_tail() {
        assert!(matches!(
            walk(b"default:\0\xff", |name| (name == b"\0\xff").then_some(())),
            Some(Source::Raw(b""))
        ));
        assert!(matches!(
            walk(b"default", |_| None),
            Some(Source::Raw(b"default"))
        ));
        assert!(matches!(
            walk(b":x", |_| None),
            Some(Source::Processor(b""))
        ));
    }

    #[test]
    fn deep_chains_do_not_recurse() {
        let mut input = b"default:a:".repeat(8192);
        input.extend_from_slice(b"X");
        let mut count = 0;
        let source = walk(&input, |_| {
            count += 1;
            Some(())
        });
        assert_eq!(count, 8192);
        assert!(matches!(source, Some(Source::Raw(b"X"))));
        assert!(walk(&input, |_| None).is_none());
    }
}
