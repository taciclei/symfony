use crate::http_foundation::headers::initial::{insert, key};
use crate::http_foundation::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::mem::MaybeUninit;

use super::cache::etag_value;
use super::policy::text;

// These tables stay rooted by the original header bag until the bridge has
// received a complete replacement. References and user conversions use the
// ordered path, where each intermediate header write remains observable.
#[repr(C)]
struct State<'a> {
    headers: &'a ZendHashTable,
    names: &'a ZendHashTable,
    control: &'a ZendHashTable,
    computed: &'a ZendHashTable,
    token: &'a ZendHashTable,
}

fn flag() -> Zval {
    let mut value = Zval::null();
    value.set_bool(true);
    value
}

fn table(data: ext_php_rs::boxed::ZBox<ZendHashTable>) -> Zval {
    let mut value = Zval::null();
    value.set_hashtable(data);
    value
}

fn token_name(name: &[u8]) -> bool {
    name.first().is_some_and(u8::is_ascii_lowercase)
        && name.len() <= 128
        && name
            .iter()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || *b == b'-')
}

fn token_value(value: &Zval) -> bool {
    value.is_true()
        || (value.is_string()
            && value.zend_str().is_some_and(|s| {
                let bytes = s.as_bytes();
                !bytes.is_empty()
                    && bytes.len() <= 1024
                    && bytes
                        .iter()
                        .all(|b| b.is_ascii_alphanumeric() || b"-._".contains(b))
            }))
}

fn plain_row(headers: &ZendHashTable, key: &str) -> bool {
    headers.get(key).is_none_or(|value| {
        value.is_array()
            && value.array().and_then(packed).is_some_and(|row| {
                row.len() <= 16 && row.iter().all(|v| v.is_string() || v.is_null())
            })
    })
}

struct Directives<'a> {
    entries: Vec<(&'a [u8], Zval)>,
    etag: Option<Zval>,
}

impl<'a> Directives<'a> {
    fn from_state(state: &State<'a>) -> Option<Self> {
        let [saved, line] = packed(state.token)? else {
            return None;
        };
        if !line.is_string()
            || !saved.is_array()
            || state.control.nNumUsed > 64
            || state.computed.nNumUsed > 65
            || !plain_row(state.headers, "cache-control")
            || state
                .names
                .get("cache-control")
                .is_some_and(|v| !v.is_string())
            || dense_buckets(state.computed)?
                .iter()
                .any(|e| !token_value(&e.val))
        {
            return None;
        }
        // The last sorted token map is shared by copy-on-write. A bag with
        // quoted directives or a manually restored token pair may differ.
        if !std::ptr::eq(saved.array()?, state.control)
            && !(state.control.is_empty()
                && saved.array()?.is_empty()
                && line.zend_str()?.as_bytes().is_empty())
        {
            return None;
        }
        let mut entries = Vec::with_capacity(state.control.nNumUsed as usize + 4);
        for entry in dense_buckets(state.control)? {
            let name = key(entry)?;
            if !token_name(name) || !token_value(&entry.val) {
                return None;
            }
            entries.push((name, entry.val.shallow_clone()));
        }
        Some(Self {
            entries,
            etag: None,
        })
    }

    fn set(&mut self, name: &'a [u8], value: Option<Zval>) {
        if let Some(i) = self.entries.iter().position(|(key, _)| *key == name) {
            if let Some(value) = value {
                self.entries[i].1 = value;
            } else {
                self.entries.swap_remove(i);
            }
        } else if let Some(value) = value {
            self.entries.push((name, value));
        }
    }

    fn public(&mut self, enabled: bool) {
        self.set(b"private", (!enabled).then(flag));
        self.set(b"public", enabled.then(flag));
    }

    fn age(&mut self, name: &'static [u8], value: &Zval) -> Option<()> {
        self.set(name, Some(text(value.long()?.to_string().as_bytes())));
        Some(())
    }

    fn etag(&mut self, value: &Zval, weak: bool) -> Option<()> {
        let bytes = value.zend_str()?.as_bytes();
        if bytes.len() > 8192 {
            return None;
        }
        self.etag = Some(etag_value(bytes, weak));
        Some(())
    }

