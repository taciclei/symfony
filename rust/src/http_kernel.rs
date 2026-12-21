use ext_php_rs::types::{ZendHashTable, Zval};

use crate::values::lookup_string;

mod attributes;
mod coercion;
mod events;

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
