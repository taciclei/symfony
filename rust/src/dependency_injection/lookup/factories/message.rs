//! Resolve namespace functions at their original PHP call sites first.
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::{bindings, store};
use crate::dependency_injection::factory;
use crate::values::builtin_function;

fn level(count: u32) -> u32 {
    count.min(2) + 1
}

unsafe fn names_ready(count: u32) -> bool {
    // SAFETY: Only this executor can update its readiness flags. Looking
    // up already registered functions cannot run PHP code.
    let mut state = unsafe { bindings() };
    let required = level(count);
    if state.names_ready >= required {
        return true;
    }
    if builtin_function(
        r"symfony\component\dependencyinjection\array_keys",
        "array_keys",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\array_pop",
        "array_pop",
    ) && builtin_function(r"symfony\component\dependencyinjection\implode", "implode")
    {
        state.names_ready = required;
        // SAFETY: No callback intervened since reading the request state.
        unsafe { store(state) };
    }
    false
}

#[cold]
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_factory_message(
    result: &mut Zval,
    id: &Zval,
    caller: &Zval,
    factories: &ZendHashTable,
) {
    use crate::values::{dense_buckets, packed};
    use ext_php_rs::types::ZendStr;
    use factory::Key;

    // SAFETY: The internal function runs on the active PHP executor.
    // The first visit at each size must bind the original namespace calls.
    if !unsafe { names_ready(factories.nNumOfElements) } {
        return;
    }
    let Some(id) = id.zend_str() else { return };
    if !caller.is_null() && !caller.is_string() {
        return;
    }
    let caller = caller.zend_str().map(|name| name.as_bytes());
    let bytes = if let Some(items) = dense_buckets(factories) {
        let keys = items.iter().map(|bucket| {
            // SAFETY: The input table roots each string key throughout this
            // immutable traversal. Integer buckets have a null key.
            match unsafe { bucket.key.as_ref() } {
                Some(name) => Key::Name(name.as_bytes()),
                None => Key::Index(bucket.h as i64),
            }
        });
        factory::message(id.as_bytes(), caller, keys)
    } else if let Some(items) = packed(factories) {
        factory::message(
            id.as_bytes(),
            caller,
            (0..items.len()).map(|i| Key::Index(i as i64)),
        )
    } else {
        return;
    };
    result.set_zend_string(ZendStr::new(&bytes, false));
}

#[cfg(test)]
mod tests {
    use super::level;

    #[test]
    fn each_additional_namespace_call_needs_a_first_php_visit() {
        assert_eq!([1, 2, 3, 3, 3], [0, 1, 2, 3, u32::MAX].map(level));
    }
}
