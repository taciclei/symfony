//! Name the methods that a service needs between two requests.
//! PHP makes the calls itself, or reads the list if this returns null.

use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    IS_ARRAY, IS_FALSE, IS_NULL, IS_STRING, std_object_handlers, zend_hash_str_find,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;

use super::tagged_reset::{Call, tagged};
use crate::frameless::frameless;
use crate::values::packed;

/// Longer names only miss the shortcut.
const LONGEST_NAME: usize = 64;

/// These proxies have their own answer to "are you initialized?".
pub(super) fn custom_proxy(class: &ClassEntry) -> bool {
    const LAZY: &[u8] = br"Symfony\Component\VarExporter\LazyObjectInterface";
    const PROXY: &[u8] = br"ProxyManager\Proxy\LazyLoadingInterface";
    if class.num_interfaces == 0 {
        return false;
    }
    // SAFETY: The class of a live object is linked, so that this list holds
    // every interface, and each of them keeps its name.
    unsafe {
        let interfaces = class.__bindgen_anon_3.interfaces;
        (0..class.num_interfaces as usize).any(|i| {
            (*interfaces.add(i))
                .as_ref()
                .and_then(|interface| interface.name.as_ref())
                .is_none_or(|name| matches!(name.as_bytes(), LAZY | PROXY))
        })
    }
}

/// The answer of method_exists(), or None if it depends on the handlers of
/// the object, as for a closure.
fn exists(object: &ZendObject, name: &[u8]) -> Option<bool> {
    let mut lower = [0; LONGEST_NAME];
    let lower = lower.get_mut(..name.len())?;
    for (target, byte) in lower.iter_mut().zip(name) {
        *target = byte.to_ascii_lowercase();
    }
    // SAFETY: The object keeps its class and handlers. Nothing calls PHP.
    unsafe {
        if !zend_hash_str_find(
            &(*object.ce).function_table,
            lower.as_ptr().cast(),
            lower.len(),
        )
        .is_null()
        {
            return Some(true);
        }
        let read = (*object.handlers).get_method? as usize;
        (read == std_object_handlers.get_method? as usize).then_some(false)
    }
}

/// Read one entry of the list. A class cannot gain or lose a method, so that
/// an optional one is known before the calls that precede it.
fn call(object: &ZendObject, entry: &Zval, shutdown: bool) -> Call<Zval> {
    if entry.is_reference() {
        return Call::Scoped;
    }
    if let Some(name) = entry.zend_str() {
        return match name.as_bytes() {
            [] | b"?" => Call::Scoped,
            [b'?', name @ ..] => match exists(object, name) {
                Some(true) => {
                    let mut target = Zval::new();
                    target.set_zend_string(ZendStr::new(name, false));
                    Call::Name(target)
                }
                Some(false) => Call::Skip,
                None => Call::Scoped,
            },
            _ => Call::Name(entry.shallow_clone()),
        };
    }
    let Some([name, optional, mode]) = entry.array().and_then(packed) else {
        return Call::Scoped;
    };
    // The accessors below also read behind a reference, which an earlier call
    // can change.
    if name.is_reference() || optional.is_reference() || mode.is_reference() {
        return Call::Scoped;
    }
    let Some(text) = name.zend_str().filter(|text| !text.is_empty()) else {
        return Call::Scoped;
    };
    let mode = if mode.is_null() {
        None
    } else if let Some(mode) = mode.zend_str() {
        Some(mode.as_bytes())
    } else {
        return Call::Scoped;
    };
    let call = match tagged(name, mode, shutdown) {
        Call::Skip => return Call::Skip,
        Call::Name(name) => Call::Name(name.shallow_clone()),
        Call::Keep => Call::Keep,
        Call::Scoped => return Call::Scoped,
    };
    if optional.is_false() {
        return call;
    }
    match optional.is_true().then(|| exists(object, text.as_bytes())) {
        Some(Some(true)) => call,
        Some(Some(false)) => Call::Skip,
        _ => Call::Scoped,
    }
}

/// The name of the only method to call, or the list of names and of tuples
/// for the methods that receive the shutdown flag. False when there is nothing
/// to call, and null for PHP. No PHP code runs here.
fn read(service: &Zval, methods: &Zval, shutdown: &Zval) -> Zval {
    let mut result = Zval::null();
    let methods = if methods.is_string() {
        // PHP casts it to a list.
        Some(std::slice::from_ref(methods))
    } else {
        methods.array().and_then(packed)
    };
    let (Some(object), Some(methods)) = (service.object(), methods) else {
        return result;
    };
    // SAFETY: A live object keeps its class.
    if !(shutdown.is_true() || shutdown.is_false()) || custom_proxy(unsafe { &*object.ce }) {
        return result;
    }
    if object.is_lazy() && !object.is_lazy_initialized() {
        result.set_bool(false);
        return result;
    }
    let shutdown = shutdown.is_true();
    let mut first = None;
    let mut list: Option<ZBox<ZendHashTable>> = None;
    for entry in methods {
        let target = match call(object, entry, shutdown) {
            Call::Skip => continue,
            Call::Scoped => return result,
            Call::Name(name) if first.is_none() && list.is_none() => {
                first = Some(name);
                continue;
            }
            Call::Name(name) => name,
            Call::Keep => entry.shallow_clone(),
        };
        let list = list.get_or_insert_with(|| ZendHashTable::with_capacity(8));
        for target in first.take().into_iter().chain([target]) {
            if list.push(target).is_err() {
                return result;
            }
        }
    }
    if let Some(list) = list {
        result.set_hashtable(list);
    } else if let Some(name) = first {
        result = name;
    } else {
        result.set_bool(false);
    }
    result
}

frameless!(
    RESET_CALL,
    c"symfony_rust_reset_call",
    1 << IS_ARRAY | 1 << IS_STRING | 1 << IS_FALSE | 1 << IS_NULL,
    read,
    service: c"service",
    methods: c"methods",
    shutdown: c"shutdown"
);

pub(crate) fn register() -> i32 {
    RESET_CALL.register()
}
