use ext_php_rs::types::{ZendHashTable, Zval};

mod availability;
mod creation;
mod optional;
mod recovery;
mod reset;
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
fn slot<'a>(table: &'a ZendHashTable, id: &Zval) -> Option<&'a Zval> {
    if table.nNumOfElements == 0 {
        return None;
    }
    // SAFETY: All callers supply string identifiers or checked string
    // aliases. The lookup borrows one slot without invoking PHP or writing the map.
    unsafe { symfony_zend_service_entry(table, id).as_ref() }
}

#[inline]
fn entry<'a>(table: &'a ZendHashTable, id: &Zval) -> Option<&'a Zval> {
    slot(table, id)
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

// The Zend bridge copies any selected method before changing the loading
// array. Scoped preserves writes through null references and non-string methods.
#[repr(i32)]
enum Creation {
    Scoped = -1,
    Unavailable = 0,
    File = 1,
    Method = 2,
    Cycle = 3,
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_source(
    id: &Zval,
    loading: &ZendHashTable,
    files: &ZendHashTable,
    methods: &ZendHashTable,
    behavior: i64,
    name: &mut *const Zval,
) -> Creation {
    use creation::Source;

    let guard = slot(loading, id);
    match creation::source(
        guard.is_some(),
        behavior == optional::IGNORE_ON_UNINITIALIZED_REFERENCE,
        || entry(files, id).is_some(),
        || entry(methods, id),
    ) {
        Source::Occupied if guard.is_some_and(|value| !value.dereference().is_null()) => {
            Creation::Cycle
        }
        Source::Occupied => Creation::Scoped,
        Source::Unavailable => Creation::Unavailable,
        Source::File => Creation::File,
        Source::Method(value) if value.is_string() => {
            *name = value;
            Creation::Method
        }
        Source::Method(_) => Creation::Scoped,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_removal(
    id: &Zval,
    services: &ZendHashTable,
    privates: &ZendHashTable,
) -> recovery::Removal {
    recovery::removal(slot(services, id).is_some(), || {
        slot(privates, id).is_some()
    })
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_service_cycle_supported() -> bool {
    use crate::values::builtin_function;

    builtin_function(
        r"symfony\component\dependencyinjection\array_keys",
        "array_keys",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\array_merge",
        "array_merge",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_reset(
    dedicated: bool,
    custom_proxy: bool,
    initialized: bool,
    shutdown: bool,
    accepts_shutdown: bool,
) -> reset::Action {
    reset::action(
        dedicated,
        custom_proxy,
        initialized,
        shutdown,
        accepts_shutdown,
    )
}
