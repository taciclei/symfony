use ext_php_rs::types::{ZendHashTable, Zval};

mod availability;
mod optional;
mod selection;

unsafe extern "C" {
    fn symfony_zend_service_entry(table: *const ZendHashTable, id: *const Zval) -> *const Zval;
}

#[inline]
fn is_container(id: &Zval) -> bool {
    id.zend_str()
        .is_some_and(|s| s.as_bytes() == b"service_container")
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
    let alias = entry(aliases, id);
    if alias.is_some_and(|value| !value.is_string()) {
        return -1;
    }
    i32::from(availability::available(
        id,
        alias,
        initialized_only,
        is_container,
        |key| entry(services, key).is_some(),
        |key| entry(files, key).is_some() || entry(methods, key).is_some(),
    ))
}

// A null target means an immediate service (or two nulls for scoped PHP).
// Otherwise value is a factory, with a null factory selecting Container::make.
// The caller copies both slots before calling back into PHP.
#[repr(C)]
struct ServiceSelection {
    value: *const Zval,
    target: *const Zval,
}

#[inline]
fn entry<'a>(table: &'a ZendHashTable, id: &Zval) -> Option<&'a Zval> {
    if table.nNumOfElements == 0 {
        return None;
    }
    // SAFETY: All callers supply string identifiers or checked string
    // aliases. The lookup borrows one slot without invoking PHP or writing the map.
    unsafe { symfony_zend_service_entry(table, id).as_ref() }
        .map(Zval::dereference)
        .filter(|value| !value.is_null())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_select_service(
    owner: &Zval,
    id: &Zval,
    aliases: &ZendHashTable,
    services: &ZendHashTable,
    factories: &ZendHashTable,
) -> ServiceSelection {
    use selection::Selection;
    use std::ptr::null;

    match selection::select(
        id,
        |key| entry(services, key),
        |key| entry(aliases, key),
        Zval::is_string,
        is_container,
        |key| entry(factories, key),
    ) {
        Selection::Shared(value) => ServiceSelection {
            value,
            target: null(),
        },
        Selection::Container => ServiceSelection {
            value: owner,
            target: null(),
        },
        Selection::Factory(target, value) => ServiceSelection { value, target },
        Selection::Make(target) => ServiceSelection {
            value: null(),
            target,
        },
        Selection::Scoped => ServiceSelection {
            value: null(),
            target: null(),
        },
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_optional_unavailable(
    id: &Zval,
    files: &ZendHashTable,
    methods: &ZendHashTable,
    behavior: i64,
) -> bool {
    optional::unavailable(
        behavior,
        || entry(files, id).is_some(),
        || entry(methods, id).is_some(),
    )
}
