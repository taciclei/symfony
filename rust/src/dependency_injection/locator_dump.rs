//! Emit both arrays used by Argument\ServiceLocator. The caller commits
//! new exports and located IDs together, after all rows have been checked.
use super::constructor_arguments::{EXPORT, ID, TEXT};
use super::{ArgumentTables, container_maps::quoted, service_calls::UNINITIALIZED};
use crate::values::{Entry, declared_field, visit};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::ptr;

unsafe extern "C" {
    fn symfony_zend_locator_flags(definition: &Zval, tag: *const Zval) -> i32;
    fn symfony_zend_locator_type(reference: &Zval) -> *const Zval;
    pub(super) fn symfony_zend_locator_cache(
        pending: &mut Zval,
        key: *const u8,
        length: usize,
        bytes: *const u8,
        size: usize,
    );
}

const INTRO: &[u8] = br"new \Symfony\Component\DependencyInjection\Argument\ServiceLocator($container->getService ??= $container->getService(...), [";
const INDENT: &[u8] = b"\n            ";
const END: &[u8] = b"\n        ]";
const LIMIT: usize = 1 << 20;
pub(super) const ENV_EXPORT: i64 = 1 << 21;

fn integer(out: &mut Vec<u8>, value: i64) {
    if value == i64::MIN {
        out.extend_from_slice(b"-9223372036854775807-1");
    } else {
        out.extend_from_slice(itoa::Buffer::new().format(value).as_bytes());
    }
}

fn storage(flags: i32) -> Option<&'static [u8]> {
    match flags & 3 {
        1 => Some(b"privates"),
        3 => Some(b"services"),
        _ => None,
    }
}

pub(super) fn lookup<'a>(table: &'a ZendHashTable, name: &[u8]) -> Option<&'a Zval> {
    // SAFETY: The immutable table owns its slots for the whole batch.
    unsafe { super::symfony_zend_path_fragment(table, name.as_ptr(), name.len()).as_ref() }
}

struct Batch<'a> {
    tables: &'a ArgumentTables<'a>,
    located: &'a ZendHashTable,
    ids: &'a mut Zval,
    exports: &'a mut Zval,
    sites: i64,
}

// Locators and iterators share PHP's export cache. Write misses to a
// private delta until the last row is known to be safe.
impl ArgumentTables<'_> {
    pub(super) fn export_into(
        &self,
        exports: &mut Zval,
        sites: &mut i64,
        out: &mut Vec<u8>,
        name: &[u8],
        literal: bool,
    ) -> Option<()> {
        if name.len() > 4096 || (literal && name.contains(&b'%')) {
            return None;
        }
        self.unchanged(name)?;
        if let Some(saved) = lookup(self.exported, name) {
            if saved.is_reference() {
                return None;
            }
            let bytes = saved.zend_str()?.as_bytes();
            if bytes.len() > 8192 || (literal && bytes.contains(&b'%')) {
                return None;
            }
            out.extend_from_slice(bytes);
        } else {
            let start = out.len();
            quoted(out, name)?;
            let bytes = &out[start..];
            // ContainerBuilder searches the quoted literal from 38 bytes.
            // Let PHP resolve possible placeholders and update its counters.
            if bytes.len() >= 38 {
                if super::service_classes::has_env_marker(bytes) {
                    return None;
                }
                *sites |= ENV_EXPORT;
            }
            *sites |= EXPORT | ID;
            // SAFETY: Zend copies both slices into the private export delta.
            unsafe {
                symfony_zend_locator_cache(
                    exports,
                    name.as_ptr(),
                    name.len(),
                    bytes.as_ptr(),
                    bytes.len(),
                );
            }
        }
        Some(())
    }
}