    // Only batch options whose declared PHP types already match. If a cast,
    // a date, an unknown option or a callback is involved, preserve the
    // earlier successful changes and error order through the scoped path.
    fn options(&mut self, options: &ZendHashTable) -> Option<()> {
        if options.is_empty() || options.nNumUsed > 14 {
            return None;
        }
        let mut shared = false;
        let mut public = None;
        let mut private = None;
        for entry in dense_buckets(options)? {
            let value = &entry.val;
            if value.is_reference() || value.is_indirect() {
                return None;
            }
            match key(entry)? {
                b"etag" => self.etag(value, false)?,
                b"max_age" => self.age(b"max-age", value)?,
                b"s_maxage" => {
                    shared = true;
                    self.age(b"s-maxage", value)?;
                }
                b"stale_if_error" => self.age(b"stale-if-error", value)?,
                b"stale_while_revalidate" => self.age(b"stale-while-revalidate", value)?,
                b"public" => public = Some(value.bool()?),
                b"private" => private = Some(value.bool()?),
                other => {
                    let name: &[u8] = match other {
                        b"must_revalidate" => b"must-revalidate",
                        b"no_cache" => b"no-cache",
                        b"no_store" => b"no-store",
                        b"no_transform" => b"no-transform",
                        b"proxy_revalidate" => b"proxy-revalidate",
                        b"immutable" => b"immutable",
                        _ => return None,
                    };
                    self.set(name, value.bool()?.then(flag));
                }
            }
        }
        // Symfony applies shared lifetime, public and finally private in
        // that order, independent of input array insertion order.
        if let Some(enabled) = private.map(|v| !v).or(public).or(shared.then_some(true)) {
            self.public(enabled);
        }
        Some(())
    }

    fn apply(&mut self, bag: bool, kind: &'a [u8], value: &Zval) -> Option<()> {
        if bag {
            if !token_name(kind) || (!value.is_null() && !token_value(value)) {
                return None;
            }
            self.set(kind, (!value.is_null()).then(|| value.shallow_clone()));
            return Some(());
        }
        match kind {
            b"setPrivate" => self.public(false),
            b"setPublic" => self.public(true),
            b"setImmutable" => self.set(b"immutable", value.bool()?.then(flag)),
            b"setSharedMaxAge" => {
                self.public(true);
                self.age(b"s-maxage", value)?;
            }
            b"setCache" => self.options(value.array()?)?,
            b"setEtag" | b"weakEtag" => self.etag(value, kind == b"weakEtag")?,
            _ => return None,
        }
        Some(())
    }

    // Publish the original map, computed map, token pair, rendered line
    // and optional ETag in the same order as response_change in Zend.
    fn finish(mut self, state: &State<'_>) -> Option<[Zval; 5]> {
        if self.etag.is_some()
            && (state.headers.get("cache-control").is_none()
                || !plain_row(state.headers, "etag")
                || state.names.get("etag").is_some_and(|v| !v.is_string()))
        {
            return None;
        }
        self.entries.sort_unstable_by(|a, b| a.0.cmp(b.0));
        let size = self.entries.len() as u32;
        let mut original = ZendHashTable::with_capacity(size);
        let mut bytes = Vec::with_capacity(64);
        let mut implicit = true;
        for (name, value) in self.entries {
            if !bytes.is_empty() {
                bytes.extend_from_slice(b", ");
            }
            bytes.extend_from_slice(name);
            if let Some(s) = value.zend_str() {
                bytes.push(b'=');
                bytes.extend_from_slice(s.as_bytes());
            }
            implicit &= !matches!(name, b"private" | b"public" | b"s-maxage");
            insert(&mut original, name, &value, false);
        }
        let original = table(original);
        let token = text(&bytes);
        let (computed, rendered) = if bytes.is_empty() {
            let mut computed = ZendHashTable::with_capacity(2);
            let revalidate = state.headers.get("last-modified").is_some()
                || state.headers.get("expires").is_some();
            let line = if revalidate {
                insert(&mut computed, b"private", &flag(), false);
                insert(&mut computed, b"must-revalidate", &flag(), false);
                text(b"private, must-revalidate")
            } else {
                insert(&mut computed, b"no-cache", &flag(), false);
                insert(&mut computed, b"private", &flag(), false);
                text(b"no-cache, private")
            };
            (table(computed), line)
        } else if implicit {
            let mut computed = ZendHashTable::with_capacity(size + 1);
            for entry in dense_buckets(original.array()?)? {
                insert(&mut computed, key(entry)?, &entry.val, false);
            }
            insert(&mut computed, b"private", &flag(), false);
            bytes.extend_from_slice(b", private");
            (table(computed), text(&bytes))
        } else {
            (original.shallow_clone(), token.shallow_clone())
        };
        let mut pair = ZendHashTable::with_capacity(2);
        pair.push(original.shallow_clone()).ok()?;
        pair.push(token).ok()?;
        Some([
            original,
            computed,
            table(pair),
            rendered,
            self.etag.unwrap_or_else(Zval::null),
        ])
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_directives(
    state: &State<'_>,
    bag: bool,
    kind: &ZendStr,
    value: &Zval,
    result: &mut MaybeUninit<[Zval; 5]>,
) -> bool {
    let Some(mut changes) = Directives::from_state(state) else {
        return false;
    };
    if changes.apply(bag, kind.as_bytes(), value).is_none() {
        return false;
    }
    let Some(fields) = changes.finish(state) else {
        return false;
    };
    result.write(fields);
    true
}
