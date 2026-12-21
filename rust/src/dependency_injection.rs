use ext_php_rs::types::{ZendHashTable, Zval};

use crate::values::lookup_string;

mod availability;

#[inline]
fn present(table: &ZendHashTable, id: &Zval) -> bool {
    !table.is_empty() && lookup_string(table, id).is_some_and(|value| !value.is_null())
}

// Zend lends the original arrays for this call. Returning -1 preserves PHP's
// key conversion and diagnostics when a subclass supplies a non-string alias.
#[unsafe(no_mangle)]
extern "C" fn symfony_service_available(
    id: &Zval,
    aliases: &ZendHashTable,
    services: &ZendHashTable,
    files: &ZendHashTable,
    methods: &ZendHashTable,
    initialized_only: bool,
) -> i32 {
    let alias = if aliases.is_empty() {
        None
    } else {
        lookup_string(aliases, id).filter(|value| !value.is_null())
    };
    if alias.is_some_and(|value| !value.is_string()) {
        return -1;
    }
    i32::from(availability::available(
        id,
        alias,
        initialized_only,
        |key| {
            key.zend_str()
                .is_some_and(|value| value.as_bytes() == b"service_container")
        },
        |key| present(services, key),
        |key| present(files, key) || present(methods, key),
    ))
}
