//! Resolve the target of a factory or configurator immediately before
//! PHP needs it. A factory can replace the configurator's target.
use super::{percent, placeholders, slot, symfony_zend_reference_id};
use ext_php_rs::ffi::zend_hash_str_find;
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

unsafe extern "C" {
    fn symfony_zend_receiver_text() -> bool;
    fn symfony_zend_receiver_parameters(bag: &ZendObject) -> *const ZendHashTable;
    fn symfony_zend_receiver_alias(
        builder: &ZendObject,
        id: &Zval,
        declared: &mut bool,
    ) -> *const Zval;
    fn symfony_zend_receiver_definition(value: &Zval) -> bool;
}

const IGNORE_UNINITIALIZED: i64 = 4;

#[derive(Debug, PartialEq)]
enum Receiver<T> {
    Cached(T),
    Declaration(T),
    Alias(T),
}

fn target<T>(
    mut id: T,
    behavior: i64,
    mut read: impl FnMut(T, bool) -> Option<Receiver<T>>,
) -> Option<Receiver<T>> {
    // An uninitialized lookup must stop before following a builder alias.
    // Long chains and cycles keep PHP's original resolution and errors.
    for _ in 0..8 {
        match read(id, behavior != IGNORE_UNINITIALIZED)? {
            Receiver::Alias(next) => id = next,
            selected => return Some(selected),
        }
    }
    None
}

fn parameter(text: &[u8]) -> Option<&[u8]> {
    if text.len() > 65536 {
        return None;
    }
    let token = placeholders::next(text)?;
    (token.whole() && !token.name.starts_with(b"env(")).then_some(token.name)
}

fn class_name<'a>(bag: &'a ZendObject, value: &'a Zval) -> Option<&'a Zval> {
    let text = value.zend_str()?.as_bytes();
    // SAFETY: The adapter checks the original resolveValue call site.
    if text.is_empty() || !unsafe { symfony_zend_receiver_text() } {
        return None;
    }
    if percent(text).is_none() {
        return Some(value);
    }
    let name = parameter(text)?;
    // SAFETY: The bag roots these ordinary parameters for the entire call.
    // This lookup neither modifies the map nor calls a PHP getter.
    let resolved = unsafe {
        let parameters = symfony_zend_receiver_parameters(bag).as_ref()?;
        zend_hash_str_find(parameters, name.as_ptr().cast(), name.len()).as_ref()?
    };
    if resolved.is_reference() || resolved.is_indirect() {
        return None;
    }
    let class = resolved.zend_str()?.as_bytes();
    (!class.is_empty() && percent(class).is_none()).then_some(resolved)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_runtime_receivers(
    builder: &ZendObject,
    bag: &ZendObject,
    value: &Zval,
    inline: &ZendHashTable,
    private: &ZendHashTable,
    shared: &ZendHashTable,
    construct: &mut bool,
    declared: &mut bool,
) -> *const Zval {
    if value.is_string() {
        return class_name(bag, value).map_or(std::ptr::null(), std::ptr::from_ref);
    }
    if !value.is_object() {
        return std::ptr::null();
    }
    let mut behavior = 0;
    let mut typed = false;
    // SAFETY: The array roots its receiver. Only exact initialized
    // references lend an ID, with no userland string conversion.
    let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
    let Some(id) = id else {
        // SAFETY: This only checks the class. PHP constructs inline services.
        *construct = unsafe { symfony_zend_receiver_definition(value) };
        return std::ptr::null();
    };
    let selected = target(id, behavior, |id, allow_creation| {
        for map in [inline, private, shared] {
            if let Some(hit) = slot(map, id) {
                return (hit.is_object() && !hit.is_reference()).then_some(Receiver::Cached(hit));
            }
        }
        if !allow_creation {
            return None;
        }
        let mut known = false;
        // SAFETY: The builder roots all aliases and declarations until
        // the bridge has copied the selected value or identifier.
        let next = unsafe { symfony_zend_receiver_alias(builder, id, &mut known).as_ref() };
        if known {
            Some(Receiver::Declaration(id))
        } else {
            next.map(Receiver::Alias)
        }
    });
    match selected {
        Some(Receiver::Cached(service)) => service,
        Some(Receiver::Declaration(id)) => {
            *declared = true;
            id
        }
        _ => std::ptr::null(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn look_up_each_target_before_following_another_alias() {
        let read = |id, allow: bool| match id {
            2 => Some(Receiver::Cached(42)),
            3 if allow => Some(Receiver::Declaration(3)),
            _ if allow => Some(Receiver::Alias(id + 1)),
            _ => None,
        };
        assert_eq!(Some(Receiver::Cached(42)), target(0, 1, read));
        assert_eq!(None, target(0, IGNORE_UNINITIALIZED, read));
        assert_eq!(
            Some(Receiver::Cached(42)),
            target(2, IGNORE_UNINITIALIZED, read)
        );
        assert_eq!(Some(Receiver::Declaration(3)), target(3, 1, read));
        assert_eq!(None, target(3, IGNORE_UNINITIALIZED, read));
        assert_eq!(None, target(0, 1, |id, _| Some(Receiver::Alias(id))));
    }

    #[test]
    fn only_complete_parameter_names_are_eligible() {
        assert_eq!(
            Some(b"service.class".as_slice()),
            parameter(b"%service.class%")
        );
        for text in [
            b"prefix%a%".as_slice(),
            b"%a%b",
            b"%a%%b%",
            b"%%",
            b"%env(X)%",
            b"%bad name%",
        ] {
            assert_eq!(None, parameter(text));
        }
    }
}
