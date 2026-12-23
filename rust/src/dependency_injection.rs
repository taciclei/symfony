use ext_php_rs::types::{ZendHashTable, Zval};

mod alias_replacement;
mod aliases;
mod argument_validity;
mod array_dump;
mod attribute_targets;
mod auto_aliases;
mod autoconfiguration;
mod autowire_inline;
mod autowiring;
mod availability;
mod build_parameters;
mod callable_services;
mod calls;
mod circular_services;
mod class_resolution;
mod closure_dump;
mod constructor_arguments;
mod constructor_keys;
mod container_header;
mod container_maps;
mod creation;
mod decorator_attributes;
mod decorator_order;
mod decorator_stacks;
mod definition_errors;
mod dumper_builtins;
mod dumper_names;
mod dumper_text;
mod dynamic_factories;
mod env_closure_dump;
mod export;
mod expression_arguments;
mod expression_dump;
mod extension_merge;
mod extension_passes;
mod factory;
mod factory_builder_cycles;
mod factory_class;
mod factory_maps;
mod factory_tables;
mod function_calls;
mod graph_cleanup;
mod hot_path;
mod inheritance;
mod inherited_methods;
mod inline_graph;
mod inline_services;
mod inline_variables;
mod instance_expressions;
mod instance_sharing;
mod instance_statements;
mod invalid;
mod iterator_dump;
mod literal_class;
mod locator;
mod locator_dump;
mod locator_tags;
mod missing_dependencies;
mod named_arguments;
mod no_preload;
mod object_factories;
mod optional;
mod order_constraints;
mod ordering;
mod parameter_block;
mod parameter_dump;
mod parameter_export;
mod parameter_metadata;
mod parameter_resolution;
mod pass_resources;
mod placeholder_values;
mod placeholders;
mod preload_classes;
mod private_references;
mod processor_types;
mod proxy_candidates;
mod proxy_factories;
mod quoting;
mod recovery;
mod reference_analysis;
mod reference_cycles;
mod reference_validity;
mod relative_paths;
mod removal;
mod required_members;
mod required_references;
mod reset;
mod runtime_locators;
mod runtime_receivers;
mod runtime_resolution;
mod runtime_withers;
mod selection;
mod service_accessors;
mod service_bindings;
mod service_blocks;
mod service_calls;
mod service_classes;
mod service_conditionals;
mod service_headers;
mod service_ids;
mod service_includes;
mod service_setup;
mod service_subscribers;
mod simple_roots;
mod special_factories;
mod subscriber_registration;
mod tag_decorators;
mod tagged_iterators;
mod tagged_order;
mod tagged_reset;
mod tagged_services;
mod trivial_instance;
mod unshared_factories;
mod unused_definitions;
mod validity;

// Bound both stack usage and repeated visits to shared subarrays. Any
// reference, hole, object or unfamiliar layout keeps the PHP cloner.
fn scalar_tree(value: &Zval, depth: u8, remaining: &mut u32) -> bool {
    use crate::values::{dense_buckets, packed};

    if value.is_reference() {
        return false;
    }
    let Some(table) = value.array() else {
        return value.is_scalar() || value.is_null();
    };
    if depth == 0 || table.nNumUsed > *remaining {
        return false;
    }
    *remaining -= table.nNumUsed;
    if let Some(items) = packed(table) {
        items.iter().all(|v| scalar_tree(v, depth - 1, remaining))
    } else {
        dense_buckets(table).is_some_and(|entries| {
            entries
                .iter()
                .all(|b| scalar_tree(&b.val, depth - 1, remaining))
        })
    }
}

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

// Keep all pointers borrowed from the current lookup. The bridge copies
// the value or call parameters before any callback can replace the map.
#[unsafe(no_mangle)]
extern "C" fn symfony_locator_row(id: &Zval, map: &ZendHashTable, count: &mut u32) -> *const Zval {
    use locator::Row;
    use std::ptr::null;

    let Some(values) = entry(map, id)
        .and_then(Zval::array)
        .and_then(crate::values::packed)
    else {
        return null();
    };
    match locator::row(values) {
        Row::Inline(value) => value.dereference(),
        Row::Invoke(args) if args.len() <= 4 && !args.iter().any(Zval::is_reference) => {
            *count = args.len() as u32;
            args.as_ptr()
        }
        _ => null(),
    }
}

#[repr(i32)]
enum Located {
    Invoke = 0,
    Shared = 1,
    Container = 2,
    Absent = 3,
}

