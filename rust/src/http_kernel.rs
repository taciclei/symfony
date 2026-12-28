use ext_php_rs::types::{ZendHashTable, Zval};

use crate::values::lookup_string;

mod attributes;
mod binding;
mod cache_store;
mod chain;
mod coercion;
mod defaults;
mod events;
mod leading;
mod metadata;
mod named;
pub(crate) mod router_listener;
mod surrogate;

pub(crate) use leading::register;

#[unsafe(no_mangle)]
extern "C" fn symfony_replace_exception_status(code: i64) -> bool {
    crate::http_status::replace_on_exception(code)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_kernel_event_required(
    registry: &ZendHashTable,
    cache: &ZendHashTable,
    name: &Zval,
) -> bool {
    let Some(event) = name.zend_str() else {
        return true;
    };
    events::required(event.as_bytes(), || {
        let occupied =
            |table: &ZendHashTable| !table.is_empty() && lookup_string(table, name).is_some();
        occupied(cache) || occupied(registry)
    })
}

/// Both controller reads use a truth test. Map absent and null to false,
/// reserving a null return from the bridge for a scoped PHP lookup. Do not
/// cache the flag because a controller factory may change the request.
#[unsafe(no_mangle)]
extern "C" fn symfony_controller_attribute<'a>(
    attributes: &'a ZendHashTable,
    key: &Zval,
    missing: &'a Zval,
) -> &'a Zval {
    lookup_string(attributes, key)
        .filter(|value| !value.is_null())
        .unwrap_or(missing)
}