// Both buffers are scratch space. No borrowed PHP value survives the call.
impl Batch<'_> {
    fn export(&mut self, out: &mut Vec<u8>, name: &[u8], literal: bool) -> Option<()> {
        self.tables
            .export_into(self.exports, &mut self.sites, out, name, literal)
    }

    fn reference(&mut self, map: &mut Vec<u8>, types: &mut Vec<u8>, value: &Zval) -> Option<()> {
        let mut mode = 0;
        let mut typed = false;
        // SAFETY: Only objects reach this method. The bridge admits exact,
        // initialized references and leaves overridden methods to PHP.
        let id =
            unsafe { super::symfony_zend_reference_id(value, &mut mode, &mut typed).as_ref()? };
        let calls = &self.tables.calls;
        // SAFETY: The reference and the builder's aliases remain rooted.
        let target =
            unsafe { super::symfony_resolve_definition(calls.aliases, id, false).as_ref()? };
        let name = target.zend_str()?.as_bytes();
        if name.len() > 4096 {
            return None;
        }
        let definition = super::entry(calls.definitions, target)?;
        // SAFETY: Both inputs are owned by the dumper or its container.
        let flags = unsafe { symfony_zend_locator_flags(definition, calls.tag) };
        if flags < 0 {
            return None;
        }
        if let Some(key) = storage(flags) {
            self.export(map, key, false)?;
        } else {
            map.extend_from_slice(b"false");
        }
        map.extend_from_slice(b", ");
        // The ID uses doExport without placeholder or directory expansion.
        self.sites |= ID | EXPORT;
        quoted(map, name)?;
        map.extend_from_slice(b", ");
        if mode == UNINITIALIZED {
            map.extend_from_slice(b"NULL");
        } else {
            // The first reservation can change subsequent method suffixes.
            let method = super::slot(calls.methods, target)?;
            if method.is_reference() {
                return None;
            }
            self.export(map, method.zend_str()?.as_bytes(), false)?;
        }
        map.extend_from_slice(if flags & 4 != 0 {
            b", true"
        } else {
            b", false"
        });
        let provided = if typed {
            // SAFETY: The exact TypedReference was checked above.
            let field = unsafe { symfony_zend_locator_type(value).as_ref()? };
            if field.is_reference() {
                return None;
            }
            field.zend_str()?.as_bytes()
        } else {
            b"?"
        };
        self.export(types, provided, false)?;
        match super::slot(self.located, target) {
            Some(old) if !old.is_reference() && old.is_true() => (),
            Some(_) => return None,
            // SAFETY: A null value stages true under the canonical PHP key.
            None => unsafe {
                symfony_zend_locator_cache(self.ids, name.as_ptr(), name.len(), ptr::null(), 0);
            },
        }
        Some(())
    }

    fn row(&mut self, map: &mut Vec<u8>, types: &mut Vec<u8>, entry: Entry<'_>) -> Option<()> {
        let start = map.len();
        map.extend_from_slice(INDENT);
        if let Some(key) = entry.key {
            self.export(map, key.as_bytes(), false)?;
        } else {
            self.sites |= EXPORT;
            integer(map, entry.index as i64);
        }
        map.extend_from_slice(b" => ");
        types.extend_from_slice(&map[start..]);
        map.push(b'[');
        let value = entry.value;
        if value.is_reference() || value.is_indirect() {
            return None;
        }
        if value.is_object() {
            let target = declared_field(
                value,
                r"Symfony\Component\DependencyInjection\Argument\LazyProxyArgument",
                "resolvedReference",
            )
            .unwrap_or(value);
            if target.is_reference() || !target.is_object() {
                return None;
            }
            self.reference(map, types, target)?;
        } else {
            if let Some(text) = value.zend_str() {
                self.sites |= TEXT;
                self.export(map, text.as_bytes(), true)?;
            } else {
                self.sites |= EXPORT;
                if let Some(n) = value.long() {
                    integer(map, n);
                } else if let Some(b) = value.bool() {
                    map.extend_from_slice(if b { b"true" } else { b"false" });
                } else if value.is_null() {
                    map.extend_from_slice(b"NULL");
                } else {
                    return None;
                }
            }
            types.extend_from_slice(b"'?'");
        }
        map.extend_from_slice(b"],");
        types.push(b',');
        (map.len() + types.len() <= LIMIT).then_some(())
    }
}

fn finish(map: &mut Vec<u8>, types: &[u8]) {
    if types.is_empty() {
        map.extend_from_slice(b"], [])");
        return;
    }
    map.extend_from_slice(END);
    map.extend_from_slice(b", [");
    map.extend_from_slice(types);
    map.extend_from_slice(END);
    map.push(b')');
}

#[unsafe(no_mangle)]
extern "C" fn symfony_locator_dump(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    values: &ZendHashTable,
    located: &ZendHashTable,
    ids: &mut Zval,
    exports: &mut Zval,
    bound: i64,
) {
    let mut batch = Batch {
        tables,
        located,
        ids,
        exports,
        sites: 0,
    };
    // An expression without arguments still receives a live locator.
    let count = values.nNumOfElements as usize;
    let mut map = Vec::with_capacity(INTRO.len() + 32 + 128 * count);
    let mut types = Vec::with_capacity(48 * count);
    map.extend_from_slice(INTRO);
    if !visit(values, |entry| {
        batch.row(&mut map, &mut types, entry).is_some()
    }) {
        return;
    }
    // SAFETY: The query only reads the current request's PCRE settings.
    if batch.sites & TEXT != 0 && !unsafe { super::symfony_zend_pcre_defaults() } {
        return;
    }
    let missing = batch.sites & !bound;
    if missing != 0 {
        if super::argument_builtins(missing) {
            out.set_long(missing);
        }
        return;
    }
    finish(&mut map, &types);
    out.set_zend_string(ZendStr::new(&map, false));
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn empty_expression_has_two_arrays_without_indentation() {
        let mut code = INTRO.to_vec();
        finish(&mut code, &[]);
        assert!(code.ends_with(b"(...), [], [])"));
    }

    #[test]
    fn populated_expression_closes_both_arrays_on_a_new_line() {
        let mut code = b"[1 => [false],".to_vec();
        finish(&mut code, b"\n            1 => '?',");
        assert_eq!(
            code,
            b"[1 => [false],\n        ], [\n            1 => '?',\n        ])"
        );
    }

    #[test]
    fn public_and_private_non_shared_services_have_no_storage_slot() {
        for files in [0, 4] {
            assert_eq!(None, storage(files));
            assert_eq!(None, storage(files | 2));
            assert_eq!(Some(b"privates".as_slice()), storage(files | 1));
            assert_eq!(Some(b"services".as_slice()), storage(files | 3));
        }
    }

    #[test]
    fn integer_keys_use_the_php_literal_for_the_lower_bound() {
        for (n, code) in [
            (i64::MIN, "-9223372036854775807-1"),
            (-1, "-1"),
            (0, "0"),
            (i64::MAX, "9223372036854775807"),
        ] {
            let mut output = Vec::new();
            integer(&mut output, n);
            assert_eq!(output, code.as_bytes());
        }
    }
}
