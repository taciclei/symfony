use super::{Status, bytes, digest, finish, prefix, version_bytes};
use crate::http_foundation::{dense_buckets, packed};
use crate::registry::pending_exception;
use ext_php_rs::binary::Binary;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn php_safe_bcmp(left: &ZendStr, right: &ZendStr) -> std::ffi::c_int;
}

// The PHP adapter records this only after the original call sites have
// resolved. It never caches a secret, a URI or a computed signature.
#[php_function]
pub fn symfony_rust_uri_builtin_query() -> bool {
    builtin!("parse_url")
        && builtin!("parse_str")
        && builtin!("ksort")
        && builtin!("http_build_query")
        && super::symfony_rust_uri_builtin_digest()
}

// http_build_query uses RFC 1738 by default, including '+' for spaces
// and %7E for '~'. The request query normalizer uses a different codec.
fn encode(output: &mut Vec<u8>, value: &[u8]) {
    const HEX: &[u8] = b"0123456789ABCDEF";
    for &byte in value {
        match byte {
            b'a'..=b'z' | b'A'..=b'Z' | b'0'..=b'9' | b'-' | b'_' | b'.' => output.push(byte),
            b' ' => output.push(b'+'),
            _ => output.extend_from_slice(&[
                b'%',
                HEX[(byte >> 4) as usize],
                HEX[(byte & 15) as usize],
            ]),
        }
    }
}

struct Query<'a> {
    fields: Vec<(&'a [u8], &'a [u8])>,
    hash_key: &'a [u8],
    hash: Option<&'a ZendStr>,
    expiry: Option<&'a Zval>,
}

impl<'a> Query<'a> {
    fn read(params: &'a Zval, hash: &'a Zval, expiry: &'a Zval) -> Option<Self> {
        let hash_key = bytes(hash)?;
        let expiry_key = bytes(expiry)?;
        if hash_key == expiry_key
            || ![hash_key, expiry_key].into_iter().all(|key| {
                key.first()
                    .is_some_and(|c| c.is_ascii_alphabetic() || *c == b'_')
                    && key
                        .iter()
                        .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'_' | b'-'))
            })
        {
            return None;
        }
        let entries = dense_buckets(params.array()?)?;
        if entries.len() > 64 {
            return None;
        }
        let mut query = Self {
            fields: Vec::with_capacity(entries.len() + 1),
            hash_key,
            hash: None,
            expiry: None,
        };
        for entry in entries {
            // SAFETY: The unmodified array roots the key for this borrow.
            // Numeric keys, references and nested input use PHP's codecs.
            let key = unsafe { entry.key.as_ref()? }.as_bytes();
            let value = entry.val.zend_str()?;
            if key == hash_key {
                query.hash = Some(value);
            } else {
                if key == expiry_key {
                    query.expiry = Some(&entry.val);
                }
                query.fields.push((key, value.as_bytes()));
            }
        }
        Some(query)
    }

    fn render(&mut self, url: &ZendHashTable) -> Option<(Vec<u8>, usize)> {
        // Array keys are unique. SORT_STRING compares their raw bytes.
        self.fields.sort_unstable_by_key(|&(key, _)| key);
        let capacity = self
            .fields
            .iter()
            .map(|(k, v)| k.len() + v.len() + 2)
            .sum::<usize>();
        let mut uri = prefix(url, capacity + self.hash_key.len() + 45)?;
        let mut position = uri.len();
        for (index, &(key, value)) in self.fields.iter().enumerate() {
            uri.push(if index == 0 { b'?' } else { b'&' });
            encode(&mut uri, key);
            uri.push(b'=');
            encode(&mut uri, value);
            if key < self.hash_key {
                position = uri.len();
            }
        }
        Some((finish(url, uri)?, position))
    }
}

fn sign(slots: &ZendHashTable) -> Option<PhpResult<Binary<u8>>> {
    let [url, params, secrets, hash, expiry, timestamp, version] = packed(slots)? else {
        return None;
    };
    // A previous signing call may have had no query to parse.
    if !builtin!("parse_str") {
        return None;
    }
    let mut query = Query::read(params, hash, expiry)?;
    if query.hash.is_some() || query.expiry.is_some() {
        return None;
    }
    let key = bytes(secrets.array()?.get_index(0)?)?;
    let version = version_bytes(version)?;
    let seconds = timestamp.long()?.to_string();
    query.fields.push((bytes(expiry)?, seconds.as_bytes()));
    let (mut uri, position) = query.render(url.array()?)?;
    let signature = match digest(key, &uri, version) {
        Ok(value) => value,
        Err(error) => return Some(Err(error)),
    };
    insert_signature(&mut uri, position, query.hash_key, &signature);
    Some(Ok(Binary::new(uri)))
}

