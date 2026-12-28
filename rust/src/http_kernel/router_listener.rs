//! What RouterListener does around the matcher: the URI that it logs, and the
//! attributes of an ordinary route.

use ext_php_rs::ffi::{
    HT_MIN_SIZE, IS_FALSE, IS_NULL, IS_STRING, IS_TRUE, zend_array_dup, zend_hash_find,
    zend_hash_update,
};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::cell::Cell;

use crate::frameless::frameless;
use crate::values::{Layout, dense_buckets};

const CONTEXT: &[u8] = br"Symfony\Component\Routing\RequestContext";
const BAG: &[u8] = br"Symfony\Component\HttpFoundation\ParameterBag";
const PARAMETERS: &[u8] = b"_route_params";

thread_local! {
    static CONTEXT_LAYOUT: Cell<Layout<6>> = const { Cell::new(Layout::EMPTY) };
    static BAG_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
}

/// Forget the classes of the request that ends.
pub(crate) fn reset() {
    CONTEXT_LAYOUT.set(Layout::EMPTY);
    BAG_LAYOUT.set(Layout::EMPTY);
}

/// Write the parts in a row, without an allocation of its own for most URIs.
fn join(parts: &[&[u8]]) -> Zval {
    let mut result = Zval::new();
    let length = parts.iter().map(|part| part.len()).sum::<usize>();
    let mut short = [0; 256];
    let text = if let Some(target) = short.get_mut(..length) {
        let mut end = 0;
        for part in parts {
            target[end..end + part.len()].copy_from_slice(part);
            end += part.len();
        }
        ZendStr::new(&*target, false)
    } else {
        ZendStr::new(parts.concat(), false)
    };
    result.set_zend_string(text);
    result
}

/// The decimal digits of a port, without the ones that the scheme implies.
fn port(secure: bool, port: i64) -> Option<String> {
    (port != if secure { 443 } else { 80 }).then(|| format!(":{port}"))
}

/// The URI of an exact RequestContext with a normalized query string.
fn uri(context: &Zval, query: &Zval) -> Zval {
    let read = |cache: &Cell<_>| {
        let [scheme, host, http_port, https_port, base_url, path] = Layout::read(
            cache,
            context,
            CONTEXT,
            [
                "scheme",
                "host",
                "httpPort",
                "httpsPort",
                "baseUrl",
                "pathInfo",
            ],
        )?;
        let scheme = scheme.zend_str()?.as_bytes();
        let secure = scheme == b"https";
        let port = port(secure, if secure { https_port } else { http_port }.long()?);
        let query = query.zend_str()?.as_bytes();
        Some(join(&[
            scheme,
            b"://",
            host.zend_str()?.as_bytes(),
            port.as_deref().unwrap_or_default().as_bytes(),
            base_url.zend_str()?.as_bytes(),
            path.zend_str()?.as_bytes(),
            if query.is_empty() { b"" } else { b"?" },
            query,
        ]))
    };
    CONTEXT_LAYOUT.with(read).unwrap_or_else(Zval::null)
}

/// Whether PHP can release this value without calling a destructor.
fn inert(value: &Zval) -> bool {
    !(value.is_array() || value.is_object() || value.is_reference() || value.is_resource())
}

/// These parameters describe the route. The others also come from the URL.
fn internal(name: &[u8]) -> bool {
    matches!(name, b"_route" | b"_controller" | b"_query")
}

/// Add the parameters of a match to an exact ParameterBag, with those that
/// describe the route itself removed from _route_params. It writes nothing
/// when it returns false.
fn assign(bag: &Zval, parameters: &Zval) -> Zval {
    let mut result = Zval::new();
    result.set_bool(write(bag, parameters).is_some());
    result
}

fn write(bag: &Zval, parameters: &Zval) -> Option<()> {
    let object = bag.object()?;
    let [current] = BAG_LAYOUT.with(|cache| Layout::read(cache, bag, BAG, ["parameters"]))?;
    let offset = BAG_LAYOUT.get().offsets()[0];
    let attributes = current.array()?;
    let source = parameters.array()?;
    let entries = dense_buckets(source)?;
    // A copy keeps the position of an internal pointer, and PHP parses the
    // default query. Look for it first, since it often follows the others.
    if source.nInternalPointer != 0
        || source
            .get("_query")
            .is_some_and(|query| !query.is_null() && !query.array().is_some_and(|v| v.is_empty()))
    {
        return None;
    }
    // SAFETY: Both tables keep their keys and values, and nothing calls PHP
    // before the last read. The new tables are complete before the bag owns
    // them. The slot holds an array and no reference, so that the new one
    // respects its type.
    unsafe {
        let mut kept = 0;
        for entry in entries {
            let name = entry.key.as_ref()?.as_bytes();
            if entry.val.is_reference() || name == PARAMETERS {
                return None;
            }
            kept += u32::from(!internal(name));
            if !attributes.is_empty()
                && !zend_hash_find(attributes, entry.key)
                    .as_ref()
                    .is_none_or(inert)
            {
                return None;
            }
        }
        if !attributes.is_empty() && attributes.get("_route_params").is_some_and(|v| !inert(v)) {
            return None;
        }
        let slot = std::ptr::from_ref(object)
            .cast_mut()
            .byte_add(offset)
            .cast::<Zval>();
        if (*slot).is_reference() {
            return None;
        }

        let mut route = ZendHashTable::with_capacity(kept.max(HT_MIN_SIZE));
        let target = zend_array_dup(std::ptr::from_ref(attributes).cast_mut());
        for entry in entries {
            if !internal((*entry.key).as_bytes()) {
                let mut value = entry.val.shallow_clone();
                zend_hash_update(&raw mut *route, entry.key, &raw mut value);
                std::mem::forget(value);
            }
            let mut value = entry.val.shallow_clone();
            zend_hash_update(target, entry.key, &raw mut value);
            std::mem::forget(value);
        }
        let mut list = Zval::new();
        list.set_hashtable(route);
        (*target).insert("_route_params", list).ok()?;
        let mut table = Zval::new();
        table.set_hashtable(ext_php_rs::boxed::ZBox::from_raw(target));
        // The previous array only loses a count or values without destructor.
        drop(std::mem::replace(&mut *slot, table));
    }
    Some(())
}

frameless!(
    CONTEXT_URI,
    c"symfony_rust_context_uri",
    1 << IS_STRING | 1 << IS_NULL,
    uri,
    context: c"context",
    query: c"query"
);
frameless!(
    ROUTE_ASSIGN,
    c"symfony_rust_route_assign",
    1 << IS_TRUE | 1 << IS_FALSE,
    assign,
    attributes: c"attributes",
    parameters: c"parameters"
);

pub(crate) fn register() -> i32 {
    match CONTEXT_URI.register() {
        0 => ROUTE_ASSIGN.register(),
        error => error,
    }
}

#[cfg(test)]
mod tests {
    use super::{internal, port};

    #[test]
    fn only_the_default_port_of_the_scheme_is_implied() {
        assert_eq!(None, port(true, 443));
        assert_eq!(None, port(false, 80));
        assert_eq!(Some(":80"), port(true, 80).as_deref());
        assert_eq!(Some(":443"), port(false, 443).as_deref());
        assert_eq!(Some(":-1"), port(false, -1).as_deref());
    }

    #[test]
    fn route_params_omit_exactly_three_names() {
        for name in [b"_route".as_slice(), b"_controller", b"_query"] {
            assert!(internal(name));
        }
        for name in [b"_locale".as_slice(), b"_Route", b"_route\0", b""] {
            assert!(!internal(name));
        }
    }
}