#[unsafe(no_mangle)]
extern "C" fn symfony_locator_target(
    args: &[Zval; 4],
    public: &ZendHashTable,
    private: &ZendHashTable,
    value: &mut *const Zval,
) -> Located {
    use locator::{Registry, Target};

    let [registry, id, method, load] = args;
    let registry = match registry.zend_str().map(|name| name.as_bytes()) {
        Some(b"services") => Registry::Public,
        Some(b"privates") => Registry::Private,
        None if registry.is_false() => Registry::Unshared,
        _ => return Located::Invoke,
    };
    if !id.is_string()
        || !(method.is_null() || method.is_string())
        || !(load.is_bool() || load.is_string())
    {
        return Located::Invoke;
    }
    match locator::resolve(
        registry,
        is_container(id),
        load.is_string(),
        !method.is_null(),
        |key| match key {
            Registry::Public => entry(public, id),
            Registry::Private => entry(private, id),
            Registry::Unshared => None,
        },
    ) {
        Target::Invoke => Located::Invoke,
        Target::Container => Located::Container,
        Target::Absent => Located::Absent,
        Target::Shared(instance) => {
            *value = instance;
            Located::Shared
        }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_locator_types_supported() -> bool {
    crate::values::builtin_function(
        r"symfony\component\dependencyinjection\argument\array_map",
        "array_map",
    )
}

// No callbacks run during either scan. Never snapshot a reference:
// an earlier method can replace a later tuple, name or shutdown mode.
#[inline]
fn tagged_call(entry: &Zval, shutdown: bool) -> tagged_reset::Call<&Zval> {
    use tagged_reset::{Call, short, tagged};

    if entry.is_reference() {
        return Call::Scoped;
    }
    if let Some(name) = entry.zend_str() {
        return short(name.as_bytes());
    }
    let Some([name, optional, mode]) = entry.array().and_then(crate::values::packed) else {
        return Call::Scoped;
    };
    if !name.is_string() || !optional.is_false() || mode.is_reference() {
        return Call::Scoped;
    }
    if mode.is_null() {
        tagged(name, None, shutdown)
    } else if let Some(mode) = mode.zend_str() {
        tagged(name, Some(mode.as_bytes()), shutdown)
    } else {
        Call::Scoped
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tagged_reset(result: &mut Zval, methods: &Zval, shutdown: bool) -> bool {
    use crate::registry::copy;
    use tagged_reset::{Batch, Call, batch};

    let Some(entries) = methods.array().and_then(crate::values::packed) else {
        return false;
    };
    let calls = entries.iter().map(|entry| tagged_call(entry, shutdown));
    match batch(calls.clone()) {
        Batch::Scoped => return false,
        Batch::Original => *result = copy(methods),
        Batch::Build(count) => {
            let mut list = ZendHashTable::with_capacity(count as u32);
            for (entry, call) in entries.iter().zip(calls) {
                let target = match call {
                    Call::Keep => entry,
                    Call::Name(name) => name,
                    Call::Skip => continue,
                    Call::Scoped => return false,
                };
                if list.push(copy(target)).is_err() {
                    return false;
                }
            }
            result.set_hashtable(list);
        }
    }
    true
}

// No borrowed slot survives a write to the loading chain or a PHP call.
#[unsafe(no_mangle)]
extern "C" fn symfony_factory_select(
    id: &Zval,
    factories: &ZendHashTable,
    loading: &ZendHashTable,
    value: &mut *const Zval,
) -> i32 {
    use factory::Selection;

    match factory::select(entry(factories, id), || {
        slot(loading, id).map(|guard| !guard.dereference().is_null())
    }) {
        Selection::Scoped => 0,
        Selection::Cycle => 1,
        Selection::Invoke(selected) => {
            *value = selected;
            2
        }
    }
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_factory_cycle_supported() -> bool {
    use crate::values::builtin_function;

    builtin_function(r"symfony\contracts\service\array_values", "array_values")
        && builtin_function(r"symfony\contracts\service\array_search", "array_search")
}

#[unsafe(no_mangle)]
extern "C" fn symfony_factory_nullable(formatted: &Zval, nullable: bool) -> bool {
    formatted
        .zend_str()
        .is_some_and(|name| factory::prefix_nullable(name.as_bytes(), nullable))
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_factory_names_supported() -> bool {
    use crate::values::builtin_function;

    builtin_function(
        r"symfony\component\dependencyinjection\array_keys",
        "array_keys",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\array_pop",
        "array_pop",
    ) && builtin_function(r"symfony\component\dependencyinjection\implode", "implode")
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_factory_message(
    result: &mut Zval,
    id: &Zval,
    caller: &Zval,
    factories: &ZendHashTable,
) {
    use crate::values::{dense_buckets, packed};
    use ext_php_rs::types::ZendStr;
    use factory::Key;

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

#[inline]
fn percent(bytes: &[u8]) -> Option<usize> {
    if bytes.len() < 32 {
        bytes.iter().position(|&b| b == b'%')
    } else {
        memchr::memchr(b'%', bytes)
    }
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_builtins() -> bool {
    use crate::values::builtin_function;

    builtin_function(
        r"symfony\component\dependencyinjection\parameterbag\preg_match",
        "preg_match",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\parameterbag\preg_replace_callback",
        "preg_replace_callback",
    )
}

// No PHP callable runs until all slices of the borrowed string have been
// consumed. An empty suffix is retained so the array always has odd length.
#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_tokens(result: &mut Zval, text: &ext_php_rs::types::ZendStr) {
    use ext_php_rs::types::ZendStr;

    fn part(bytes: &[u8]) -> Zval {
        let mut item = Zval::new();
        item.set_zend_string(ZendStr::new(bytes, false));
        item
    }

    let Some(mut token) = placeholders::next(text.as_bytes()) else {
        result.set_bool(false);
        return;
    };
    if token.whole() {
        result.set_zend_string(ZendStr::new(token.name, false));
        return;
    }

    let mut parts = ZendHashTable::with_capacity(8);
    loop {
        if parts.len() >= 256
            || parts.push(part(token.literal)).is_err()
            || parts.push(part(token.name)).is_err()
        {
            return;
        }
        match placeholders::next(token.tail) {
            Some(next) => token = next,
            None => {
                if parts.push(part(token.tail)).is_ok() {
                    result.set_hashtable(parts);
                }
                return;
            }
        }
    }
}

#[inline]
fn percent_count(bytes: &[u8]) -> usize {
    if bytes.len() < 32 {
        bytes.iter().filter(|&&b| b == b'%').count()
    } else {
        memchr::memchr_iter(b'%', bytes).count()
    }
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_replace_supported() -> bool {
    crate::values::builtin_function(
        r"symfony\component\dependencyinjection\parameterbag\str_replace",
        "str_replace",
    )
}

unsafe extern "C" {
    fn symfony_zend_output_buffer(
        output: *mut Zval,
        capacity: usize,
    ) -> *mut std::mem::MaybeUninit<u8>;
}

// Zero means reuse the original string. A replacement always has at
// least one byte. No Zend allocation is needed until the first change.
#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_percent(
    output: *mut Zval,
    text: &ext_php_rs::types::ZendStr,
    escape: bool,
) -> usize {
    let Some(change) = quoting::Change::find(text.as_bytes(), escape) else {
        return 0;
    };
    let capacity = change.capacity();
    // SAFETY: The caller supplies a fresh output slot. The bridge rejects
    // oversized allocations and never calls user code.
    let buffer = unsafe { symfony_zend_output_buffer(output, capacity) };
    if buffer.is_null() {
        return usize::MAX;
    }
    // SAFETY: The new Zend string has capacity bytes plus a terminator.
    // The caller sets its length and terminator before publishing the value.
    change.write(unsafe { std::slice::from_raw_parts_mut(buffer, capacity) })
}

fn fresh_list(values: &ZendHashTable) -> bool {
    values.nInternalPointer == 0 && values.nNextFreeElement == values.nNumUsed.into()
}

// Each call to addMethodCall() constructs a new list. Only reuse a list
// whose values, cursor and append index are indistinguishable from that
// result. Nested argument arrays keep their own cursors and references.
fn normalize_calls(input: &Zval) -> Option<Zval> {
    use crate::registry::copy;
    use calls::Row;

    let source = input.array()?;
    let entries = crate::values::packed(source)?;
    let mut list = (!fresh_list(source)).then(|| ZendHashTable::with_capacity(source.nNumUsed));
    for (index, entry) in entries.iter().enumerate() {
        let tuple = entry.array()?;
        let fields = crate::values::packed(tuple)?;
        let [name, args, rest @ ..] = fields else {
            return None;
        };
        if !args.is_array() || !name.is_string() {
            return None;
        }
        let clone = match rest.first() {
            Some(v) if v.is_true() => true,
            Some(v) if !v.is_false() && !v.is_null() => return None,
            _ => false,
        };
        let shape = calls::row(
            name.zend_str()?.as_bytes(),
            clone,
            fields.len(),
            !entry.is_reference() && fresh_list(tuple),
        )?;
        if shape == Row::Reuse && list.is_none() {
            continue;
        }
        if list.is_none() {
            let mut prefix = ZendHashTable::with_capacity(source.nNumUsed);
            for earlier in &entries[..index] {
                prefix.push(copy(earlier)).ok()?;
            }
            list = Some(prefix);
        }
        let call = if shape == Row::Reuse {
            copy(entry)
        } else {
            let mut row = ZendHashTable::with_capacity(2 + u32::from(clone));
            row.push(copy(name)).ok()?;
            row.push(copy(args)).ok()?;
            if shape == Row::Triple {
                row.push(true).ok()?;
            }
            let mut output = Zval::new();
            output.set_hashtable(row);
            output
        };
        list.as_mut()?.push(call).ok()?;
    }
    let Some(list) = list else {
        return Some(copy(input));
    };
    let mut result = Zval::new();
    result.set_hashtable(list);
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_definition_calls(output: &mut Zval, input: &Zval) {
    if let Some(value) = normalize_calls(input) {
        *output = value;
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_definition_first(
    name: &ext_php_rs::types::ZendStr,
    method: &ext_php_rs::types::ZendStr,
) -> bool {
    std::ptr::eq(name, method) || name.as_bytes() == method.as_bytes()
}

unsafe extern "C" {
    fn symfony_zend_remove_call(result: *mut Zval, calls: *const ZendHashTable, index: usize);
}

// Packed lists may have holes after unset(). Their indices are observable
// through getMethodCalls() and must survive subsequent removals.
#[unsafe(no_mangle)]
extern "C" fn symfony_definition_scan(
    result: &mut Zval,
    calls: &ZendHashTable,
    slots: *const Zval,
    method: &ext_php_rs::types::ZendStr,
    remove: bool,
) -> i32 {
    use ext_php_rs::flags::DataType;
    // SAFETY: Zend passes a nonempty packed table. Its used range includes
    // deleted slots whose type is IS_UNDEF. Only a separate copy is modified.
    let entries = unsafe { std::slice::from_raw_parts(slots, calls.nNumUsed as usize) };
    let names = entries.iter().enumerate().filter_map(|(index, entry)| {
        if !entry.is_array() && matches!(entry.get_type(), DataType::Undef) {
            return None;
        }
        let name = entry
            .array()
            .and_then(crate::values::packed)
            .and_then(|fields| fields.first())
            .and_then(Zval::zend_str);
        Some((index, name.map(|s| s.as_bytes())))
    });
    calls::scan(names, method.as_bytes(), |index| {
        if remove {
            // SAFETY: The caller holds the entire input alive, so deleting a
            // row from the duplicate cannot release its last reference.
            unsafe { symfony_zend_remove_call(result, calls, index) };
        }
        remove
    })
    .map_or(-1, i32::from)
}

unsafe extern "C" {
    fn symfony_zend_export_false(value: *const Zval) -> i32;
    fn symfony_zend_export_insert(
        output: *mut ZendHashTable,
        name: *const u8,
        length: usize,
        value: *const Zval,
    );
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_export_builtins(argument: bool) -> bool {
    use crate::values::builtin_function;
    if argument {
        builtin_function(
            r"symfony\component\dependencyinjection\argument\strrpos",
            "strrpos",
        ) && builtin_function(
            r"symfony\component\dependencyinjection\argument\substr",
            "substr",
        )
    } else {
        builtin_function(r"symfony\component\dependencyinjection\strrpos", "strrpos")
            && builtin_function(r"symfony\component\dependencyinjection\substr", "substr")
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_export_fields(
    result: &mut Zval,
    properties: &ZendHashTable,
    kind: u8,
) -> bool {
    use export::Kind;

    let kind = match kind {
        0 => Kind::Definition,
        1 => Kind::Reference,
        2 => Kind::Alias,
        3 => Kind::Argument,
        _ => return false,
    };
    let Some(fields) = crate::values::dense_buckets(properties) else {
        return false;
    };
    let mut output = None;
    for bucket in fields {
        // SAFETY: The caller roots this PHP array throughout the immutable scan.
        // Dynamic integer properties need the PHP key coercion path.
        let Some(key) = (unsafe { bucket.key.as_ref() }) else {
            return false;
        };
        let value = bucket.val.dereference();
        let omit = match kind {
            Kind::Definition | Kind::Alias if value.is_null() || value.is_false() => true,
            Kind::Definition | Kind::Alias if value.is_true() => false,
            Kind::Definition | Kind::Alias if value.is_array() => {
                value.array().is_some_and(|a| a.nNumOfElements == 0)
            }
            Kind::Definition | Kind::Alias if value.is_string() => value
                .zend_str()
                .is_some_and(|s| matches!(s.as_bytes(), b"" | b"0")),
            Kind::Definition | Kind::Alias => {
                // SAFETY: The bridge declines any conversion that can call PHP.
                match unsafe { symfony_zend_export_false(value) } {
                    0 => false,
                    1 => true,
                    _ => return false,
                }
            }
            Kind::Reference => value.long() == Some(1),
            Kind::Argument => value.is_null(),
        };
        if let Some(name) = kind.field(key.as_bytes(), omit) {
            let table = output
                .get_or_insert_with(|| ZendHashTable::with_capacity(properties.nNumUsed.min(8)));
            // SAFETY: Zend copies the borrowed name and increments the value's
            // reference count. Overwritten fields are still rooted by the input.
            unsafe { symfony_zend_export_insert(&mut **table, name.as_ptr(), name.len(), value) };
        }
    }
    if let Some(output) = output {
        result.set_hashtable(output);
    }
    true
}

unsafe extern "C" {
    fn symfony_zend_inherit_append(output: *mut ZendHashTable, value: *const Zval) -> bool;
    fn symfony_zend_inherit_write(
        output: *mut ZendHashTable,
        key: *const ext_php_rs::ffi::zend_string,
        index: u64,
        replace: bool,
        value: *const Zval,
    ) -> bool;
}

// The three namespaced calls in the PHP loop are nested. Binding substr
// implies the prefix and numeric tests have also run.
#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_inherit_builtins(bound: i32, needed: i32) -> bool {
    use crate::values::builtin_function;
    (bound >= 1
        || builtin_function(
            r"symfony\component\dependencyinjection\compiler\is_numeric",
            "is_numeric",
        ))
        && (needed < 2
            || bound >= 2
            || builtin_function(
                r"symfony\component\dependencyinjection\compiler\str_starts_with",
                "str_starts_with",
            ))
        && (needed < 3
            || builtin_function(
                r"symfony\component\dependencyinjection\compiler\substr",
                "substr",
            ))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_inherit_fields(
    output: &mut ZendHashTable,
    child: &ZendHashTable,
    packed: *const Zval,
    mixed: *const ext_php_rs::ffi::Bucket,
    properties: bool,
) -> i32 {
    use ext_php_rs::flags::DataType;
    use inheritance::Argument;

    // SAFETY: Zend owns a separate working copy. Writes reject references
    // at the destination and cannot release the only copy of an object.
    let append = |out: &mut ZendHashTable, value: &Zval| unsafe {
        symfony_zend_inherit_append(out, value.dereference())
    };
    let mut needed = if properties { 0 } else { 1 };
    let holes = child.nNumUsed != child.nNumOfElements;
    let len = child.nNumUsed as usize;
    if !packed.is_null() {
        // SAFETY: The bridge exposes the used range of this nonempty packed
        // array. Deleted entries are skipped before inspecting their values.
        let values = unsafe { std::slice::from_raw_parts(packed, len) };
        for (index, value) in values.iter().enumerate() {
            if holes && matches!(value.get_type(), DataType::Undef) {
                continue;
            }
            let ok = if properties {
                // SAFETY: A packed property index survives PHP string coercion.
                unsafe {
                    symfony_zend_inherit_write(
                        output,
                        std::ptr::null(),
                        index as u64,
                        false,
                        value.dereference(),
                    )
                }
            } else {
                append(output, value)
            };
            if !ok {
                return -1;
            }
        }
        return needed;
    }
    // SAFETY: For mixed arrays Zend supplies the corresponding bucket
    // range. A deleted bucket has no live string key or value.
    let fields = unsafe { std::slice::from_raw_parts(mixed, len) };
    for field in fields {
        if holes && matches!(field.val.get_type(), DataType::Undef) {
            continue;
        }
        let mut key = field.key.cast_const();
        let mut index = field.h;
        let mut replace = false;
        if !properties {
            // SAFETY: The child array roots each string through the entire scan.
            let bytes = unsafe { key.as_ref() }.map(|s| s.as_bytes());
            match inheritance::argument(bytes) {
                Some(Argument::Append) => {
                    if !append(output, &field.val) {
                        return -1;
                    }
                    continue;
                }
                Some(Argument::Replace(n)) => {
                    needed = 3;
                    key = std::ptr::null();
                    index = n as u64;
                    replace = true;
                }
                Some(Argument::Named) => needed = needed.max(2),
                None => return -1,
            }
        }
        // SAFETY: The borrowed key and value remain rooted by the child.
        if !unsafe {
            symfony_zend_inherit_write(output, key, index, replace, field.val.dereference())
        } {
            return -1;
        }
    }
    needed
}

unsafe extern "C" {
    fn symfony_zend_alias_id(alias: *const Zval, check_deprecation: bool) -> *const Zval;
}

#[unsafe(no_mangle)]
extern "C" fn symfony_resolve_definition(
    aliases: &ZendHashTable,
    id: &Zval,
    compiler: bool,
) -> *const Zval {
    use aliases::Link;
    aliases::resolve(
        id,
        |name, first| {
            let Some(alias) = slot(aliases, name) else {
                return Link::End;
            };
            // SAFETY: The live map roots every ordinary alias and its string slot.
            // The bridge declines lazy objects and user code before any read.
            let target = unsafe { symfony_zend_alias_id(alias, compiler && first).as_ref() };
            target.map_or(Link::Defer, Link::Target)
        },
        // The same field address necessarily has the same next link. Equal
        // strings at different addresses converge on the same slot one hop later.
        |a, b| std::ptr::eq(a, b),
    )
    .map_or(std::ptr::null(), std::ptr::from_ref)
}

unsafe extern "C" {
    fn symfony_zend_reference_id(
        value: *const Zval,
        behavior: *mut i64,
        typed: *mut bool,
    ) -> *const Zval;
    fn symfony_zend_reference_available(definition: *const Zval) -> i32;
    fn symfony_zend_nullable_inner(definition: *const Zval, id: *const Zval) -> i32;
    fn symfony_zend_reference_entries(
        array: *const ZendHashTable,
        mixed: *mut *const ext_php_rs::ffi::Bucket,
    ) -> *const Zval;
    fn symfony_zend_reference_write(
        result: *mut Zval,
        source: *const ZendHashTable,
        key: *const ext_php_rs::ffi::zend_string,
        index: u64,
        value: *const Zval,
    );
    fn symfony_zend_reference_list(result: *mut Zval, source: *const ZendHashTable);
}

struct ReferenceWalk<'a> {
    definitions: &'a ZendHashTable,
    aliases: &'a ZendHashTable,
    current: &'a Zval,
    root: u8,
    used_list: bool,
}

enum Processed {
    Keep,
    Replace(Zval),
    Ignore,
}

impl ReferenceWalk<'_> {
    fn reference(&self, value: &Zval) -> Option<Processed> {
        use invalid::Action;
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: The source array owns the reference. The bridge only reads
        // initialized fields of ordinary Reference and TypedReference objects.
        let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref()? };
        let available = if let Some(definition) = entry(self.definitions, id) {
            // SAFETY: The builder roots the definition. A custom hasTag must run in PHP.
            match unsafe { symfony_zend_reference_available(definition) } {
                0 => false,
                1 => true,
                _ => return None,
            }
        } else {
            entry(self.aliases, id).is_some()
        };
        let mut nullable_inner = false;
        if !available {
            let owner = entry(self.definitions, self.current)?;
            // SAFETY: Both objects are still live and no application code runs.
            nullable_inner = match unsafe { symfony_zend_nullable_inner(owner, id) } {
                0 => false,
                1 => true,
                _ => return None,
            };
        }
        match invalid::reference(available, nullable_inner, behavior, typed) {
            Action::Keep => Some(Processed::Keep),
            Action::Null => Some(Processed::Replace(Zval::null())),
            Action::Ignore => Some(Processed::Ignore),
            // The original PHP branch can register a new errored definition.
            Action::RuntimeError => None,
        }
    }

    fn array(&mut self, source: &ZendHashTable, depth: u8, outer: bool) -> Option<Processed> {
        use ext_php_rs::flags::DataType;
        use invalid::Ignore;

        // A deeper subtree can resume at the normal PHP recursion boundary.
        if depth >= 48 {
            return None;
        }
        let mut result = Zval::null();
        let mut mixed = std::ptr::null();
        // SAFETY: The bridge supplies exactly one storage layout for this
        // live table. Mutations below are made in a separate Zend array.
        let packed = unsafe { symfony_zend_reference_entries(source, &mut mixed) };
        let holes = source.nNumUsed != source.nNumOfElements;
        let mut sequential = true;
        let mut position = 0;
        for i in 0..source.nNumUsed as usize {
            // SAFETY: Both storage layouts have nNumUsed slots. A deleted
            // bucket has no live key and must be skipped before reading it.
            let (value, key, index) = unsafe {
                if packed.is_null() {
                    let field = &*mixed.add(i);
                    if holes && matches!(field.val.get_type(), DataType::Undef) {
                        continue;
                    }
                    (&field.val, field.key.cast_const(), field.h)
                } else {
                    let item = &*packed.add(i);
                    if holes && matches!(item.get_type(), DataType::Undef) {
                        continue;
                    }
                    (item, std::ptr::null(), i as u64)
                }
            };
            sequential &= key.is_null() && index == position;
            position += 1;
            if value.is_reference() {
                return None;
            }
            let change = if let Some(array) = value.array() {
                self.array(array, depth + 1, false)?
            } else if value.is_object() {
                self.reference(value)?
            } else {
                continue;
            };
            let replacement = match change {
                Processed::Keep => continue,
                Processed::Replace(new) => Some(new),
                Processed::Ignore => match invalid::ignored(self.root, depth) {
                    Ignore::Remove => None,
                    Ignore::Propagate => return Some(Processed::Ignore),
                    Ignore::Null => Some(Zval::null()),
                },
            };
            // SAFETY: On the first write Zend duplicates the source. The
            // original roots the old value even if a later item needs PHP.
            unsafe {
                symfony_zend_reference_write(
                    &mut result,
                    source,
                    key,
                    index,
                    replacement
                        .as_ref()
                        .map_or(std::ptr::null(), std::ptr::from_ref),
                )
            };
        }
        if sequential {
            self.used_list = true;
            // PHP only writes a nested array back when its contents differ.
            if outer || result.is_array() {
                // SAFETY: The helper applies array_values to the working copy.
                unsafe { symfony_zend_reference_list(&mut result, source) };
            }
        }
        Some(if result.is_array() {
            Processed::Replace(result)
        } else {
            Processed::Keep
        })
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_reference_skip(
    synthetic: bool,
    abstract_service: bool,
    excluded: bool,
    pristine: bool,
) -> bool {
    invalid::skip(synthetic, abstract_service, excluded, pristine)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_invalid_lists_builtin() -> bool {
    crate::values::builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_values",
        "array_values",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_invalid_references(
    output: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
    current: &Zval,
    values: &ZendHashTable,
    root: u8,
    depth: u8,
    used_list: &mut bool,
) -> bool {
    let mut walk = ReferenceWalk {
        definitions,
        aliases,
        current,
        root,
        used_list: false,
    };
    match walk.array(values, depth, true) {
        None => return false,
        Some(Processed::Keep) => {}
        Some(Processed::Replace(new)) => *output = new,
        Some(Processed::Ignore) => output.set_bool(false),
    }
    *used_list = walk.used_list;
    true
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_autowire_builtins(kind: u8) -> bool {
    use crate::values::builtin_function;
    macro_rules! compiler {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\compiler\", $name),
                $name,
            )
        };
    }
    macro_rules! attribute {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\attribute\", $name),
                $name,
            )
        };
    }
    match kind {
        0 => {
            compiler!("str_contains")
                && compiler!("explode")
                && compiler!("array_diff")
                && compiler!("sort")
                && compiler!("implode")
        }
        1 => {
            attribute!("preg_replace")
                && attribute!("ucwords")
                && attribute!("str_replace")
                && attribute!("lcfirst")
        }
        2 | 3 => compiler!("preg_match"),
        4 => {
            compiler!("preg_replace")
                && compiler!("ucwords")
                && compiler!("str_replace")
                && compiler!("lcfirst")
        }
        _ => false,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_autowire_name(
    out: &mut Zval,
    input: &ext_php_rs::types::ZendStr,
    target: bool,
) -> bool {
    let bytes = input.as_bytes();
    let output = if target {
        autowiring::target(bytes)
    } else if let Some(result) = autowiring::filtered(bytes) {
        result
    } else {
        return false;
    };
    if matches!(output, std::borrow::Cow::Borrowed(slice) if slice.len() == bytes.len()) {
        return true;
    }
    out.set_zend_string(ext_php_rs::types::ZendStr::new(output.as_ref(), false));
    false
}

#[unsafe(no_mangle)]
extern "C" fn symfony_autowire_alias(
    input: &ext_php_rs::types::ZendStr,
    ty: &mut usize,
    name: &mut usize,
) -> bool {
    let Some((service, argument)) = autowiring::alias(input.as_bytes()) else {
        return false;
    };
    *ty = service.len();
    *name = argument.len();
    true
}

#[unsafe(no_mangle)]
extern "C" fn symfony_autowire_common(
    aliases: &ZendHashTable,
    types: &ZendHashTable,
    prefix: &ext_php_rs::types::ZendStr,
    suffix: &ext_php_rs::types::ZendStr,
) -> *const Zval {
    let Some(list) = crate::values::packed(types) else {
        return std::ptr::null();
    };
    autowiring::common(
        list.iter().map(|v| v.zend_str().map(|s| s.as_bytes())),
        prefix.as_bytes(),
        suffix.as_bytes(),
        |key| {
            // SAFETY: The builder roots the immutable alias map. Missing entries,
            // including integer keys, return to PHP without any callback.
            let alias = unsafe {
                ext_php_rs::ffi::zend_hash_str_find(aliases, key.as_ptr().cast(), key.len())
                    .as_ref()?
            };
            // SAFETY: The bridge declines overridden or lazy aliases. The string
            // is owned by the alias object and remains live until Zend copies it.
            let value = unsafe { symfony_zend_alias_id(alias, false).as_ref()? };
            Some((value.zend_str()?.as_bytes(), std::ptr::from_ref(value)))
        },
    )
    .unwrap_or(std::ptr::null())
}

unsafe extern "C" {
    fn symfony_zend_rule_position(rules: &ZendHashTable, key: &ext_php_rs::types::ZendStr) -> u32;
    fn symfony_zend_rule_type(
        class: *mut *const std::ffi::c_void,
        interface: *mut u32,
    ) -> *const ext_php_rs::types::ZendStr;
    fn symfony_zend_rule_result(
        out: &mut Zval,
        rules: &ZendHashTable,
        order: *const u32,
        len: usize,
        wrap: bool,
    ) -> bool;
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_rule_functions(operation: u8) -> bool {
    use crate::values::builtin_function;
    macro_rules! compiler {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\compiler\", $name),
                $name,
            )
        };
    }
    // Keep the operation numbers in sync with autoconfigure_operation.
    match operation {
        0 => {
            compiler!("class_implements")
                && compiler!("class_parents")
                && compiler!("strtolower")
                && compiler!("array_intersect_key")
        }
        1 => compiler!("array_map"),
        2 => {
            compiler!("class_parents")
                && compiler!("class_implements")
                && compiler!("uasort")
                && compiler!("array_values")
        }
        _ => false,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_select_rules(
    out: &mut Zval,
    rules: &ZendHashTable,
    candidates: &ZendHashTable,
    types: &ZendHashTable,
    mut class: *const std::ffi::c_void,
) -> bool {
    use crate::values::{dense_buckets, packed};
    use autoconfiguration::{Matches, Names};
    use ext_php_rs::ffi::zend_hash_str_find;
    let Some(keys) = dense_buckets(candidates) else {
        return false;
    };
    let mut matches = Matches::default();
    let mut insert = |key: &ext_php_rs::types::ZendStr| {
        // SAFETY: The caller keeps the registration map and key alive throughout the lookup.
        let position = unsafe { symfony_zend_rule_position(rules, key) };
        if position != u32::MAX {
            matches.push(position);
        }
    };
    for item in keys {
        // SAFETY: The slice contains only live buckets. PHP handles integer keys.
        let Some(key) = (unsafe { item.key.as_ref() }) else {
            return false;
        };
        insert(key);
    }
    let mut names = Names::new();
    let mut interface = 0;
    // SAFETY: The bridge walks the interfaces and parent chain of a linked
    // class. These names remain alive throughout the current request.
    while let Some(name) = unsafe { symfony_zend_rule_type(&mut class, &mut interface).as_ref() } {
        let lower = names.fold(name.as_bytes());
        // SAFETY: The temporary bytes are only used for this lookup and the
        // type index roots the returned list for the rest of the scan.
        let Some(list) =
            (unsafe { zend_hash_str_find(types, lower.as_ptr().cast(), lower.len()).as_ref() })
        else {
            continue;
        };
        let Some(entries) = list.array().and_then(packed) else {
            return false;
        };
        for entry in entries {
            let Some(key) = entry.zend_str() else {
                return false;
            };
            insert(key);
        }
    }
    let order = matches.ordered();
    // SAFETY: The original map has not changed. Zend checks the slots and
    // copies the live keys and values before this call returns.
    unsafe { symfony_zend_rule_result(out, rules, order.as_ptr(), order.len(), false) }
}

// The original rows stay rooted by the packed table for the entire sort.
unsafe extern "C" {
    fn symfony_zend_rule_depth(name: &ext_php_rs::types::ZendStr) -> u32;
    fn symfony_zend_ordered_rule_tags(
        out: &mut Zval,
        tags: &ZendHashTable,
        ranks: *const u64,
        length: usize,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_sort_rule_tags(out: &mut Zval, tags: &ZendHashTable) -> bool {
    use crate::values::packed;
    let Some(rows) = packed(tags) else {
        return false;
    };
    let mut local = [0; 16];
    let mut large;
    let ranks = if rows.len() <= local.len() {
        &mut local[..rows.len()]
    } else {
        large = vec![0; rows.len()];
        large.as_mut_slice()
    };
    if !autoconfiguration::order_tags(ranks, |index| {
        let [name, _] = rows[index].array().and_then(packed)? else {
            return None;
        };
        let name = name.zend_str()?;
        // SAFETY: Lookup only inspects linked classes. No autoloader or
        // user handler can mutate the rows during the scan.
        let depth = unsafe { symfony_zend_rule_depth(name) };
        (depth != u32::MAX).then_some(depth)
    }) {
        return false;
    }
    // SAFETY: Each low word is an index of the original packed table.
    // Zend copies each row before the temporary rank storage goes away.
    unsafe { symfony_zend_ordered_rule_tags(out, tags, ranks.as_ptr(), ranks.len()) };
    true
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_attribute_builtins(lookup: bool) -> bool {
    use crate::values::builtin_function;
    macro_rules! compiler {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\compiler\", $name),
                $name,
            )
        };
    }
    if lookup {
        compiler!("class_exists") && compiler!("get_parent_class")
    } else {
        compiler!("lcfirst")
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_attribute_targets(names: &ZendHashTable) -> i32 {
    let Some(list) = crate::values::packed(names) else {
        return -1;
    };
    attribute_targets::Targets::from_names(
        list.iter()
            .map(|value| value.zend_str().map(|name| name.as_bytes())),
    )
    .map_or(-1, |targets| i32::from(targets.bits()))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_accept_attribute(
    automatic: bool,
    recursive: bool,
    abstract_service: bool,
    tags: &ZendHashTable,
) -> bool {
    let tagged = |name: &[u8]| {
        // SAFETY: A string lookup cannot invoke a user handler. The tags array
        // roots both the entry and any reference to its current value.
        unsafe {
            ext_php_rs::ffi::zend_hash_str_find(tags, name.as_ptr().cast(), name.len()).as_ref()
        }
        .is_some_and(|value| !value.dereference().is_null())
    };
    let excluded = automatic && recursive && abstract_service && tagged(b"container.excluded");
    let ignored = automatic && tagged(b"container.ignore_attributes");
    attribute_targets::accepts(automatic, recursive, abstract_service, excluded, ignored)
}

unsafe extern "C" {
    fn symfony_zend_attribute_ancestor(
        class: *mut *const std::ffi::c_void,
    ) -> *const ext_php_rs::types::ZendStr;
    fn symfony_zend_attribute_entry(
        table: &ZendHashTable,
        name: *const ext_php_rs::types::ZendStr,
    ) -> *const Zval;
}

#[unsafe(no_mangle)]
extern "C" fn symfony_attribute_path(
    table: &ZendHashTable,
    requested: &ext_php_rs::types::ZendStr,
    mut class: *const std::ffi::c_void,
    pending: *mut *const ext_php_rs::types::ZendStr,
    capacity: usize,
    hit: &mut *const Zval,
) -> i32 {
    use attribute_targets::lookup;
    use ext_php_rs::types::ZendStr;
    // SAFETY: Zend supplies a writable, zero-initialized pointer array of
    // capacity slots and retains the map until the entire traversal ends.
    let slots = unsafe { std::slice::from_raw_parts_mut(pending, capacity) };
    let ancestors = std::iter::from_fn(|| {
        // SAFETY: The bridge only follows parents of already linked classes.
        let ptr = unsafe { symfony_zend_attribute_ancestor(&mut class) };
        (!ptr.is_null()).then_some(ptr)
    });
    let result = lookup(
        requested as *const ZendStr,
        ancestors,
        // SAFETY: Only the requested name and linked class names are visited.
        |a, b| a == b || unsafe { (*a).as_bytes() == (*b).as_bytes() },
        |key| {
            // SAFETY: Names live throughout the request. Only a borrowed slot
            // is returned, and PHP copies its value before changing the map.
            let value = unsafe { symfony_zend_attribute_entry(table, key) };
            (!value.is_null()).then_some(value)
        },
        slots,
    );
    let Some((length, value)) = result else {
        return -1;
    };
    *hit = value.unwrap_or(std::ptr::null());
    i32::try_from(length).unwrap_or(-1)
}

impl validity::TagValue for Zval {
    #[inline]
    fn scalar_or_null(&self) -> bool {
        self.is_null() || self.is_string() || self.is_long() || self.is_bool() || self.is_double()
    }

    #[inline]
    fn all_children(&self, mut visit: impl FnMut(&Self) -> bool) -> bool {
        use crate::values::{dense_buckets, packed};
        if self.is_reference() {
            return false;
        }
        let Some(values) = self.array() else {
            return false;
        };
        if let Some(items) = packed(values) {
            return items.iter().all(visit);
        }
        dense_buckets(values).is_some_and(|items| items.iter().all(|entry| visit(&entry.val)))
    }
}

#[inline]
fn definition_leaf(value: &Zval, allow_typed: bool, allow_inner: bool) -> bool {
    if value.is_reference() {
        return false;
    }
    if validity::TagValue::scalar_or_null(value) {
        // AbstractRecursivePass evaluates !$value before skipping scalars.
        // A nested NaN can trigger PHP's boolean conversion warning.
        return !value.double().is_some_and(f64::is_nan);
    }
    if !value.is_object() {
        return false;
    }
    let mut behavior = 0;
    let mut typed = false;
    // SAFETY: The current graph roots the receiver. The bridge recognizes
    // only ordinary Reference and TypedReference instances without callbacks.
    let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
    id.is_some_and(|id| {
        allow_inner
            || id
                .zend_str()
                .is_some_and(|name| name.as_bytes() != b".inner")
    }) && (allow_typed || !typed)
}

impl factory_class::Value for Zval {
    #[inline]
    fn leaf(&self) -> bool {
        definition_leaf(self, true, true)
    }

    #[inline]
    fn every_child(&self, visit: impl FnMut(&Self) -> bool) -> bool {
        validity::TagValue::all_children(self, visit)
    }
}

// setMethodCalls() rebuilds its rows. Even when no receiver needs a class,
// a sparse list or a noncanonical clone flag must still be normalized.
fn unchanged_calls(value: &Zval, check: impl Fn(&Zval) -> bool) -> bool {
    use crate::values::packed;
    let Some(list) = value.array() else {
        return false;
    };
    if list.is_empty() {
        // The Zend bridge checked the cursor and next key of an empty list.
        return true;
    }
    fresh_list(list)
        && packed(list).is_some_and(|entries| {
            entries.iter().all(|entry| {
                if entry.is_reference() {
                    return false;
                }
                let Some(row) = entry.array().filter(|row| fresh_list(row)) else {
                    return false;
                };
                let Some([name, args, rest @ ..]) = packed(row) else {
                    return false;
                };
                let clone = rest
                    .first()
                    .is_some_and(|flag| !flag.is_reference() && flag.is_true());
                !name.is_reference()
                    && name.zend_str().is_some_and(|name| {
                        calls::row(name.as_bytes(), clone, 2 + rest.len(), true)
                            == Some(calls::Row::Reuse)
                    })
                    && args.is_array()
                    && check(args)
            })
        })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_resolve_factory_class(
    out: &mut Zval,
    factory: &Zval,
    class: &Zval,
    arguments: &Zval,
    properties: &Zval,
    calls: &Zval,
    configurator: &Zval,
) {
    use crate::registry::copy;
    use factory_class::{Resolution, Value};

    let pair = if factory.is_null() {
        None
    } else {
        let Some(array) = factory.array().filter(|list| fresh_list(list)) else {
            return;
        };
        let Some([receiver, method]) = crate::values::packed(array) else {
            return;
        };
        if !receiver.leaf() || !method.is_string() || method.is_reference() {
            return;
        }
        Some(((!receiver.is_null()).then_some(receiver), method))
    };
    let action = factory_class::resolve(pair, class.is_string().then_some(class), || {
        factory_class::unchanged(arguments)
            && factory_class::unchanged(properties)
            && unchanged_calls(calls, factory_class::unchanged)
            && factory_class::unchanged(configurator)
    });
    match action {
        Resolution::Keep => out.set_bool(true),
        Resolution::Bind { class, method } => {
            let mut result = ZendHashTable::with_capacity(2);
            if result.push(copy(class)).is_ok() && result.push(copy(method)).is_ok() {
                out.set_hashtable(result);
            }
        }
        Resolution::Visit => {}
    }
}

// The PHP pass rebuilds a positional row only if the values differ. In
// particular, a NaN can make an otherwise identical numeric row compare unequal.
fn positional_row(row: &Zval) -> bool {
    use crate::values::{dense_buckets, packed};
    if row.is_reference() {
        return false;
    }
    let Some(args) = row.array() else {
        return false;
    };
    if let Some(values) = packed(args) {
        return values.iter().all(factory_class::unchanged);
    }
    dense_buckets(args).is_some_and(|items| {
        items
            .iter()
            .all(|entry| entry.key.is_null() && factory_class::unchanged(&entry.val))
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_positional_definition(
    arguments: &Zval,
    properties: &Zval,
    calls: &Zval,
    factory: &Zval,
    configurator: &Zval,
) -> bool {
    positional_row(arguments)
        && unchanged_calls(calls, positional_row)
        && factory_class::unchanged(properties)
        && factory_class::unchanged(factory)
        && factory_class::unchanged(configurator)
}

// A TypedReference in any child can consume a binding from the root service.
// Other passes may treat it as an ordinary, immutable Reference.
#[unsafe(no_mangle)]
extern "C" fn symfony_definition_children_unchanged(
    arguments: &Zval,
    properties: &Zval,
    calls: &Zval,
    factory: &Zval,
    configurator: &Zval,
    allow_typed: bool,
) -> bool {
    let unchanged = |value: &Zval| {
        factory_class::unchanged_if(value, |v| definition_leaf(v, allow_typed, true))
    };
    unchanged(arguments)
        && unchanged(properties)
        && unchanged_calls(calls, unchanged)
        && unchanged(factory)
        && unchanged(configurator)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_locator_values(values: &Zval) -> bool {
    factory_class::unchanged(values)
}

unsafe extern "C" {
    fn symfony_zend_plain_inner(value: *const Zval) -> bool;
}

// false asks PHP to walk the tree. true keeps it. An integer carries the
// invalid-reference behavior of the first constructor argument to replace.
#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_arguments(
    out: &mut Zval,
    arguments: &Zval,
    properties: &Zval,
    calls: &Zval,
) {
    let unchanged =
        |value: &Zval| factory_class::unchanged_if(value, |v| definition_leaf(v, true, false));
    if !unchanged(properties) || !unchanged_calls(calls, unchanged) {
        return;
    }
    if let Some([first, rest @ ..]) = arguments.array().and_then(crate::values::packed)
        && first.is_object()
        && !first.is_reference()
    {
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: The current argument list roots the object and ID. Only
        // a plain Reference without additional properties can be released
        // without running a user destructor from a dynamic property.
        let id = unsafe { symfony_zend_reference_id(first, &mut behavior, &mut typed).as_ref() };
        let Some(name) = id.and_then(Zval::zend_str) else {
            return;
        };
        if name.as_bytes() == b".inner" {
            // SAFETY: The exact non-lazy object was checked above.
            if !typed && unsafe { symfony_zend_plain_inner(first) } && rest.iter().all(unchanged) {
                out.set_long(behavior);
            }
        } else {
            out.set_bool(rest.iter().all(unchanged));
        }
    } else {
        out.set_bool(unchanged(arguments));
    }
}

unsafe extern "C" {
    fn symfony_zend_decoration(definition: *const Zval) -> *const Zval;
}

fn decoration(definition: &Zval) -> Option<&Zval> {
    // SAFETY: The live definition table owns the object. The bridge checks
    // the exact layout and rejects lazy objects and ordering tags.
    unsafe { symfony_zend_decoration(definition).as_ref() }
}

fn decorator_order(definitions: &ZendHashTable) -> Option<Zval> {
    use crate::values::{builtin_function, packed};
    use decorator_order::Decorator;
    use ext_php_rs::flags::DataType;

    if !builtin_function(
        r"symfony\component\dependencyinjection\compiler\iterator_to_array",
        "iterator_to_array",
    ) || !builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_merge",
        "array_merge",
    ) {
        return None;
    }
    let mut rows = Vec::new();
    let mut nested = false;
    let mut mixed = std::ptr::null();
    // SAFETY: The builder roots the entire table. Only mixed arrays have
    // named service IDs. No callbacks or writes occur during the scan.
    let _ = unsafe { symfony_zend_reference_entries(definitions, &mut mixed) };
    if definitions.nNumUsed > 0 {
        if mixed.is_null() {
            return None;
        }
        // SAFETY: The mixed table owns nNumUsed slots, including any holes.
        let buckets = unsafe { std::slice::from_raw_parts(mixed, definitions.nNumUsed as usize) };
        for bucket in buckets {
            if matches!(bucket.val.get_type(), DataType::Undef) {
                continue;
            }
            let field = decoration(&bucket.val)?;
            if field.is_null() {
                continue;
            }
            // SAFETY: The table owns all live string keys. Numeric IDs use
            // a null pointer and retain PHP's original key conversion.
            let id = unsafe { bucket.key.as_ref()? };
            let [target, _, priority, ..] = packed(field.array()?)? else {
                return None;
            };
            if target.is_reference() || priority.is_reference() {
                return None;
            }
            let inner = target.zend_str()?.as_bytes();
            let service = entry(definitions, target);
            if !nested && let Some(service) = service {
                nested = !decoration(service)?.is_null();
            }
            rows.push(ordering::Group {
                priority: priority.long()?,
                entries: Decorator {
                    id: id.as_bytes(),
                    inner,
                    present: service.is_some(),
                    value: (id, &bucket.val),
                },
            });
        }
    }

    decorator_order::resolve(&mut rows, nested)?;
    let mut result = ZendHashTable::with_capacity(rows.len() as u32);
    for row in rows {
        let (name, definition) = row.entries.value;
        let mut id = Zval::null();
        id.set_zend_string(name.to_owned());
        let mut pair = ZendHashTable::with_capacity(2);
        pair.push(id).ok()?;
        pair.push(definition.shallow_clone()).ok()?;
        let mut item = Zval::null();
        item.set_hashtable(pair);
        result.push(item).ok()?;
    }
    let mut out = Zval::null();
    out.set_hashtable(result);
    Some(out)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_order(out: &mut Zval, definitions: &ZendHashTable) {
    if let Some(entries) = decorator_order(definitions) {
        *out = entries;
    }
}

unsafe extern "C" {
    fn symfony_zend_sorted_items(out: *mut Zval, items: *const ZendHashTable, order: *const usize);
    fn symfony_zend_sorted_priorities(
        out: *mut Zval,
        items: *const ZendHashTable,
        order: *const ResolvedPriority,
    );
}

#[repr(C)]
struct ResolvedPriority {
    index: usize,
    priority: i64,
}

fn constraint_graph(
    names: &[&[u8]],
    constraints: &ZendHashTable,
    aliases: &ZendHashTable,
    before: &Zval,
    after: &Zval,
) -> Option<order_constraints::Graph> {
    use crate::values::{dense_buckets, packed};
    use std::collections::HashMap;

    let mut graph = order_constraints::Graph::new(names.len());
    if names.is_empty() {
        return Some(graph);
    }
    // Small decorator groups and tag lists fit in one linear scan. Avoid
    // allocating a hash table and initializing its seed on their first use.
    let mut positions = None;
    if names.len() <= 12 {
        for (i, name) in names.iter().enumerate() {
            if names[..i].contains(name) {
                return None;
            }
        }
    } else {
        let map: HashMap<_, _> = names.iter().copied().zip(0..).collect();
        if map.len() != names.len() {
            return None;
        }
        positions = Some(map);
    }
    let find = |id: &[u8]| match &positions {
        Some(map) => map.get(id).copied(),
        None => names.iter().position(|&key| key == id),
    };

    for rule in dense_buckets(constraints)? {
        // SAFETY: The constraints table owns each borrowed key for the scan.
        let key = unsafe { rule.key.as_ref() }?;
        let Some(source) = find(key.as_bytes()) else {
            continue;
        };
        if rule.val.is_reference() {
            return None;
        }
        let fields = rule.val.array()?;
        for (direction, forwards) in [(before, true), (after, false)] {
            let Some(targets) = slot(fields, direction).filter(|v| !v.is_null()) else {
                continue;
            };
            if targets.is_reference() {
                return None;
            }
            for target in packed(targets.array()?)? {
                if target.is_reference() || !target.is_string() {
                    return None;
                }
                let group = match slot(aliases, target).filter(|v| !v.is_null()) {
                    Some(v) if v.is_reference() => return None,
                    Some(v) => packed(v.array()?)?,
                    None => std::slice::from_ref(target),
                };
                for item in group {
                    if item.is_reference() {
                        return None;
                    }
                    if let Some(other) = find(item.zend_str()?.as_bytes()) {
                        if forwards {
                            graph.link(source, other);
                        } else {
                            graph.link(other, source);
                        }
                    }
                }
            }
        }
    }
    Some(graph)
}

// Each return path has its own namespaced call sites. A later compiler
// pass can declare a function between two calls to the sorter.
const SEED: u32 = 1;
const UNCONSTRAINED: u32 = 2;
const CONSTRAINED: u32 = 4;
const FREE: u32 = 8;

#[cold]
fn constraint_builtins(sites: u32) -> bool {
    use crate::values::builtin_function;
    macro_rules! compiler {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\compiler\", $name),
                $name,
            )
        };
    }
    (sites & (SEED | CONSTRAINED) == 0 || compiler!("array_fill_keys"))
        && (sites & (UNCONSTRAINED | CONSTRAINED) == 0
            || (compiler!("array_keys")
                && compiler!("array_flip")
                && compiler!("usort")
                && compiler!("array_combine")
                && compiler!("array_map")))
        && (sites & FREE == 0 || (compiler!("min") && compiler!("max")))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_order_constraints(
    out: &mut Zval,
    items: &ZendHashTable,
    constraints: &ZendHashTable,
    aliases: &ZendHashTable,
    before: &Zval,
    after: &Zval,
    priorities: bool,
    bound: u32,
) -> u32 {
    use crate::values::{dense_buckets, packed};

    if before.zend_str().map(|s| s.as_bytes()) == after.zend_str().map(|s| s.as_bytes()) {
        return 0;
    }
    let usable = |sites: u32| sites & !bound == 0 || constraint_builtins(sites & !bound);
    if !priorities {
        if constraints.nNumOfElements == 0 {
            return 0;
        }
        let Some(list) = packed(items) else { return 0 };
        if list.is_empty() {
            if !usable(SEED) {
                return 0;
            }
            // SAFETY: An empty table has no elements to read.
            unsafe { symfony_zend_sorted_items(out, items, std::ptr::null()) }
            return SEED;
        }
        let mut names = Vec::with_capacity(list.len());
        for value in list {
            let Some(name) = value.zend_str().filter(|_| !value.is_reference()) else {
                return 0;
            };
            let bytes = name.as_bytes();
            if matches!(bytes.first(), Some(b'0'..=b'9' | b'-')) {
                return 0;
            }
            names.push(bytes);
        }
        let Some(graph) = constraint_graph(&names, constraints, aliases, before, after) else {
            return 0;
        };
        let Some(order) = graph.visit(0..names.len()) else {
            return 0;
        };
        if !usable(SEED) {
            return 0;
        }
        // SAFETY: The order is a permutation of all packed string slots.
        unsafe { symfony_zend_sorted_items(out, items, order.as_ptr()) }
        return SEED;
    }

    let Some(entries) = dense_buckets(items) else {
        return 0;
    };
    if constraints.nNumOfElements == 0 {
        if !usable(UNCONSTRAINED) {
            return 0;
        }
        let mut order = Vec::with_capacity(entries.len());
        for (index, entry) in entries.iter().enumerate() {
            if entry.key.is_null() || entry.val.is_reference() {
                return 0;
            }
            let priority = match entry.val.long() {
                Some(value) => value,
                None if entry.val.is_null() => 0,
                _ => return 0,
            };
            order.push(ResolvedPriority { index, priority });
        }
        order.sort_unstable_by_key(|v| (std::cmp::Reverse(v.priority), v.index));
        // SAFETY: Each dense bucket has a string key and occurs exactly once.
        unsafe { symfony_zend_sorted_priorities(out, items, order.as_ptr()) }
        return UNCONSTRAINED;
    }
    let mut names = Vec::with_capacity(entries.len());
    let mut declared = Vec::with_capacity(entries.len());
    let mut free = false;
    for entry in entries {
        // SAFETY: The immutable priority map roots its keys for this call.
        let Some(name) = (unsafe { entry.key.as_ref() }) else {
            return 0;
        };
        names.push(name.as_bytes());
        if entry.val.is_reference() {
            return 0;
        }
        if entry.val.is_null() {
            declared.push(None);
            free = true;
        } else if let Some(priority) = entry.val.long() {
            declared.push(Some(priority));
        } else {
            return 0;
        }
    }
    let Some(graph) = constraint_graph(&names, constraints, aliases, before, after) else {
        return 0;
    };
    let Some(resolved) = graph.resolve(&declared) else {
        return 0;
    };
    let sites = CONSTRAINED | if free { FREE } else { 0 };
    if !usable(sites) {
        return 0;
    }
    let order: Vec<_> = resolved
        .into_iter()
        .map(|(index, priority)| ResolvedPriority { index, priority })
        .collect();
    // SAFETY: Each original string key occurs once in the resolved order.
    unsafe { symfony_zend_sorted_priorities(out, items, order.as_ptr()) }
    sites
}

#[repr(C)]
struct ReflectedMethod {
    key: *const ext_php_rs::types::ZendStr,
    name: *const ext_php_rs::types::ZendStr,
    flags: u8,
}

#[unsafe(no_mangle)]
extern "C" fn symfony_inherited_methods(
    rows: *mut ReflectedMethod,
    count: usize,
    first: bool,
) -> bool {
    if first
        && !crate::values::builtin_function(
            r"symfony\component\dependencyinjection\dumper\strtolower",
            "strtolower",
        )
    {
        return false;
    }
    // SAFETY: The bridge lends an exclusive, initialized batch. Only the
    // local pointers change. The linked class owns both strings throughout.
    for row in unsafe { std::slice::from_raw_parts_mut(rows, count) } {
        // SAFETY: The bridge checked the strings before filling this row.
        let (key, name) = unsafe { ((&*row.key).as_bytes(), (&*row.name).as_bytes()) };
        match inherited_methods::include(row.flags, key, name) {
            Some(true) => {}
            Some(false) => row.key = std::ptr::null(),
            None => return false,
        }
    }
    true
}

unsafe extern "C" {
    fn symfony_zend_alias_position(aliases: &ZendHashTable, id: &Zval) -> u32;
    fn symfony_zend_dump_alias(alias: *const Zval, deprecated: *mut bool) -> *const Zval;
}

unsafe extern "C" {
    fn symfony_zend_inline_fields(value: *const Zval, fields: *mut *const Zval) -> bool;
    fn symfony_zend_inline_result(
        out: *mut Zval,
        definitions: *const inline_graph::Definition<&Zval>,
        count: usize,
        calls: *const inline_graph::Call<&Zval>,
        call_count: usize,
    );
}

struct InlineWalk<'a> {
    aliases: &'a ZendHashTable,
    graph: inline_graph::Graph<&'a Zval>,
    min_bound: bool,
    checked: bool,
    remaining: usize,
}

impl<'a> InlineWalk<'a> {
    fn visit(&mut self, value: &'a Zval, phase: Option<bool>, depth: u8) -> Option<()> {
        use crate::values::{builtin_function, dense_buckets, packed};
        use validity::TagValue;
        if depth > 32 || value.is_reference() {
            return None;
        }
        self.remaining = self.remaining.checked_sub(1)?;
        if value.scalar_or_null() {
            return Some(());
        }
        if let Some(items) = value.array() {
            if let Some(values) = packed(items) {
                for child in values {
                    self.visit(child, phase, depth + 1)?;
                }
            } else {
                for child in dense_buckets(items)? {
                    self.visit(&child.val, phase, depth + 1)?;
                }
            }
            return Some(());
        }
        let object = value.object()?;
        if let Some(constructor) = phase {
            let mut behavior = 0;
            let mut typed = false;
            // SAFETY: The graph roots the object and the bridge checks both reference classes.
            let reference =
                unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
            if let Some(id) = reference {
                // SAFETY: Only the reference or an alias in the borrowed map owns the final ID.
                let id = unsafe { symfony_resolve_definition(self.aliases, id, false).as_ref()? };
                return self.graph.reference(
                    id,
                    behavior,
                    constructor,
                    |a, b| a.zend_str().map(|s| s.as_bytes()) == b.zend_str().map(|s| s.as_bytes()),
                    || {
                        if self.min_bound && !self.checked {
                            self.checked = builtin_function(
                                r"symfony\component\dependencyinjection\dumper\min",
                                "min",
                            );
                        }
                        self.checked
                    },
                );
            }
        }
        let mut fields = [std::ptr::null(); 5];
        // SAFETY: The bridge fills all five slots from this ordinary live definition or declines.
        if !unsafe { symfony_zend_inline_fields(value, fields.as_mut_ptr()) } {
            return None;
        }
        if self.graph.enter(value, std::ptr::from_ref(object).addr())? {
            for (i, field) in fields.into_iter().enumerate() {
                // SAFETY: The definition owns these properties. No PHP code runs during the scan.
                let child = unsafe { field.as_ref()? };
                self.visit(child, Some(phase.unwrap_or(i < 2)), depth + 1)?;
            }
        }
        Some(())
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_inline_graph(
    out: &mut Zval,
    aliases: &ZendHashTable,
    definition: &Zval,
    min_bound: bool,
) {
    let mut walk = InlineWalk {
        aliases,
        graph: inline_graph::Graph::new(),
        min_bound,
        checked: false,
        remaining: 4096,
    };
    if walk.visit(definition, None, 0).is_none() {
        return;
    }
    let graph = walk.graph;
    if graph.single() {
        out.set_bool(true);
    } else {
        // SAFETY: Both slices live through the call. Zend copies the results before returning.
        unsafe {
            symfony_zend_inline_result(
                out,
                graph.definitions.as_ptr(),
                graph.definitions.len(),
                graph.calls.as_ptr(),
                graph.calls.len(),
            );
        }
    }
}

#[repr(C)]
struct InlineTables<'a> {
    aliases: &'a ZendHashTable,
    definitions: &'a ZendHashTable,
    calls: &'a ZendHashTable,
    reserved: &'a ZendHashTable,
    circular: &'a ZendHashTable,
    id: &'a Zval,
}

unsafe extern "C" {
    fn symfony_zend_inline_shared(value: *const Zval) -> i32;
    fn symfony_zend_inline_leaves(out: *mut Zval, values: *const &Zval, count: usize);
    fn symfony_zend_inline_assignment(out: *mut Zval, target: *const Zval, behavior: i64);
}

impl<'a> InlineTables<'a> {
    fn reference<'b>(&self, name: &'b Zval) -> Option<(inline_variables::Action, &'b Zval, i64)>
    where
        'a: 'b,
    {
        use crate::values::packed;
        // SAFETY: Both possible owners of the resolved ID live through this inspection.
        let target = unsafe { symfony_resolve_definition(self.aliases, name, false).as_ref()? };
        let row = slot(self.calls, target)?;
        if row.is_reference() {
            return None;
        }
        let [uses, behavior, ..] = packed(row.array()?)? else {
            return None;
        };
        if uses.is_reference() || behavior.is_reference() {
            return None;
        }
        let action = inline_variables::action(
            self.id.zend_str()?.as_bytes(),
            target.zend_str()?.as_bytes(),
            uses.long()?,
            entry(self.reserved, target).is_some(),
            || {
                let Some(value) = slot(self.definitions, target) else {
                    return Some(true);
                };
                // SAFETY: The builder owns the definition. The bridge rejects overrides.
                match unsafe { symfony_zend_inline_shared(value) } {
                    0 => Some(false),
                    1 => Some(true),
                    _ => None,
                }
            },
            || {
                let Some(row) = entry(self.circular, self.id) else {
                    return Some(false);
                };
                Some(entry(row.array()?, target).is_some())
            },
        );
        Some((action, target, behavior.long()?))
    }

    fn collect(
        &self,
        leaves: &mut inline_variables::Leaves<&'a Zval>,
        value: &'a Zval,
        depth: u8,
    ) -> Option<()> {
        use crate::values::{dense_buckets, packed};
        use validity::TagValue;
        leaves.visit(depth)?;
        if value.is_reference() {
            return None;
        }
        if value.scalar_or_null() {
            return Some(());
        }
        if let Some(table) = value.array() {
            if let Some(items) = packed(table) {
                for child in items {
                    self.collect(leaves, child, depth + 1)?;
                }
            } else {
                for item in dense_buckets(table)? {
                    self.collect(leaves, &item.val, depth + 1)?;
                }
            }
            return Some(());
        }
        if !value.is_object() {
            return None;
        }
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: A live input object roots any ordinary reference ID supplied by Zend.
        let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
        if let Some(id) = id {
            leaves.push(value, || {
                matches!(
                    self.reference(id),
                    Some((inline_variables::Action::Skip, _, _))
                )
            });
        } else {
            // SAFETY: Only keep initialized ordinary definitions. No getters run here.
            if unsafe { symfony_zend_inline_shared(value) } < 0 {
                return None;
            }
            leaves.push(value, || false);
        }
        Some(())
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_simple_root(
    out: &mut Zval,
    fields: &[&Zval; 5],
    tracked: bool,
    tables: Option<&InlineTables<'_>>,
) {
    let [arguments, factory, properties, calls, configurator] = *fields;
    if !arguments.is_array() || !(factory.is_null() || factory.is_string() || factory.is_array()) {
        return;
    }
    let (Some(properties), Some(calls)) = (properties.array(), calls.array()) else {
        return;
    };
    // Leave unusual falsy strings and empty configurators to PHP's array_filter.
    let configured = if configurator.is_null() {
        false
    } else if let Some(name) = configurator.zend_str() {
        if matches!(name.as_bytes(), b"" | b"0") {
            return;
        }
        true
    } else if configurator.array().is_some_and(|v| v.nNumOfElements != 0) {
        true
    } else {
        return;
    };
    let setup = configured || properties.nNumOfElements != 0 || calls.nNumOfElements != 0;
    let result = if let Some(tables) = tables {
        simple_roots::with_references(*fields, setup, tracked, |value| {
            if !value.is_object() || value.is_reference() || value.is_indirect() {
                return false;
            }
            let mut behavior = 0;
            let mut typed = false;
            // SAFETY: The definition roots this object throughout the walk.
            // Zend checks its exact layout without calling __toString().
            let id =
                unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
            matches!(
                id.and_then(|name| tables.reference(name)),
                Some((inline_variables::Action::Skip, _, _))
            )
        })
    } else {
        simple_roots::classify(*fields, setup, tracked)
    };
    if let Some(simple) = result {
        out.set_bool(simple);
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_inline_variables(out: &mut Zval, tables: &InlineTables<'_>, input: &Zval) {
    use inline_variables::{Action, Leaves};
    if input.is_string() {
        match tables.reference(input) {
            Some((Action::Skip, _, _)) => out.set_bool(true),
            Some((Action::Generate, target, behavior)) => {
                // SAFETY: The live source or alias roots the ID while Zend copies it.
                unsafe { symfony_zend_inline_assignment(out, target, behavior) };
            }
            _ => (),
        }
        return;
    }
    let mut leaves = Leaves::new();
    if tables.collect(&mut leaves, input, 0).is_none() {
        return;
    }
    if leaves.items.is_empty() {
        out.set_bool(true);
    } else {
        // SAFETY: The input roots every leaf until Zend copies its object handle.
        unsafe { symfony_zend_inline_leaves(out, leaves.items.as_ptr(), leaves.items.len()) };
    }
}

#[repr(C)]
struct CallTables<'a> {
    aliases: &'a ZendHashTable,
    definitions: &'a ZendHashTable,
    single_use: &'a ZendHashTable,
    methods: &'a ZendHashTable,
    tag: *const Zval,
}

unsafe extern "C" {
    fn symfony_zend_service_factory(value: &Zval, tag: *const Zval) -> i32;
}

// Keep the decision borrowed until the caller chooses to export a PHP
// value or to write directly into the current argument list.
enum ResolvedCall<'a> {
    Null,
    Code(Vec<u8>),
    Inline {
        definition: &'a Zval,
        single_use: bool,
    },
}

impl CallTables<'_> {
    fn expression(&self, id: &Zval, reference: &Zval) -> Option<Zval> {
        use ext_php_rs::types::ZendStr;
        fn code(bytes: &[u8]) -> Zval {
            let mut result = Zval::new();
            result.set_zend_string(ZendStr::new(bytes, false));
            result
        }
        // SAFETY: The caller roots both the input and the builder's alias table.
        let target = unsafe { symfony_resolve_definition(self.aliases, id, false).as_ref()? };
        if is_container(target) {
            let mut result = Zval::new();
            result.set_bool(true);
            return Some(result);
        }
        let behavior = if reference.is_null() {
            None
        } else {
            let mut mode = 0;
            let mut typed = false;
            // SAFETY: The bridge admits objects only. Reject custom or lazy references.
            unsafe { symfony_zend_reference_id(reference, &mut mode, &mut typed).as_ref()? };
            Some(mode)
        };
        let definition = match self.resolved::<false>(target, behavior)? {
            ResolvedCall::Null => return Some(code(b"null")),
            ResolvedCall::Code(bytes) => return Some(code(&bytes)),
            ResolvedCall::Inline { definition, .. } => definition,
        };
        // Returning just the object is valid only if PHP already has the final ID.
        if std::ptr::eq(id, target) {
            return Some(definition.shallow_clone());
        }
        let mut pair = Zval::new();
        let values = [target, definition];
        // SAFETY: Zend copies the resolved ID and object while their owners are live.
        unsafe { symfony_zend_inline_leaves(&mut pair, values.as_ptr(), values.len()) };
        Some(pair)
    }

    fn resolved<const REQUIRE_KNOWN: bool>(
        &self,
        target: &Zval,
        behavior: Option<i64>,
    ) -> Option<ResolvedCall<'_>> {
        use service_calls::{Call, Service, UNINITIALIZED};
        let name = target.zend_str()?.as_bytes();
        let render = |service: Service, call| {
            if !export_builtins() {
                return None;
            }
            service.render(name, call).map(ResolvedCall::Code)
        };
        let Some(definition) = entry(self.definitions, target) else {
            if REQUIRE_KNOWN {
                return None;
            }
            if behavior == Some(UNINITIALIZED) {
                return Some(ResolvedCall::Null);
            }
            let service = Service {
                public: true,
                shared: true,
                single_use: false,
            };
            return render(service, Call::Missing(behavior));
        };
        // SAFETY: The table owns the object. No observer or getter can run.
        let flags = unsafe { symfony_zend_factory_flags(definition, std::ptr::null()) };
        if flags > 3 {
            return None;
        }
        // SAFETY: The definition remains rooted for the duration of this call.
        let shared = match unsafe { symfony_zend_inline_shared(definition) } {
            0 => false,
            1 => true,
            _ => return None,
        };
        let service = Service {
            public: flags & 2 != 0,
            shared,
            single_use: entry(self.single_use, target).is_some(),
        };
        if flags & 1 != 0 {
            return render(service, Call::Synthetic(behavior));
        }
        if behavior == Some(UNINITIALIZED) {
            if !service.stored() {
                return Some(ResolvedCall::Null);
            }
            return render(service, Call::Uninitialized);
        }
        // PHP must reserve new method names, run constructors and bind any
        // additional namespace functions. Only reuse an existing reservation.
        if !service.single_use
            && let Some(method) = slot(self.methods, target).and_then(Zval::zend_str)
        {
            // SAFETY: Both the definition and the optional tag belong to the caller.
            let kind = unsafe { symfony_zend_service_factory(definition, self.tag) };
            if kind != 0 {
                return render(
                    service,
                    Call::Factory {
                        method: method.as_bytes(),
                        file: kind == 2,
                    },
                );
            }
        }
        Some(ResolvedCall::Inline {
            definition,
            single_use: service.single_use,
        })
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_call(
    out: &mut Zval,
    tables: &CallTables<'_>,
    id: &Zval,
    reference: &Zval,
) {
    if let Some(value) = tables.expression(id, reference) {
        *out = value;
    }
}

impl CallTables<'_> {
    fn condition<'a>(
        &self,
        value: &'a Zval,
        checks: &mut service_conditionals::Conditions<'a>,
        depth: u8,
    ) -> Option<()> {
        use crate::values::{dense_buckets, packed};
        checks.visit(depth)?;
        if value.is_indirect() || value.is_reference() {
            return None;
        }
        if let Some(items) = value.array() {
            if let Some(values) = packed(items) {
                for item in values {
                    self.condition(item, checks, depth + 1)?;
                }
            } else {
                for row in dense_buckets(items)? {
                    self.condition(&row.val, checks, depth + 1)?;
                }
            }
        } else if value.is_object() {
            let mut behavior = 0;
            let mut typed = false;
            // SAFETY: The argument tree roots the original Reference throughout this scan.
            let id =
                unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref()? };
            if matches!(behavior, 3 | 4) {
                // Conditions inspect the declared ID itself, even when it is an alias.
                let public = if let Some(definition) = entry(self.definitions, id) {
                    // SAFETY: This exact definition is owned by the current builder.
                    let flags = unsafe { symfony_zend_factory_flags(definition, std::ptr::null()) };
                    if flags > 3 {
                        return None;
                    }
                    Some(flags & 2 != 0)
                } else {
                    None
                };
                checks.push(
                    id.zend_str()?.as_bytes(),
                    behavior == service_calls::UNINITIALIZED,
                    public,
                )?;
            }
        }
        Some(())
    }

    fn conditionals(&self, value: &Zval, bound: i64) -> Option<Zval> {
        use crate::values::builtin_function;
        use service_conditionals::{AVAILABLE, Conditions, EXPORT, INITIALIZED};
        let mut checks = Conditions::default();
        self.condition(value, &mut checks, 0)?;
        let missing = checks.sites(value.is_array()) & !bound;
        let mut out = Zval::new();
        if missing != 0 {
            if (missing & (INITIALIZED | AVAILABLE) != 0
                && !builtin_function(
                    r"symfony\component\dependencyinjection\array_values",
                    "array_values",
                ))
                || (missing & EXPORT != 0 && !export_builtins())
            {
                return None;
            }
            out.set_long(missing);
        } else if checks.impossible() {
            out.set_bool(false);
        } else {
            let mut parts = ZendHashTable::with_capacity(checks.len());
            checks.emit(|text| {
                let mut item = Zval::new();
                item.set_zend_string(ext_php_rs::types::ZendStr::new(text, false));
                parts.push(item).ok()
            })?;
            out.set_hashtable(parts);
        }
        Some(out)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_conditionals(
    out: &mut Zval,
    tables: &CallTables<'_>,
    value: &Zval,
    bound: i64,
) {
    if let Some(result) = tables.conditionals(value, bound) {
        *out = result;
    }
}

fn directory_plan(pattern: &Zval, count: i64) -> Option<Zval> {
    let parts = relative_paths::parse(pattern.zend_str()?.as_bytes(), count.try_into().ok()?)?;
    let mut row = ZendHashTable::with_capacity((parts.len() + 1) as u32);
    row.push(pattern.shallow_clone()).ok()?;
    for bytes in parts {
        let mut cell = Zval::new();
        cell.set_zend_string(ext_php_rs::types::ZendStr::new(&bytes, false));
        row.push(cell).ok()?;
    }
    let mut result = Zval::new();
    result.set_hashtable(row);
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_directory_plan(out: &mut Zval, pattern: &Zval, count: i64) {
    if crate::values::builtin_function(
        r"symfony\component\dependencyinjection\dumper\preg_match",
        "preg_match",
    ) && let Some(plan) = directory_plan(pattern, count)
    {
        *out = plan;
    }
}

fn path_location(plan: &ZendHashTable, input: &[u8]) -> Option<Option<relative_paths::Location>> {
    if !input.contains(&b'/') {
        return Some(None);
    }
    let [_, root, optional @ ..] = crate::values::packed(plan)? else {
        return None;
    };
    relative_paths::locate(
        input,
        root.zend_str()?.as_bytes(),
        optional
            .iter()
            .map(|part| part.zend_str().map(|s| s.as_bytes())),
    )
}

unsafe extern "C" {
    fn symfony_zend_path_fragment(
        table: &ZendHashTable,
        key: *const u8,
        length: usize,
    ) -> *const Zval;
}

fn fragment<'a>(exports: &'a ZendHashTable, key: &[u8]) -> Option<&'a [u8]> {
    if key.is_empty() {
        return Some(b"");
    }
    // SAFETY: The input string owns the complete key. The immutable cache
    // roots the lookup result for the duration of this call.
    let saved = unsafe { symfony_zend_path_fragment(exports, key.as_ptr(), key.len()).as_ref()? };
    let bytes = saved.zend_str()?.as_bytes();
    (!bytes.is_empty()).then_some(bytes)
}

fn relative_export(
    plan: &ZendHashTable,
    exports: &ZendHashTable,
    input: &Zval,
    split: bool,
    bound: i64,
) -> Option<Zval> {
    use ext_php_rs::types::ZendStr;
    let text = input.zend_str()?.as_bytes();
    let mut result = Zval::new();
    let Some(path) = path_location(plan, text)? else {
        if let Some(value) = slot(exports, input).filter(|value| value.is_string()) {
            return Some(value.shallow_clone());
        }
        result.set_bool(false);
        return Some(result);
    };
    let directory = path.directory(split);
    if path.start == 0 && path.end == text.len() {
        result.set_zend_string(ZendStr::new(directory, false));
        return Some(result);
    }
    let prefix = fragment(exports, &text[..path.start])?;
    let suffix = fragment(exports, &text[path.end..])?;
    // A namespace can provide substr between the two original call sites.
    let sites = i64::from(path.start != 0) | (i64::from(path.end != text.len()) << 1);
    let missing = sites & !bound;
    if missing != 0 {
        if !crate::values::builtin_function(
            r"symfony\component\dependencyinjection\dumper\substr",
            "substr",
        ) {
            return None;
        }
        result.set_long(missing);
    } else {
        let bytes = relative_paths::expression(prefix, directory, suffix)?;
        result.set_zend_string(ZendStr::new(&bytes, false));
    }
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_relative_path(
    out: &mut Zval,
    plan: &ZendHashTable,
    exports: &ZendHashTable,
    input: &Zval,
    split: bool,
    bound: i64,
) {
    if let Some(result) = relative_export(plan, exports, input, split, bound) {
        *out = result;
    }
}

#[repr(C)]
struct ArgumentTables<'a> {
    calls: CallTables<'a>,
    variables: &'a ZendHashTable,
    exported: &'a ZendHashTable,
    builder: *const std::ffi::c_void,
    locals: &'a Zval,
    directory: Option<&'a ZendHashTable>,
    dumper: *mut std::ffi::c_void,
}

unsafe extern "C" {
    fn symfony_zend_inline_receiver(
        locals: &Zval,
        value: &Zval,
        mapped: &mut Zval,
        fields: *mut *const Zval,
    ) -> *const Zval;
    fn symfony_zend_definition_variable(out: &mut Zval, locals: &Zval, value: &Zval) -> bool;
    fn symfony_zend_argument_double(out: &mut Zval, value: &Zval);
    fn symfony_zend_argument_class(
        value: &Zval,
        exposed: &mut bool,
        shared: *mut bool,
    ) -> *const Zval;
    fn symfony_zend_distinct_parameter(builder: *const std::ffi::c_void, count: usize) -> bool;
    fn symfony_zend_pcre_defaults() -> bool;
}

fn argument_builtins(sites: i64) -> bool {
    use crate::values::builtin_function;
    dumper_builtins::available(sites, builtin_function)
        && (sites & locator_dump::ENV_EXPORT == 0
            || builtin_function(r"symfony\component\dependencyinjection\stripos", "stripos"))
}

impl ArgumentTables<'_> {
    fn unchanged(&self, text: &[u8]) -> Option<()> {
        if let Some(plan) = self.directory
            && path_location(plan, text)?.is_some()
        {
            return None;
        }
        Some(())
    }

    fn variable_name(value: &Zval) -> Option<&[u8]> {
        let name = crate::values::declared_field(
            value,
            r"Symfony\Component\DependencyInjection\Variable",
            "name",
        )?;
        if name.is_reference() {
            return None;
        }
        Some(name.zend_str()?.as_bytes())
    }

    fn variable(&self, value: &Zval, out: &mut constructor_arguments::Arguments) -> Option<()> {
        out.raw(b"$")?;
        out.raw(Self::variable_name(value)?)
    }

    fn argument<const METHOD: bool>(
        &self,
        value: &Zval,
        out: &mut constructor_arguments::Arguments,
        depth: u8,
    ) -> Option<()> {
        out.visit(depth)?;
        if value.is_reference() || value.is_indirect() {
            return None;
        }
        if let Some(n) = value.long() {
            return out.integer(n);
        }
        if let Some(flag) = value.bool() {
            return out.scalar(if flag { b"true" } else { b"false" });
        }
        if value.is_null() {
            return out.scalar(b"NULL");
        }
        if value.is_double() {
            let mut literal = Zval::new();
            // SAFETY: Only doubles are passed to PHP's scalar formatting routine.
            unsafe { symfony_zend_argument_double(&mut literal, value) };
            return out.scalar(literal.zend_str()?.as_bytes());
        }
        if let Some(text) = value.zend_str() {
            self.unchanged(text.as_bytes())?;
            let saved = slot(self.exported, value)?;
            return out.cached(text.as_bytes(), saved.zend_str()?.as_bytes());
        }
        if let Some(values) = value.array() {
            return self.nested::<METHOD>(values, out, depth);
        }
        if !value.is_object() {
            return None;
        }
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: The argument list roots this object, and the bridge checks its layout.
        let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
        let Some(id) = id else {
            let mut local = Zval::new();
            // SAFETY: The list and dumper root both objects. The bridge checks
            // the exact classes and SPL returns an owned copy on a hit.
            if unsafe { symfony_zend_definition_variable(&mut local, self.locals, value) } {
                return self.variable(&local, out);
            }
            return self.variable(value, out);
        };
        if METHOD && matches!(behavior, 3 | 4) {
            // Optional setters need wrapServiceConditionals(), including nested references.
            return None;
        }
        self.reference_argument::<false>(behavior, id, out, None)
    }

    fn reference_argument<const REQUIRE_KNOWN: bool>(
        &self,
        behavior: i64,
        id: &Zval,
        out: &mut constructor_arguments::Arguments,
        exports: Option<&mut Zval>,
    ) -> Option<()> {
        // SAFETY: The live aliases and the original reference root the resolved ID.
        let target = unsafe { symfony_resolve_definition(self.calls.aliases, id, false).as_ref()? };
        if let Some(variable) = entry(self.variables, target) {
            return self.variable(variable, out);
        }
        if is_container(target) {
            return out.service(b"$container");
        }
        // The reference and its aliases have already been checked. A factory
        // receiver still needs a known service and may never inline a single use.
        let definition = match self
            .calls
            .resolved::<REQUIRE_KNOWN>(target, Some(behavior))?
        {
            ResolvedCall::Code(bytes) => return out.service(&bytes),
            ResolvedCall::Null => return out.service(b"null"),
            ResolvedCall::Inline {
                single_use: true, ..
            } => return None,
            ResolvedCall::Inline { definition, .. } => definition,
        };
        let mut public = false;
        let mut shared = true;
        let storage = if exports.is_some() {
            &mut shared as *mut bool
        } else {
            std::ptr::null_mut()
        };
        // SAFETY: The definition owns the class name. Only deferred arguments opt
        // into unshared instances and can stage previously unseen literals.
        let class =
            unsafe { symfony_zend_argument_class(definition, &mut public, storage).as_ref()? };
        let text = class.zend_str()?.as_bytes();
        let mut cold = Vec::new();
        let literal = if let Some(saved) = slot(self.exported, class) {
            if text.contains(&b'%') || saved.is_reference() {
                return None;
            }
            self.unchanged(text)?;
            saved.zend_str()?.as_bytes()
        } else {
            self.export_into(exports?, &mut out.sites, &mut cold, text, true)?;
            &cold
        };
        if !shared {
            out.sites |= constructor_arguments::CLASS | constructor_arguments::TEXT;
            out.raw(b"(new ")?;
            out.qualified_name(literal)?;
            return out.raw(b"())");
        }
        let name = literal_class::qualified(literal)?;
        out.inline(target.zend_str()?.as_bytes(), public, &name)
    }

    fn distinct(&self, count: usize) -> Option<()> {
        // SAFETY: This borrowed builder stays live and no PHP calls are made.
        unsafe { symfony_zend_distinct_parameter(self.builder, count) }.then_some(())
    }

    fn nested<const METHOD: bool>(
        &self,
        values: &ZendHashTable,
        out: &mut constructor_arguments::Arguments,
        depth: u8,
    ) -> Option<()> {
        use crate::values::{dense_buckets, packed};
        if !values.is_empty() {
            self.distinct(values.len())?;
        }
        out.array(!values.is_empty())?;
        if let Some(items) = packed(values) {
            for (i, item) in items.iter().enumerate() {
                if i > 0 {
                    out.raw(b", ")?;
                }
                self.argument::<METHOD>(item, out, depth + 1)?;
            }
        } else {
            let rows = dense_buckets(values)?;
            let list = rows
                .iter()
                .enumerate()
                .all(|(i, row)| row.key.is_null() && row.h == i as u64);
            for (i, row) in rows.iter().enumerate() {
                if i > 0 {
                    out.raw(b", ")?;
                }
                if !list {
                    // SAFETY: The argument array roots the key. The dump cache stays immutable.
                    if let Some(name) = unsafe { row.key.as_ref() } {
                        self.unchanged(name.as_bytes())?;
                        // SAFETY: Both the key and the cache live through this read.
                        let saved = unsafe {
                            ext_php_rs::ffi::zend_hash_find(self.exported, row.key).as_ref()?
                        };
                        out.cached(name.as_bytes(), saved.zend_str()?.as_bytes())?;
                    } else {
                        out.integer(row.h as i64)?;
                    }
                    out.raw(b" => ")?;
                }
                self.argument::<METHOD>(&row.val, out, depth + 1)?;
            }
        }
        out.raw(b"]")
    }

    fn arguments(&self, values: &ZendHashTable, bound: i64) -> Option<Zval> {
        use crate::values::{dense_buckets, packed};
        use constructor_arguments::{Arguments, TEXT};
        let mut strings = None;
        let mut out = Arguments::with_bindings(bound);
        let mut push = |name: Option<&[u8]>, value: &Zval| -> Option<()> {
            out.bytes.clear();
            if let Some(name) = name {
                out.name(name)?;
            }
            self.argument::<false>(value, &mut out, 0)?;
            if out.missing() != 0 {
                return Some(());
            }
            let strings =
                strings.get_or_insert_with(|| ZendHashTable::with_capacity(values.nNumOfElements));
            let mut item = Zval::new();
            item.set_zend_string(ext_php_rs::types::ZendStr::new(&out.bytes, false));
            strings.push(item).ok()
        };
        if let Some(items) = packed(values) {
            for item in items {
                push(None, item)?;
            }
        } else {
            for row in dense_buckets(values)? {
                // SAFETY: The argument array owns the name throughout the call.
                let key = unsafe { row.key.as_ref() }.map(|name| name.as_bytes());
                push(key, &row.val)?;
            }
        }
        // SAFETY: This only reads the current request's regular expression settings.
        if out.sites & TEXT != 0 && !unsafe { symfony_zend_pcre_defaults() } {
            return None;
        }
        let mut result = Zval::new();
        let missing = out.missing();
        if missing == 0 {
            result.set_hashtable(strings?);
        } else if argument_builtins(missing) {
            // Let the real PHP call sites bind before the first native batch.
            result.set_long(missing);
        } else {
            return None;
        }
        Some(result)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_constructor_arguments(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    values: &ZendHashTable,
    bound: i64,
) {
    if let Some(result) = tables.arguments(values, bound) {
        *out = result;
    }
}

impl ArgumentTables<'_> {
    fn properties(
        &self,
        values: &ZendHashTable,
        variable: &[u8],
        out: &mut constructor_arguments::Arguments,
    ) -> Option<()> {
        use crate::values::{dense_buckets, packed};
        if let Some(items) = packed(values) {
            for (i, item) in items.iter().enumerate() {
                service_setup::property(out, variable, i.to_string().as_bytes())?;
                self.argument::<false>(item, out, 0)?;
                out.raw(b";\n")?;
            }
        } else {
            for row in dense_buckets(values)? {
                // SAFETY: The live array owns the key until this call ends.
                if let Some(key) = unsafe { row.key.as_ref() } {
                    service_setup::property(out, variable, key.as_bytes())?;
                } else {
                    service_setup::property(out, variable, (row.h as i64).to_string().as_bytes())?;
                }
                self.argument::<false>(&row.val, out, 0)?;
                out.raw(b";\n")?;
            }
        }
        Some(())
    }

    fn methods(
        &self,
        calls: &ZendHashTable,
        variable: &[u8],
        publication: Option<&circular_services::Publication<'_>>,
        out: &mut constructor_arguments::Arguments,
    ) -> Option<()> {
        use crate::values::packed;
        for (index, call) in packed(calls)?.iter().enumerate() {
            let (name, values, wither) = match packed(call.array()?)? {
                [name, values] => (name, values, false),
                [name, values, flag] => (name, values, flag.bool()?),
                _ => return None,
            };
            let arguments = values.array()?;
            let name = name.zend_str()?.as_bytes();
            if let Some(slot) = publication.filter(|p| p.at(index)) {
                slot.method(out, name)?;
            } else {
                service_setup::method(out, variable, name, wither)?;
            }
            self.argument_list::<true>(arguments, out)?;
            out.raw(b");\n")?;
        }
        Some(())
    }

    fn object_receiver<const REQUIRE_KNOWN: bool>(
        &self,
        target: &Zval,
        out: &mut constructor_arguments::Arguments,
    ) -> Option<()> {
        if !target.is_object() {
            return None;
        }
        let mut mode = 0;
        let mut typed = false;
        // SAFETY: The live callable owns the object. Only exact references
        // and definitions already assigned to a variable may be rendered.
        let id = unsafe { symfony_zend_reference_id(target, &mut mode, &mut typed).as_ref() };
        if let Some(id) = id {
            out.visit(0)?;
            return self.reference_argument::<REQUIRE_KNOWN>(mode, id, out, None);
        }
        let mut local = Zval::new();
        // SAFETY: The bridge rejects custom storage and returns an owned copy.
        if !unsafe { symfony_zend_definition_variable(&mut local, self.locals, target) } {
            return None;
        }
        self.variable(&local, out)
    }

    fn object_factory(
        &self,
        callable: &ZendHashTable,
        out: &mut constructor_arguments::Arguments,
    ) -> Option<()> {
        let [target, method] = crate::values::packed(callable)? else {
            return None;
        };
        let method = method.zend_str()?.as_bytes();
        self.object_receiver::<false>(target, out)?;
        object_factories::open(out, method)
    }

    fn configurator(
        &self,
        callable: &ZendHashTable,
        variable: &[u8],
        out: &mut constructor_arguments::Arguments,
    ) -> Option<()> {
        use constructor_arguments::{CLASS, ID, TEXT};
        let [target, method] = crate::values::packed(callable)? else {
            return None;
        };
        let method = method.zend_str()?.as_bytes();
        out.raw(b"        ")?;
        let is_static = if let Some(class) = target.zend_str() {
            if class.len() > 4096 || class.as_bytes().contains(&b'%') {
                return None;
            }
            self.unchanged(class.as_bytes())?;
            let saved = slot(self.exported, target)?.zend_str()?;
            let name = literal_class::qualified(saved.as_bytes())?;
            out.sites |= CLASS | ID | TEXT;
            out.raw(&name)?;
            true
        } else {
            self.object_receiver::<false>(target, out)?;
            false
        };
        service_setup::configure(out, variable, method, is_static)
    }

    fn setup(&self, kind: u8, values: &ZendHashTable, variable: &[u8], bound: i64) -> Option<Zval> {
        let mut out = constructor_arguments::Arguments::with_bindings(bound);
        match kind {
            0 => self.properties(values, variable, &mut out)?,
            1 => self.methods(values, variable, None, &mut out)?,
            2 => self.configurator(values, variable, &mut out)?,
            3 => self.object_factory(values, &mut out)?,
            _ => return None,
        }
        Self::finish_setup(out)
    }

    fn finish_setup(out: constructor_arguments::Arguments) -> Option<Zval> {
        use constructor_arguments::TEXT;
        // SAFETY: Reads current request settings without running a PHP callback.
        if out.sites & TEXT != 0 && !unsafe { symfony_zend_pcre_defaults() } {
            return None;
        }
        let missing = out.missing();
        let mut result = Zval::new();
        if missing == 0 {
            result.set_zend_string(ext_php_rs::types::ZendStr::new(&out.bytes, false));
        } else {
            if !argument_builtins(missing) {
                return None;
            }
            result.set_long(missing);
        }
        Some(result)
    }
}

impl ArgumentTables<'_> {
    fn circular_methods(
        &self,
        values: &ZendHashTable,
        definition: &Zval,
        id: &[u8],
        bound: i64,
    ) -> Option<Zval> {
        use crate::values::packed;
        // SAFETY: The caller roots the exact definition. This reads its
        // current visibility without invoking a getter or initializing a proxy.
        let flags = unsafe { symfony_zend_factory_flags(definition, std::ptr::null()) };
        if flags > 3 {
            return None;
        }
        // The forward pass validates every call, including malformed flags.
        let withers = packed(values)?.iter().map(|call| {
            call.array()
                .and_then(packed)
                .and_then(|pair| pair.get(2))
                .and_then(Zval::bool)
                == Some(true)
        });
        let publication = circular_services::Publication::plan(withers, id, flags & 2 != 0);
        let mut out = constructor_arguments::Arguments::with_bindings(bound);
        self.methods(values, b"instance", publication.as_ref(), &mut out)?;
        let code = Self::finish_setup(out)?;
        if code.long().is_some() {
            return Some(code);
        }
        let mut pair = ZendHashTable::with_capacity(2);
        pair.push(code).ok()?;
        pair.push(publication.is_some()).ok()?;
        let mut result = Zval::new();
        result.set_hashtable(pair);
        Some(result)
    }
}

unsafe extern "C" {
    fn symfony_zend_sharing_result(
        out: &mut Zval,
        before: *const u8,
        prefix: usize,
        slot: *const u8,
        length: usize,
        after: *const u8,
        suffix: usize,
        last: *const Zval,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_class(
    out: &mut Zval,
    name: &Zval,
    exports: &ZendHashTable,
    bound: i64,
) {
    use service_classes::Plan;
    let Some(raw) = name.zend_str() else { return };
    let cached = match slot(exports, name) {
        None => None,
        Some(value) => {
            let Some(literal) = value.zend_str() else {
                return;
            };
            Some(literal.as_bytes())
        }
    };
    match service_classes::prepare(
        raw.as_bytes(),
        cached,
        bound,
        crate::values::builtin_function,
    ) {
        Some(Plan::Bind(sites)) => out.set_long(sites),
        Some(Plan::Cached) => out.set_bool(true),
        Some(Plan::Export(literal)) => {
            out.set_zend_string(ext_php_rs::types::ZendStr::new(&literal, false))
        }
        None => {}
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_instance_sharing(
    out: &mut Zval,
    id: &Zval,
    calls: &ZendHashTable,
    single: &ZendHashTable,
    circular: &ZendHashTable,
    flags: u8,
    bound: bool,
) {
    use constructor_arguments::{EXPORT, ID};
    use instance_sharing::Assignment;
    let Some(name) = id.zend_str() else { return };
    // Reject special IDs before any shortcut, including unshared services.
    if !service_accessors::supported(name.as_bytes()) {
        return;
    }
    let Some((wither, last)) = runtime_withers::instance_calls(calls) else {
        return;
    };
    if !bound {
        if argument_builtins(EXPORT | ID) {
            out.set_bool(false);
        }
        return;
    }
    let plan = Assignment::select(
        flags & 1 != 0 && flags & 8 == 0,
        entry(single, id).is_some(),
        wither,
        entry(circular, id).is_some(),
        flags & 4 != 0,
    );
    let slot = if plan.shared() {
        let Some(slot) = service_accessors::render(name.as_bytes(), flags & 2 != 0, None) else {
            return;
        };
        slot
    } else {
        Vec::new()
    };
    let (before, after) = plan.parts();
    // SAFETY: Zend copies the slices and retains only the final method row,
    // matching the lifetime of PHP's foreach variable during construction.
    unsafe {
        symfony_zend_sharing_result(
            out,
            before.as_ptr(),
            before.len(),
            slot.as_ptr(),
            slot.len(),
            after.as_ptr(),
            after.len(),
            last,
        );
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_instance_guard(
    out: &mut Zval,
    slot: &ext_php_rs::types::ZendStr,
    simple: bool,
) {
    if let Some(code) = instance_sharing::guard(slot.as_bytes(), simple) {
        out.set_zend_string(ext_php_rs::types::ZendStr::new(&code, false));
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_accessor(
    out: &mut Zval,
    id: &ext_php_rs::types::ZendStr,
    exposed: bool,
    bound: bool,
    setup: Option<&ext_php_rs::types::ZendStr>,
) {
    use constructor_arguments::{EXPORT, ID};

    if !bound {
        // Only a plain ID exercises both str_contains and var_export at
        // their original sites. Newlines use a different export expression.
        if service_accessors::supported(id.as_bytes())
            && argument_builtins(EXPORT | ID)
            && (setup.is_none() || block_builtins())
        {
            out.set_bool(false);
        }
    } else if let Some(bytes) =
        service_accessors::render(id.as_bytes(), exposed, setup.map(|s| s.as_bytes()))
    {
        out.set_zend_string(ext_php_rs::types::ZendStr::new(&bytes, false));
    }
}

fn block_builtins() -> bool {
    use crate::values::builtin_function;
    for (local, global) in [
        (
            r"symfony\component\dependencyinjection\dumper\explode",
            "explode",
        ),
        (
            r"symfony\component\dependencyinjection\dumper\array_map",
            "array_map",
        ),
        (
            r"symfony\component\dependencyinjection\dumper\implode",
            "implode",
        ),
    ] {
        if !builtin_function(local, global) {
            return false;
        }
    }
    true
}

#[unsafe(no_mangle)]
extern "C" fn symfony_unshared_factory(
    out: &mut Zval,
    key: &ext_php_rs::types::ZendStr,
    public: bool,
    lazy: bool,
    bound: bool,
    body: Option<&ext_php_rs::types::ZendStr>,
) {
    use constructor_arguments::{EXPORT, ID};

    let key = key.as_bytes();
    if !bound {
        let ready = match body {
            None => service_accessors::supported(key) && argument_builtins(EXPORT | ID),
            Some(_) => block_builtins(),
        };
        if ready {
            out.set_bool(false);
        }
        return;
    }
    let code = match body {
        None => unshared_factories::slot(key, public),
        Some(body) => unshared_factories::closure(key, body.as_bytes(), lazy),
    };
    if let Some(bytes) = code {
        out.set_zend_string(ext_php_rs::types::ZendStr::new(&bytes, false));
    }
}

#[cold]
fn proxy_builtins(sites: i64) -> bool {
    use crate::values::builtin_function;
    use proxy_factories::{CLASSIFY, EXPORT, NAME, TRIM};
    macro_rules! proxy {
        ($name:literal) => {
            builtin_function(
                concat!(
                    r"symfony\component\dependencyinjection\lazyproxy\phpdumper\",
                    $name
                ),
                $name,
            )
        };
    }
    (sites & CLASSIFY == 0 || proxy!("str_contains"))
        && (sites & EXPORT == 0 || proxy!("var_export"))
        && (sites & TRIM == 0 || proxy!("ltrim"))
        && (sites & NAME == 0
            || (proxy!("preg_replace")
                && proxy!("ucfirst")
                && proxy!("substr")
                && proxy!("hash")
                && proxy!("serialize")))
        && proxy!("sprintf")
}

unsafe extern "C" {
    fn symfony_proxy_suffix(data: *const u8, len: usize) -> u64;
}

fn proxy_metadata<'a>(
    dumper: &'a Zval,
    tags: Option<&'a ZendHashTable>,
) -> Option<(&'a [u8], impl ExactSizeIterator<Item = Option<&'a [u8]>>)> {
    use crate::values::{declared_field, dense_buckets, packed};
    // SAFETY: Reads the current request's PCRE limits and error state only.
    if !unsafe { symfony_zend_pcre_defaults() } {
        return None;
    }
    let salt = declared_field(
        dumper,
        r"Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\LazyServiceDumper",
        "salt",
    )?;
    if salt.is_reference() {
        return None;
    }
    let interfaces = match tags {
        Some(list) => packed(list)?,
        None => &[],
    };
    let names = interfaces.iter().map(|row| {
        if row.is_reference() {
            return None;
        }
        let [field] = dense_buckets(row.array()?)? else {
            return None;
        };
        // SAFETY: The tag array keeps the field and its key alive throughout the scan.
        let name = unsafe { field.key.as_ref() }?;
        if name.as_bytes() != b"interface" || field.val.is_reference() {
            return None;
        }
        Some(field.val.zend_str()?.as_bytes())
    });
    Some((salt.zend_str()?.as_bytes(), names))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_proxy_factory(
    out: &mut Zval,
    dumper: &Zval,
    tags: Option<&ZendHashTable>,
    id: &ext_php_rs::types::ZendStr,
    declared: &ext_php_rs::types::ZendStr,
    class: &ext_php_rs::types::ZendStr,
    code: &ext_php_rs::types::ZendStr,
    flags: u8,
    bound: i64,
) {
    let Some(plan) = proxy_factories::Factory::plan(
        id.as_bytes(),
        declared.as_bytes(),
        class.as_bytes(),
        code.as_bytes(),
        (flags & 1 != 0).then_some(flags & 2 != 0),
        flags & 4 != 0,
    ) else {
        return;
    };
    let missing = plan.sites() & !bound;
    let mut name = None;
    if plan.needs_name() {
        let Some((salt, mut interfaces)) = proxy_metadata(dumper, tags) else {
            return;
        };
        if missing != 0 {
            // PHP still needs to bind its functions. Rule out serialization
            // callbacks, but leave the actual name calculation to PHP.
            if interfaces.len() > 64 || interfaces.any(|item| item.is_none()) {
                return;
            }
        } else {
            name = proxy_factories::generated_name(
                declared.as_bytes(),
                class.as_bytes(),
                salt,
                interfaces,
                |key| {
                    // SAFETY: PHP's bundled xxHash reads the borrowed input synchronously.
                    unsafe { symfony_proxy_suffix(key.as_ptr(), key.len()) }
                },
            );
        }
    }
    if missing != 0 {
        if proxy_builtins(missing) {
            out.set_long(missing);
        }
    } else if let Some(bytes) = plan.render(name.as_deref()) {
        out.set_zend_string(ext_php_rs::types::ZendStr::new(&bytes, false));
    }
}

unsafe extern "C" {
    fn symfony_zend_preload_fields(
        definition: &Zval,
        tag: &ext_php_rs::types::ZendStr,
        fields: *mut *const Zval,
    ) -> i32;
    fn symfony_zend_preload_result(
        out: &mut Zval,
        names: *const preload_classes::Name<&ext_php_rs::types::ZendStr>,
        count: usize,
    );
}

#[cold]
fn preload_builtins(sites: i64) -> bool {
    use crate::values::builtin_function;
    use preload_classes::{CLASS, CONTAINS, FACTORY, PREFIX, SPLIT, TAG};
    macro_rules! dumper {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    (sites & (TAG | CLASS | FACTORY) == 0 || dumper!("trim"))
        && (sites & PREFIX == 0 || dumper!("str_starts_with"))
        && (sites & CONTAINS == 0 || dumper!("str_contains"))
        && (sites & SPLIT == 0 || dumper!("explode"))
}

fn preload_chain<'a>(
    mut definition: &'a Zval,
    tag: &ext_php_rs::types::ZendStr,
    names: &mut preload_classes::Names<&'a ext_php_rs::types::ZendStr>,
) -> Option<()> {
    use preload_classes::{CLASS, FACTORY, TAG};
    for depth in 0..256 {
        let mut fields = [std::ptr::null(); 3];
        // SAFETY: The bridge fills three borrowed slots for an ordinary
        // definition only. The root keeps the whole chain alive. No PHP
        // callbacks or writes can occur before the final array copy.
        match unsafe { symfony_zend_preload_fields(definition, tag, fields.as_mut_ptr()) } {
            1 => {}
            0 if depth != 0 => return Some(()),
            _ => return None,
        }
        // SAFETY: Each field is either null or a slot of the rooted definition.
        let [tags, class, factory] = fields.map(|p| unsafe { p.as_ref() });
        if let Some(rows) = tags.filter(|v| !v.is_null()) {
            for row in crate::values::packed(rows.array()?)? {
                let name = row.array()?.get("class")?.zend_str()?;
                names.push(name, name.as_bytes(), TAG)?;
            }
        }
        let class = class?;
        if !class.is_null() {
            let name = class.zend_str()?;
            names.push(name, name.as_bytes(), CLASS)?;
        }
        let factory = factory?;
        if factory.is_null() {
            return Some(());
        }
        if let Some(name) = factory.zend_str() {
            names.callable(name, name.as_bytes())?;
            return Some(());
        }
        let Some(target) = factory.array()?.get_index(0) else {
            return Some(());
        };
        if let Some(name) = target.zend_str() {
            names.push(name, name.as_bytes(), FACTORY)?;
            return Some(());
        }
        if target.is_reference() {
            return None;
        }
        if !target.is_object() {
            return Some(());
        }
        definition = target;
    }
    None
}

#[unsafe(no_mangle)]
extern "C" fn symfony_preload_classes(
    out: &mut Zval,
    definition: &Zval,
    tag: &ext_php_rs::types::ZendStr,
    bound: i64,
) {
    let mut names = preload_classes::Names::new();
    if preload_chain(definition, tag, &mut names).is_none() {
        return;
    }
    let missing = names.sites & !bound;
    if missing != 0 {
        if preload_builtins(missing) {
            out.set_long(missing);
        }
        return;
    }
    let entries = names.entries();
    // SAFETY: Each range is taken from its own input string. Zend retains
    // or copies every name before this call returns.
    unsafe { symfony_zend_preload_result(out, entries.as_ptr(), entries.len()) };
}

#[cold]
fn header_builtins(sites: i64) -> bool {
    use crate::values::builtin_function;
    use service_headers::{COMMENT, ENV, SPLIT};
    macro_rules! dumper {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    (sites & COMMENT == 0
        || (dumper!("str_starts_with")
            && dumper!("ltrim")
            && dumper!("sprintf")
            && dumper!("implode")))
        && (sites & (COMMENT | SPLIT) == 0 || dumper!("str_replace"))
        && (sites & ENV == 0
            || builtin_function(r"symfony\component\dependencyinjection\stripos", "stripos"))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_header(
    out: &mut Zval,
    id: &ext_php_rs::types::ZendStr,
    class: &ext_php_rs::types::ZendStr,
    method: &ext_php_rs::types::ZendStr,
    flags: u8,
    bound: i64,
) {
    use ext_php_rs::types::ZendStr;
    let header = service_headers::Header {
        id: id.as_bytes(),
        class: class.as_bytes(),
        method: method.as_bytes(),
        shared: flags & 1 != 0,
        public: flags & 2 != 0,
        autowired: flags & 4 != 0,
        lazy: flags & 8 != 0,
        debug: flags & 16 != 0,
        split: flags & 32 != 0,
    };
    let Some(sites) = header.sites() else { return };
    let missing = sites & !bound;
    if missing != 0 {
        if header_builtins(missing) {
            out.set_long(missing);
        }
        return;
    }
    let mut file = Zval::new();
    if header.split {
        let mut name = Vec::with_capacity(header.method.len() + 4);
        name.extend_from_slice(header.method);
        name.extend_from_slice(b".php");
        file.set_zend_string(ZendStr::new(&name, false));
    } else {
        file.set_null();
    }
    let mut code = Zval::new();
    code.set_zend_string(ZendStr::new(header.render(), false));
    let mut name = Zval::new();
    name.set_zend_string(method.to_owned());
    let mut result = ZendHashTable::with_capacity(3);
    if result.push(file).is_ok() && result.push(code).is_ok() && result.push(name).is_ok() {
        out.set_hashtable(result);
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_block(
    out: &mut Zval,
    code: &ext_php_rs::types::ZendStr,
    bound: bool,
) {
    if !bound {
        if block_builtins() {
            out.set_bool(false);
        }
    } else if let Some(bytes) = service_blocks::indent(code.as_bytes()) {
        out.set_zend_string(ext_php_rs::types::ZendStr::new(&bytes, false));
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_circular_methods(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    values: &ZendHashTable,
    definition: &Zval,
    id: &ext_php_rs::types::ZendStr,
    bound: i64,
) {
    if let Some(result) = tables.circular_methods(values, definition, id.as_bytes(), bound) {
        *out = result;
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_setup(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    kind: u8,
    values: &ZendHashTable,
    variable: &ext_php_rs::types::ZendStr,
    bound: i64,
) {
    if let Some(result) = tables.setup(kind, values, variable.as_bytes(), bound) {
        *out = result;
    }
}

impl ArgumentTables<'_> {
    fn call_argument<const METHOD: bool>(
        &self,
        value: &Zval,
        out: &mut constructor_arguments::Arguments,
    ) -> Option<()> {
        if !METHOD
            && value.is_object()
            && !value.is_reference()
            && !value.is_indirect()
            && let Some(id) = crate::values::declared_field(
                value,
                r"Symfony\Component\DependencyInjection\Parameter",
                "id",
            )
        {
            return parameter_dump::argument(self, id, out);
        }
        self.argument::<METHOD>(value, out, 0)
    }

    fn argument_list<const METHOD: bool>(
        &self,
        arguments: &ZendHashTable,
        out: &mut constructor_arguments::Arguments,
    ) -> Option<()> {
        use crate::values::{dense_buckets, packed};
        if let Some(items) = packed(arguments) {
            for (i, item) in items.iter().enumerate() {
                if i > 0 {
                    out.raw(b", ")?;
                }
                self.call_argument::<METHOD>(item, out)?;
            }
        } else {
            for (i, row) in dense_buckets(arguments)?.iter().enumerate() {
                if i > 0 {
                    out.raw(b", ")?;
                }
                // SAFETY: The live argument array owns all string keys.
                if let Some(key) = unsafe { row.key.as_ref() } {
                    out.name(key.as_bytes())?;
                }
                self.call_argument::<METHOD>(&row.val, out)?;
            }
        }
        Some(())
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_function_configurator(
    out: &mut Zval,
    name: &ext_php_rs::types::ZendStr,
    variable: &ext_php_rs::types::ZendStr,
) {
    let Some(call) = function_calls::Configurator::new(name.as_bytes(), variable.as_bytes()) else {
        return;
    };
    // SAFETY: A fresh return slot receives an exclusive Zend allocation.
    let buffer = unsafe { symfony_zend_output_buffer(out, call.len()) };
    if !buffer.is_null() {
        // SAFETY: Zend allocates one extra byte. The writer initializes it
        // together with the complete string before returning to PHP.
        call.write(unsafe { std::slice::from_raw_parts_mut(buffer, call.len() + 1) });
    }
}

struct Statement<'a> {
    pending: &'a std::cell::OnceCell<(Zval, i64)>,
    depth: u8,
    reset: Option<&'a ZendHashTable>,
    definition: &'a Zval,
    exports: &'a ZendHashTable,
    tables: Option<&'a ArgumentTables<'a>>,
    class: &'a Zval,
    factory: &'a Zval,
    arguments: &'a ZendHashTable,
}

impl Statement<'_> {
    fn inline_receiver<'a>(&'a self, target: &'a Zval, mapped: &mut Zval) -> Option<Statement<'a>> {
        if self.depth >= 16 {
            return None;
        }
        let mut fields = [std::ptr::null(); 6];
        // SAFETY: The packed factory roots the target throughout rendering.
        // The bridge validates its exact class, SPL storage and all six
        // declared fields without invoking user code.
        let class = unsafe {
            symfony_zend_inline_receiver(self.tables?.locals, target, mapped, fields.as_mut_ptr())
                .as_ref()?
        };
        // SAFETY: Success above guarantees six live, initialized properties.
        let [args, factory, properties, calls, configure, tags] = fields.map(|p| unsafe { &*p });
        if !properties.array()?.is_empty()
            || !calls.array()?.is_empty()
            || !configure.is_null()
            || class.zend_str().is_some_and(|s| {
                s.as_bytes() == br"Symfony\Component\DependencyInjection\ServiceLocator"
            })
            || factory
                .zend_str()
                .is_some_and(|s| !function_calls::ordinary(s.as_bytes()))
        {
            return None;
        }
        let reset = match locator_dump::lookup(tags.array()?, b"container.tracked_for_reset") {
            Some(tag) if !tag.is_reference() && !tag.is_indirect() => {
                Some(tag.array()?).filter(|t| !t.is_empty())
            }
            Some(_) => return None,
            None => None,
        };
        Some(Statement {
            pending: self.pending,
            reset,
            definition: target,
            exports: self.exports,
            tables: self.tables,
            class,
            factory,
            arguments: args.array()?,
            depth: self.depth + 1,
        })
    }

    fn write_receiver(&self, out: &mut constructor_arguments::Arguments) -> Option<()> {
        let Some(reset) = self.reset else {
            if self.depth == 1
                && self.factory.is_null()
                && self.class.is_string()
                && slot(self.exports, self.class).is_none()
            {
                let delta = array_dump::receiver(
                    self.tables?,
                    self.class.zend_str()?.as_bytes(),
                    self.arguments,
                    out,
                )?;
                return self.pending.set(delta).ok();
            }
            return self.write(b"", out);
        };
        out.raw(b"$container->trackForReset(")?;
        self.write(b"", out)?;
        out.raw(b", [")?;
        for (i, tag) in crate::values::packed(reset)?.iter().enumerate() {
            out.visit(0)?;
            let name = locator_dump::lookup(tag.array()?, b"method")?;
            let text = name.zend_str()?.as_bytes();
            self.tables?.unchanged(text)?;
            let saved = slot(self.exports, name)?.zend_str()?.as_bytes();
            if saved.len() < 2 || saved[0] != b'\'' || saved.last() != Some(&b'\'') {
                return None;
            }
            if i > 0 {
                out.raw(b", ")?;
            }
            out.raw(saved)?;
        }
        out.raw(b"])")
    }

    fn dynamic(
        &self,
        prefix: &[u8],
        out: &mut constructor_arguments::Arguments,
        target: &Zval,
        method: &[u8],
        call: dynamic_factories::Call,
    ) -> Option<()> {
        use dynamic_factories::Call;
        let tables = self.tables?;
        if !target.is_object() || target.is_reference() || target.is_indirect() {
            return None;
        }
        if call != Call::Factory {
            if !self.class.is_null() && self.class.zend_str()?.as_bytes() != b"Closure" {
                return None;
            }
            // LazyClosure generation records preload metadata in the dumper.
            let mut lazy = false;
            // SAFETY: The bridge checks the exact live definition and reads
            // its declared fields without invoking any PHP code.
            if unsafe { symfony_zend_proxy_fields(self.definition, &mut lazy) }.is_null() || lazy {
                return None;
            }
        }
        let mut mapped = Zval::new();
        if call == Call::Factory
            && let Some(inner) = self.inline_receiver(target, &mut mapped)
        {
            let tail = dynamic_factories::inline(
                out,
                prefix,
                method,
                inner.factory.is_null() && inner.reset.is_none(),
                !self.arguments.is_empty(),
                |out| inner.write_receiver(out),
            )?;
            if inner.reset.is_some() {
                out.sites |= dynamic_factories::RESET_JOIN;
            }
            tables.argument_list::<false>(self.arguments, out)?;
            return tail.finish(out);
        }
        let local = if mapped.is_object() {
            None
        } else {
            ArgumentTables::variable_name(target)
        };
        if call == Call::Invoke && local.is_some() {
            return None;
        }
        let tail = dynamic_factories::begin(
            out,
            prefix,
            local,
            method,
            call != Call::Factory || !self.arguments.is_empty(),
            |out| {
                if mapped.is_object() {
                    tables.variable(&mapped, out)
                } else {
                    tables.object_receiver::<true>(target, out)
                }
            },
        )?;
        if call == Call::Factory {
            tables.argument_list::<false>(self.arguments, out)?;
        } else {
            out.raw(b"...")?;
        }
        tail.finish(out)
    }

    fn current(&self, prefix: &[u8], out: &mut constructor_arguments::Arguments) -> Option<()> {
        let [list] = crate::values::packed(self.arguments)? else {
            return None;
        };
        if list.is_reference() || list.is_indirect() {
            return None;
        }
        let values = crate::values::packed(list.array()?)?;
        let tables = self.tables?;
        if let [item] = values {
            // dumpArguments() would search the parameter bag for the discarded
            // wrapper as well. Never elide a possible parameter expansion.
            tables.distinct(1)?;
            special_factories::current(out, prefix, |out| tables.argument::<false>(item, out, 1))
        } else {
            let saved = slot(self.exports, self.factory)?.zend_str()?.as_bytes();
            let tail = special_factories::current_call(out, prefix, saved)?;
            tables.argument::<false>(list, out, 0)?;
            tail.finish(out)
        }
    }

    fn callable(&self, prefix: &[u8], out: &mut constructor_arguments::Arguments) -> Option<()> {
        use crate::values::packed;
        use special_factories::Callable;
        let [value] = packed(self.arguments)? else {
            return None;
        };
        if value.is_reference() || value.is_indirect() {
            return None;
        }
        let tables = self.tables?;
        if value.is_object() {
            return self.dynamic(
                prefix,
                out,
                value,
                b"__invoke",
                dynamic_factories::Call::Invoke,
            );
        }
        // PHP exports the original argument before reading it back as a
        // callable. Require the same cache entries even for discarded text.
        let cached = |field: &Zval| {
            if field.is_reference() || field.is_indirect() {
                return None;
            }
            let name = field.zend_str()?.as_bytes();
            if name.len() > 4096 || memchr::memchr2(b'%', b'/', name).is_some() {
                return None;
            }
            let saved = slot(self.exports, field)?.zend_str()?;
            tables.unchanged(name)?;
            Some(saved.as_bytes())
        };
        let (call, literal) = if let Some(items) = value.array() {
            let [target, method] = packed(items)? else {
                return None;
            };
            cached(method)?;
            tables.distinct(2)?;
            if target.is_object() {
                out.sites |= constructor_arguments::ARRAY
                    | constructor_arguments::SEARCH
                    | constructor_arguments::TEXT;
                return self.dynamic(
                    prefix,
                    out,
                    target,
                    method.zend_str()?.as_bytes(),
                    dynamic_factories::Call::Pair,
                );
            }
            (
                Callable::Pair(method.zend_str()?.as_bytes()),
                cached(target)?,
            )
        } else {
            let input = value.zend_str()?.as_bytes();
            let saved = slot(self.exports, value)?.zend_str()?.as_bytes();
            let (name, call) = Callable::parse(input)?;
            tables.unchanged(input)?;
            let literal = if name.len() == input.len() {
                saved
            } else {
                tables.unchanged(name)?;
                // SAFETY: The original string roots the class slice and the
                // live dumper owns the immutable export table during lookup.
                let class = unsafe {
                    ext_php_rs::ffi::zend_hash_str_find(
                        self.exports,
                        name.as_ptr().cast(),
                        name.len(),
                    )
                    .as_ref()?
                };
                class.zend_str()?.as_bytes()
            };
            (call, literal)
        };
        if !matches!(call, Callable::Function)
            && !self.class.is_null()
            && self.class.zend_str()?.as_bytes() != b"Closure"
        {
            return None;
        }
        call.render(out, prefix, literal)
    }

    fn write(&self, prefix: &[u8], out: &mut constructor_arguments::Arguments) -> Option<()> {
        let function = self.factory.is_string();
        let (target, method) = if self.factory.is_null() {
            (self.class, None)
        } else if function {
            (self.factory, None)
        } else {
            let [target, method] = crate::values::packed(self.factory.array()?)? else {
                return None;
            };
            let name = method.zend_str()?.as_bytes();
            if target.is_object() {
                return self.dynamic(prefix, out, target, name, dynamic_factories::Call::Factory);
            }
            if name == b"fromCallable" && target.zend_str()?.as_bytes() == b"Closure" {
                return self.callable(prefix, out);
            }
            (target, Some(name))
        };
        let raw = target.zend_str()?.as_bytes();
        if raw.len() > 4096 || memchr::memchr2(b'%', b'/', raw).is_some() {
            return None;
        }
        if function && raw == b"current" {
            return self.current(prefix, out);
        }
        if function && !function_calls::ordinary(raw) {
            return None;
        }
        // A cache miss must still run the export and placeholder resolution in PHP.
        let saved = slot(self.exports, target)?.zend_str()?.as_bytes();
        let has_args = !self.arguments.is_empty();
        let tail = if function {
            instance_statements::begin_function(out, prefix, saved, has_args)?
        } else {
            instance_statements::begin(out, prefix, saved, method, has_args)?
        };
        if has_args {
            self.tables?.argument_list::<false>(self.arguments, out)?;
        }
        tail.finish(out)
    }

    fn render(&self, prefix: &[u8], bound: i64) -> Option<Zval> {
        let mut out = constructor_arguments::Arguments::with_bindings(bound);
        self.write(prefix, &mut out)?;
        // A cold receiver needs its own binding bits. The parent records
        // them before PHP visits the child, which must bind its own calls.
        const COLD_SHIFT: u32 = 29;
        if let Some((_, sites)) = self.pending.get() {
            out.sites |= sites << COLD_SHIFT;
        }
        let mut value = Zval::new();
        let missing = out.missing();
        if missing == 0 {
            value.set_zend_string(ext_php_rs::types::ZendStr::new(&out.bytes, false));
        } else if instance_statements::available(missing, crate::values::builtin_function)
            && argument_builtins(missing >> COLD_SHIFT)
        {
            value.set_long(missing);
        } else {
            return None;
        }
        Some(value)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_instance_statement(
    out: &mut Zval,
    definition: &Zval,
    exports: &ZendHashTable,
    tables: Option<&ArgumentTables<'_>>,
    class: &Zval,
    factory: &Zval,
    arguments: &ZendHashTable,
    prefix: &ext_php_rs::types::ZendStr,
    bound: i64,
    expressions: bool,
    pending: &mut Zval,
) {
    if expressions
        && factory
            .zend_str()
            .is_some_and(|s| s.as_bytes().starts_with(b"@="))
    {
        if expression_dump::discard_arguments(arguments, prefix.as_bytes(), bound) {
            out.set_bool(false);
        }

        return;
    }

    let staged = std::cell::OnceCell::new();
    let statement = Statement {
        pending: &staged,
        depth: 0,
        reset: None,
        definition,
        exports,
        tables,
        class,
        factory,
        arguments,
    };
    if let Some(value) = statement.render(prefix.as_bytes(), bound) {
        if value.is_string()
            && let Some((exports, _)) = staged.into_inner()
        {
            *pending = exports;
        }
        *out = value;
    }
}

fn instance_target<'a>(
    exports: &'a ZendHashTable,
    target: &'a Zval,
) -> Option<(&'a [u8], Option<&'a [u8]>)> {
    use crate::values::packed;
    let (class, method) = if let Some(callable) = target.array() {
        let [class, method] = packed(callable)? else {
            return None;
        };
        (class, Some(method.zend_str()?.as_bytes()))
    } else {
        (target, None)
    };
    let raw = class.zend_str()?.as_bytes();
    if raw.len() > 4096 || memchr::memchr2(b'%', b'/', raw).is_some() {
        return None;
    }
    let saved = slot(exports, class)?.zend_str()?.as_bytes();
    Some((saved, method))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_instance_binding(
    out: &mut Zval,
    exports: &ZendHashTable,
    target: &Zval,
    prefix: &ext_php_rs::types::ZendStr,
) {
    if let Some((literal, method)) = instance_target(exports, target)
        && let Some(sites) = instance_statements::binding(
            literal,
            method,
            prefix.as_bytes(),
            crate::values::builtin_function,
        )
    {
        out.set_long(sites);
    }
}

fn instance_expression(exports: &ZendHashTable, target: &Zval, arguments: &Zval) -> Option<Zval> {
    let (saved, method) = instance_target(exports, target)?;
    let mut result = Zval::new();
    if arguments.is_null() {
        // This check runs only after the original PHP path has completed.
        use constructor_arguments::{ARRAY, CLASS, ID, TEXT};
        if !instance_expressions::supported(saved, method) {
            return None;
        }
        result.set_bool(argument_builtins(ARRAY | CLASS | ID | TEXT));
    } else {
        let args = crate::values::packed(arguments.array()?)?;
        let code = instance_expressions::render(
            saved,
            method,
            args.iter().map(|arg| arg.zend_str().map(|s| s.as_bytes())),
        )?;
        result.set_zend_string(ext_php_rs::types::ZendStr::new(&code, false));
    }
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_instance_expression(
    out: &mut Zval,
    exports: &ZendHashTable,
    target: &Zval,
    arguments: &Zval,
) {
    if let Some(value) = instance_expression(exports, target, arguments) {
        *out = value;
    }
}

unsafe extern "C" {
    fn symfony_zend_include_next(files: &ZendHashTable, position: &mut u32) -> *const Zval;
    fn symfony_zend_include_mark(
        changes: &mut Zval,
        initial: *const ZendHashTable,
        file: &Zval,
        capacity: u32,
    ) -> i32;
    fn symfony_zend_include_single(
        out: &mut Zval,
        file: &Zval,
        before: *const u8,
        prefix: usize,
        after: *const u8,
        suffix: usize,
        publish: bool,
    );
    fn symfony_zend_include_result(
        out: &mut Zval,
        text: *const u8,
        length: usize,
        changes: &mut Zval,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_include_builtins() -> bool {
    use crate::values::builtin_function;
    builtin_function(
        r"symfony\component\dependencyinjection\dumper\array_diff_key",
        "array_diff_key",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\dumper\array_flip",
        "array_flip",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_includes(
    out: &mut Zval,
    files: &ZendHashTable,
    included: &ZendHashTable,
    layout: &ext_php_rs::types::ZendStr,
) {
    use crate::values::lookup_string;
    use ext_php_rs::types::ZendStr;
    use service_includes::{Mode, render};
    let Some(mode) = Mode::parse(layout.as_bytes()) else {
        return;
    };

    let mut position = 0;
    let count = files.nNumOfElements as usize;
    if count == 0 && mode == Mode::HotProxy {
        out.set_zend_string(ZendStr::new(service_includes::PROXY_ONLY, false));
        return;
    }
    // A child and its parent can live in the same source file. Collapse
    // that pair before allocating either a key set or a temporary string.
    let mut distinct_pair = false;
    if matches!(count, 1 | 2) && included.nNumOfElements == 0 {
        let mut read = || {
            // SAFETY: The cursor returns only ordinary strings rooted by files.
            unsafe { symfony_zend_include_next(files, &mut position).as_ref() }
        };
        let Some(file) = read() else { return };
        let Some(name) = file.zend_str() else { return };
        if count == 2 {
            let Some(other) = read().and_then(Zval::zend_str) else {
                return;
            };
            distinct_pair = name.as_bytes() != other.as_bytes();
        }
        if distinct_pair {
            position = 0;
        } else {
            let Some((before, after)) = service_includes::single(mode, name.as_bytes()) else {
                return;
            };
            // SAFETY: The prefix and suffix are static, and the input table
            // roots the middle slice until Zend copies the text and file key.
            unsafe {
                symfony_zend_include_single(
                    out,
                    file,
                    before.as_ptr(),
                    before.len(),
                    after.as_ptr(),
                    after.len(),
                    mode.publish(),
                )
            };
            return;
        }
    }
    let mut changes = Zval::new();
    // The hot loader runs once. Each inline proxy returns only its own
    // additions to avoid copying a growing map for every proxy.
    let initial = if mode.hot() && included.nNumOfElements != 0 {
        std::ptr::from_ref(included)
    } else {
        std::ptr::null()
    };
    let selected = (0..count).filter_map(|_| {
        // SAFETY: PHP roots both input arrays. The cursor walks initialized
        // entries in insertion order, including after unset and reinsertion.
        let Some(file) = (unsafe { symfony_zend_include_next(files, &mut position).as_ref() })
        else {
            return Some(None);
        };
        if included.nNumOfElements != 0
            && let Some(flag) = lookup_string(included, file)
            && (!mode.hot() || !flag.is_null())
        {
            return None;
        }
        if mode.publish() || (count > 1 && !distinct_pair) {
            // SAFETY: Only a private scratch table is mutated. The bridge
            // declines writes through PHP references before publishing.
            match unsafe {
                symfony_zend_include_mark(&mut changes, initial, file, files.nNumOfElements)
            } {
                1 => (),
                0 => return None,
                _ => return Some(None),
            }
        }
        Some(file.zend_str().map(ZendStr::as_bytes))
    });
    let Some(code) = render(mode, selected, count) else {
        return;
    };
    if mode.publish() && changes.is_array() {
        // SAFETY: The bridge copies the bytes and moves the local change
        // map into a fresh pair, leaving the temporary undefined.
        unsafe { symfony_zend_include_result(out, code.as_ptr(), code.len(), &mut changes) };
    } else {
        out.set_zend_string(ZendStr::new(&code, false));
    }
}

unsafe extern "C" {
    fn symfony_zend_proxy_fields(value: &Zval, lazy: &mut bool) -> *const Zval;
}

fn proxy_candidate(value: &Zval) -> Option<bool> {
    let mut lazy = false;
    // SAFETY: The bridge only lends an initialized field of a plain
    // Definition rooted by value. It never calls getters or autoloaders.
    let factory = unsafe { symfony_zend_proxy_fields(value, &mut lazy).as_ref()? };
    let pair = if lazy
        && let Some(table) = factory.array()
        && table.len() == 2
    {
        // Compare the keys in insertion order, including non-packed arrays.
        let slots = if let Some([class, method]) = crate::values::packed(table) {
            Some((class, method))
        } else {
            // A removed key can leave holes even in a zero-based pair.
            let mut entries = table.iter();
            let (first, class) = entries.next_zval()?;
            let (second, method) = entries.next_zval()?;
            (first.long() == Some(0) && second.long() == Some(1)).then_some((class, method))
        };
        slots.and_then(|(class, method)| {
            Some((
                class.dereference().zend_str()?.as_bytes(),
                method.dereference().zend_str()?.as_bytes(),
            ))
        })
    } else {
        None
    };
    Some(proxy_candidates::eligible(lazy, pair))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_proxy_candidates(out: &mut Zval, input: &Zval) {
    if let Some(table) = input.array() {
        // Leave numeric service IDs and their argument coercion to PHP.
        let prefix = if let Some(rows) = crate::values::dense_buckets(table) {
            proxy_candidates::prefix(rows.iter().map(|row| {
                if row.key.is_null() {
                    None
                } else {
                    proxy_candidate(&row.val)
                }
            }))
        } else {
            let mut entries = table.iter();
            proxy_candidates::prefix((0..table.len()).map(|_| {
                let (key, value) = entries.next_zval()?;
                key.zend_str()?;
                proxy_candidate(value)
            }))
        };
        if let Some(skip) = prefix {
            // A Zend array has at most u32::MAX slots.
            out.set_long(skip as i64);
        }
    } else if let Some(answer) = proxy_candidate(input) {
        out.set_bool(answer);
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_dumper_text(
    out: &mut Zval,
    input: Option<&ext_php_rs::types::ZendStr>,
    exported: bool,
) {
    use ext_php_rs::types::ZendStr;
    let Some(value) = input else {
        out.set_bool(argument_builtins(constructor_arguments::TEXT));
        return;
    };
    let text = value.as_bytes();
    if !exported {
        if let Some(name) = dumper_text::whole(text) {
            out.set_zend_string(ZendStr::new(name, false));
        } else {
            out.set_bool(false);
        }
        return;
    }
    if percent(text).is_none() {
        out.set_bool(false);
        return;
    }
    let mut parts = dumper_text::Parts::new(text);
    let Some(mut token) = parts.next() else {
        out.set_bool(true);
        return;
    };
    let mut tokens = ZendHashTable::with_capacity(4);
    let piece = |bytes: &[u8]| {
        let mut part = Zval::new();
        part.set_zend_string(ZendStr::new(bytes, false));
        part
    };
    loop {
        if tokens.len() >= 256
            || tokens.push(piece(token.0)).is_err()
            || tokens.push(piece(token.1)).is_err()
        {
            return;
        }
        match parts.next() {
            Some(next) => token = next,
            None => {
                if tokens.push(piece(parts.tail())).is_ok() {
                    out.set_hashtable(tokens);
                }
                return;
            }
        }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_literal_builtins() -> bool {
    argument_builtins(constructor_arguments::CLASS)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_literal_class(out: &mut Zval, class: &ext_php_rs::types::ZendStr) {
    if let Some(name) = literal_class::qualified(class.as_bytes()) {
        out.set_zend_string(ext_php_rs::types::ZendStr::new(&name, false));
    }
}

// Only the inner array keys are exported. The outer loop ignores names.
fn inspect_arguments(
    arguments: &ZendHashTable,
    nested: bool,
    inspection: &mut trivial_instance::Inspection,
) -> Option<bool> {
    use crate::values::{dense_buckets, packed};

    if let Some(values) = packed(arguments) {
        for value in values {
            if nested {
                inspection.literal();
            }
            if !inspect_argument(value, nested, inspection)? {
                return Some(false);
            }
        }
    } else {
        for entry in dense_buckets(arguments)? {
            if nested {
                if !entry.key.is_null() {
                    return None;
                }
                inspection.literal();
            }
            if !inspect_argument(&entry.val, nested, inspection)? {
                return Some(false);
            }
        }
    }
    Some(true)
}

fn inspect_argument(
    value: &Zval,
    nested: bool,
    inspection: &mut trivial_instance::Inspection,
) -> Option<bool> {
    use trivial_instance::Decision;

    if value.is_reference() {
        return None;
    }
    if let Some(array) = value.array() {
        return match inspection.array(array.len(), nested) {
            Decision::Inline => Some(true),
            Decision::Factory => Some(false),
            Decision::Inspect => inspect_arguments(array, true, inspection),
        };
    }
    if let Some(text) = value.zend_str() {
        // Even plain nonempty strings can consult the dumper's export cache.
        return matches!(text.as_bytes(), b"" | b"0").then_some(true);
    }
    if value.is_null() || value.is_false() || value.long() == Some(0) || value.double() == Some(0.0)
    {
        return Some(true);
    }
    if value.is_true() || value.is_long() || value.double().is_some_and(|v| !v.is_nan()) {
        inspection.literal();
        return Some(true);
    }
    // Leave reference resolution, boolean conversion warnings and application
    // callbacks to PHP. An exact Parameter is skipped without reading it.
    value.object().and_then(|object| {
        (object.get_class_entry().name()
            == Some(r"Symfony\Component\DependencyInjection\Parameter"))
        .then_some(true)
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_trivial_instance(out: &mut Zval, fields: u16, arguments: &ZendHashTable) {
    use trivial_instance::{Decision, Inspection, construction};

    let mut inspection = Inspection::default();
    let inline = match construction(fields, arguments.len()) {
        Decision::Inline => true,
        Decision::Factory => false,
        Decision::Inspect => {
            let Some(inline) = inspect_arguments(arguments, false, &mut inspection) else {
                return;
            };
            inline
        }
    };
    if !inspection.export {
        out.set_bool(inline);
    } else if crate::values::builtin_function(
        r"symfony\component\dependencyinjection\dumper\var_export",
        "var_export",
    ) {
        // Integer results ask the caller to bind the original PHP export site.
        out.set_long(i64::from(inline));
    }
}

fn export_builtins() -> bool {
    use crate::values::builtin_function;
    builtin_function(
        r"symfony\component\dependencyinjection\dumper\str_contains",
        "str_contains",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\dumper\var_export",
        "var_export",
    )
}

unsafe extern "C" {
    fn symfony_zend_mark_private(
        ids: &mut Zval,
        id: *const ext_php_rs::types::ZendStr,
        index: u64,
    ) -> bool;
}

fn service_ids(
    definitions: &ZendHashTable,
    table: service_ids::Table,
    mut selected: impl FnMut(&ext_php_rs::types::ZendStr) -> Option<()>,
) -> Option<()> {
    for row in crate::values::dense_buckets(definitions)? {
        // SAFETY: The unchanged mixed table owns both object and key.
        // No tag lookup is needed. Subclasses and lazy objects defer.
        let flags = unsafe { symfony_zend_factory_flags(&row.val, std::ptr::null()) };
        // SAFETY: Null denotes an integer key and requires PHP's exporter.
        let id = unsafe { row.key.as_ref()? };
        if table.includes(flags, id.as_bytes())? {
            selected(id)?;
        }
    }
    Some(())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_private_ids(ids: &mut Zval, definitions: &ZendHashTable) -> bool {
    service_ids(definitions, service_ids::Table::Private, |id| {
        // SAFETY: The bridge only writes a separated array. References
        // and non-boolean slots are handled by PHP in the original order.
        unsafe { symfony_zend_mark_private(ids, id, 0) }.then_some(())
    })
    .is_some()
}

/// Traverse PHP's left-biased union without allocating it. The bridge
/// owns the candidate array and discards it on any unsupported entry.
#[unsafe(no_mangle)]
extern "C" fn symfony_finalize_ids(
    ids: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) -> *const Zval {
    use ext_php_rs::ffi::{zend_hash_find_known_hash, zend_hash_index_find};

    let mut last = std::ptr::null();
    for (table, alias) in [(definitions, false), (aliases, true)] {
        if !crate::values::visit(table, |entry| {
            let key = entry.key.map_or(std::ptr::null(), std::ptr::from_ref);
            if alias {
                // SAFETY: The alias table owns the hashed key. Both inputs
                // stay rooted and immutable throughout this callback-free scan.
                let shadow = unsafe {
                    if key.is_null() {
                        zend_hash_index_find(definitions, entry.index)
                    } else {
                        zend_hash_find_known_hash(definitions, key)
                    }
                };
                if !shadow.is_null() {
                    return true;
                }
            }
            last = std::ptr::from_ref(entry.value);
            let removed = service_ids::removed(entry.key.map(|id| id.as_bytes()), || {
                // SAFETY: Only plain Definition and Alias bool slots are read.
                unsafe { symfony_zend_retention_public(entry.value, alias) }
            });
            match removed {
                // SAFETY: Zend separates the candidate before a write and
                // rejects slots that could call PHP or update a reference.
                Some(true) => unsafe { symfony_zend_mark_private(ids, key, entry.index) },
                Some(false) => true,
                None => false,
            }
        }) {
            return std::ptr::null();
        }
    }
    // The caller copies this last foreach value before releasing the inputs.
    last
}

#[unsafe(no_mangle)]
extern "C" fn symfony_synthetic_entries(result: &mut Zval, definitions: &ZendHashTable) {
    let mut body = Vec::new();
    if service_ids(definitions, service_ids::Table::Synthetic, |id| {
        container_maps::flag(&mut body, id.as_bytes(), false)
    })
    .is_some()
        && (body.is_empty() || export_builtins())
    {
        result.set_zend_string(ext_php_rs::types::ZendStr::new(&body, false));
    }
}

fn removed_entries(ids: &ZendHashTable, files: bool) -> Option<Vec<u8>> {
    use crate::values::{builtin_function, packed};
    if !files
        && !builtin_function(
            r"symfony\component\dependencyinjection\dumper\preg_match",
            "preg_match",
        )
    {
        return None;
    }
    let mut out = Vec::new();
    for item in packed(ids)? {
        let key = item.zend_str()?.as_bytes();
        if !files && service_ids::anonymous(key) {
            continue;
        }
        container_maps::flag(&mut out, key, files)?;
    }
    (out.is_empty() || export_builtins()).then_some(out)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_removed_entries(result: &mut Zval, ids: &ZendHashTable, files: bool) {
    if let Some(body) = removed_entries(ids, files) {
        result.set_zend_string(ext_php_rs::types::ZendStr::new(&body, false));
    }
}

fn alias_entries(aliases: &ZendHashTable) -> Option<Vec<u8>> {
    use crate::values::dense_buckets;
    if !export_builtins() {
        return None;
    }
    let buckets = dense_buckets(aliases)?;
    let mut targets = container_maps::Targets::new();
    let mut out = Vec::new();
    out.try_reserve(buckets.len().checked_mul(64)?).ok()?;
    for entry in buckets {
        let mut deprecated = false;
        // SAFETY: The sorted map owns each exact Alias object. The bridge
        // declines custom methods and lazy properties before any field read.
        let id = unsafe { symfony_zend_dump_alias(&entry.val, &mut deprecated).as_ref()? };
        if deprecated {
            continue;
        }
        // SAFETY: The array owns all keys. A null key is a numeric PHP
        // array index and needs PHP's original integer export.
        let key = unsafe { entry.key.as_ref()? };
        let end = targets.resolve(
            buckets.len(),
            id,
            |name| {
                // SAFETY: This dense, mixed table remains rooted and unchanged.
                unsafe { symfony_zend_alias_position(aliases, name) as usize }
            },
            |index| {
                // SAFETY: Each bucket owns the object. Intermediate deprecated
                // aliases still supply their ID, without calling user code.
                unsafe { symfony_zend_alias_id(&buckets[index].val, false).as_ref() }
            },
        )?;
        container_maps::append(&mut out, key.as_bytes(), end.zend_str()?.as_bytes())?;
    }
    Some(out)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_alias_entries(result: &mut Zval, aliases: &ZendHashTable) {
    if let Some(body) = alias_entries(aliases) {
        result.set_zend_string(ext_php_rs::types::ZendStr::new(&body, false));
    }
}

unsafe extern "C" {
    fn symfony_zend_factory_flags(value: &Zval, tag: *const Zval) -> u8;
    fn symfony_zend_reserve_factory(
        ids: &mut Zval,
        used: &mut Zval,
        id: &ext_php_rs::types::ZendStr,
        name: *const u8,
        length: usize,
        key: *const u8,
        key_length: usize,
    );
}

struct FactoryTable<'a> {
    warm: Option<&'a ext_php_rs::types::ZendStr>,
    definitions: &'a ZendHashTable,
    ids: &'a mut Zval,
    used: &'a mut Zval,
    tag: &'a Zval,
    mode: u8,
    bound: u8,
}

impl<'a> FactoryTable<'a> {
    fn render(
        mut self,
        aliases: Option<&'a ZendHashTable>,
    ) -> Option<(Vec<u8>, Option<&'a ext_php_rs::types::ZendStr>)> {
        use crate::values::{builtin_function, dense_buckets};
        use factory_maps::FactoryMap;
        if !export_builtins() {
            return None;
        }
        let mode = FactoryMap::from_mode(self.mode)?;
        let tag = if mode == FactoryMap::Inline {
            std::ptr::null()
        } else {
            std::ptr::from_ref(self.tag)
        };
        let definitions = dense_buckets(self.definitions)?;
        let flags = |row: &ext_php_rs::ffi::Bucket| {
            // SAFETY: The definition array and optional tag stay rooted
            // throughout the scan. Custom and lazy objects are declined.
            unsafe { symfony_zend_factory_flags(&row.val, tag) }
        };
        let out = if let Some(aliases) = aliases {
            let split = mode != FactoryMap::Inline;
            if split
                && !builtin_function(
                    r"symfony\component\dependencyinjection\dumper\sprintf",
                    "sprintf",
                )
            {
                return None;
            }
            let services = definitions.iter().map(|row| {
                // SAFETY: The immutable mixed table owns the string key.
                // Numeric keys must use PHP's integer exporter.
                let key = unsafe { row.key.as_ref()? };
                Some((row, key.as_bytes(), flags(row)))
            });
            let aliases = dense_buckets(aliases)?.iter().map(|row| {
                let mut deprecated = false;
                // SAFETY: The alias table roots the exact object during
                // the read. No userland methods run on this path.
                unsafe { symfony_zend_dump_alias(&row.val, &mut deprecated).as_ref()? };
                Some((row, deprecated))
            });
            factory_tables::render(services, aliases, split, |out, row, file| {
                self.append(out, row, file)
            })?
        } else {
            let mut out = Vec::new();
            for row in definitions {
                if mode.selected(flags(row))? {
                    self.append(&mut out, row, mode == FactoryMap::Files)?;
                }
            }
            out
        };
        Some((out, self.warm))
    }

    fn append(
        &mut self,
        out: &mut Vec<u8>,
        row: &'a ext_php_rs::ffi::Bucket,
        files: bool,
    ) -> Option<()> {
        // SAFETY: Keys are borrowed from the unchanged definition table.
        let id = unsafe { row.key.as_ref()? };
        let bytes = id.as_bytes();
        // SAFETY: No writes to the private cache occur during this borrow.
        let cached =
            unsafe { ext_php_rs::ffi::zend_hash_find(self.ids.array()?, row.key).as_ref() };
        if let Some(saved) = cached {
            let name = saved.zend_str()?.as_bytes();
            if files && name.iter().any(|&b| matches!(b, b'\\' | b'\'')) {
                return None;
            }
            container_maps::append(out, bytes, name)?;
            return Some(());
        }
        if self.bound != 3
            && (self.bound == 0 || (bytes.contains(&b'\\') && !bytes.ends_with(b"\\")))
        {
            let sites = symfony_dumper_builtins(id, self.bound);
            if sites == 0 {
                return None;
            }
            if sites & !self.bound != 0 {
                self.warm = Some(id);
                self.bound |= sites;
            }
        }
        let reserved = self.used.array()?;
        let mut referenced = false;
        let (name, key) = dumper_names::method(bytes, |key| {
            // SAFETY: The private name table is unchanged during lookup.
            unsafe {
                ext_php_rs::ffi::zend_hash_str_find(reserved, key.as_ptr().cast(), key.len())
                    .as_ref()
            }
            .is_some_and(|v| {
                referenced |= v.is_reference();
                !v.is_null()
            })
        })?;
        // Replacing an aliased slot would bypass PHP's write through
        // the reference. Let the original loop perform such writes.
        if referenced {
            return None;
        }
        container_maps::append(out, bytes, &name)?;
        // SAFETY: The cache key was absent. The bridge copies both
        // byte strings before returning and only writes private arrays.
        unsafe {
            symfony_zend_reserve_factory(
                self.ids,
                self.used,
                id,
                name.as_ptr(),
                name.len(),
                key.as_ptr(),
                key.len(),
            )
        };
        Some(())
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_factory_entries(
    code: &mut Zval,
    warm: &mut Zval,
    definitions: &ZendHashTable,
    ids: &mut Zval,
    used: &mut Zval,
    tag: &Zval,
    mode: u8,
    bound: u8,
    aliases: Option<&ZendHashTable>,
) -> bool {
    let batch = FactoryTable {
        warm: None,
        definitions,
        ids,
        used,
        tag,
        mode,
        bound,
    };
    let Some((rows, first)) = batch.render(aliases) else {
        return false;
    };
    code.set_zend_string(ext_php_rs::types::ZendStr::new(&rows, false));
    if let Some(id) = first {
        warm.set_zend_string(id.to_owned());
    }
    true
}

// PHP must bind each unqualified call on the branch that actually uses it.
// The substring operation only runs for a nonempty class name suffix.
#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_dumper_builtins(id: &ext_php_rs::types::ZendStr, bound: u8) -> u8 {
    use crate::values::builtin_function;
    macro_rules! dumper {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    let bytes = id.as_bytes();
    let short = !bytes.ends_with(b"\\") && bytes.contains(&b'\\');
    if (bound & 1 == 0
        && !(dumper!("strrpos")
            && dumper!("preg_replace")
            && dumper!("strtolower")
            && builtin_function(r"symfony\component\dependencyinjection\strtr", "strtr")
            && builtin_function(r"symfony\component\dependencyinjection\ucwords", "ucwords")))
        || (short && bound & 2 == 0 && !dumper!("substr"))
    {
        return 0;
    }
    1 | (u8::from(short) << 1)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_dumper_method(
    result: &mut Zval,
    id: &ext_php_rs::types::ZendStr,
    used: &ZendHashTable,
) {
    if let Some((name, _)) = dumper_names::method(id.as_bytes(), |key| {
        // SAFETY: Candidates start with "get", so there is no numeric key
        // conversion. The caller roots the map until this lookup completes.
        unsafe {
            ext_php_rs::ffi::zend_hash_str_find(used, key.as_ptr().cast(), key.len()).as_ref()
        }
        .is_some_and(|v| !v.dereference().is_null())
    }) {
        result.set_zend_string(ext_php_rs::types::ZendStr::new(&name, false));
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_dumper_variable(
    output: &mut [u8; 16],
    next: &mut i64,
    reserved: &ZendHashTable,
) -> usize {
    let Some(words) = crate::values::packed(reserved) else {
        return 0;
    };
    let Some(local) = dumper_names::variable(*next, |name| {
        words.iter().any(|word| {
            word.dereference()
                .zend_str()
                .is_some_and(|s| s.as_bytes() == name)
        })
    }) else {
        return 0;
    };
    let len = local.name().len();
    output[..len].copy_from_slice(local.name());
    *next = local.next;
    len
}

unsafe extern "C" {
    fn symfony_zend_tagged_row(out: *mut Zval, id: *const Zval, priority: *const Zval);
    fn symfony_zend_typed_writer() -> bool;
    fn symfony_zend_tagged_references(
        out: *mut Zval,
        rows: *const Zval,
        order: *const tagged_order::Rank,
    );
    fn symfony_zend_tagged_classes(
        out: *mut Zval,
        rows: *const Zval,
        order: *const tagged_order::Rank,
    );
    fn symfony_zend_tagged_rows(
        out: *mut Zval,
        rows: *const Zval,
        order: *const tagged_order::Rank,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tagged_entry(
    out: &mut Zval,
    attributes: &ZendHashTable,
    id: &Zval,
    needs_default: bool,
) {
    let Some([first, ..]) = crate::values::packed(attributes) else {
        return;
    };
    if first.is_reference() {
        return;
    }
    let Some(fields) = first.array() else {
        return;
    };
    let field = |key: &[u8]| {
        // SAFETY: The first tag owns these slots throughout the lookup.
        unsafe {
            ext_php_rs::ffi::zend_hash_str_find(fields, key.as_ptr().cast(), key.len()).as_ref()
        }
        .filter(|value| !value.is_null())
    };
    let priority = field(b"priority");
    if priority.is_some_and(|v| v.is_reference() || !(v.is_long() || v.is_string())) {
        return;
    }
    let constrained = field(b"before").is_some() || field(b"after").is_some();
    if tagged_order::direct(priority.is_some(), needs_default, constrained) {
        // SAFETY: Zend copies the original ID and optional priority. The
        // resulting row retains null for an undeclared sorting priority.
        unsafe {
            symfony_zend_tagged_row(
                out,
                id,
                priority.map_or(std::ptr::null(), std::ptr::from_ref),
            )
        }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tagged_order(out: &mut Zval, rows: &Zval) {
    rank_tags(out, rows, TagOutput::Rows);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tagged_class_map(out: &mut Zval, rows: &Zval) {
    rank_tags(out, rows, TagOutput::Classes);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tagged_references(out: &mut Zval, rows: &Zval) {
    rank_tags(out, rows, TagOutput::References);
}

enum TagOutput {
    Rows,
    Classes,
    References,
}

fn tag_reference(
    key: &Zval,
    id: &Zval,
    class: &Zval,
    constraints: &Zval,
    indexed: &mut Option<bool>,
) -> Option<tagged_order::Reference> {
    if [key, id, class, constraints]
        .iter()
        .any(|v| v.is_reference())
        || constraints.array()?.nNumOfElements != 0
        || !(key.is_null() || key.is_string() || key.is_long())
    {
        return None;
    }
    // One trait call emits a list or an indexed map. Never append after
    // PHP_INT_MAX, which could raise an error inside the Zend writer.
    let has_key = !key.is_null();
    if *indexed.get_or_insert(has_key) != has_key {
        return None;
    }
    let id = id.zend_str()?.as_bytes();
    let ty = if class.is_null() {
        None
    } else {
        Some(class.zend_str()?.as_bytes())
    };
    let same_key = key.is_null() || key.zend_str().is_some_and(|k| k.as_bytes() == id);
    Some(tagged_order::reference(id, ty, same_key))
}

#[inline]
fn rank_tags(out: &mut Zval, rows: &Zval, output: TagOutput) {
    use crate::values::{builtin_function, packed};
    use tagged_order::Rank;

    let Some(services) = rows.array().and_then(packed) else {
        return;
    };
    if !builtin_function(
        r"symfony\component\dependencyinjection\compiler\uasort",
        "uasort",
    ) {
        return;
    }
    let mut small = [Rank::default(); 16];
    let mut large;
    let order = if services.len() <= small.len() {
        &mut small[..services.len()]
    } else {
        large = vec![Rank::default(); services.len()];
        &mut large[..]
    };
    let mut indexed = None;
    let mut typed = false;
    for (index, (item, rank)) in services.iter().zip(order.iter_mut()).enumerate() {
        if item.is_reference() {
            return;
        }
        let Some([priority, occurrence, key, id, class, constraints, _]) =
            item.array().and_then(packed)
        else {
            return;
        };
        // PHP handles key coercion with diagnostics, indirect values and
        // null classes, for which a later duplicate can still replace the key.
        if matches!(output, TagOutput::Classes)
            && (key.is_reference()
                || (key.long().is_none() && key.zend_str().is_none())
                || class.is_reference()
                || class.zend_str().is_none())
        {
            return;
        }
        if priority.is_reference() || occurrence.is_reference() {
            return;
        }
        let priority = priority
            .long()
            .or_else(|| tagged_order::decimal(priority.zend_str()?.as_bytes()));
        let (Some(priority), Some(occurrence)) = (priority, occurrence.long()) else {
            return;
        };
        let reference = if matches!(output, TagOutput::References) {
            let Some(kind) = tag_reference(key, id, class, constraints, &mut indexed) else {
                return;
            };
            if !typed && kind != tagged_order::Reference::Plain {
                // SAFETY: This checks the linked class without invoking autoload.
                // On fallback only the row-only path should have to sort.
                if !unsafe { symfony_zend_typed_writer() } {
                    return;
                }
                typed = true;
            }
            kind
        } else {
            tagged_order::Reference::Plain
        };
        *rank = Rank {
            priority,
            occurrence,
            source: index as u32,
            reference,
        };
    }
    let changed = tagged_order::reorder(order);
    if matches!(output, TagOutput::References) {
        // SAFETY: All rows and keys have been checked. The writer only
        // initializes plain storage for already loaded, standard records.
        unsafe { symfony_zend_tagged_references(out, rows, order.as_ptr()) };
        return;
    }
    if matches!(output, TagOutput::Classes) {
        // SAFETY: Every ranked slot has a checked integer or string key and
        // string class. Insert in priority order, keeping the first match.
        unsafe { symfony_zend_tagged_classes(out, rows, order.as_ptr()) };
        return;
    }
    // SAFETY: The order is a permutation of the packed input's u32 keys.
    // A null pointer instructs Zend to reuse the already ordered list.
    unsafe {
        symfony_zend_tagged_rows(
            out,
            rows,
            if changed {
                order.as_ptr()
            } else {
                std::ptr::null()
            },
        )
    }
}

unsafe extern "C" {
    fn symfony_zend_service_tags(definition: *const Zval) -> *const ZendHashTable;
    fn symfony_zend_next_service_match(
        definitions: &ZendHashTable,
        name: &Zval,
        slot: &mut usize,
        excluded: &mut bool,
    ) -> *const Zval;
    fn symfony_zend_next_service_tags(
        definitions: &ZendHashTable,
        slot: &mut usize,
    ) -> *const ZendHashTable;
    fn symfony_zend_resource_class(definition: *const Zval) -> *const Zval;
    fn symfony_zend_tag_match(
        out: *mut Zval,
        key: *const ext_php_rs::ffi::zend_string,
        index: u64,
        attributes: *const Zval,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_resource_contains_builtin() -> bool {
    crate::values::builtin_function(
        r"symfony\component\dependencyinjection\parameterbag\str_contains",
        "str_contains",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tagged_services(
    out: &mut Zval,
    definitions: &ZendHashTable,
    name: &Zval,
    reject_abstract: bool,
    resources: bool,
) -> bool {
    use tagged_services::Decision;

    let mut mixed = std::ptr::null();
    // SAFETY: The builder roots the table throughout this callback-free scan.
    let packed = unsafe { symfony_zend_reference_entries(definitions, &mut mixed) };
    let mut next = 0;
    while next < definitions.nNumUsed as usize {
        let mut i = next;
        let mut excluded = false;
        // SAFETY: The builder roots the matching attributes. A null slot
        // before the end requires PHP to inspect a custom definition.
        let Some(attributes) = (unsafe {
            symfony_zend_next_service_match(definitions, name, &mut i, &mut excluded).as_ref()
        }) else {
            return i == definitions.nNumUsed as usize;
        };
        next = i + 1;
        // SAFETY: A non-null tag table belongs to a live slot in this layout.
        let (definition, key, index) = unsafe {
            if packed.is_null() {
                let field = &*mixed.add(i);
                (&field.val, field.key.cast_const(), field.h)
            } else {
                (&*packed.add(i), std::ptr::null(), i as u64)
            }
        };
        match tagged_services::select(
            resources,
            excluded,
            reject_abstract,
            // SAFETY: Both accessors read the current validated definition.
            || unsafe { symfony_zend_reference_abstract(definition) == 0 },
            || {
                // SAFETY: The definition owns this string until the scan ends.
                let class = unsafe { symfony_zend_resource_class(definition).as_ref()? };
                Some(class.zend_str()?.as_bytes())
            },
        ) {
            Decision::Skip => continue,
            Decision::Defer => return false,
            Decision::Include => {
                if !attributes.is_array() {
                    return false;
                }
                // SAFETY: A fresh Zend array receives each unique source key
                // once. Only the outer PHP reference is removed by getTag().
                unsafe { symfony_zend_tag_match(out, key, index, attributes) };
            }
        }
    }
    true
}

// Produce one key per input, including collisions. PHP creates the real
// ServiceClosureArgument for every entry and owns all of the writes.
fn locator_keys(values: &ZendHashTable) -> Option<Zval> {
    use crate::values::{dense_buckets, packed};
    use ext_php_rs::types::ZendStr;
    use locator_tags::{Cursor, Key};

    let mut cursor = Cursor::new();
    let mut keys = ZendHashTable::with_capacity(values.nNumOfElements);
    let mut add = |key: Key<&ZendStr>, value: &Zval| {
        if value.is_reference() {
            return None;
        }
        let id = if value.is_object() {
            let mut behavior = 0;
            let mut typed = false;
            // SAFETY: Only the exact Reference and TypedReference classes
            // expose a borrowed ID. The PHP array roots the object throughout.
            let id =
                unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref()? };
            Some(id.zend_str()?)
        } else if validity::TagValue::scalar_or_null(value) {
            None
        } else {
            return None;
        };
        match cursor.key(key, id) {
            Key::Index(index) => {
                keys.push(index).ok()?;
            }
            Key::Name(name) => {
                let mut copied = Zval::null();
                copied.set_zend_string(name.to_owned());
                keys.push(copied).ok()?;
            }
        }
        Some(())
    };
    if let Some(items) = packed(values) {
        for (index, value) in items.iter().enumerate() {
            add(Key::Index(index as i64), value)?;
        }
    } else {
        for item in dense_buckets(values)? {
            // SAFETY: The live array owns all string keys. Numeric buckets
            // carry a null key and store the signed PHP index in h.
            let key = unsafe { item.key.as_ref() }.map_or(Key::Index(item.h as i64), Key::Name);
            add(key, &item.val)?;
        }
    }
    let mut result = ZendHashTable::with_capacity(2);
    let mut row = Zval::null();
    row.set_hashtable(keys);
    result.push(row).ok()?;
    result.push(cursor.sort_count()).ok()?;
    let mut pair = Zval::null();
    pair.set_hashtable(result);
    Some(pair)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_locator_keys(out: &mut Zval, values: &ZendHashTable) {
    if let Some(pair) = locator_keys(values) {
        *out = pair;
    }
}

// Return the number of preg_replace sites reached and a bit for substr.
// The result slot belongs to the input map and is copied by Zend before
// any further PHP work. A null slot is a miss, -1 asks PHP to take over.
#[unsafe(no_mangle)]
extern "C" fn symfony_service_binding(
    bindings: &ZendHashTable,
    hint: &Zval,
    target: &Zval,
    parsed: &Zval,
    variable: &Zval,
    hit: &mut *const Zval,
) -> i32 {
    let (Some(hint), Some(target), Some(parsed), Some(variable)) = (
        hint.zend_str(),
        target.zend_str(),
        parsed.zend_str(),
        variable.zend_str(),
    ) else {
        return -1;
    };
    let names = [target.as_bytes(), parsed.as_bytes(), variable.as_bytes()];
    let Some(selected) = service_bindings::select(hint.as_bytes(), names, |key| {
        // SAFETY: Every candidate is a nonnumeric binding key. This lookup
        // borrows the live map without invoking user code or retaining the key.
        unsafe {
            ext_php_rs::ffi::zend_hash_str_find(bindings, key.as_ptr().cast(), key.len()).as_ref()
        }
    }) else {
        return -1;
    };
    *hit = selected.value.map_or(std::ptr::null(), std::ptr::from_ref);
    ((1 << selected.replacements) - 1) | (i32::from(selected.substring) << 3)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_binding_builtins(first: i32) -> bool {
    use crate::values::builtin_function;
    (first & 7 == 0
        || builtin_function(
            r"symfony\component\dependencyinjection\compiler\preg_replace",
            "preg_replace",
        ))
        && (first & 8 == 0
            || builtin_function(
                r"symfony\component\dependencyinjection\compiler\substr",
                "substr",
            ))
}

fn resolve_definition_arguments(
    parameters: &[ext_php_rs::ffi::zend_arg_info],
    variadic: bool,
    arguments: &ZendHashTable,
) -> Option<Zval> {
    use crate::registry::copy;
    use crate::values::dense_buckets;
    use named_arguments::{Key, Target};
    let entries = dense_buckets(arguments)?;
    let mut keys = ZendHashTable::with_capacity(arguments.nNumOfElements);
    let mut values = ZendHashTable::with_capacity(arguments.nNumOfElements);
    for entry in entries {
        let value = &entry.val;
        if value.is_reference()
            || value.object().is_some_and(|object| {
                object.get_class_entry().name()
                    == Some(r"Symfony\Component\DependencyInjection\Argument\AbstractArgument")
            })
        {
            return None;
        }
        // SAFETY: Zend owns the unmodified input buckets and parameter names
        // throughout the call. The bridge only accepts userland methods.
        let key = match unsafe { entry.key.as_ref() } {
            Some(name) => Key::Name(name.as_bytes()),
            None => Key::Position(entry.h as i64),
        };
        let names = parameters.iter().map(|parameter| {
            // SAFETY: Each name belongs to the live user function.
            unsafe { parameter.name.as_ref() }.map_or(&[][..], |name| name.as_bytes())
        });
        match named_arguments::target(key, names, variadic, value.is_array())? {
            Target::Position(position) => {
                keys.insert(position, position).ok()?;
                values.insert(position, copy(value)).ok()?;
            }
            Target::Parameter(index) => {
                // SAFETY: The matched index is in this same signature.
                let name = unsafe { parameters.get(index)?.name.as_ref()? };
                let mut key = Zval::null();
                key.set_zend_string(name.to_owned());
                keys.insert(index as i64, key).ok()?;
                values.insert(index as i64, copy(value)).ok()?;
            }
            Target::Expand(index) => {
                for (offset, (_, item)) in value.array()?.iter().enumerate() {
                    let position = (index + offset) as i64;
                    keys.insert(position, position).ok()?;
                    values.insert(position, copy(item)).ok()?;
                }
            }
        }
    }
    let mut result = ZendHashTable::with_capacity(2);
    for table in [keys, values] {
        let mut row = Zval::null();
        row.set_hashtable(table);
        result.push(row).ok()?;
    }
    let mut pair = Zval::null();
    pair.set_hashtable(result);
    Some(pair)
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_definition_arguments(
    out: &mut Zval,
    parameters: *const ext_php_rs::ffi::zend_arg_info,
    count: u32,
    variadic: bool,
    arguments: &ZendHashTable,
) {
    // SAFETY: Zend provides one record for each fixed parameter and one
    // more for the variadic tail. No PHP callbacks run during the borrow.
    let parameters =
        unsafe { std::slice::from_raw_parts(parameters, count as usize + usize::from(variadic)) };
    if let Some(pair) = resolve_definition_arguments(parameters, variadic, arguments) {
        *out = pair;
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_class_resolution(
    synthetic: bool,
    has_errors: bool,
    class_name: &Zval,
) -> bool {
    class_resolution::needs_name(
        synthetic,
        has_errors,
        class_name.zend_str().map(|name| name.as_bytes()),
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_definition_visibility(
    has_errors: bool,
    synthetic: bool,
    public: bool,
    abstract_service: bool,
    class_name: &Zval,
    tags: &Zval,
) -> i32 {
    use validity::{Definition, Validation, check_tags};

    let definition = Definition {
        has_errors,
        synthetic,
        public,
        abstract_service,
        class: class_name.zend_str().map(|name| name.as_bytes()),
    };
    let locator = || {
        let name = b"container.service_locator";
        tags.array().is_some_and(|map| {
            // SAFETY: Zend keeps the read-only tags table live for this call.
            // A string lookup for this key cannot run application code.
            unsafe {
                ext_php_rs::ffi::zend_hash_str_find(map, name.as_ptr().cast(), name.len()).as_ref()
            }
            .is_some_and(|value| !value.dereference().is_null())
        })
    };
    match definition.validate(locator, || check_tags(tags)) {
        Validation::Finished => 0,
        Validation::PublicName => 1,
        Validation::Php => -1,
    }
}

unsafe extern "C" {
    fn symfony_zend_reference_abstract(definition: *const Zval) -> i32;
}

impl reference_validity::Value for Zval {
    type Definitions = ZendHashTable;
    #[inline]
    fn kind(&self, definitions: &Self::Definitions) -> reference_validity::Kind {
        use reference_validity::Kind;
        use validity::TagValue;
        if self.is_reference() {
            return Kind::Unsupported;
        }
        if self.is_array() {
            return Kind::Array;
        }
        if self.scalar_or_null() {
            return Kind::Scalar;
        }
        if !self.is_object() {
            return Kind::Unsupported;
        }
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: Only ordinary Reference and TypedReference objects yield a
        // borrowed ID. The owning object remains rooted during the lookup.
        let Some(id) =
            (unsafe { symfony_zend_reference_id(self, &mut behavior, &mut typed).as_ref() })
        else {
            return Kind::Unsupported;
        };
        let Some(target) = entry(definitions, id) else {
            return Kind::Missing;
        };
        // SAFETY: The live builder owns the target. The bridge declines
        // overridden isAbstract methods and uninitialized lazy objects.
        match unsafe { symfony_zend_reference_abstract(target) } {
            0 => Kind::Concrete,
            1 => Kind::Abstract,
            _ => Kind::Unsupported,
        }
    }

    #[inline]
    fn every_child(&self, visit: impl FnMut(&Self) -> bool) -> bool {
        validity::TagValue::all_children(self, visit)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_skip_reference_validation(
    root: bool,
    synthetic: bool,
    abstract_service: bool,
) -> bool {
    reference_validity::skip(root, synthetic, abstract_service)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_checked_references(definitions: &ZendHashTable, value: &Zval) -> bool {
    reference_validity::checked(value, definitions)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_argument_match_builtin() -> bool {
    crate::values::builtin_function(
        r"symfony\component\dependencyinjection\compiler\preg_match",
        "preg_match",
    )
}

/// An ordinary packed array already has the required sequence of keys.
fn check_argument_keys(arguments: &Zval) -> Option<bool> {
    use crate::values::{dense_buckets, packed};
    use argument_validity::{Key, ordered};

    if arguments.is_reference() {
        return None;
    }
    let array = arguments.array()?;
    if let Some(items) = packed(array) {
        return Some(!items.is_empty());
    }
    let items = dense_buckets(array)?;
    let keys = items.iter().map(|item| {
        // SAFETY: The read-only array owns the string key for this traversal.
        // Integer entries have a null key and store the position in h.
        match unsafe { item.key.as_ref() } {
            Some(name) => Key::Name(name.as_bytes()),
            None => Key::Position(item.h),
        }
    });
    ordered(keys).then_some(!items.is_empty())
}

/// Bits 0 and 1 indicate which PHP preg_match sites have actual keys to visit.
#[unsafe(no_mangle)]
extern "C" fn symfony_checked_arguments(arguments: &Zval, calls: &Zval) -> i32 {
    use crate::values::packed;
    fn scan(arguments: &Zval, calls: &Zval) -> Option<i32> {
        let constructor = check_argument_keys(arguments)?;
        let mut methods = false;
        for call in packed(calls.array()?)? {
            if call.is_reference() {
                return None;
            }
            let fields = packed(call.array()?)?;
            methods |= check_argument_keys(fields.get(1)?)?;
        }
        Some(i32::from(constructor) | (i32::from(methods) << 1))
    }
    scan(arguments, calls).unwrap_or(-1)
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_pass_builtins() -> bool {
    use crate::values::builtin_function;
    builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_merge",
        "array_merge",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\compiler\krsort",
        "krsort",
    )
}

unsafe extern "C" {
    fn symfony_zend_cycle_node(
        nodes: &ZendHashTable,
        index: usize,
        lazy: *const ZendHashTable,
        leaf: &mut bool,
        deferred: &mut bool,
    ) -> *const ZendHashTable;
    fn symfony_zend_cycle_edge(nodes: &ZendHashTable, edge: &Zval, concrete: &mut bool) -> usize;
    fn symfony_zend_cycle_result(
        result: &mut Zval,
        nodes: &ZendHashTable,
        lazy: *const ZendHashTable,
        checked: *const usize,
        checked_count: usize,
        deferred: *const usize,
        deferred_count: usize,
        path: *const usize,
        path_count: usize,
        cycle: usize,
        bound: i64,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_reference_cycles(
    out: &mut Zval,
    nodes: &ZendHashTable,
    lazy: *const ZendHashTable,
    mut bound: i64,
) {
    use crate::values::{builtin_function, packed};
    use reference_cycles::{Edge, Node};

    if (bound & 1 == 0
        && !builtin_function(
            r"symfony\component\dependencyinjection\compiler\array_search",
            "array_search",
        ))
        || (bound & 2 == 0
            && !builtin_function(
                r"symfony\component\dependencyinjection\compiler\array_pop",
                "array_pop",
            ))
    {
        return;
    }
    let mut graph = Vec::with_capacity(nodes.nNumUsed as usize);
    for index in 0..nodes.nNumUsed as usize {
        let (mut leaf, mut deferred) = (false, false);
        // SAFETY: The bridge checked density and the lazy map. Every edge
        // list is rooted by nodes for this call. No PHP callbacks run.
        let list = unsafe {
            symfony_zend_cycle_node(nodes, index, lazy, &mut leaf, &mut deferred).as_ref()
        };
        let Some(edges) = list.and_then(packed) else {
            return;
        };
        graph.push(Node {
            edges,
            leaf,
            deferred,
        });
    }
    let Some(visit) = reference_cycles::walk(&mut graph, |edge| {
        let mut concrete = false;
        // SAFETY: Both inputs are borrowed from the same live graph.
        // The bridge returns a slot only for the identical target object.
        let target = unsafe { symfony_zend_cycle_edge(nodes, edge, &mut concrete) };
        (target != usize::MAX).then_some(Edge { target, concrete })
    }) else {
        return;
    };
    bound |= i64::from(visit.searched) | (i64::from(visit.popped) << 1);
    // SAFETY: All indices were checked against this dense table. The
    // bridge copies strings and booleans before these vectors are dropped.
    unsafe {
        symfony_zend_cycle_result(
            out,
            nodes,
            lazy,
            visit.checked.as_ptr(),
            visit.checked.len(),
            visit.deferred.as_ptr(),
            visit.deferred.len(),
            visit.path.as_ptr(),
            visit.path.len(),
            visit.cycle.unwrap_or(usize::MAX),
            bound,
        );
    }
}

unsafe extern "C" {
    fn symfony_zend_ordinary_pass(value: *const Zval) -> bool;
    fn symfony_zend_eager_definition(value: &Zval) -> bool;
}

#[unsafe(no_mangle)]
extern "C" fn symfony_next_resource(
    definitions: &ZendHashTable,
    start: usize,
    force: bool,
    result: &mut usize,
) -> bool {
    use ext_php_rs::flags::DataType;

    let end = definitions.nNumUsed as usize;
    let eager = |index| {
        let value = retention_slot(definitions, index)?;
        if matches!(value.get_type(), DataType::Undef) {
            return None;
        }
        // SAFETY: The snapshot holds the object. Zend only reads an exact
        // Definition's ordinary bool slot, without initializing lazy objects.
        Some(unsafe { symfony_zend_eager_definition(value) })
    };
    let visit = pass_resources::next_resource(start..end, force, eager);
    if start == 0
        && let Some(first) = visit
        && pass_resources::frequent_visits((first + 1..end).filter_map(eager))
    {
        return false;
    }
    *result = visit.unwrap_or(usize::MAX);
    true
}

#[unsafe(no_mangle)]
extern "C" fn symfony_pass_resource_plan(out: &mut Zval, list: &ZendHashTable) {
    let Some(entries) = crate::values::packed(list) else {
        return;
    };
    let Some(masks) = pass_resources::plan(entries.iter().map(|value| {
        if value.is_reference() {
            return None;
        }
        let object = value.object()?;
        // SAFETY: the list owns this live object. Zend inspects the linked
        // class without autoloading anything or initializing a lazy pass.
        if !unsafe { symfony_zend_ordinary_pass(value) } {
            return Some(pass_resources::Pass::External);
        }
        let class = object.get_class_entry();
        let parent = match class.parent() {
            Some(entry) => Some(entry.name()?),
            None => None,
        };
        Some(pass_resources::classify(class.name()?, parent))
    })) else {
        return;
    };
    let mut result = ZendHashTable::with_capacity(list.nNumOfElements);
    for mask in masks {
        if result.push(i64::from(mask)).is_err() {
            return;
        }
    }
    out.set_hashtable(result);
}

/// Recheck at the actual visit. Loading a resource can install namespace
/// overrides after an earlier pass has already registered the same file.
#[unsafe(no_mangle)]
extern "C" fn symfony_pass_resource_builtins() -> bool {
    use crate::values::builtin_function;
    [
        (
            r"symfony\component\dependencyinjection\file_exists",
            "file_exists",
        ),
        (r"symfony\component\dependencyinjection\is_file", "is_file"),
        (r"symfony\component\dependencyinjection\is_dir", "is_dir"),
        (
            r"symfony\component\dependencyinjection\realpath",
            "realpath",
        ),
        (
            r"symfony\component\dependencyinjection\str_starts_with",
            "str_starts_with",
        ),
        (r"symfony\component\config\resource\realpath", "realpath"),
        (
            r"symfony\component\config\resource\file_exists",
            "file_exists",
        ),
        (r"symfony\component\config\resource\time", "time"),
        (r"symfony\component\config\resource\filemtime", "filemtime"),
        (r"symfony\component\config\resource\hash_file", "hash_file"),
    ]
    .into_iter()
    .all(|(local, global)| builtin_function(local, global))
}

type PassGroup = ordering::Group<*const ZendHashTable>;

unsafe extern "C" {
    fn symfony_zend_extension_plan(output: &mut Zval, mask: *const u8, len: usize);
    fn symfony_zend_emit_passes(
        output: *mut Zval,
        merge: *const Zval,
        groups: *const PassGroup,
        count: usize,
        size: u32,
    );
}

/// Every phase and its children are borrowed from the current PassConfig.
/// Finish planning before allocating or writing any PHP output.
#[unsafe(no_mangle)]
extern "C" fn symfony_order_passes(
    output: &mut Zval,
    merge: *const Zval,
    phases: *const *const ZendHashTable,
    count: usize,
    extensions: *const ZendHashTable,
) {
    use crate::values::{dense_buckets, packed};
    // SAFETY: The caller provides one or five live, read-only tables.
    let phases = unsafe { std::slice::from_raw_parts(phases, count) };
    let tables = || {
        phases.iter().map(|&phase| {
            // SAFETY: Each pointer was checked for an array before this call.
            unsafe { &*phase }
        })
    };
    let capacity = tables().map(|t| t.nNumOfElements as usize).sum::<usize>();
    let empty = PassGroup {
        priority: 0,
        entries: std::ptr::null(),
    };
    let mut short = [empty; 12];
    let mut long;
    let groups: &mut [PassGroup] = if capacity <= short.len() {
        &mut short[..capacity]
    } else {
        long = vec![empty; capacity];
        &mut long
    };
    let mut size = u32::from(!merge.is_null());
    let mut start = 0;
    for table in tables() {
        let length = table.nNumOfElements as usize;
        if length == 0 {
            continue;
        }
        let end = start + length;
        let phase = &mut groups[start..end];
        let mut rest = phase.iter_mut();
        let mut append = |priority, entry: &Zval| {
            if entry.is_reference() {
                return None;
            }
            let list = entry.array()?;
            let values = packed(list)?;
            if values
                .iter()
                .any(|pass| !pass.is_object() || pass.is_reference())
            {
                return None;
            }
            size = size.checked_add(list.nNumOfElements)?;
            *rest.next()? = PassGroup {
                priority,
                entries: list,
            };
            Some(())
        };
        if let Some(items) = packed(table) {
            for (index, entry) in items.iter().enumerate() {
                if append(index as i64, entry).is_none() {
                    return;
                }
            }
        } else if let Some(items) = dense_buckets(table) {
            for item in items {
                if !item.key.is_null() || append(item.h as i64, &item.val).is_none() {
                    return;
                }
            }
        } else {
            return;
        }
        ordering::order(phase);
        start = end;
    }
    let emit = |out: &mut Zval| {
        // SAFETY: All lists are packed and their lengths sum to size including
        // the optional merge pass. Zend copies each object before this returns.
        unsafe { symfony_zend_emit_passes(out, merge, groups.as_ptr(), groups.len(), size) }
    };
    // SAFETY: The extension reader supplies two live fields of the exact
    // builder and PassConfig. Ordinary ordering supplies a null extension map.
    let Some((extensions, first)) = (unsafe { extensions.as_ref().zip(merge.as_ref()) }) else {
        emit(output);
        return;
    };
    let Some(mask) = extension_passes::select(extensions, first, groups) else {
        return;
    };
    if mask.is_empty() {
        // SAFETY: The empty branch emits Zend's shared empty array without
        // reading the merge pointer or any entries.
        unsafe { symfony_zend_emit_passes(output, std::ptr::null(), groups.as_ptr(), 0, 0) };
        return;
    }
    emit(output);
    // SAFETY: Zend wraps the owned pass snapshot and copies exactly the
    // initialized bytes of the mask before the borrow ends.
    unsafe { symfony_zend_extension_plan(output, mask.as_ptr(), mask.len()) }
}

unsafe extern "C" {
    fn symfony_zend_build_name(out: *mut Zval, entry: *const ext_php_rs::ffi::Bucket);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_build_parameter_names(out: &mut Zval, input: &ZendHashTable) {
    let Some(entries) = crate::values::dense_buckets(input) else {
        return;
    };
    let selected = build_parameters::select(entries, |entry| {
        // SAFETY: The read-only input owns the string. Integer keys are null.
        unsafe { entry.key.as_ref() }.map(|key| key.as_bytes())
    });
    for entry in selected {
        // SAFETY: Each key is a live string. Zend copies its reference before returning.
        unsafe { symfony_zend_build_name(out, entry) }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_log_builtin() -> bool {
    crate::values::builtin_function(r"symfony\component\dependencyinjection\stripos", "stripos")
}

fn plain_message(message: &[u8]) -> bool {
    !memchr::memchr_iter(b'_', message)
        .any(|i| i >= 3 && message[i - 3..i].eq_ignore_ascii_case(b"env"))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_plain_log(message: &Zval) -> bool {
    message
        .zend_str()
        .is_some_and(|s| plain_message(s.as_bytes()))
}

#[cfg(test)]
mod compiler_log_tests {
    use super::plain_message;

    #[test]
    fn environment_markers_are_ascii_case_insensitive() {
        for name in [
            b"env_".as_slice(),
            b"key.EnV_value",
            b"\0\xffENV_",
            b"_env__",
        ] {
            assert!(!plain_message(name));
        }
    }

    #[test]
    fn ordinary_names_can_contain_underscores() {
        for name in [b"".as_slice(), b"_", b"__env", b"environment_", b"env.\0_"] {
            assert!(plain_message(name));
        }
    }
}

unsafe extern "C" {
    fn symfony_zend_analysis_fields(
        value: &Zval,
        fields: *mut *const Zval,
        lazy: &mut bool,
    ) -> bool;
    fn symfony_zend_analysis_argument(value: &Zval, iterator: &mut bool) -> *const Zval;
    fn symfony_zend_analysis_result(out: &mut Zval, edges: *const AnalysisEdge<'_>, count: usize);
}

type AnalysisEdge<'a> = reference_analysis::Edge<'a, Zval>;

unsafe extern "C" {
    fn symfony_zend_analysis_graph(pass: &Zval, id: &mut *const Zval) -> *mut Zval;
    fn symfony_zend_graph_definition(value: &Zval) -> bool;
    fn symfony_zend_graph_alias_source(
        nodes: *mut Zval,
        aliases: &ZendHashTable,
        index: usize,
    ) -> *mut std::ffi::c_void;
    fn symfony_zend_graph_accepts(node: &Zval, id: &Zval, value: &Zval) -> bool;
    fn symfony_zend_graph_node(nodes: *mut Zval, id: &Zval, value: &Zval) -> *mut std::ffi::c_void;
    fn symfony_zend_graph_append(
        source: *mut std::ffi::c_void,
        target: *mut std::ffi::c_void,
        edge: &AnalysisEdge<'_>,
    );
}

unsafe extern "C" {
    fn symfony_zend_clearable_node(value: &Zval) -> *mut std::ffi::c_void;
}

// Only Zend releases lists. In particular, no Rust borrow survives a PHP
// destructor, exception or recursive call to ServiceReferenceGraph::clear.
#[unsafe(no_mangle)]
extern "C" fn symfony_graph_cleanup(
    packed: *const Zval,
    mixed: *const ext_php_rs::ffi::Bucket,
    count: usize,
    output: *mut std::mem::MaybeUninit<*mut std::ffi::c_void>,
) -> bool {
    // SAFETY: The bridge owns one uninitialized slot per live entry.
    let handles = unsafe { std::slice::from_raw_parts_mut(output, count) };
    let inspect = |value: &Zval| {
        // SAFETY: Zend checks the node and its two slots without calling PHP.
        // The caller keeps the graph snapshot alive until cleanup finishes.
        let node = unsafe { symfony_zend_clearable_node(value) };
        (!node.is_null()).then_some(std::mem::MaybeUninit::new(node))
    };
    if packed.is_null() {
        // SAFETY: The nonempty mixed map has count live buckets and no holes.
        let buckets = unsafe { std::slice::from_raw_parts(mixed, count) };
        graph_cleanup::plan(buckets.iter().map(|entry| &entry.val), handles, inspect)
    } else {
        // SAFETY: The bridge verified a packed table with count live entries.
        let values = unsafe { std::slice::from_raw_parts(packed, count) };
        graph_cleanup::plan(values.iter(), handles, inspect)
    }
}

struct ServiceGraph(*mut Zval);

impl reference_analysis::Graph<Zval> for ServiceGraph {
    // Object handles, never pointers to buckets in the resizable map.
    type Node = *mut std::ffi::c_void;

    fn accepts(&self, id: &Zval, value: &Zval) -> bool {
        // SAFETY: The validated graph owns this array throughout the read
        // phase. No map or bucket borrow survives a call to node().
        let Some(nodes) = (unsafe { &*self.0 }).array() else {
            return false;
        };
        slot(nodes, id).is_none_or(|node| {
            // SAFETY: Validate the existing object's slots without calling PHP.
            unsafe { symfony_zend_graph_accepts(node, id, value) }
        })
    }

    fn node(&mut self, id: &Zval, value: &Zval) -> Self::Node {
        // SAFETY: All touched slots were checked against the same builder
        // snapshot. The exact graph roots both new and reused objects.
        unsafe { symfony_zend_graph_node(self.0, id, value) }
    }

    fn append(&mut self, source: Self::Node, target: Self::Node, edge: &AnalysisEdge<'_>) {
        // SAFETY: Both handles still belong to the graph. The bridge only
        // appends to checked lists and copies the original reference.
        unsafe { symfony_zend_graph_append(source, target, edge) };
    }
}

type AliasTarget<'a> = aliases::Destination<Option<(&'a Zval, &'a Zval)>>;

fn plan_aliases<'a>(
    table: &mut [AliasTarget<'a>],
    definitions: &'a ZendHashTable,
    links: &'a ZendHashTable,
) -> Option<()> {
    use aliases::Destination::{Next, Resolved};
    use ext_php_rs::flags::DataType;

    // Preserve bucket offsets, including deleted keys. A live lookup can
    // never point at a hole. Missing services have no graph entry either.
    for (index, target) in table.iter_mut().enumerate() {
        let alias = retention_slot(links, index)?;
        if matches!(alias.get_type(), DataType::Undef) {
            continue;
        }
        // SAFETY: Only the original Alias::__toString is a plain ID read.
        // This pass never invokes the deprecation machinery.
        let id = unsafe { symfony_zend_alias_id(alias, false).as_ref()? };
        // SAFETY: Zend resolves the checked string with PHP numeric key rules.
        let next = unsafe { symfony_zend_retention_target(links, id) };
        if next != usize::MAX {
            *target = Next(next);
        } else if let Some(definition) = slot(definitions, id) {
            // SAFETY: The live builder holds this slot throughout planning.
            if !unsafe { symfony_zend_graph_definition(definition) } {
                return None;
            }
            *target = Resolved(Some((id, definition)));
        }
    }
    aliases::resolve_all(table)
}

// A first autoload may replace the target or mutate either snapshot.
// The bridge has checked both maps and the two-node count. Confirm that
// the only existing nodes are exactly the first resolved pair.
fn alias_resume(
    nodes: &ZendHashTable,
    links: &ZendHashTable,
    table: &[AliasTarget<'_>],
    after: &Zval,
) -> Option<usize> {
    use aliases::Destination::Resolved;

    // SAFETY: The bridge validated the source as a PHP string key.
    let index = unsafe { symfony_zend_retention_target(links, after) };
    let Resolved(Some((id, definition))) = *table.get(index)? else {
        return None;
    };
    if table[..index].iter().any(|v| !matches!(v, Resolved(None))) {
        return None;
    }
    let alias = retention_slot(links, index)?;
    for (key, value) in [(after, alias), (id, definition)] {
        let node = slot(nodes, key)?;
        // SAFETY: Read the graph only before the first insertion.
        if !unsafe { symfony_zend_graph_accepts(node, key, value) } {
            return None;
        }
    }
    Some(index + 1)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_graph_aliases(
    nodes: *mut Zval,
    definitions: &ZendHashTable,
    links: &ZendHashTable,
    after: &Zval,
) -> bool {
    use aliases::Destination::Resolved;
    use reference_analysis::{Flags, Graph};

    let count = links.nNumUsed as usize;
    let mut small = [Resolved(None); 8];
    let mut large = Vec::new();
    let table = if count <= small.len() {
        &mut small[..count]
    } else {
        if large.try_reserve_exact(count).is_err() {
            return false;
        }
        large.resize(count, Resolved(None));
        large.as_mut_slice()
    };
    if plan_aliases(table, definitions, links).is_none() {
        return false;
    }

    let start = if after.is_null() {
        0
    } else {
        // SAFETY: The pass owns the checked graph. Drop the array borrow
        // before any insertion into the node map.
        let Some(index) = (unsafe { &*nodes })
            .array()
            .and_then(|map| alias_resume(map, links, table, after))
        else {
            return false;
        };
        index
    };
    // Alias keys are unique and disjoint from terminal IDs. Only
    // destination nodes can be shared, including the first PHP target.
    let mut graph = ServiceGraph(nodes);
    let null = Zval::null();
    for (index, target) in table.iter().enumerate().skip(start) {
        let Resolved(Some((id, definition))) = *target else {
            continue;
        };
        // SAFETY: The key and alias remain in the validated snapshot. The
        // graph owns the source before insertion can grow its node map.
        let source = unsafe { symfony_zend_graph_alias_source(nodes, links, index) };
        let dest = graph.node(id, definition);
        graph.append(
            source,
            dest,
            &AnalysisEdge {
                id,
                definition,
                reference: &null,
                flags: Flags {
                    lazy: false,
                    weak: false,
                    constructor: false,
                    multi: false,
                },
            },
        );
    }
    true
}

struct Analysis<'a> {
    root: &'a Zval,
    definitions: &'a ZendHashTable,
    aliases: &'a ZendHashTable,
    only: bool,
    proxy: bool,
    remaining: usize,
    edges: reference_analysis::Batch<AnalysisEdge<'a>>,
}

impl<'a> Analysis<'a> {
    fn definition(
        &mut self,
        value: &'a Zval,
        scope: reference_analysis::Scope,
        depth: u8,
    ) -> Option<()> {
        use crate::values::packed;
        let mut lazy = false;
        let mut fields = [std::ptr::null(); 6];
        // SAFETY: Exact definitions own all six checked fields until PHP resumes.
        if !unsafe { symfony_zend_analysis_fields(value, fields.as_mut_ptr(), &mut lazy) } {
            return None;
        }
        // SAFETY: Success supplies all six initialized slots of the rooted definition.
        let [factory, arguments, properties, calls, configurator, class] =
            fields.map(|p| unsafe { &*p });
        let deferred = if let Some(pair) = factory.array() {
            matches!(packed(pair)?, [owner, method]
                if owner.zend_str().is_some_and(|s| s.as_bytes() == b"Closure")
                && method.zend_str().is_some_and(|s| s.as_bytes() == b"fromCallable"))
                && (lazy
                    || class
                        .zend_str()
                        .is_some_and(|s| !matches!(s.as_bytes(), b"" | b"0" | b"Closure")))
        } else {
            false
        };
        let calls = packed(calls.array()?)?;
        let fields = reference_analysis::Definition {
            factory,
            arguments,
            properties,
            calls,
            configurator,
            deferred,
        };
        scope.visit(
            fields,
            depth == 0,
            self.only,
            |call| {
                if call.is_reference() {
                    return None;
                }
                match packed(call.array()?)? {
                    [_, _] => Some(false),
                    [_, _, flag] if !flag.is_reference() => flag.bool(),
                    _ => None,
                }
            },
            |child, phase| self.visit(child, phase, depth + 1),
        )
    }

    fn visit(
        &mut self,
        value: &'a Zval,
        scope: reference_analysis::Scope,
        depth: u8,
    ) -> Option<()> {
        use validity::TagValue;
        if depth > 48 || value.is_reference() {
            return None;
        }
        self.remaining = self.remaining.checked_sub(1)?;
        if value.scalar_or_null() {
            return Some(());
        }
        if let Some(array) = value.array() {
            use crate::values::{dense_buckets, packed};
            if let Some(items) = packed(array) {
                for item in items {
                    self.visit(item, scope, depth + 1)?;
                }
            } else {
                for entry in dense_buckets(array)? {
                    self.visit(&entry.val, scope, depth + 1)?;
                }
            }
            return Some(());
        }
        let object = value.object()?;
        if std::ptr::eq(object, self.root.object()?) {
            return Some(());
        }
        let mut behavior = 0;
        let mut typed = false;
        if let Some(id) =
            // SAFETY: The root retains this object and the bridge checks both reference classes.
            unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() }
        {
            // SAFETY: The alias snapshot and the original reference remain live during traversal.
            let id = unsafe { symfony_resolve_definition(self.aliases, id, false).as_ref()? };
            let Some(definition) = slot(self.definitions, id) else {
                // A null target makes ServiceReferenceGraph::connect return immediately.
                return Some(());
            };
            let mut lazy = false;
            // SAFETY: Only ordinary, initialized definitions can supply a lazy flag.
            if unsafe { symfony_zend_proxy_fields(definition, &mut lazy) }.is_null() {
                return None;
            }
            self.edges.push(AnalysisEdge {
                id,
                definition,
                reference: value,
                flags: scope.flags(behavior, self.proxy && lazy),
            });
            return Some(());
        }
        let mut iterator = false;
        if let Some(values) =
            // SAFETY: Only built-in argument wrappers lend a checked array of values.
            unsafe { symfony_zend_analysis_argument(value, &mut iterator).as_ref() }
        {
            return self.visit(values, scope.argument(iterator), depth + 1);
        }
        self.definition(value, scope, depth)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_reference_analysis(
    out: &mut Zval,
    root: &Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
    only: bool,
    proxy: bool,
    pass: *const Zval,
) {
    let mut plan = Analysis {
        root,
        definitions,
        aliases,
        only,
        proxy,
        remaining: 65_536,
        edges: reference_analysis::Batch::Inline(None),
    };
    if plan
        .definition(root, reference_analysis::Scope::default(), 0)
        .is_none()
    {
        return;
    }
    let edges = plan.edges.as_slice();
    // SAFETY: The read-only adapter passes null. The writer supplies its
    // live, exact AnalyzeServiceReferencesPass for the duration of this call.
    let Some(pass) = (unsafe { pass.as_ref() }) else {
        // SAFETY: The validated plan and all its inputs remain live.
        unsafe { symfony_zend_analysis_result(out, edges.as_ptr(), edges.len()) };
        return;
    };
    if edges.is_empty() {
        out.set_bool(true);
        return;
    }

    let mut id = std::ptr::null();
    // SAFETY: The pass roots the graph and identifier. No classes are
    // autoloaded and no PHP callbacks run while the plan is borrowed.
    let nodes = unsafe { symfony_zend_analysis_graph(pass, &mut id) };
    if !nodes.is_null() {
        // SAFETY: Success supplies the initialized string from currentId.
        let id = unsafe { &*id };
        if let Some(source) = slot(definitions, id)
            && !source.is_reference()
            && let (Some(stored), Some(current)) = (source.object(), root.object())
            && std::ptr::eq(stored, current)
        {
            out.set_bool(reference_analysis::connect(
                &mut ServiceGraph(nodes),
                id,
                root,
                edges,
            ));
        }
    }
}

unsafe extern "C" {
    fn symfony_zend_retention_slot(table: &ZendHashTable, index: usize) -> *const Zval;
    fn symfony_zend_retention_public(value: &Zval, alias: bool) -> i32;
    fn symfony_zend_retention_target(table: &ZendHashTable, id: &Zval) -> usize;
    fn symfony_zend_retention_fields(value: &Zval, fields: *mut *const Zval) -> bool;
    fn symfony_zend_retention_argument(value: &Zval) -> *const Zval;
    fn symfony_zend_connected_result(
        out: &mut Zval,
        table: &ZendHashTable,
        seen: *const u8,
        count: usize,
    );
}

fn canonical_call_arguments(row: &Zval) -> Option<&Zval> {
    use crate::values::packed;
    if row.is_reference() {
        return None;
    }
    let tuple = row.array()?;
    let fields = packed(tuple)?;
    let [name, arguments, ..] = fields else {
        return None;
    };
    let clone = match fields {
        [_, _] => false,
        [_, _, flag] if flag.is_true() && !flag.is_reference() => true,
        _ => return None,
    };
    if name.is_reference()
        || !arguments.is_array()
        || calls::row(
            name.zend_str()?.as_bytes(),
            clone,
            fields.len(),
            fresh_list(tuple),
        )? != calls::Row::Reuse
    {
        return None;
    }
    Some(arguments)
}

#[derive(Clone, Copy)]
enum ScanMode<'a> {
    Errors(&'a std::cell::Cell<Option<Zval>>),
    AutowireInline,
    Required,
    Parameters,
    Preload,
    HotPath,
    Recursive,
    Inlining,
    Subscribers,
    Registration { check_root: bool },
}

/// Visit only fields that AbstractRecursivePass would write back unchanged.
/// The caller discards the entire tentative result if a setter must run.
struct DefinitionScan<'a, F> {
    mode: ScanMode<'a>,
    reference: F,
    remaining: usize,
}

impl<F: FnMut(&Zval, i64) -> Option<()>> DefinitionScan<'_, F> {
    fn definition(&mut self, value: &Zval, depth: u8) -> Option<()> {
        use crate::values::packed;
        if depth > 0
            && matches!(self.mode, ScanMode::Preload)
            && preload_flags(value)? & (PRELOAD_BLOCKED | PRELOAD_INVALID) != 0
        {
            return Some(());
        }
        let mut fields = [std::ptr::null(); 5];
        // SAFETY: The bridge checks a plain definition and its initialized
        // arrays. The root owns the properties until the scan finishes.
        if !unsafe { symfony_zend_retention_fields(value, fields.as_mut_ptr()) } {
            return None;
        }
        if let ScanMode::Errors(issue) = self.mode {
            definition_errors::inspect(value, issue)?;
        }
        if matches!(self.mode, ScanMode::Required) {
            // SAFETY: The ordinary definition and its fields were checked above.
            // Recurse into children even if this definition needs no autowiring.
            if !unsafe { symfony_zend_required_inactive(value) } {
                return None;
            }
        }
        if matches!(self.mode, ScanMode::AutowireInline) && !autowire_inline::inactive(value)? {
            return None;
        }
        if matches!(self.mode, ScanMode::Parameters) {
            let mut class = std::ptr::null();
            // SAFETY: Retention checked this exact definition. The optional
            // class name is a borrowed property of the same live object.
            if !unsafe { symfony_zend_parameter_header(value, &mut class) } {
                return None;
            }
            // SAFETY: A non-null field holds a string or PHP null.
            if let Some(name) = unsafe { class.as_ref() }.and_then(Zval::zend_str) {
                parameter_resolution::literal(name.as_bytes()).then_some(())?;
            }
        }
        let pending = match self.mode {
            ScanMode::Registration { check_root } if check_root || depth > 0 => {
                Some("container.service_subscriber")
            }
            ScanMode::Subscribers => Some("container.service_subscriber.locator"),
            _ => None,
        };
        if let Some(tag) = pending {
            // SAFETY: Each nested ordinary definition owns its tag map.
            let tags = unsafe { symfony_zend_service_tags(value).as_ref()? };
            if tags.get(tag).is_some() {
                return None;
            }
        }
        // SAFETY: Each non-null slot points into the live definition.
        let [args, properties, calls, factory, configurator] =
            fields.map(|p| unsafe { p.as_ref() });
        self.visit(args?, depth + 1)?;
        self.visit(properties?, depth + 1)?;

        // setMethodCalls rebuilds the outer list and each tuple, including
        // their cursors and next numeric indices. Only skip canonical lists.
        let list = calls?.array()?;
        if list.is_empty() {
            if list.nNextFreeElement > 0 {
                return None;
            }
        } else {
            if !fresh_list(list) {
                return None;
            }
            for row in packed(list)? {
                let arguments = canonical_call_arguments(row)?;
                if matches!(self.mode, ScanMode::Parameters) {
                    let name = packed(row.array()?)?.first()?.zend_str()?;
                    parameter_resolution::literal(name.as_bytes()).then_some(())?;
                }
                self.visit(arguments, depth + 1)?;
            }
        }
        for callable in [factory, configurator].into_iter().flatten() {
            self.visit(callable, depth + 1)?;
        }
        Some(())
    }

    // Earlier passes can leave a simple LazyProxyArgument untouched. The
    // proxy pass itself must still visit it to install the new reference.
    fn inactive_proxy(&mut self, value: &Zval, depth: u8) -> Option<()> {
        use crate::values::{builtin_function, declared_field};
        const PROXY: &str = r"Symfony\Component\DependencyInjection\Argument\LazyProxyArgument";
        let interfaces = declared_field(value, PROXY, "interfaces")?.array()?;
        if !interfaces.is_empty()
            || interfaces.nNextFreeElement > 0
            || !declared_field(value, PROXY, "resolvedReference")?.is_null()
            || !builtin_function(
                r"symfony\component\dependencyinjection\argument\array_filter",
                "array_filter",
            )
        {
            return None;
        }
        self.visit(declared_field(value, PROXY, "service")?, depth + 2)
    }

    fn visit(&mut self, value: &Zval, depth: u8) -> Option<()> {
        use validity::TagValue;
        // AbstractRecursivePass evaluates !$v before skipScalars. PHP 8.5
        // can warn on NaN and the warning handler may change a later service.
        if depth > 48 || value.is_reference() || value.double().is_some_and(f64::is_nan) {
            return None;
        }
        self.remaining = self.remaining.checked_sub(1)?;
        if matches!(self.mode, ScanMode::Parameters) {
            if let Some(text) = value.zend_str() {
                return parameter_resolution::literal(text.as_bytes()).then_some(());
            }
            if let Some(table) = value.array() {
                return self.literal_array(table, depth);
            }
        }
        if value.scalar_or_null() {
            return Some(());
        }
        if value.is_array() {
            return value
                .all_children(|item| self.visit(item, depth + 1).is_some())
                .then_some(());
        }
        value.object()?;
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: Ordinary references own the checked string field. A
        // deserialized reference that would restore its default stays in PHP.
        let id = unsafe { symfony_zend_reference_id(value, &mut behavior, &mut typed).as_ref() };
        if let Some(id) = id {
            return (self.reference)(id, behavior);
        }
        if matches!(self.mode, ScanMode::HotPath) {
            let mut iterator = false;
            // SAFETY: Known iterator, closure and locator arguments stop the walk.
            if !unsafe { symfony_zend_analysis_argument(value, &mut iterator) }.is_null() {
                return Some(());
            }
            // SAFETY: Only a fully initialized lazy proxy can lend its
            // resolved reference. The original service is never traversed.
            if let Some(target) = unsafe { symfony_zend_hot_proxy(value).as_ref() } {
                return self.visit(target, depth + 1);
            }
            return self.definition(value, depth);
        }
        if matches!(self.mode, ScanMode::Errors(_)) {
            // This pass reads ArgumentInterface::getValues() without calling setValues().
            let mut iterator = false;
            // SAFETY: The adapter only lends arrays of exact built-in wrappers.
            let values = unsafe { symfony_zend_analysis_argument(value, &mut iterator).as_ref() };
            if let Some(items) = values {
                return self.visit(items, depth + 1);
            }
            return self.definition(value, depth);
        }
        // SAFETY: Only wrappers with a plain assignment setter lend their values.
        let values = unsafe { symfony_zend_retention_argument(value).as_ref() };
        if let Some(items) = values {
            if matches!(self.mode, ScanMode::Inlining) {
                return Some(());
            }
            return self.visit(items, depth + 1);
        }
        if matches!(
            self.mode,
            ScanMode::AutowireInline
                | ScanMode::Required
                | ScanMode::Parameters
                | ScanMode::Registration { .. }
        ) && self.inactive_proxy(value, depth).is_some()
        {
            return Some(());
        }
        self.definition(value, depth)
    }
}

fn retention_slot(table: &ZendHashTable, index: usize) -> Option<&Zval> {
    // SAFETY: The bridge checks the offset in the borrowed packed or mixed
    // table. The caller skips deleted slots before inspecting their data.
    unsafe { symfony_zend_retention_slot(table, index).as_ref() }
}

fn retained_definitions(
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) -> Option<(Vec<u8>, usize)> {
    use ext_php_rs::flags::DataType;
    use unused_definitions::Reachable;
    let mut live = Reachable::new(definitions.nNumUsed as usize);
    let target = |id: &Zval| {
        // SAFETY: All identifiers come from checked string slots. Zend
        // handles numeric keys without converting the service ID in Rust.
        let index = unsafe { symfony_zend_retention_target(definitions, id) };
        (index != usize::MAX).then_some(index)
    };
    let scan = |definition: &Zval, live: &mut Reachable| {
        DefinitionScan {
            mode: ScanMode::Recursive,
            reference: |id: &Zval, behavior| {
                if unused_definitions::retains(behavior) {
                    live.reference(target(id))?;
                }
                Some(())
            },
            remaining: 65_536,
        }
        .definition(definition, 0)
    };
    for (table, alias) in [(aliases, true), (definitions, false)] {
        for index in 0..table.nNumUsed as usize {
            let value = retention_slot(table, index)?;
            if matches!(value.get_type(), DataType::Undef) {
                continue;
            }
            // SAFETY: Visibility is read only for exact, non-lazy objects.
            match unsafe { symfony_zend_retention_public(value, alias) } {
                0 => continue,
                1 => {}
                _ => return None,
            }
            if alias {
                // SAFETY: The alias belongs to the snapshot. This pass
                // follows just its direct ID, even for an alias chain.
                let id = unsafe { symfony_zend_alias_id(value, false).as_ref()? };
                live.reference(target(id))?;
            } else {
                live.public(index)?;
                scan(value, &mut live)?;
            }
        }
    }
    while let Some(index) = live.next() {
        scan(retention_slot(definitions, index)?, &mut live)?;
    }
    live.finish()
}

#[unsafe(no_mangle)]
extern "C" fn symfony_connected_definitions(
    out: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) {
    if let Some((seen, count)) = retained_definitions(definitions, aliases) {
        // SAFETY: The flags cover every used slot, including holes, of the
        // same unmodified table. Zend copies the keys before returning.
        unsafe { symfony_zend_connected_result(out, definitions, seen.as_ptr(), count) };
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_definition_references(out: &mut Zval, definition: &Zval) {
    let mut ids = ZendHashTable::with_capacity(0);
    let mut scan = DefinitionScan {
        mode: ScanMode::Recursive,
        reference: |id: &Zval, behavior| {
            if unused_definitions::retains(behavior) {
                ids.push(crate::registry::copy(id)).ok()?;
            }
            Some(())
        },
        remaining: 65_536,
    };
    if scan.definition(definition, 0).is_some() {
        out.set_hashtable(ids);
    }
}

unsafe extern "C" {
    fn symfony_zend_alias_order(
        out: &mut Zval,
        table: &ZendHashTable,
        slots: *const usize,
        count: usize,
    );
    fn symfony_zend_last_root(out: &mut Zval, definitions: &ZendHashTable, index: usize);
    fn symfony_zend_alias_change(
        out: &mut Zval,
        values: &ZendHashTable,
        index: usize,
        next: usize,
        source: &Zval,
        target: &Zval,
        behavior: i64,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_alias_order(out: &mut Zval, aliases: &ZendHashTable) {
    use ext_php_rs::flags::DataType;
    if !crate::values::builtin_function(
        r"symfony\component\dependencyinjection\compiler\uasort",
        "uasort",
    ) {
        return;
    }
    let order = alias_replacement::order(aliases.nNumUsed as usize, |index| {
        let value = retention_slot(aliases, index)?;
        if matches!(value.get_type(), DataType::Undef) {
            return Some(None);
        }
        let mut deprecated = false;
        // SAFETY: The live table roots each ordinary alias. No getter runs.
        unsafe { symfony_zend_dump_alias(value, &mut deprecated).as_ref()? };
        Some(Some(deprecated))
    });
    if let Some(order) = order {
        // SAFETY: Each index identifies a live alias in the same table.
        // An empty order shares the already sorted array with PHP.
        unsafe { symfony_zend_alias_order(out, aliases, order.as_ptr(), order.len()) };
    }
}

fn unchanged_alias_definition(definition: &Zval, replacements: &ZendHashTable) -> bool {
    // Unlike service retention, renaming includes weak references too.
    DefinitionScan {
        mode: ScanMode::Recursive,
        reference: |id: &Zval, _| slot(replacements, id).is_none().then_some(()),
        remaining: 65_536,
    }
    .definition(definition, 0)
    .is_some()
}

fn unchanged_roots(
    definitions: &ZendHashTable,
    mut checked: impl FnMut(&Zval) -> bool,
) -> Option<usize> {
    use ext_php_rs::flags::DataType;
    let mut last = usize::MAX;
    for index in 0..definitions.nNumUsed as usize {
        let value = retention_slot(definitions, index)?;
        if matches!(value.get_type(), DataType::Undef) {
            continue;
        }
        // SAFETY: Only built-in definition classes can supply the tag map.
        match unsafe { symfony_zend_reference_available(value) } {
            0 => continue,
            1 if checked(value) => last = index,
            _ => return None,
        }
    }
    Some(last)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_alias_replacement(
    out: &mut Zval,
    value: &Zval,
    replacements: &ZendHashTable,
    offset: usize,
) {
    use alias_replacement::Step;
    use validity::TagValue;
    if offset == usize::MAX {
        if let Some(definitions) = value.array() {
            if let Some(index) = unchanged_roots(definitions, |value| {
                unchanged_alias_definition(value, replacements)
            }) {
                // SAFETY: The original table still owns the last visited key.
                unsafe { symfony_zend_last_root(out, definitions, index) };
            }
        } else if value.is_object() && unchanged_alias_definition(value, replacements) {
            out.set_bool(true);
        }
        return;
    }
    let Some(array) = value.array() else {
        return;
    };
    // Copy-on-write can compact holes after a replacement. Only dense
    // tables guarantee that a resumed position is the same PHP key.
    if array.nNumUsed != array.nNumOfElements {
        return;
    }
    let step = alias_replacement::next(array.nNumUsed as usize, offset, |index| {
        let item = retention_slot(array, index)?;
        if item.is_reference() {
            return None;
        }
        if item.scalar_or_null() {
            return Some(None);
        }
        item.object()?;
        let mut behavior = 0;
        let mut typed = false;
        // SAFETY: The array roots the checked Reference or TypedReference
        // until the bridge copies its ID. No PHP logging has happened yet.
        let source =
            unsafe { symfony_zend_reference_id(item, &mut behavior, &mut typed).as_ref()? };
        let Some(target) = slot(replacements, source) else {
            return Some(None);
        };
        if !(target.is_string() || target.is_long()) || target.is_reference() {
            return None;
        }
        Some(Some((source, target, behavior)))
    });
    match step {
        Some(Step::Done) => out.set_bool(true),
        Some(Step::Replace {
            index,
            next,
            change: (source, target, behavior),
        }) => {
            // SAFETY: The input array and map own all three borrowed values.
            unsafe { symfony_zend_alias_change(out, array, index, next, source, target, behavior) };
        }
        None => {}
    }
}

/// Read the lazy flag and class from the same live target. The caller
/// still resolves parameters and reflects the class in PHP.
#[unsafe(no_mangle)]
extern "C" fn symfony_lazy_proxy_target(
    out: &mut Zval,
    id: &Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) {
    // SAFETY: The id and all alias strings remain rooted by the caller.
    // Resolution declines cycles, lazy objects and custom alias readers.
    let Some(target) = (unsafe { symfony_resolve_definition(aliases, id, false).as_ref() }) else {
        return;
    };
    let Some(definition) = entry(definitions, target) else {
        return;
    };
    let mut fields = [std::ptr::null(); 6];
    let mut lazy = false;
    // SAFETY: Only an exact, initialized Definition lends these six fields.
    if !unsafe { symfony_zend_analysis_fields(definition, fields.as_mut_ptr(), &mut lazy) } {
        return;
    }
    if lazy {
        out.set_bool(true);
    } else {
        // SAFETY: Slot five is the class name owned by the live definition.
        // A null class needs PHP's parameter and type fallback.
        if let Some(name) = unsafe { fields[5].as_ref() }.filter(|name| name.is_string()) {
            *out = name.shallow_clone();
        }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_required_references(
    out: &mut Zval,
    value: &Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) {
    let checked = |definition: &Zval| {
        DefinitionScan {
            mode: ScanMode::Recursive,
            reference: |id: &Zval, behavior| {
                required_references::checked(behavior, || {
                    entry(definitions, id).is_some() || entry(aliases, id).is_some()
                })
                .then_some(())
            },
            remaining: 65_536,
        }
        .definition(definition, 0)
        .is_some()
    };
    if let Some(roots) = value.array() {
        if let Some(index) = unchanged_roots(roots, checked) {
            // SAFETY: The borrowed table still owns the last visited key.
            unsafe { symfony_zend_last_root(out, roots, index) };
        }
    } else if value.is_object() && checked(value) {
        out.set_bool(true);
    }
}

fn service_alternatives(
    id: &Zval,
    current: &Zval,
    names: &ZendHashTable,
) -> Option<ext_php_rs::boxed::ZBox<ZendHashTable>> {
    use crate::values::builtin_function;
    use ext_php_rs::flags::DataType;
    if !builtin_function(
        r"symfony\component\dependencyinjection\compiler\levenshtein",
        "levenshtein",
    ) || !builtin_function(
        r"symfony\component\dependencyinjection\compiler\str_contains",
        "str_contains",
    ) {
        return None;
    }

    let id = id.zend_str()?.as_bytes();
    let current = current.zend_str()?.as_bytes();
    let mut matcher = required_references::Alternatives::default();
    let mut found = ZendHashTable::with_capacity(0);
    for i in 0..names.nNumUsed as usize {
        let name = retention_slot(names, i)?;
        if matches!(name.get_type(), DataType::Undef) {
            continue;
        }
        if name.is_reference() || !name.is_string() {
            return None;
        }
        if matcher.matches(id, name.zend_str()?.as_bytes(), current) {
            found.push(crate::registry::copy(name)).ok()?;
        }
    }
    Some(found)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_service_alternatives(
    out: &mut Zval,
    id: &Zval,
    current: &Zval,
    names: &ZendHashTable,
) {
    if let Some(found) = service_alternatives(id, current, names) {
        out.set_hashtable(found);
    }
}

unsafe extern "C" {
    fn symfony_zend_inline_flags(definition: &Zval) -> i32;
    fn symfony_zend_inline_factory_owner(definition: &Zval) -> i32;
    fn symfony_zend_inline_edges(node: &Zval, incoming: bool) -> *const ZendHashTable;
    fn symfony_zend_inline_source(edge: &Zval, deferred: &mut bool) -> *const Zval;
    fn symfony_zend_inline_node(
        nodes: &ZendHashTable,
        roots: &ZendHashTable,
        index: usize,
    ) -> *const Zval;
    fn symfony_zend_inline_idle(
        out: &mut Zval,
        roots: &ZendHashTable,
        last: usize,
        first: *const Zval,
    );
}

fn inline_flags(definition: &Zval, same: bool) -> Option<inline_services::Service> {
    // SAFETY: The bridge reads initialized properties of ordinary definitions only.
    let flags = unsafe { symfony_zend_inline_flags(definition) };
    (flags >= 0).then_some(inline_services::Service {
        blocked: flags & 1 != 0,
        shared: flags & 2 != 0,
        public: flags & 4 != 0,
        same,
    })
}

fn inline_edges(node: &Zval, incoming: bool) -> Option<&[Zval]> {
    // SAFETY: The original graph owns this node and its edge array.
    let edges = unsafe { symfony_zend_inline_edges(node, incoming).as_ref()? };
    crate::values::packed(edges)
}

fn inline_source(edge: &Zval) -> Option<(&Zval, bool)> {
    let mut deferred = false;
    // SAFETY: The ordinary edge holds the source node and its string ID.
    let id = unsafe { symfony_zend_inline_source(edge, &mut deferred).as_ref()? };
    Some((id, deferred))
}

fn inline_action<'a>(
    nodes: &'a ZendHashTable,
    id: &'a Zval,
    definition: &Zval,
    service: inline_services::Service,
    connect: impl FnMut(&'a Zval),
) -> Option<inline_services::Action<&'a Zval>> {
    let edges = match slot(nodes, id) {
        None => None,
        Some(node) => Some(inline_edges(node, true)?),
    };
    inline_services::decide(
        service,
        id,
        edges.map(<[_]>::len),
        |i| {
            let (source, deferred) = inline_source(edges?.get(i)?)?;
            Some((source.zend_str()?.as_bytes(), source, deferred))
        },
        connect,
        || {
            // SAFETY: The original definition still owns the factory.
            match unsafe { symfony_zend_inline_factory_owner(definition) } {
                0 => Some(false),
                1 => Some(true),
                _ => None,
            }
        },
    )
}

fn inline_decision(
    out: &mut Zval,
    nodes: &ZendHashTable,
    id: &Zval,
    definition: &Zval,
    same: bool,
) -> Option<()> {
    use inline_services::Action;
    let service = inline_flags(definition, same)?;
    if service.keep() {
        out.set_bool(false);
        return Some(());
    }
    // Most private services have a single use. Keep its two connection
    // IDs on the stack and return the owner directly in that case.
    let mut pair = [None, None];
    let mut more = Vec::new();
    let mut count = 0usize;
    let action = inline_action(nodes, id, definition, service, |name| {
        if count < 2 {
            pair[count] = Some(name);
        } else {
            more.push(name);
        }
        count += 1;
    })?;
    if count == 0 {
        out.set_bool(matches!(action, Action::Inline));
        return Some(());
    }
    if matches!(action, Action::CheckOwner(_)) && count == 2
        || matches!(action, Action::Inline) && count == 1
    {
        *out = crate::registry::copy(pair[count - 1]?);
        return Some(());
    }
    let mut decision = Zval::new();
    match action {
        Action::Inline => decision.set_bool(true),
        Action::Keep => decision.set_bool(false),
        Action::Revisit => decision.set_null(),
        Action::CheckOwner(source) => decision = crate::registry::copy(source),
    }
    let mut links = ZendHashTable::with_capacity(count.try_into().ok()?);
    for source in pair.into_iter().flatten().chain(more) {
        links.push(crate::registry::copy(source)).ok()?;
    }
    let mut list = Zval::new();
    list.set_hashtable(links);
    let mut result = ZendHashTable::with_capacity(2);
    result.push(decision).ok()?;
    result.push(list).ok()?;
    out.set_hashtable(result);
    Some(())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_inline_service(
    out: &mut Zval,
    nodes: &ZendHashTable,
    id: &Zval,
    definition: &Zval,
    same: bool,
) {
    inline_decision(out, nodes, id, definition, same);
}

/// A round with only protected targets cannot inline anything. No later
/// iteration can observe its transient connection sets. Keep the last
/// visited ID and the first ID that binds the PHP prefix check.
fn idle_inline_roots(
    definitions: &ZendHashTable,
    nodes: &ZendHashTable,
    roots: &ZendHashTable,
    selected: &ZendHashTable,
) -> Option<(usize, *const Zval)> {
    use ext_php_rs::flags::DataType;
    let mut last = usize::MAX;
    let mut first: *const Zval = std::ptr::null();
    let mut rejected = std::collections::HashSet::new();
    if nodes.is_empty() {
        return Some((last, first));
    }
    for i in 0..roots.nNumUsed as usize {
        let root = retention_slot(roots, i)?;
        if matches!(root.get_type(), DataType::Undef) {
            continue;
        }
        // SAFETY: The index identifies a live root. The node map remains borrowed.
        let Some(node) = (unsafe { symfony_zend_inline_node(nodes, roots, i).as_ref() }) else {
            continue;
        };
        // SAFETY: isPublic() must be free of user callbacks, even on leaf nodes.
        if unsafe { symfony_zend_retention_public(root, false) } < 0 {
            return None;
        }
        for edge in inline_edges(node, false)? {
            let (source, _) = inline_source(edge)?;
            if entry(selected, source).is_none() {
                continue;
            }
            DefinitionScan {
                mode: ScanMode::Inlining,
                remaining: 65_536,
                reference: |id: &Zval, _| {
                    let Some(target) = slot(definitions, id) else {
                        return Some(());
                    };
                    if id.zend_str()?.as_bytes().starts_with(b".autowire_inline.") {
                        return None;
                    }
                    let service = inline_flags(target, false)?;
                    // Cache by table slot, since aliases can share one object.
                    // No PHP callback runs during this read-only traversal.
                    if !service.keep() && rejected.insert(std::ptr::from_ref(target)) {
                        use inline_services::Action;
                        match inline_action(nodes, id, target, service, |_| {})? {
                            Action::Revisit | Action::Keep => {}
                            Action::CheckOwner(_) | Action::Inline => return None,
                        }
                    }
                    if first.is_null() {
                        first = std::ptr::from_ref(id);
                    }
                    Some(())
                },
            }
            .definition(root, 0)?;
            last = i;
            break;
        }
    }
    if !first.is_null()
        && !crate::values::builtin_function(
            r"symfony\component\dependencyinjection\compiler\str_starts_with",
            "str_starts_with",
        )
    {
        return None;
    }
    Some((last, first))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_inline_roots(
    out: &mut Zval,
    definitions: &ZendHashTable,
    nodes: &ZendHashTable,
    roots: &ZendHashTable,
    selected: &ZendHashTable,
) {
    if let Some((last, first)) = idle_inline_roots(definitions, nodes, roots, selected) {
        // SAFETY: The root table owns all visited definitions and their references.
        // The bridge copies the key and optional ID before any PHP callback.
        unsafe { symfony_zend_inline_idle(out, roots, last, first) };
    }
}

unsafe extern "C" {
    fn symfony_zend_plain_reference_id(item: &Zval, allow_typed: bool) -> *const Zval;
}

fn unsubscribed(definition: &Zval) -> bool {
    DefinitionScan {
        mode: ScanMode::Subscribers,
        reference: |_: &Zval, _| Some(()),
        remaining: 65_536,
    }
    .definition(definition, 0)
    .is_some()
}

/// The parent array keeps each checked reference alive until PHP receives
/// the list of original keys. A custom object or nested scope cancels the
/// whole plan before PHP changes a field.
fn subscriber_keys(values: &ZendHashTable) -> Option<Zval> {
    use validity::TagValue;
    let mut result = Zval::null();
    if values.is_empty() {
        return Some(result);
    }
    let slots = service_subscribers::positions(values.nNumUsed as usize, |i| {
        let item = retention_slot(values, i)?;
        if item.is_reference() || item.double().is_some_and(f64::is_nan) {
            return None;
        }
        if item.scalar_or_null() || matches!(item.get_type(), ext_php_rs::flags::DataType::Undef) {
            return Some(None);
        }
        item.object()?;
        // SAFETY: The borrowed field contains an object. The bridge checks
        // its exact class, initialized properties and lazy state.
        let name = unsafe { symfony_zend_plain_reference_id(item, false).as_ref()? };
        Some(Some(name.zend_str()?.as_bytes()))
    })?;
    if !slots.is_empty() {
        let mut keys = ZendHashTable::with_capacity(slots.len().try_into().ok()?);
        for index in slots {
            let mut key = Zval::null();
            // SAFETY: Every selected index is a live reference in values.
            unsafe { symfony_zend_last_root(&mut key, values, index) };
            keys.push(key).ok()?;
        }
        result.set_hashtable(keys);
    }
    Some(result)
}

fn reference_changes(
    out: &mut Zval,
    value: &Zval,
    mut keys: impl FnMut(&ZendHashTable) -> Option<Zval>,
) -> Option<()> {
    use crate::values::packed;
    let mut fields = [std::ptr::null(); 5];
    // SAFETY: Only ordinary initialized definitions lend their fields.
    if !unsafe { symfony_zend_retention_fields(value, fields.as_mut_ptr()) } {
        return None;
    }
    // SAFETY: The definition owns each non-null property for this call.
    let [arguments, properties, calls, factory, configurator] =
        fields.map(|p| unsafe { p.as_ref() });
    if factory.is_some() || configurator.is_some() {
        return None;
    }
    let arguments = keys(arguments?.array()?)?;
    let properties = keys(properties?.array()?)?;
    let calls = calls?.array()?;
    let mut methods = Zval::null();
    if calls.is_empty() {
        if calls.nNextFreeElement > 0 {
            return None;
        }
    } else {
        if !fresh_list(calls) {
            return None;
        }
        let mut rows = ZendHashTable::with_capacity(calls.nNumOfElements);
        for (i, row) in packed(calls)?.iter().enumerate() {
            let keys = keys(canonical_call_arguments(row)?.array()?)?;
            if !keys.is_null() {
                rows.insert(i as i64, keys).ok()?;
            }
        }
        if !rows.is_empty() {
            methods.set_hashtable(rows);
        }
    }
    if arguments.is_null() && properties.is_null() && methods.is_null() {
        out.set_bool(true);
        return Some(());
    }
    let mut plan = ZendHashTable::with_capacity(3);
    for keys in [arguments, properties, methods] {
        plan.push(keys).ok()?;
    }
    out.set_hashtable(plan);
    Some(())
}

fn unchanged_private_definition(value: &Zval, aliases: &ZendHashTable) -> bool {
    if unchanged_alias_definition(value, aliases) {
        return true;
    }
    // The shared read-only scan accepts dense arrays. The key planner
    // also understands holes and preserves their PHP integer keys.
    if !aliases.is_empty() {
        return false;
    }
    let mut budget = private_references::Budget::default();
    let mut unchanged = Zval::null();
    reference_changes(&mut unchanged, value, |values| {
        budget.keys(values, aliases, 0)
    })
    .is_some()
        && unchanged.is_true()
}

/// An empty map still requires the recursive pass for custom getters
/// and noncanonical method calls. With aliases, plan one live definition
/// at a time, including every occurrence of the same reference.
#[unsafe(no_mangle)]
extern "C" fn symfony_private_references(out: &mut Zval, value: &Zval, aliases: &ZendHashTable) {
    if let Some(roots) = value.array() {
        if let Some(index) =
            unchanged_roots(roots, |root| unchanged_private_definition(root, aliases))
        {
            // SAFETY: The key belongs to this snapshot or is the empty sentinel.
            unsafe { symfony_zend_last_root(out, roots, index) };
        }
    } else if aliases.is_empty() {
        if unchanged_private_definition(value, aliases) {
            out.set_bool(true);
        }
    } else {
        let mut budget = private_references::Budget::default();
        reference_changes(out, value, |values| budget.keys(values, aliases, 0));
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_subscriber_plan(out: &mut Zval, value: &Zval, locator: &Zval) {
    if let Some(roots) = value.array() {
        if let Some(index) = unchanged_roots(roots, unsubscribed) {
            // SAFETY: roots owns the last eligible key or the sentinel.
            unsafe { symfony_zend_last_root(out, roots, index) };
        }
    } else if locator
        .zend_str()
        .is_some_and(|s| service_subscribers::active(s.as_bytes()))
    {
        reference_changes(out, value, subscriber_keys);
    } else if unsubscribed(value) {
        out.set_bool(true);
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_subscriber_type(value: &ext_php_rs::types::ZendStr) -> i32 {
    subscriber_registration::valid(value.as_bytes()).map_or(-1, i32::from)
}

/// The root array still needs registration for each tagged definition.
/// A single definition has already had its own tags processed by PHP.
#[unsafe(no_mangle)]
extern "C" fn symfony_subscriber_walk(out: &mut Zval, value: &Zval) {
    let roots = value.array();
    let checked = |definition: &Zval| {
        DefinitionScan {
            mode: ScanMode::Registration {
                check_root: roots.is_some(),
            },
            reference: |_: &Zval, _| Some(()),
            remaining: 65_536,
        }
        .definition(definition, 0)
        .is_some()
    };
    if let Some(roots) = roots {
        if let Some(index) = unchanged_roots(roots, checked) {
            // SAFETY: Only the sentinel or a live root key can be returned.
            unsafe { symfony_zend_last_root(out, roots, index) };
        }
    } else if value.is_object() && checked(value) {
        out.set_bool(true);
    }
}

unsafe extern "C" {
    fn symfony_zend_hot_flags(value: &Zval) -> i32;
    fn symfony_zend_hot_proxy(value: &Zval) -> *const Zval;
    fn symfony_zend_hot_changes(
        out: &mut Zval,
        definitions: &ZendHashTable,
        last: usize,
        additions: *const usize,
        count: usize,
        removals: *const usize,
        cleared: usize,
    );
}

fn hot_changes(definitions: &ZendHashTable) -> Option<hot_path::Changes> {
    use ext_php_rs::flags::DataType;
    let size = definitions.nNumUsed as usize;
    let mut plan = hot_path::Plan::new(size);
    for index in 0..size {
        let definition = retention_slot(definitions, index)?;
        if !matches!(definition.get_type(), DataType::Undef) {
            // SAFETY: The bridge only reads initialized fields on ordinary definitions.
            plan.root(index, unsafe { symfony_zend_hot_flags(definition) })?;
        }
    }
    while let Some(index) = plan.next() {
        DefinitionScan {
            mode: ScanMode::HotPath,
            reference: |id: &Zval, behavior| {
                if unused_definitions::retains(behavior) {
                    // SAFETY: The ID belongs to a live reference in this definition.
                    let slot = unsafe { symfony_zend_retention_target(definitions, id) };
                    if slot != usize::MAX {
                        plan.reference(slot)?;
                    }
                }
                Some(())
            },
            remaining: 65_536,
        }
        .definition(retention_slot(definitions, index)?, 0)?;
    }
    let result = plan.finish()?;
    if !result.additions.is_empty() {
        // Two IDs can share the same mutable definition. Preserve the exact
        // PHP visit order when adding a tag could affect another root.
        let mut seen = std::collections::HashSet::with_capacity(definitions.len());
        for i in 0..size {
            let value = retention_slot(definitions, i)?;
            if !matches!(value.get_type(), DataType::Undef)
                && !seen.insert(std::ptr::from_ref(value.object()?))
            {
                return None;
            }
        }
    }
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_hot_path(out: &mut Zval, definitions: &ZendHashTable) {
    if let Some(changes) = hot_changes(definitions) {
        // SAFETY: The root and every changed slot are still owned by this table.
        unsafe {
            symfony_zend_hot_changes(
                out,
                definitions,
                changes.last.unwrap_or(usize::MAX),
                changes.additions.as_ptr(),
                changes.additions.len(),
                changes.removals.as_ptr(),
                changes.removals.len(),
            )
        };
    }
}

unsafe extern "C" {
    fn symfony_zend_no_preload_flags(value: &Zval) -> i32;
    fn symfony_zend_definition_list(
        out: &mut Zval,
        table: &ZendHashTable,
        slots: *const usize,
        count: usize,
    );
}

const PRELOAD_PUBLIC: i32 = 1;
const PRELOAD_BLOCKED: i32 = 2;
const PRELOAD_INVALID: i32 = 4;
const PRELOAD_SHARED: i32 = 8;

fn preload_flags(definition: &Zval) -> Option<i32> {
    // SAFETY: Only exact, initialized definitions lend their fields.
    let flags = unsafe { symfony_zend_no_preload_flags(definition) };
    (flags >= 0).then_some(flags)
}

fn preload_exclusions(definitions: &ZendHashTable, aliases: &ZendHashTable) -> Option<Vec<usize>> {
    use ext_php_rs::flags::DataType;
    if !crate::values::builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_pop",
        "array_pop",
    ) {
        return None;
    }
    let size = definitions.nNumUsed as usize;
    let mut plan = no_preload::Plan::new(size);
    let mut shared = std::collections::HashSet::new();
    for i in 0..size {
        let value = retention_slot(definitions, i)?;
        if matches!(value.get_type(), DataType::Undef) {
            continue;
        }
        let flags = preload_flags(value)?;
        // Two keys sharing a definition can consume the same temporary tag.
        if flags & PRELOAD_SHARED != 0 && !shared.insert(std::ptr::from_ref(value.object()?)) {
            return None;
        }
        plan.definition(
            i,
            flags & PRELOAD_PUBLIC != 0,
            flags & PRELOAD_BLOCKED != 0,
            flags & PRELOAD_INVALID != 0,
        )?;
    }
    let target = |plan: &mut no_preload::Plan, id: &Zval| {
        // SAFETY: IDs are strings borrowed from a checked alias or reference.
        let index = unsafe { symfony_zend_retention_target(definitions, id) };
        if index != usize::MAX {
            plan.target(index)?;
        }
        Some(())
    };
    for i in 0..aliases.nNumUsed as usize {
        let alias = retention_slot(aliases, i)?;
        if matches!(alias.get_type(), DataType::Undef) {
            continue;
        }
        // SAFETY: Alias fields are checked before reading their current values.
        match unsafe { symfony_zend_retention_public(alias, true) } {
            0 => continue,
            1 => {}
            _ => return None,
        }
        // SAFETY: The original table owns the alias until the walk finishes.
        let id = unsafe { symfony_zend_alias_id(alias, false).as_ref()? };
        target(&mut plan, id)?;
    }
    while let Some(slot) = plan.next() {
        DefinitionScan {
            mode: ScanMode::Preload,
            reference: |id: &Zval, behavior| {
                if unused_definitions::retains(behavior) {
                    target(&mut plan, id)?;
                }
                Some(())
            },
            remaining: 65_536,
        }
        .definition(retention_slot(definitions, slot)?, 0)?;
    }
    plan.finish()
}

#[unsafe(no_mangle)]
extern "C" fn symfony_no_preload(
    out: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
) {
    if let Some(slots) = preload_exclusions(definitions, aliases) {
        // SAFETY: Each selected slot is live in the unchanged definition table.
        unsafe { symfony_zend_definition_list(out, definitions, slots.as_ptr(), slots.len()) };
    }
}

unsafe extern "C" {
    fn symfony_zend_iterator_root(
        out: &mut Zval,
        definitions: &ZendHashTable,
        slot: usize,
        next: usize,
        custom: bool,
        previous: usize,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tagged_iterator_walk(
    out: &mut Zval,
    definitions: &ZendHashTable,
    start: usize,
    observed: bool,
) {
    definition_roots(out, definitions, start, observed, ScanMode::Recursive, true);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_roots(
    out: &mut Zval,
    definitions: &ZendHashTable,
    start: usize,
    observed: bool,
    resume: bool,
) {
    definition_roots(
        out,
        definitions,
        start,
        observed || !parameter_functions(),
        ScanMode::Parameters,
        resume,
    );
}

fn definition_roots(
    out: &mut Zval,
    definitions: &ZendHashTable,
    start: usize,
    observed: bool,
    mode: ScanMode<'_>,
    resume: bool,
) {
    use ext_php_rs::flags::DataType;
    use tagged_iterators::{Root, Step};
    let step = tagged_iterators::walk(definitions.nNumUsed as usize, start, |slot| {
        let Some(value) = retention_slot(definitions, slot) else {
            return Root::Custom;
        };
        if matches!(value.get_type(), DataType::Undef) {
            return Root::Skip;
        }
        if observed {
            return Root::Custom;
        }
        // SAFETY: Only built-in definitions expose their exclusion tag.
        match unsafe { symfony_zend_reference_available(value) } {
            0 => return Root::Skip,
            1 => {}
            _ => return Root::Custom,
        }
        let mut scan = DefinitionScan {
            mode,
            reference: |_: &Zval, _| Some(()),
            remaining: 65_536,
        };
        if scan.definition(value, 0).is_some() {
            Root::Unchanged
        } else {
            Root::Visit
        }
    });
    // Before the first array reconstruction in PHP, skip only a fully
    // literal graph. A callback might bind namespace functions mid-pass.
    if !resume && matches!(step, Some(Step::Visit { .. })) {
        return;
    }
    // SAFETY: All reported slots are live keys in this borrowed snapshot.
    // The bridge copies them before PHP can start the next visit.
    unsafe {
        match step {
            Some(Step::Done(last)) => {
                symfony_zend_last_root(out, definitions, last.unwrap_or(usize::MAX))
            }
            Some(Step::Visit {
                slot,
                next,
                previous,
            }) => symfony_zend_iterator_root(
                out,
                definitions,
                slot,
                next,
                previous.is_some(),
                previous.flatten().unwrap_or(usize::MAX),
            ),
            None => {}
        }
    }
}

unsafe extern "C" {
    fn symfony_zend_parameter_header(value: &Zval, name: *mut *const Zval) -> bool;
}

impl<F: FnMut(&Zval, i64) -> Option<()>> DefinitionScan<'_, F> {
    fn literal_array(&mut self, array: &ZendHashTable, depth: u8) -> Option<()> {
        use crate::values::{dense_buckets, packed};
        use parameter_resolution::{literal, reusable};

        let list = packed(array);
        reusable(
            array.nInternalPointer,
            array.nNextFreeElement,
            array.nNumUsed,
            list.is_some(),
        )
        .then_some(())?;
        if let Some(items) = list {
            for item in items {
                self.visit(item, depth + 1)?;
            }
        } else {
            for b in dense_buckets(array)? {
                // SAFETY: Only string keys in a dense, borrowed map. PHP
                // must rebuild mixed integer keys and their append index.
                let key = unsafe { b.key.as_ref()? };
                literal(key.as_bytes()).then_some(())?;
                self.visit(&b.val, depth + 1)?;
            }
        }
        Some(())
    }
}

fn parameter_functions() -> bool {
    use crate::values::builtin_function;
    builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_keys",
        "array_keys",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_combine",
        "array_combine",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\parameterbag\str_contains",
        "str_contains",
    )
}

fn parameter_item<'a>(
    value: &'a Zval,
    parameters: &'a ZendHashTable,
    matched: &mut bool,
) -> Option<&'a Zval> {
    use parameter_resolution::{direct_name, literal};
    use validity::TagValue;
    if value.is_reference() || !value.scalar_or_null() || value.double().is_some_and(f64::is_nan) {
        return None;
    }
    let Some(text) = value.zend_str() else {
        return Some(value);
    };
    if literal(text.as_bytes()) {
        return Some(value);
    }
    let name = direct_name(text.as_bytes())?;
    // SAFETY: The parameter bag roots the string-indexed table throughout
    // the lookup. A null pointer denotes absence, distinct from PHP null.
    let replacement = unsafe {
        ext_php_rs::ffi::zend_hash_str_find(parameters, name.as_ptr().cast(), name.len())
            .as_ref()?
    };
    // When resolveArrays is false PHP also coerces the result to bool.
    if replacement.is_reference()
        || replacement.double().is_some_and(f64::is_nan)
        || !replacement.scalar_or_null()
        || replacement
            .zend_str()
            .is_some_and(|s| !literal(s.as_bytes()))
    {
        return None;
    }
    *matched = true;
    Some(replacement)
}

fn resolve_parameters(input: &ZendHashTable, parameters: &ZendHashTable) -> Option<(Zval, bool)> {
    use crate::values::{dense_buckets, packed};
    if !parameter_functions()
        || !crate::values::builtin_function(
            r"symfony\component\dependencyinjection\parameterbag\str_starts_with",
            "str_starts_with",
        )
    {
        return None;
    }
    let mut matched = false;
    let mut result = ZendHashTable::with_capacity(input.nNumOfElements);
    if let Some(items) = packed(input) {
        for value in items {
            let resolved = parameter_item(value, parameters, &mut matched)?;
            // SAFETY: Each scalar is still rooted by the input or the bag.
            if !unsafe { symfony_zend_inherit_append(&mut *result, resolved) } {
                return None;
            }
        }
    } else {
        for b in dense_buckets(input)? {
            // SAFETY: The borrowed input keeps each non-null key alive.
            if let Some(key) = unsafe { b.key.as_ref() } {
                parameter_resolution::literal(key.as_bytes()).then_some(())?;
            }
            let resolved = parameter_item(&b.val, parameters, &mut matched)?;
            // SAFETY: Keys come from distinct live input slots and the output
            // owns a copy of the string key and each selected scalar.
            if !unsafe { symfony_zend_inherit_write(&mut *result, b.key, b.h, false, resolved) } {
                return None;
            }
        }
    }
    let mut output = Zval::new();
    output.set_hashtable(result);
    Some((output, matched))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_values(
    out: &mut Zval,
    input: &ZendHashTable,
    parameters: &ZendHashTable,
) -> bool {
    let Some((result, matched)) = resolve_parameters(input, parameters) else {
        return false;
    };
    *out = result;
    matched
}

unsafe extern "C" {
    fn symfony_zend_required_inactive(value: &Zval) -> bool;
    fn symfony_zend_required_slot(
        table: &ZendHashTable,
        slot: u32,
        methods: bool,
        prototype: *mut *const std::ffi::c_void,
    ) -> i32;
    fn symfony_zend_required_prototype(
        method: *const std::ffi::c_void,
        prototype: *mut *const std::ffi::c_void,
    ) -> i32;
    fn symfony_zend_required_names(
        out: &mut Zval,
        table: &ZendHashTable,
        methods: bool,
        slots: *const u32,
        length: usize,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_required_walk(
    out: &mut Zval,
    definitions: &ZendHashTable,
    start: usize,
    observed: bool,
) {
    definition_roots(out, definitions, start, observed, ScanMode::Required, true);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_required_members(out: &mut Zval, table: &ZendHashTable, methods: bool) {
    use required_members::Member;
    use std::ffi::c_void;

    // A namespaced strtolower must still see every method, even unmarked ones.
    if methods
        && !crate::values::builtin_function(
            r"symfony\component\dependencyinjection\compiler\strtolower",
            "strtolower",
        )
    {
        return;
    }

    fn decode(read: impl FnOnce(*mut *const c_void) -> i32) -> Option<Member<*const c_void>> {
        let mut prototype = std::ptr::null();
        match read(&mut prototype) {
            0 => Some(Member::Absent),
            1 => Some(Member::Required),
            2 if !prototype.is_null() => Some(Member::Prototype(prototype)),
            _ => None,
        }
    }
    let selected = required_members::select(
        table.nNumUsed,
        |slot| {
            decode(|next| {
                // SAFETY: The bridge provided a linked class's member table.
                unsafe { symfony_zend_required_slot(table, slot, methods, next) }
            })
        },
        |method| {
            decode(|next| {
                // SAFETY: The prototype belongs to the same live class graph.
                unsafe { symfony_zend_required_prototype(method, next) }
            })
        },
    );
    if let Some(slots) = selected {
        // SAFETY: Only validated live slots are returned. No PHP callback
        // runs between visiting the table and copying the member names.
        unsafe { symfony_zend_required_names(out, table, methods, slots.as_ptr(), slots.len()) };
    }
}