fn insert_signature(uri: &mut Vec<u8>, position: usize, name: &[u8], signature: &[u8; 43]) {
    // Reuse the canonical bytes and insert the signature at its sorted
    // position before the fragment. The expiration guarantees a query.
    let size = name.len() + 2 + signature.len();
    let end = uri.len();
    let first = uri.get(position) == Some(&b'?');
    uri.resize(end + size, 0);
    uri.copy_within(position..end, position + size);
    uri[position] = if first { b'?' } else { b'&' };
    if first {
        uri[position + size] = b'&';
    }
    uri[position + 1..position + 1 + name.len()].copy_from_slice(name);
    uri[position + name.len() + 1] = b'=';
    uri[position + name.len() + 2..position + size].copy_from_slice(signature);
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_uri_signed(slots: &ZendHashTable) -> PhpResult<Option<Binary<u8>>> {
    sign(slots).transpose()
}

// Preserve both Base64 alphabets and ignore only trailing padding.
// Most signatures are already canonical and need no copy.
fn normalize(input: &[u8]) -> Option<[u8; 43]> {
    let (payload, padding) = input.split_at_checked(43)?;
    if !padding.iter().all(|&b| b == b'=') {
        return None;
    }
    let mut result: [u8; 43] = payload.try_into().ok()?;
    for byte in &mut result {
        *byte = match *byte {
            b'+' => b'-',
            b'/' => b'_',
            value => value,
        };
    }
    Some(result)
}

fn check(slots: &ZendHashTable) -> Option<PhpResult<Status>> {
    let [url, params, secrets, hash, expiry, version, signer, fresh] = packed(slots)? else {
        return None;
    };
    // PHP's per-call comparator can see a late namespace override.
    if !builtin!("hash_equals") {
        return None;
    }
    let mut query = Query::read(params, hash, expiry)?;
    let supplied = query.hash?;
    let version = version_bytes(version)?;
    let translated;
    let supplied =
        if supplied.len() == 43 && !supplied.as_bytes().iter().any(|b| matches!(b, b'+' | b'/')) {
            supplied
        } else {
            translated = ZendStr::new(normalize(supplied.as_bytes())?, false);
            &translated
        };
    let (uri, _) = query.render(url.array()?)?;
    for secret in packed(secrets.array()?)? {
        let signature = match digest(bytes(secret)?, &uri, version) {
            Ok(value) => ZendStr::new(value, false),
            Err(error) => return Some(Err(error)),
        };
        // SAFETY: Both strings are live and immutable, with the same length.
        // Use the PHP engine's constant-time comparison for every candidate.
        if unsafe { php_safe_bcmp(&signature, supplied) } == 0 {
            return Some(match query.expiry {
                None => Ok(Status::Valid),
                Some(expiration) => is_fresh(fresh, signer, expiration),
            });
        }
    }
    Some(Ok(Status::Invalid))
}

fn is_fresh(fresh: &Zval, signer: &Zval, expiration: &Zval) -> PhpResult<Status> {
    let valid = fresh.try_call(vec![signer, expiration])?.coerce_to_bool();
    pending_exception()?;
    Ok(if valid {
        Status::Valid
    } else {
        Status::Expired
    })
}

pub(super) fn verify(slots: &ZendHashTable) -> PhpResult<Option<Status>> {
    check(slots).transpose()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_uri_builtin_query))
        .function(wrap_function!(symfony_rust_uri_signed))
}

#[cfg(test)]
mod tests {
    use super::{encode, insert_signature, normalize};

    #[test]
    fn query_bytes_follow_form_encoding() {
        let mut bytes = vec![];
        encode(&mut bytes, b" +~*._-=/\0\xff");
        assert_eq!(bytes, b"+%2B%7E%2A._-%3D%2F%00%FF");
    }

    #[test]
    fn signature_goes_before_between_or_after_fields() {
        let signature = [b'X'; 43];
        for (input, position, left, right) in [
            ("/?b=1", 1, "/?h=", "&b=1"),
            ("/?a=1&z=2#q", 5, "/?a=1&h=", "&z=2#q"),
            ("/?a=1#?x", 5, "/?a=1&h=", "#?x"),
            ("/?a=1", 5, "/?a=1&h=", ""),
        ] {
            let mut url = input.as_bytes().to_vec();
            insert_signature(&mut url, position, b"h", &signature);
            assert_eq!(
                url,
                [left.as_bytes(), &signature, right.as_bytes()].concat()
            );
        }
    }

    #[test]
    fn legacy_signatures_allow_extra_padding_but_no_extra_data() {
        let mut value = [b'/'; 43].to_vec();
        value[0] = b'+';
        value.extend_from_slice(b"===");
        let mut canonical = [b'_'; 43];
        canonical[0] = b'-';
        assert_eq!(normalize(&value), Some(canonical));
        assert_eq!(normalize(&value[..42]), None);
        value.push(b'a');
        assert_eq!(normalize(&value), None);
    }
}
