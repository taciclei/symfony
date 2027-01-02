use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{
    IS_ARRAY, IS_DOUBLE, IS_FALSE, IS_LONG, IS_NULL, IS_STRING, IS_TRUE, zend_hash_add,
    zend_hash_find, zend_hash_index_find, zend_hash_index_update, zend_hash_str_find,
    zend_throw_exception,
};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals};
use std::cell::{Cell, OnceCell};
use std::ffi::{CStr, CString, c_char};

use crate::registry::{caught, copy, insert, pending_exception};
use crate::values::{Layout, declared_field, lookup_string, packed, slot, visit};

mod access;
mod attributes;
mod csv;
mod date;
mod denormalize;
mod direct;
pub(crate) mod getter;
mod inherited;
mod json;
mod names;
mod writing;
mod xml;

const OBJECT: &str = r"Symfony\Component\Serializer\Normalizer\ObjectNormalizer";
const SERIALIZER: &str = r"Symfony\Component\Serializer\Serializer";
const METADATA: &str = r"Symfony\Component\Serializer\Mapping\AttributeMetadata";
const ACCESSOR: &str = r"Symfony\Component\PropertyAccess\PropertyAccessor";
/// The plans that a normalizer keeps for its classes and groups.
const PLANS: usize = 1000;
const DISCRIMINATOR: &str = r"Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping";
const DATES: &str = r"Symfony\Component\Serializer\Normalizer\DateTimeNormalizer";
const ENUMS: &str = r"Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer";
const PROPERTY_PATH: &str = r"Symfony\Component\PropertyAccess\PropertyPath";
const COUNTERS: &str = "circular_reference_limit_counters";
const ATTRIBUTES: &str = "attributes";
// Leave deeper graphs to PHP, which checks its own stack limit.
const DEPTH: usize = 64;
// The marks of a lazy object, in its extra flags.
pub(crate) const LAZY: u32 = 3 << 30;

thread_local! {
    static DATES_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    // The lists that are being normalized, one inside the other.
    static LISTS: Cell<usize> = const { Cell::new(0) };
    static SERIALIZER_LAYOUT: Cell<Layout<4>> = const { Cell::new(Layout::EMPTY) };
    // The properties of the normalizer that each value needs.
    static OWN_SLOTS: Cell<(*const ClassEntry, [usize; 3])> =
        const { Cell::new((std::ptr::null(), [0; 3])) };
}

pub(crate) fn reset() {
    DATES_LAYOUT.set(Layout::EMPTY);
    LISTS.set(0);
    SERIALIZER_LAYOUT.set(Layout::EMPTY);
    OWN_SLOTS.set((std::ptr::null(), [0; 3]));
    json::reset();
    attributes::reset();
    inherited::reset();
    names::reset();
}

unsafe extern "C" {
    fn symfony_zend_inherited_field(
        receiver: *const Zval,
        name: *const c_char,
        length: usize,
    ) -> *const Zval;
    fn symfony_zend_public_slot(value: *const Zval, name: *const ZendStr) -> *const Zval;
    fn symfony_zend_property_method(value: *const Zval, name: *const ZendStr) -> bool;
    fn symfony_zend_bag_find(parameters: *const ZendHashTable, key: *const Zval) -> *const Zval;
    fn symfony_zend_closure_scope(closure: *const Zval, name: *const c_char, length: usize)
    -> bool;
    fn symfony_zend_call_public(
        receiver: *const Zval,
        name: *const c_char,
        length: usize,
        count: u32,
        arguments: *mut Zval,
        result: *mut Zval,
    ) -> bool;
}

fn class(value: &Zval) -> Option<String> {
    value.dereference().object()?.get_class_name().ok()
}

fn class_name(value: &Zval) -> Option<&ZendStr> {
    // SAFETY: A live object keeps its class, and the class its name.
    unsafe { value.dereference().object()?.ce.as_ref()?.name.as_ref() }
}

fn is(value: &Zval, names: &[&str]) -> bool {
    class_name(value).is_some_and(|class| {
        let class = class.as_bytes();
        names.iter().any(|name| name.as_bytes() == class)
    })
}

// Zend stores the hash of a key in the key itself.
pub(crate) fn find<'a>(table: &'a ZendHashTable, key: &ZendStr) -> Option<&'a Zval> {
    // SAFETY: Both are live. The table owns the value, and no PHP code runs.
    unsafe { zend_hash_find(table, std::ptr::from_ref(key).cast_mut()).as_ref() }
        .map(Zval::dereference)
}

pub(crate) fn find_bytes<'a>(table: &'a ZendHashTable, key: &[u8]) -> Option<&'a Zval> {
    // SAFETY: Both are live. The table owns the value, and no PHP code runs.
    unsafe { zend_hash_str_find(table, key.as_ptr().cast(), key.len()).as_ref() }
        .map(Zval::dereference)
}

fn entry<'a>(context: &'a Zval, name: &str) -> Option<&'a Zval> {
    find_bytes(context.array()?, name.as_bytes())
}

pub(crate) fn call<const N: usize>(
    receiver: &Zval,
    name: &CStr,
    mut args: [Zval; N],
) -> PhpResult<Zval> {
    let mut result = Zval::null();
    // SAFETY: Owned arguments and the receiver stay rooted during the call.
    let called = unsafe {
        symfony_zend_call_public(
            receiver.dereference(),
            name.as_ptr(),
            name.count_bytes(),
            N as u32,
            args.as_mut_ptr(),
            &mut result,
        )
    };
    pending_exception()?;
    called
        .then_some(result)
        .ok_or_else(|| PhpException::from("Missing serializer method."))
}

// Call a name converter. PHP reports its error later, after it has read the
// attributes or called the constructor.
fn convert(converter: &Zval, method: &CStr, arguments: [Zval; 4]) -> PhpResult<Option<Zval>> {
    let name = call(converter, method, arguments).ok();
    if name.is_none() {
        drop(caught()?);
    }
    Ok(name)
}

// The caller checks that the normalizer extends the class of the property.
fn inherited_slot<'a>(normalizer: &'a Zval, name: &'static str) -> Option<&'a Zval> {
    // SAFETY: The object owns the slot. The borrow ends before PHP code runs.
    unsafe {
        symfony_zend_inherited_field(normalizer.dereference(), name.as_ptr().cast(), name.len())
            .as_ref()
    }
}

fn inherited_field<'a>(normalizer: &'a Zval, name: &'static str) -> Option<&'a Zval> {
    inherited_slot(normalizer, name).map(Zval::dereference)
}

// The serializer, the property accessor and the plans of an ObjectNormalizer.
fn own(normalizer: &Zval) -> Option<[&Zval; 3]> {
    let object = normalizer.dereference().object()?;
    let (class, mut offsets) = OWN_SLOTS.get();
    if !std::ptr::eq(object.ce, class) {
        for (offset, name) in
            offsets
                .iter_mut()
                .zip(["serializer", "propertyAccessor", "normalizationPlans"])
        {
            // SAFETY: The object owns the slot. Only its address is read.
            let slot = unsafe {
                symfony_zend_inherited_field(
                    normalizer.dereference(),
                    name.as_ptr().cast(),
                    name.len(),
                )
            };
            if slot.is_null() {
                return None;
            }
            *offset = slot.addr() - std::ptr::from_ref(object).addr();
        }
        OWN_SLOTS.set((object.ce, offsets));
    }
    // SAFETY: The offsets belong to this exact class. A lazy object has
    // undefined slots, which no reader accepts.
    Some(offsets.map(|offset| unsafe { slot(object, offset) }))
}

/// Add an entry to a new array.
fn add(result: &mut Zval, key: Option<&ZendStr>, index: u64, mut value: Zval) -> PhpResult {
    let table = crate::listener_array(result)?;
    // SAFETY: The array is not shared. On success it takes over the value and
    // its own reference to the key.
    let added = unsafe {
        match key {
            Some(key) => zend_hash_add(table, std::ptr::from_ref(key).cast_mut(), &raw mut value),
            None => zend_hash_index_update(table, index, &raw mut value),
        }
    };
    if added.is_null() {
        // Two attributes have the same name, so the last one wins.
        let key = key.ok_or_else(|| PhpException::from("Invalid array key."))?;
        let mut name = Zval::null();
        name.set_zend_string(ZendStr::new(key.as_bytes(), false));
        return insert(result, &name, value);
    }
    std::mem::forget(value);
    Ok(())
}

fn array_of(size: usize) -> Zval {
    let mut result = Zval::new();
    result.set_hashtable(ZendHashTable::with_capacity(
        u32::try_from(size).unwrap_or(0),
    ));
    result
}

// Call a method in the scope of the calling PHP method. An exception that a
// void method throws is only visible in the engine.
fn scoped(
    normalizer: &Zval,
    name: &str,
    arguments: Vec<&dyn ext_php_rs::convert::IntoZvalDyn>,
) -> PhpResult<Zval> {
    let result = normalizer.try_call_method(name, arguments);
    pending_exception()?;
    Ok(result?)
}

fn empty(value: Option<&Zval>) -> bool {
    value
        .and_then(|value| value.dereference().array())
        .is_some_and(ZendHashTable::is_empty)
}

// Options read by the encoders and the date normalizer only. Messenger adds one
// for its own normalizers, whose answers are not cached: PHP asks them.
fn neutral(name: &str) -> bool {
    matches!(
        name,
        "json_encode_options"
            | "json_decode_options"
            | "json_decode_associative"
            | "json_decode_recursion_depth"
            | "datetime_format"
            | "datetime_timezone"
            | "datetime_cast"
            | "datetime_force_timezone"
            | "messenger_serialization"
    )
}

// The options that #[Context] can give to an attribute in a plan, which holds
// no objects.
fn date_options(options: &Zval) -> bool {
    options.array().is_some_and(|options| {
        visit(options, |entry| {
            let value = entry.value.dereference();
            (value.is_null() || value.is_string() || value.is_bool())
                && entry
                    .key
                    .and_then(|key| key.as_str().ok())
                    .is_some_and(|name| name.starts_with("datetime_") && neutral(name))
        })
    })
}

// Give their chosen attributes to the children, or remove the option.
fn limit(context: &mut Zval, attributes: Zval) -> PhpResult {
    let name = ATTRIBUTES.into_zval(false)?;
    if attributes.is_null() {
        drop(crate::registry::remove(context, &name)?);
        return Ok(());
    }
    insert(context, &name, attributes)
}

fn merge(context: &mut Zval, options: &Zval) -> PhpResult {
    for (name, value) in options.array().into_iter().flat_map(ZendHashTable::iter) {
        insert(
            context,
            &crate::subscriber::event_name(name)?,
            copy(value.dereference()),
        )?;
    }
    Ok(())
}

// The keys of a #[SerializedPath], or None if a part of it is not a key.
fn path_keys(path: &Zval) -> Option<Zval> {
    let field = |name| {
        is(path, &[PROPERTY_PATH])
            .then(|| declared_field(path, PROPERTY_PATH, name)?.array())
            .flatten()
    };
    let all = |flags: &ZendHashTable, expected| {
        visit(flags, |flag| {
            flag.value.dereference().bool() == Some(expected)
        })
    };
    if !all(field("isIndex")?, true) || !all(field("isNullSafe")?, false) {
        return None;
    }
    let mut keys = Zval::new_array();
    for key in field("elements")?.values() {
        crate::listener_array(&mut keys)
            .ok()?
            .push(copy(key))
            .ok()?;
    }
    Some(keys)
}

// Whether a value can be added at this path without an object, a reference or
// another value in the way.
fn vacant(data: &Zval, path: &[Zval]) -> bool {
    let mut current = data;
    for key in path {
        let Some(array) = current.array() else {
            return false;
        };
        // SAFETY: The table owns the slot, and no PHP code runs.
        match unsafe { symfony_zend_bag_find(array, key).as_ref() } {
            Some(slot) if !slot.is_reference() => current = slot,
            Some(_) => return false,
            None => return true,
        }
    }
    current.is_null()
}

fn place(target: &mut Zval, path: &[Zval], value: Zval) -> PhpResult {
    let [key, rest @ ..] = path else {
        return Ok(());
    };
    if rest.is_empty() {
        return insert(target, key, value);
    }
    let table = crate::listener_array(target)?;
    if let Some(child) = table.get_mut(crate::registry::key(key)?) {
        return place(child, rest, value);
    }
    let mut child = Zval::new_array();
    place(&mut child, rest, value)?;
    table.insert(crate::registry::key(key)?, child)?;
    Ok(())
}

fn default_options(options: &ZendHashTable) -> bool {
    visit(options, |entry| {
        let value = entry.value.dereference();
        match entry.key.and_then(|key| key.as_str().ok()) {
            Some("allow_extra_attributes") => true,
            // PHP handles the cycles.
            Some("circular_reference_handler") => true,
            Some("skip_null_values") => value.is_null() || value.is_bool(),
            Some("circular_reference_limit") => value.long() == Some(1),
            Some("ignored_attributes") => empty(Some(value)),
            Some("exclude_from_cache_key") => value.array().is_some_and(|keys| {
                keys.len() == 1 && keys.get_index(0).and_then(Zval::str) == Some(COUNTERS)
            }),
            Some(name) => neutral(name),
            None => false,
        }
    })
}

#[derive(Default)]
struct Options {
    groups: String,
    // The option of the normalizer replaces a missing one.
    skip_null: Option<bool>,
    // Whether PHP is already normalizing an object around this value.
    counters: bool,
    // Whether an object without values stays an object.
    preserve: bool,
    // Whether the attributes with a maximum depth are counted.
    depths: bool,
    // Whether some attributes have a callback.
    callbacks: bool,
    // The chosen attributes at the current level, or null without a choice.
    // None if the context does not have this option.
    attributes: Option<Zval>,
    // The length of the part of the groups that is the same at each level.
    shared: usize,
}

impl Options {
    // The key of the plans also depends on the attributes of the level.
    fn select(&mut self, attributes: Zval) {
        self.groups.truncate(self.shared);
        if let Some(chosen) = attributes.array() {
            self.groups.push_str("\x01a");
            visit(chosen, |entry| {
                let value = entry.value.dereference();
                if let Some(name) = entry.key.and_then(|key| key.as_str().ok())
                    && !value.is_null()
                {
                    name_key('k', name, &mut self.groups);
                }
                if let Some(name) = value.str() {
                    name_key('v', name, &mut self.groups);
                }
                true
            });
        }
        self.attributes = Some(attributes);
    }

    // The choice for the children of an attribute, if the context has this option.
    fn below(&self, attribute: &Zval) -> Option<Zval> {
        let chosen = self.attributes.as_ref()?.array();
        let below = chosen.and_then(|chosen| lookup_string(chosen, attribute));
        Some(below.map(copy).unwrap_or_default())
    }

    // Go to the children of an attribute, and return what restores this level.
    fn descend(&mut self, attribute: &Zval) -> Option<Zval> {
        if self.attributes.as_ref()?.is_null() {
            return None;
        }
        let below = self.below(attribute)?;
        let level = self.attributes.take();
        self.select(below);
        level
    }

    fn restore(&mut self, level: Option<Zval>) {
        if let Some(level) = level {
            self.select(level);
        }
    }
}

fn name_key(kind: char, name: &str, key: &mut String) {
    key.push(kind);
    key.push_str(&name.len().to_string());
    key.push(':');
    key.push_str(name);
}

// Whether the chosen attributes are only names, at each level.
fn selectable(attributes: &Zval, depth: usize) -> bool {
    attributes.array().is_some_and(|attributes| {
        visit(attributes, |entry| {
            let value = entry.value.dereference();
            entry.key.is_none_or(|key| key.as_str().is_ok())
                && match kind(value) {
                    Some(ARRAY) => depth < DEPTH && selectable(value, depth + 1),
                    Some(_) => !value.is_string() || value.str().is_some(),
                    None => false,
                }
        })
    })
}

// Whether PHP accepts these callbacks. None if there are none.
fn callbacks(value: &Zval) -> Option<bool> {
    let Some(callbacks) = value.array() else {
        return (!value.is_null()).then_some(false);
    };
    (!callbacks.is_empty()).then(|| {
        visit(callbacks, |entry| {
            entry.key.is_some_and(|key| key.as_str().is_ok())
                && entry.value.dereference().is_callable()
        })
    })
}

// Whether the context has a callback for this attribute.
fn has_callback(context: &Zval, attribute: &Zval) -> bool {
    context
        .array()
        .and_then(|context| find_bytes(context, b"callbacks"))
        .and_then(|callbacks| callbacks.dereference().array())
        .zip(attribute.zend_str())
        .is_some_and(|(callbacks, name)| find(callbacks, name).is_some())
}

// Add the attributes to ignore to a key.
fn ignored_key(names: &Zval, key: &mut String) -> bool {
    key.push_str("\x01i");
    names.array().is_some_and(|names| {
        visit(names, |entry| {
            entry.value.dereference().str().is_some_and(|name| {
                name_key('v', name, key);
                true
            })
        })
    })
}

fn group_key(value: &Zval, key: &mut String) -> bool {
    key.push('g');
    let mut add = |group: &Zval| {
        group.str().is_some_and(|group| {
            key.push('\0');
            key.push_str(group);
            !group.contains(['\0', '\x01'])
        })
    };
    match value.array() {
        Some(groups) => visit(groups, |group| add(group.value.dereference())),
        None => add(value),
    }
}

fn options(context: &ZendHashTable) -> Option<Options> {
    let mut result = Options::default();
    let mut ignored = String::new();
    let plain = visit(context, |entry| {
        let value = entry.value.dereference();
        match entry.key.and_then(|key| key.as_str().ok()) {
            Some("groups") => group_key(value, &mut result.groups),
            Some("skip_null_values") => {
                result.skip_null = value.bool();
                value.is_bool()
            }
            Some("_read_attributes") => value.bool() == Some(true),
            // PHP has no key when it cannot serialize an option, such as a closure.
            Some("cache_key") => {
                value.bool() == Some(false)
                    || value.str().is_some_and(|key| !matches!(key, "" | "0"))
            }
            Some("ignored_attributes") => ignored_key(value, &mut ignored),
            Some(ATTRIBUTES) => {
                result.attributes = Some(copy(value));
                value.is_null() || selectable(value, 0)
            }
            Some("preserve_empty_objects") => {
                result.preserve = value.bool() == Some(true);
                value.is_bool() || value.is_null()
            }
            Some("enable_max_depth") => {
                result.depths = value.bool() == Some(true);
                value.is_bool() || value.is_null()
            }
            Some("callbacks") => {
                let callbacks = callbacks(value);
                result.callbacks = callbacks.is_some();
                callbacks != Some(false)
            }
            // PHP handles the cycles.
            Some("circular_reference_handler") => true,
            // A counter of an object that PHP has read.
            Some(name) if name.starts_with("depth_") => value.is_long(),
            Some(COUNTERS) => {
                result.counters = true;
                value.is_array()
            }
            Some(name) => neutral(name),
            None => false,
        }
    });
    if !plain {
        return None;
    }
    result.groups.push_str(&ignored);
    if result.depths {
        result.groups.push_str("\x01d");
        if result.callbacks {
            result.groups.push('c');
        }
    }
    result.shared = result.groups.len();
    if let Some(attributes) = result.attributes.take() {
        result.select(attributes);
    }
    Some(result)
}

fn converter(value: &Zval) -> bool {
    const SIMPLE: [&str; 2] = [
        r"Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter",
        r"Symfony\Component\Serializer\NameConverter\SnakeCaseToCamelCaseNameConverter",
    ];
    const METADATA: &str = r"Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter";
    value.is_null()
        || is(value, &SIMPLE)
        || is(value, &[METADATA])
            && declared_field(value, METADATA, "fallbackNameConverter")
                .is_some_and(|fallback| fallback.is_null() || is(fallback, &SIMPLE))
}

fn factory(value: &Zval) -> bool {
    const PLAIN: &str = r"Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory";
    const CACHED: &str = r"Symfony\Component\Serializer\Mapping\Factory\CacheClassMetadataFactory";
    const SHARED: &str = r"Symfony\Component\Serializer\Mapping\Factory\SharedClassMetadataFactory";
    let cached = |value: &Zval| {
        is(value, &[PLAIN])
            || is(value, &[CACHED])
                && declared_field(value, CACHED, "decorated")
                    .is_some_and(|decorated| is(decorated, &[PLAIN]))
    };
    // FrameworkBundle shares the metadata between its serializers.
    value.is_null()
        || cached(value)
        || is(value, &[SHARED]) && declared_field(value, SHARED, "decorated").is_some_and(cached)
}

// PHP asks the normalizers about these objects, then reads their items.
fn traversable(value: &Zval) -> bool {
    let class = value.dereference().object().map(|object| object.ce);
    // SAFETY: A live object keeps its class.
    class.is_some_and(|class| unsafe { (*class).get_iterator.is_some() })
}

const KINDS: [&str; 6] = [
    "native-NULL",
    "native-boolean",
    "native-integer",
    "native-double",
    "native-string",
    "native-array",
];

const ARRAY: usize = 5;

/// The index of the type of a value among the kinds.
fn kind(value: &Zval) -> Option<usize> {
    // SAFETY: Every value has its type.
    match u32::from(unsafe { value.u1.v.type_ }) {
        IS_NULL => Some(0),
        IS_FALSE | IS_TRUE => Some(1),
        IS_LONG => Some(2),
        IS_DOUBLE => Some(3),
        IS_STRING => Some(4),
        IS_ARRAY => Some(ARRAY),
        _ => None,
    }
}

enum Answer {
    // PHP has not seen this type yet.
    Unknown,
    Nobody,
    Normalizer(Zval),
}

enum Choice {
    Result(Zval),
    // The normalizer of a date, with its format and its text.
    Date(Zval, Zval, [u8; date::LENGTH]),
    // The normalizer whose plan can apply.
    Plan(Zval),
}

struct Run {
    // Null until a list has its first object.
    normalizer: Zval,
    serializer: Zval,
    accessor: Zval,
    format: Zval,
    context: Zval,
    options: Options,
    // Whether the plans handle all the options.
    planned: bool,
    // Objects and attributes from the root to the current value, with the
    // options of each attribute and the cache key of these options.
    path: Vec<(i64, Option<Zval>, Zval)>,
    // The kinds of values that no normalizer supports.
    direct: direct::Direct,
    // Whether PHP had to choose the normalizer of the last object. The answer
    // can then be another one for the next object of its class.
    asked: bool,
    // The cache key of the context, before the attributes of the path.
    cache_key: OnceCell<Zval>,
    // The buffer for the keys of plans.
    key: Vec<u8>,
    // The arrays around the current value.
    depth: usize,
    // How many times PHP would have counted the attributes that have a limit,
    // under the keys of its context.
    counts: Vec<(Zval, i64)>,
    // The rows of the next object that are too deep.
    hidden: Vec<usize>,
}

impl Run {
    fn open(normalizer: &Zval, format: &Zval, context: &Zval, options: Options) -> Option<Self> {
        if !is(normalizer, &[OBJECT]) {
            return None;
        }
        let [serializer, accessor, _] = own(normalizer)?;
        let (serializer, accessor) = (copy(serializer), copy(accessor));
        (is(&serializer, &[SERIALIZER]) && is(&accessor, &[ACCESSOR])).then(|| Self {
            normalizer: copy(normalizer),
            serializer,
            accessor,
            format: copy(format),
            context: copy(context),
            options,
            planned: true,
            path: Vec::new(),
            direct: direct::Direct::default(),
            asked: false,
            cache_key: OnceCell::new(),
            key: Vec::new(),
            depth: 0,
            counts: Vec::new(),
            hidden: Vec::new(),
        })
    }

    // A list has the services of its serializer only.
    fn list(
        serializer: &Zval,
        format: &Zval,
        context: &Zval,
        options: Option<Options>,
    ) -> Option<Self> {
        is(serializer, &[SERIALIZER]).then(|| Self {
            normalizer: Zval::null(),
            serializer: copy(serializer),
            accessor: Zval::null(),
            format: copy(format),
            context: copy(context),
            planned: options.is_some(),
            options: options.unwrap_or_default(),
            path: Vec::new(),
            direct: direct::Direct::default(),
            asked: false,
            cache_key: OnceCell::new(),
            key: Vec::new(),
            depth: 0,
            counts: Vec::new(),
            hidden: Vec::new(),
        })
    }

    // Use the normalizer of the first object for the whole list.
    fn adopt(&mut self, normalizer: &Zval) {
        let services = is(normalizer, &[OBJECT])
            .then(|| own(normalizer))
            .flatten()
            .filter(|[serializer, accessor, _]| {
                same(serializer, &self.serializer) && is(accessor, &[ACCESSOR])
            });
        if let Some([_, accessor, _]) = services {
            self.accessor = copy(accessor);
            self.normalizer = copy(normalizer);
        }
    }

    fn field(&self, name: &'static str) -> Option<&Zval> {
        inherited_field(&self.normalizer, name)
    }

    // The context that normalize() would hold for the current path.
    fn child_context(&self) -> PhpResult<Zval> {
        let mut context = copy(&self.context);
        for name in ["_read_attributes", "cache_key"] {
            if entry(&context, name).is_none() {
                let value = if name != "cache_key" {
                    Zval::from(true)
                } else if let Some(key) = self.cache_key.get() {
                    copy(key)
                } else {
                    let key = scoped(
                        &self.normalizer,
                        "getCacheKey",
                        vec![&self.format, &context],
                    )?;
                    copy(self.cache_key.get_or_init(|| key))
                };
                insert(&mut context, &name.into_zval(false)?, value)?;
            }
        }
        let name = COUNTERS.into_zval(false)?;
        let mut counters = entry(&context, COUNTERS).map_or_else(Zval::new_array, copy);
        let key = entry(&context, "cache_key").map(copy).unwrap_or_default();
        let cached = key.bool() != Some(false);
        let mut key = match key.string() {
            Some(key) => key,
            None if !cached => String::new(),
            None => return Err(PhpException::from("Missing cache key.")),
        };
        for (id, attribute, own) in &self.path {
            insert(
                &mut counters,
                &id.into_zval(false)?,
                1_i64.into_zval(false)?,
            )?;
            if let Some(own) = own.array().and_then(|own| own.get_index(1)) {
                key.push('-');
                key.push_str(own.str().unwrap_or_default());
            }
            if let Some(attribute) = attribute.as_ref().and_then(Zval::string) {
                key.push('-');
                key.push_str(&attribute);
            }
        }
        insert(&mut context, &name, counters)?;
        for (key, count) in &self.counts {
            insert(&mut context, key, count.into_zval(false)?)?;
        }
        insert(
            &mut context,
            &"cache_key".into_zval(false)?,
            if cached {
                key.into_zval(false)?
            } else {
                Zval::from(false)
            },
        )?;
        if let Some(attributes) = &self.options.attributes {
            limit(&mut context, copy(attributes))?;
        }
        self.inherit(&mut context)?;
        Ok(context)
    }

    // The options of the attributes in the path, outermost first.
    fn own_options(&self) -> impl DoubleEndedIterator<Item = &Zval> {
        self.path
            .iter()
            .filter_map(|(_, _, own)| own.array()?.get_index(0))
    }

    fn inherit(&self, context: &mut Zval) -> PhpResult {
        self.own_options()
            .try_for_each(|options| merge(context, options))
    }

    // Null means that this class needs the PHP implementation.
    fn plan(&mut self, data: &Zval) -> PhpResult<Zval> {
        self.key.clear();
        let size = class_name(data).map_or(0, |name| name.as_bytes().len());
        self.key.reserve(size + 1 + self.options.groups.len());
        self.key
            .extend_from_slice(class_name(data).map_or(b"", ZendStr::as_bytes));
        self.key.push(0);
        self.key.extend_from_slice(self.options.groups.as_bytes());
        if let Some(plan) = own(&self.normalizer)
            .and_then(|[_, _, plans]| plans.array())
            .and_then(|plans| find_bytes(plans, &self.key))
        {
            return Ok(copy(plan));
        }
        // PHP handles a class name that is not UTF-8.
        let Some(name) = class(data) else {
            return Ok(Zval::null());
        };
        let key = format!("{name}\0{}", self.options.groups).into_zval(false)?;
        let plan = self.build(data, &name)?.unwrap_or_else(Zval::null);
        self.store(&key, copy(&plan))?;
        self.direct.check();
        Ok(plan)
    }

    fn resolver(&self) -> Option<Zval> {
        self.field("classDiscriminatorResolver")
            .filter(|resolver| !resolver.is_null())
            .map(copy)
    }

    // Whether only built-in services and default options are in use.
    fn known(&self) -> PhpResult<bool> {
        Ok(self
            .field("defaultContext")
            .and_then(Zval::array)
            .is_some_and(default_options)
            && self.field("nameConverter").is_some_and(converter)
            && self.field("classMetadataFactory").is_some_and(factory)
            && self.field("objectClassResolver").is_some_and(|closure| {
                // SAFETY: The bridge only reads the closure's declaration.
                unsafe { symfony_zend_closure_scope(closure, OBJECT.as_ptr().cast(), OBJECT.len()) }
            })
            && self.resolver().is_none_or(|resolver| {
                is(
                    &resolver,
                    &[r"Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata"],
                )
            }))
    }

    fn store(&self, key: &Zval, plan: Zval) -> PhpResult {
        let field = "normalizationPlans";
        // SAFETY: The normalizer owns this writable declared slot. Plans
        // hold no objects, so that a replaced one runs no destructor.
        unsafe {
            let plans = symfony_zend_inherited_field(
                self.normalizer.dereference(),
                field.as_ptr().cast(),
                field.len(),
            )
            .cast_mut();
            if let Some(plans) = plans.as_mut() {
                if plans.array().is_some_and(|plans| plans.len() > PLANS) {
                    // As PHP does with the attributes of too many groups.
                    let mut recent = Zval::new_array();
                    for (key, plan) in plans.array().into_iter().flatten().skip(PLANS / 2) {
                        let key = crate::subscriber::event_name(key)?;
                        insert(&mut recent, &key, copy(plan))?;
                    }
                    *plans = recent;
                }
                insert(plans, key, plan)?;
            }
        }
        Ok(())
    }

    // The options of an attribute for these groups, with their cache key, or
    // null without options, and its path or null. None leaves the class to PHP.
    fn attribute_options(
        &self,
        metadata: &Zval,
        context: &Zval,
    ) -> PhpResult<Option<(Zval, Zval)>> {
        if !is(metadata, &[METADATA]) {
            return Ok(None);
        }
        if ["normalizationContexts", "serializedPaths"]
            .iter()
            .all(|name| empty(declared_field(metadata, METADATA, name)))
        {
            return Ok(Some((Zval::null(), Zval::null())));
        }
        let groups = scoped(&self.normalizer, "getGroups", vec![context])?;
        let options = call(
            metadata,
            c"getnormalizationcontextforgroups",
            [copy(&groups)],
        )?;
        if !date_options(&options) {
            return Ok(None);
        }
        let mut path = call(metadata, c"getserializedpath", [groups])?;
        if !path.is_null() {
            let Some(keys) = path_keys(&path) else {
                return Ok(None);
            };
            path = keys;
        }
        if empty(Some(&options)) {
            return Ok(Some((Zval::null(), path)));
        }
        let key = scoped(
            &self.normalizer,
            "getCacheKey",
            vec![&Zval::null(), &options],
        )?;
        let mut own = Zval::new_array();
        for value in [options, key] {
            crate::listener_array(&mut own)?.push(value)?;
        }
        Ok(Some((own, path)))
    }

    // The number of levels of an attribute, or null, and the key that counts
    // them. None leaves the class to PHP.
    fn limit(
        &self,
        data: &Zval,
        factory: &Zval,
        metadata: &Zval,
        attribute: &Zval,
    ) -> PhpResult<Option<(Zval, Zval)>> {
        let maximum = |metadata: &Zval| {
            is(metadata, &[METADATA])
                .then(|| declared_field(metadata, METADATA, "maxDepth").map(copy))
                .flatten()
        };
        let Some(limit) = maximum(metadata).filter(|limit| limit.is_null() || limit.is_long())
        else {
            return Ok(None);
        };
        if limit.is_null() {
            return Ok(Some((limit, Zval::null())));
        }
        let class = data.dereference().object().map(ZendObject::get_class_entry);
        // PHP gives a context without the next counters to the callbacks.
        let Some(mut class) = class.filter(|_| !self.options.callbacks) else {
            return Ok(None);
        };
        // The parents with the same limit share the counter.
        while let Some(parent) = class.parent() {
            let Some(name) = parent.name() else {
                return Ok(None);
            };
            let metadata = call(factory, c"getmetadatafor", [name.into_zval(false)?])?;
            let metadata = call(&metadata, c"getattributesmetadata", [])?;
            let same = metadata
                .array()
                .and_then(|metadata| lookup_string(metadata, attribute))
                .and_then(maximum)
                .is_some_and(|other| other.long() == limit.long());
            if !same {
                break;
            }
            class = parent;
        }
        let (Some(class), Some(attribute)) = (class.name(), attribute.str()) else {
            return Ok(None);
        };
        let key = format!("depth_{class}::{attribute}").into_zval(false)?;
        Ok(Some((limit, key)))
    }

    // Count the attributes of an object that have a limit, as PHP does before
    // it reads them. The result restores the counters of this level.
    fn count(&mut self, rows: &[Zval]) -> Option<Vec<(Zval, i64)>> {
        let limits = rows.as_chunks::<4>().1.get(1)?.array().and_then(packed)?;
        let level = self.counts.iter().map(|(key, n)| (copy(key), *n)).collect();
        for [index, key, limit] in limits.as_chunks::<3>().0 {
            let known = self
                .counts
                .iter()
                .position(|(other, _)| other.str() == key.str());
            let count = match known {
                Some(known) => Some(self.counts[known].1),
                None => self
                    .context
                    .array()
                    .and_then(|context| lookup_string(context, key))
                    .and_then(Zval::long),
            };
            if count.is_some() && count == limit.long() {
                self.hidden
                    .extend(index.long().and_then(|index| usize::try_from(index).ok()));
                continue;
            }
            let count = count.map_or(1, |count| count.wrapping_add(1));
            match known {
                Some(known) => self.counts[known].1 = count,
                None => self.counts.push((copy(key), count)),
            }
        }
        Some(level)
    }

    fn uncount(&mut self, level: Option<Vec<(Zval, i64)>>) {
        if let Some(level) = level {
            self.counts = level;
        }
    }

    fn build(&self, data: &Zval, name: &str) -> PhpResult<Option<Zval>> {
        if name == "stdClass" || !self.known()? {
            return Ok(None);
        }
        self.hold();
        let (mut type_property, mut type_reading) = (Zval::null(), Zval::null());
        if let Some(resolver) = self.resolver() {
            let mapping = call(&resolver, c"getmappingformappedobject", [copy(data)])?;
            if !mapping.is_null() {
                if !is(&mapping, &[DISCRIMINATOR]) {
                    return Ok(None);
                }
                type_property = call(&mapping, c"gettypeproperty", [])?;
                let name = name.into_zval(false)?;
                type_reading = call(&resolver, c"gettypeformappedobject", [name])?;
                let declared = data.dereference().object().is_some_and(|object| {
                    object
                        .get_class_entry()
                        .properties_info
                        .get(type_property.str().unwrap_or_default())
                        .is_some()
                });
                // The value of the property can choose among several types.
                if declared || !type_reading.is_string() {
                    type_reading = Zval::new_array();
                }
            }
        }
        let context = self.child_context()?;
        // The plan outlives the context. Without its key, PHP does not return
        // the attributes that it remembers for other groups with the same key.
        let mut fresh = copy(&context);
        insert(
            &mut fresh,
            &"cache_key".into_zval(false)?,
            Zval::from(false),
        )?;
        let attributes = scoped(
            &self.normalizer,
            "getAttributes",
            vec![data, &self.format, &fresh],
        )?;
        let converter = self.field("nameConverter").map(copy).unwrap_or_default();
        let factory = self
            .field("classMetadataFactory")
            .map(copy)
            .unwrap_or_default();
        let metadata = if factory.is_null() {
            Zval::new_array()
        } else {
            let metadata = call(&factory, c"getmetadatafor", [copy(data)])?;
            call(&metadata, c"getattributesmetadata", [])?
        };
        let (Some(attributes), Some(metadata)) = (attributes.array(), metadata.array()) else {
            return Ok(None);
        };
        let mut plan = Zval::new_array();
        let mut names = Vec::new();
        let mut limits = Zval::new_array();
        let standard = access::standard(&self.accessor, "readInfoExtractor");
        for attribute in attributes.values() {
            let attribute = copy(attribute);
            if !attribute.is_string() {
                return Ok(None);
            }
            let known = lookup_string(metadata, &attribute);
            if self.options.depths
                && let Some(metadata) = known
            {
                let Some((limit, key)) = self.limit(data, &factory, metadata, &attribute)? else {
                    return Ok(None);
                };
                if !limit.is_null() {
                    for value in [names.len().into_zval(false)?, key, limit] {
                        crate::listener_array(&mut limits)?.push(value)?;
                    }
                }
            }
            let own = match known {
                Some(metadata) => self.attribute_options(metadata, &context)?,
                None => Some((Zval::null(), Zval::null())),
            };
            let Some((own, path)) = own else {
                return Ok(None);
            };
            let name = if path.is_array() {
                path
            } else if converter.is_null() {
                copy(&attribute)
            } else {
                let arguments = [
                    copy(&attribute),
                    name.into_zval(false)?,
                    copy(&self.format),
                    copy(&context),
                ];
                match convert(&converter, c"normalize", arguments)? {
                    Some(name) => name,
                    None => return Ok(None),
                }
            };
            if !name.is_array()
                && !matches!(
                    crate::registry::key(&name)?,
                    ext_php_rs::types::ArrayKey::ZendString(_)
                )
            {
                return Ok(None);
            }
            let reading = if type_property.is_string() && attribute.str() == type_property.str() {
                copy(&type_reading)
            } else {
                // The accessor reads the others, with the method that its extractor chooses.
                let direct = standard
                    && attribute.zend_str().is_some_and(|name| {
                        // SAFETY: The object owns its class. No PHP code runs.
                        !unsafe { symfony_zend_property_method(data.dereference(), name) }
                    })
                    && attribute.str().is_some_and(|name| {
                        let class = data.dereference().object().map(ZendObject::get_class_entry);
                        class.is_some_and(|class| !access::renamed(class, name))
                    });
                Zval::from(
                    direct && {
                        let class = data.dereference().object().map(ZendObject::get_class_entry);
                        let class = class.and_then(ClassEntry::name).unwrap_or_default();
                        access::reads(&self.accessor, &class.into_zval(false)?, &attribute)?
                    },
                )
            };
            names.push(copy(&name));
            for value in [attribute, name, reading, own] {
                crate::listener_array(&mut plan)?.push(value)?;
            }
        }
        crate::listener_array(&mut plan)?.push(json::names(&names))?;
        if !empty(Some(&limits)) {
            crate::listener_array(&mut plan)?.push(limits)?;
        }
        Ok(Some(plan))
    }

    // Read the normalizer that getNormalizer() has selected for a type.
    fn selected(&self, name: &str) -> Option<Option<&Zval>> {
        self.selected_in("normalizerCache", name)
    }

    fn selected_in(&self, cache: &'static str, name: &str) -> Option<Option<&Zval>> {
        self.select(self.cache(cache, |types| find_bytes(types, name.as_bytes()))?)
    }

    fn select(&self, known: &ZendHashTable) -> Option<Option<&Zval>> {
        if known.is_empty() {
            return Some(None);
        }
        let (normalizer, supported) = self.first(known)?;
        supported.then_some(Some(normalizer))
    }

    fn has_normalizers(&self) -> bool {
        self.services()
            .is_some_and(|services| !empty(Some(services[0])))
    }

    // The normalizers, their two caches and the default context.
    fn services(&self) -> Option<[&Zval; 4]> {
        SERIALIZER_LAYOUT.with(|layout| {
            Layout::read(
                layout,
                &self.serializer,
                SERIALIZER.as_bytes(),
                [
                    "normalizers",
                    "normalizerCache",
                    "denormalizerCache",
                    "defaultContext",
                ],
            )
        })
    }

    fn cache<'b>(
        &'b self,
        cache: &'static str,
        find_type: impl Fn(&'b ZendHashTable) -> Option<&'b Zval>,
    ) -> Option<&'b ZendHashTable> {
        let [_, normalizers, denormalizers, _] = self.services()?;
        let formats = if cache == "normalizerCache" {
            normalizers
        } else {
            denormalizers
        }
        .array()?;
        let types = match self.format.zend_str() {
            // PHP stores a numeric format under an integer key.
            Some(format) => find(formats, format)
                .or_else(|| formats.get(format.as_str().ok()?).map(Zval::dereference)),
            None => find_bytes(formats, b""),
        }?;
        find_type(types.array()?)?.array()
    }

    // The first normalizer to ask, and whether its answer is already known.
    fn first_in(&self, cache: &'static str, name: &str) -> Option<(&Zval, bool)> {
        self.first(self.cache(cache, |types| find_bytes(types, name.as_bytes()))?)
    }

    fn first(&self, known: &ZendHashTable) -> Option<(&Zval, bool)> {
        let normalizers = self.services()?[0].array()?;
        let mut found = None;
        visit(known, |entry| {
            let normalizer = match entry.key {
                Some(key) => find(normalizers, key),
                // SAFETY: The table owns the value, and no PHP code runs.
                None => unsafe { zend_hash_index_find(normalizers, entry.index).as_ref() },
            };
            let Some(normalizer) = normalizer else {
                return false;
            };
            let normalizer = normalizer.dereference();
            let supported = entry.value.dereference().bool() == Some(true);
            // It only acts on an option that the accepted contexts exclude.
            if supported
                || !is(
                    normalizer,
                    &[r"Symfony\Component\Serializer\Normalizer\UnwrappingDenormalizer"],
                )
            {
                found = Some((normalizer, supported));
                return false;
            }
            true
        });
        found
    }

    // Call it before PHP code that can teach something to the serializer, and
    // check what the list knows after it.
    #[inline]
    fn hold(&self) {
        if self.direct.is_open() {
            self.hold_answers();
        }
    }

    #[cold]
    fn hold_answers(&self) {
        // This read also finds the offsets of the class.
        if self.services().is_some()
            && let Some(serializer) = self.serializer.object()
        {
            let [_, answers, ..] = SERIALIZER_LAYOUT.get().offsets();
            self.direct.hold(serializer, answers);
        }
    }

    // End a value. The end of its last reference can run a destructor.
    #[cold]
    #[inline(never)]
    fn release(&self, value: Zval) {
        self.hold();
        drop(value);
        self.direct.check();
    }

    // The items of a list have the context of the list.
    fn current_context(&self) -> PhpResult<Zval> {
        if self.path.is_empty() {
            Ok(copy(&self.context))
        } else {
            self.child_context()
        }
    }

    // The caller checks what the list knows after these two.
    fn php(&self, value: Zval) -> PhpResult<Zval> {
        self.delegate(&self.serializer, value)
    }

    fn delegate(&self, normalizer: &Zval, value: Zval) -> PhpResult<Zval> {
        let context = self.current_context()?;
        self.hold();
        call(
            normalizer,
            c"normalize",
            [value, copy(&self.format), context],
        )
    }

    // Ask the normalizers whose answer depends on the value, as getNormalizer() does.
    fn ask(&self, name: &[u8], value: &Zval) -> PhpResult<Answer> {
        let known = self.cache("normalizerCache", |types| find_bytes(types, name));
        let normalizers = self.services().and_then(|services| services[0].array());
        let (Some(known), Some(normalizers)) = (known, normalizers) else {
            return Ok(Answer::Unknown);
        };
        let mut candidates = Vec::with_capacity(known.len());
        let complete = visit(known, |entry| {
            let normalizer = match entry.key {
                Some(key) => find(normalizers, key),
                // SAFETY: The table owns the value, and no PHP code runs.
                None => unsafe { zend_hash_index_find(normalizers, entry.index).as_ref() },
            };
            let supported = entry.value.dereference().bool() == Some(true);
            candidates.extend(normalizer.map(|normalizer| (copy(normalizer), supported)));
            normalizer.is_some()
        });
        if !complete {
            return Ok(Answer::Unknown);
        }
        if candidates.is_empty() {
            return Ok(Answer::Nobody);
        }
        let context = self.current_context()?;
        for (normalizer, mut supported) in candidates {
            if !supported {
                self.hold();
                supported = call(
                    &normalizer,
                    c"supportsnormalization",
                    [copy(value), copy(&self.format), copy(&context)],
                )?
                .coerce_to_bool();
                self.direct.check();
            }
            if supported {
                return Ok(Answer::Normalizer(normalizer));
            }
        }
        Ok(Answer::Nobody)
    }

    /// The result of the normalizer of a value that is not an object, if one
    /// supports it.
    fn supported(&mut self, kind: usize, value: &Zval) -> PhpResult<Option<Zval>> {
        if self.direct.has(kind) {
            return Ok(None);
        }
        let name = KINDS[kind];
        if matches!(self.selected(name), Some(None)) {
            self.direct.add(kind);
            return Ok(None);
        }
        let result = match self.ask(name.as_bytes(), value)? {
            Answer::Unknown => self.php(copy(value)),
            Answer::Normalizer(normalizer) => self.delegate(&normalizer, copy(value)),
            Answer::Nobody => return Ok(None),
        };
        self.direct.check();
        result.map(Some)
    }

    // PHP continues deeper arrays, because it does not use the native stack. It
    // asks the normalizers about them, so Rust must not have done it.
    fn deep(&self, value: &Zval) -> bool {
        self.depth >= DEPTH && value.array().is_some_and(|array| !array.is_empty())
    }

    fn value(&mut self, value: Zval) -> PhpResult<Zval> {
        let Some(kind) = kind(&value) else {
            return self.object(value);
        };
        if self.deep(&value) {
            let result = self.php(value);
            self.direct.check();
            return result;
        }
        if let Some(result) = self.supported(kind, &value)? {
            return Ok(result);
        }
        let Some(array) = value.array() else {
            return Ok(value);
        };
        if array.is_empty() {
            return if self.empty_as_object() {
                empty_object()
            } else if array.nNextFreeElement == i64::MIN {
                Ok(value)
            } else {
                // PHP makes a new array, without the next key of this one.
                Ok(Zval::new_array())
            };
        }
        self.depth += 1;
        let result = self.items(array);
        self.depth -= 1;
        if array.gc.refcount == 1 {
            self.release(value);
        } else {
            drop(value);
        }
        result
    }

    fn empty_as_object(&self) -> bool {
        const NAME: &[u8] = b"empty_array_as_object";
        let defaults = self.services().and_then(|services| services[3].array());
        [self.context.array(), defaults]
            .into_iter()
            .flatten()
            .filter_map(|options| find_bytes(options, NAME))
            .find(|value| !value.is_null())
            .is_some_and(Zval::coerce_to_bool)
    }

    // The caller owns the array, which roots the table while PHP code runs.
    fn items(&mut self, array: &ZendHashTable) -> PhpResult<Zval> {
        let mut result = array_of(array.len());
        let mut error = Ok(());
        visit(array, |entry| {
            error = self
                .value(copy(entry.value))
                .and_then(|item| add(&mut result, entry.key, entry.index, item));
            error.is_ok()
        });
        error.map(|()| result)
    }

    // The format of a date whose DateTimeNormalizer has no other option to apply.
    fn date_format(&self, normalizer: &Zval, value: &Zval) -> Option<Zval> {
        if !is(value, &["DateTimeImmutable", "DateTime"]) {
            return None;
        }
        let defaults = date_defaults(normalizer)?.array()?;
        let option = |name: &str| {
            self.own_options()
                .rev()
                .chain([&self.context])
                .find_map(|options| find_bytes(options.array()?, name.as_bytes()))
                .filter(|value| !value.is_null())
                .or_else(|| find_bytes(defaults, name.as_bytes()))
                .filter(|value| !value.is_null())
        };
        if option("datetime_timezone").is_some() || option("datetime_cast").is_some() {
            return None;
        }
        option("datetime_format")
            .filter(|format| format.is_string())
            .map(copy)
    }

    fn object(&mut self, value: Zval) -> PhpResult<Zval> {
        match self.choose(&value)? {
            Choice::Result(result) => {
                drop(value);
                self.direct.check();
                Ok(result)
            }
            Choice::Date(_, _, text) => {
                let mut result = Zval::new();
                result.set_zend_string(ZendStr::new(text, false));
                Ok(result)
            }
            Choice::Plan(normalizer) => match self.apply(&value)? {
                Some(result) => {
                    if value.object().is_some_and(|object| object.gc.refcount == 1) {
                        self.release(value);
                    }
                    Ok(result)
                }
                None => {
                    let result = self.delegate(&normalizer, value);
                    self.direct.check();
                    result
                }
            },
        }
    }

    // The plan of an object that this serializer gives to an ObjectNormalizer.
    fn root(&mut self, data: &Zval) -> PhpResult<Option<(i64, Zval)>> {
        let Some(normalizer) = self.known_normalizer(data) else {
            return Ok(None);
        };
        self.adopt(&normalizer);
        if self.normalizer.is_null() {
            return Ok(None);
        }
        self.applicable(data)
    }

    fn known_normalizer(&self, value: &Zval) -> Option<Zval> {
        let name = class_name(value)?;
        self.select(self.cache("normalizerCache", |types| find(types, name))?)?
            .map(copy)
    }

    // Normalize an object, unless its normalizer may have a plan for it.
    // The caller also checks what the list knows after a result.
    fn choose(&mut self, value: &Zval) -> PhpResult<Choice> {
        let known = self.known_normalizer(value);
        self.asked = known.is_none();
        let normalizer = match known {
            Some(normalizer) => normalizer,
            None if traversable(value) => return self.php(copy(value)).map(Choice::Result),
            None => match self.ask(class_name(value).map_or(b"", ZendStr::as_bytes), value)? {
                Answer::Normalizer(normalizer) => normalizer,
                Answer::Nobody if self.has_normalizers() => return Err(unsupported(value)?),
                // PHP has another error for a serializer without normalizers.
                Answer::Unknown | Answer::Nobody => {
                    return self.php(copy(value)).map(Choice::Result);
                }
            },
        };
        let name = class_name(&normalizer).map_or(&b""[..], ZendStr::as_bytes);
        let dates = name == DATES.as_bytes();
        let cases = name == ENUMS.as_bytes();
        if dates && let Some(format) = self.date_format(&normalizer, value) {
            return match date::write(value, &format) {
                Some(text) => Ok(Choice::Date(normalizer, format, text)),
                None => call(value, c"format", [format]).map(Choice::Result),
            };
        }
        if dates || cases {
            // These two only read the options of the caller and the attributes.
            let mut context = copy(&self.context);
            self.inherit(&mut context)?;
            self.hold();
            return call(
                &normalizer,
                c"normalize",
                [copy(value), copy(&self.format), context],
            )
            .map(Choice::Result);
        }
        if !self.planned {
            return self.delegate(&normalizer, copy(value)).map(Choice::Result);
        }
        if self.normalizer.is_null() && is(&normalizer, &[OBJECT]) {
            self.adopt(&normalizer);
        }
        if same(&normalizer, &self.normalizer) {
            return Ok(Choice::Plan(normalizer));
        }
        self.delegate(&normalizer, copy(value)).map(Choice::Result)
    }

    fn apply(&mut self, data: &Zval) -> PhpResult<Option<Zval>> {
        let Some((id, plan)) = self.applicable(data)? else {
            return Ok(None);
        };
        let rows = plan.array().and_then(packed).unwrap_or_default();
        self.assemble(data, id, rows).map(Some)
    }

    // The identifier of an object, unless PHP must handle a cycle or its depth.
    fn enter(&self, data: &Zval) -> Option<i64> {
        let id = i64::from(data.dereference().object()?.handle);
        let refused = self.path.len() >= DEPTH
            || self.path.iter().any(|(seen, ..)| *seen == id)
            || self.options.counters && self.counted(id);
        (!refused).then_some(id)
    }

    // The identifier of an object and the plan that applies to it. No user code
    // has run if there is none.
    fn applicable(&mut self, data: &Zval) -> PhpResult<Option<(i64, Zval)>> {
        let Some(id) = self.enter(data) else {
            return Ok(None);
        };
        let plan = self.plan(data)?;
        Ok(plan
            .array()
            .and_then(packed)
            .is_some()
            .then_some((id, plan)))
    }

    // Read every attribute before normalizing the first one, as PHP does. Each
    // value comes with its row. The properties of some rows can be known.
    fn read(
        &mut self,
        data: &Zval,
        rows: &[Zval],
        known: &[Option<getter::Property>],
        values: &mut Vec<(usize, Zval)>,
    ) -> PhpResult {
        let plan = rows.as_chunks::<4>().0;
        values.reserve(plan.len());
        let hidden = std::mem::take(&mut self.hidden);
        let mut undecided = false;
        let callbacks = self.options.callbacks;
        // The context of the callbacks for the attributes without options.
        let mut shared = None;
        for (index, row) in plan.iter().enumerate() {
            if hidden.contains(&index) {
                continue;
            }
            if let Some(Some(property)) = known.get(index)
                && let Some(value) = property.read(data)
            {
                let mut value = copy(value);
                if callbacks {
                    value = self.callback(data, row, value, &mut shared)?;
                }
                values.push((index, value));
                continue;
            }
            if row[2].is_string() || row[2].is_array() {
                let mut value = self.mapped_type(data, &row[2])?;
                if callbacks {
                    value = self.callback(data, row, value, &mut shared)?;
                }
                // The list can also have the property itself.
                match values
                    .iter_mut()
                    .find(|(seen, _)| plan[*seen][0].str() == row[0].str())
                {
                    Some(seen) => seen.1 = value,
                    None => values.push((index, value)),
                }
                continue;
            }
            let slot = row[0]
                .zend_str()
                .filter(|_| row[2].bool() == Some(true))
                .and_then(|name| {
                    // SAFETY: The value is copied before any PHP code runs.
                    unsafe { symfony_zend_public_slot(data.dereference(), name).as_ref() }
                });
            let slot = slot.or_else(|| getter::read(data, row[2].long()?));
            let mut value = if let Some(slot) = slot {
                copy(slot)
            } else {
                undecided |= row[2].bool() == Some(false);
                self.hold();
                let value = call(&self.accessor, c"getvalue", [copy(data), copy(&row[0])]);
                self.direct.check();
                match value {
                    Ok(value) => {
                        // It can be a new object, which ends before the list.
                        // SAFETY: Every value has its type.
                        if u32::from(unsafe { value.u1.v.type_ }) >= IS_ARRAY {
                            self.hold_answers();
                        }
                        value
                    }
                    Err(error) => {
                        if !uninitialized() {
                            return Err(error);
                        }
                        drop(ExecutorGlobals::take_exception());
                        continue;
                    }
                }
            };
            if callbacks {
                value = self.callback(data, row, value, &mut shared)?;
            }
            values.push((index, value));
        }
        if undecided {
            self.refine(data, rows)?;
        }
        Ok(())
    }

    // The value that the callback of an attribute returns.
    #[cold]
    #[inline(never)]
    fn callback(
        &mut self,
        data: &Zval,
        row: &[Zval; 4],
        value: Zval,
        shared: &mut Option<Zval>,
    ) -> PhpResult<Zval> {
        if !has_callback(&self.context, &row[0]) {
            return Ok(value);
        }
        self.hold();
        let context = match shared {
            Some(context) if row[3].is_null() => copy(context),
            _ => {
                let id = data
                    .dereference()
                    .object()
                    .map_or(0, |object| object.handle);
                self.path.push((i64::from(id), None, copy(&row[3])));
                let context = self.child_context();
                self.path.pop();
                let context = context?;
                if row[3].is_null() {
                    *shared = Some(copy(&context));
                }
                context
            }
        };
        let result = attributes::callback(
            &self.normalizer,
            [&value, data, &row[0], &self.format, &context],
        );
        drop((value, context));
        self.direct.check();
        let result = result?;
        // It can be a new object, which ends before the list.
        // SAFETY: Every value has its type.
        if u32::from(unsafe { result.u1.v.type_ }) >= IS_ARRAY {
            self.hold_answers();
        }
        Ok(result)
    }

    fn assemble(&mut self, data: &Zval, id: i64, rows: &[Zval]) -> PhpResult<Zval> {
        let mut values = Vec::new();
        let counts = self.count(rows);
        self.read(data, rows, &[], &mut values)?;
        self.path.push((id, None, Zval::null()));
        let mut result = array_of(values.len());
        let rows = rows.as_chunks::<4>().0;
        for (index, value) in values {
            let row = &rows[index];
            if let Some(last) = self.path.last_mut() {
                last.1 = Some(copy(&row[0]));
                last.2 = copy(&row[3]);
            }
            let level = self.options.descend(&row[0]);
            let value = self.value(value)?;
            self.options.restore(level);
            if !(value.is_null() && self.skips_null()) {
                match row[1].zend_str() {
                    Some(name) => add(&mut result, Some(name), 0, value)?,
                    None => self.nest(&mut result, data, row, value)?,
                }
            }
        }
        self.path.pop();
        self.uncount(counts);
        if self.options.preserve && result.array().is_some_and(ZendHashTable::is_empty) {
            return empty_object();
        }
        Ok(result)
    }

    // Add a value at the path of its attribute.
    fn nest(&self, result: &mut Zval, data: &Zval, row: &[Zval; 4], value: Zval) -> PhpResult {
        let path = row[1].array().and_then(packed).unwrap_or_default();
        if vacant(result, path) {
            return place(result, path, value);
        }
        // PHP writes to objects, and reports a value in the way.
        self.hold();
        let class = copy(data)
            .object()
            .map(ZendObject::get_class_name)
            .transpose()?;
        let factory = self.field("classMetadataFactory").map(copy);
        let metadata = call(
            &factory.unwrap_or_default(),
            c"getmetadatafor",
            [copy(data)],
        )?;
        let metadata = call(&metadata, c"getattributesmetadata", [])?;
        let context = copy(&self.context);
        let groups = scoped(&self.normalizer, "getGroups", vec![&context])?;
        let mut holder = Zval::new_array();
        crate::listener_array(&mut holder)?.push(std::mem::replace(result, Zval::null()))?;
        let target = crate::registry::entry_reference(&mut holder, &0_i64.into_zval(false)?)?;
        scoped(
            &self.normalizer,
            "updateData",
            vec![
                &target,
                &row[0],
                &value,
                &class,
                &self.format,
                &context,
                &context,
                &metadata,
                &groups,
            ],
        )?;
        *result = copy(&target);
        self.direct.check();
        Ok(())
    }

    // The type that the discriminator map gives to an object. A string is the
    // type of all the objects of the class without a dynamic property.
    fn mapped_type(&self, data: &Zval, reading: &Zval) -> PhpResult<Zval> {
        let plain = data
            .dereference()
            .object()
            .is_some_and(|object| object.properties.is_null() && object.extra_flags & LAZY == 0);
        match self.resolver() {
            Some(resolver) if !plain || !reading.is_string() => {
                self.hold();
                let result = call(&resolver, c"gettypeformappedobject", [copy(data)]);
                self.direct.check();
                result
            }
            _ => Ok(copy(reading)),
        }
    }

    fn skips_null(&mut self) -> bool {
        if let Some(skip) = self.options.skip_null {
            return skip;
        }
        let skip = self
            .field("defaultContext")
            .and_then(Zval::array)
            .and_then(|options| find_bytes(options, b"skip_null_values"))
            .and_then(Zval::bool)
            == Some(true);
        *self.options.skip_null.insert(skip)
    }

    // Remember the properties behind the getters that the accessor has chosen.
    fn refine(&self, data: &Zval, rows: &[Zval]) -> PhpResult {
        let mut plan = array_of(rows.len());
        let mut changed = false;
        for row in rows.as_chunks::<4>().0 {
            let reading = if row[2].bool() == Some(false)
                && let Some(reading) = getter::decide(&self.accessor, data, &row[0])
            {
                changed = true;
                reading
            } else {
                copy(&row[2])
            };
            for value in [copy(&row[0]), copy(&row[1]), reading, copy(&row[3])] {
                crate::listener_array(&mut plan)?.push(value)?;
            }
        }
        for value in rows.as_chunks::<4>().1 {
            crate::listener_array(&mut plan)?.push(copy(value))?;
        }
        if changed {
            let mut key = Zval::new();
            key.set_zend_string(ZendStr::new(&self.key, false));
            self.store(&key, plan)?;
        }
        Ok(())
    }

    fn counted(&self, id: i64) -> bool {
        self.context
            .array()
            .and_then(|context| context.get(COUNTERS))
            .and_then(|counters| counters.dereference().array())
            .is_some_and(|counters| counters.get_index(id).is_some())
    }
}

// The default options of a DateTimeNormalizer.
fn date_defaults(normalizer: &Zval) -> Option<&Zval> {
    let [defaults] = DATES_LAYOUT
        .with(|layout| Layout::read(layout, normalizer, DATES.as_bytes(), ["defaultContext"]))?;
    Some(defaults)
}

/// Throw the error for an object that no normalizer supports. Asking PHP to do
/// it would ask all the normalizers again.
fn unsupported(value: &Zval) -> PhpResult<PhpException> {
    const ERROR: &str = r"Symfony\Component\Serializer\Exception\NotNormalizableValueException";
    let class = ClassEntry::try_find(ERROR)
        .ok_or_else(|| PhpException::from("Missing serializer exception."))?;
    // Like get_debug_type(), without the path of an anonymous class.
    let name = class_name(value)
        .and_then(|name| name.as_bytes().split(|byte| *byte == 0).next())
        .unwrap_or_default();
    let mut message = b"Could not normalize object of type \"".to_vec();
    message.extend(name);
    message.extend(b"\", no supporting normalizer found.");
    let message = CString::new(message).unwrap_or_default();
    // SAFETY: The class and the message live during this call, which copies
    // the text. A class name does not have to be valid UTF-8.
    unsafe {
        zend_throw_exception(std::ptr::from_ref(class).cast_mut(), message.as_ptr(), 0);
    }
    pending_exception()?;
    Ok(PhpException::from("Missing serializer exception."))
}

fn same(left: &Zval, right: &Zval) -> bool {
    match (left.dereference().object(), right.dereference().object()) {
        (Some(left), Some(right)) => std::ptr::eq(left, right),
        _ => false,
    }
}

fn empty_object() -> PhpResult<Zval> {
    let class = ClassEntry::try_find("ArrayObject")
        .ok_or_else(|| PhpException::from("Missing ArrayObject class."))?;
    Ok(class.new().into_zval(false)?)
}

fn uninitialized() -> bool {
    ExecutorGlobals::get()
        .exception()
        .and_then(|error| error.get_class_name().ok())
        .is_some_and(|name| {
            name == r"Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException"
        })
}

// Null leaves the whole call to PHP, before any user code has run.
#[php_function]
pub fn symfony_rust_normalize_object(
    normalizer: &Zval,
    data: &Zval,
    format: &Zval,
    context: &Zval,
) -> PhpResult<Option<Zval>> {
    let Some(options) = context
        .array()
        .and_then(options)
        .filter(|_| data.is_object())
    else {
        return Ok(None);
    };
    match Run::open(normalizer, format, context, options) {
        Some(mut run) => run.apply(data),
        None => Ok(None),
    }
}

struct Nested;

impl Nested {
    // PHP continues very deep values, because it does not use the native stack.
    fn open() -> Option<Self> {
        (LISTS.get() < DEPTH).then(|| {
            LISTS.set(LISTS.get() + 1);
            Self
        })
    }
}

impl Drop for Nested {
    fn drop(&mut self) {
        LISTS.set(LISTS.get().saturating_sub(1));
    }
}

/// Normalize the items of an array that no normalizer supports as a whole.
/// Null leaves it to PHP, before any user code has run.
#[php_function]
pub fn symfony_rust_normalize_list(
    serializer: &Zval,
    data: &Zval,
    format: &Zval,
    context: &Zval,
) -> PhpResult<Option<Zval>> {
    // The arguments of the call root the array.
    let Some(array) = data.array().filter(|array| !array.is_empty()) else {
        return Ok(None);
    };
    // PHP reads the items of these objects without another call.
    if !visit(array, |entry| !traversable(entry.value)) {
        return Ok(None);
    }
    let options = context.array().and_then(options);
    let Some(mut run) = Run::list(serializer, format, context, options) else {
        return Ok(None);
    };
    let Some(_nested) = Nested::open() else {
        return Ok(None);
    };
    run.items(array).map(Some)
}

/// Declare the functions that opcache calls without a frame.
pub(crate) fn register_direct() -> i32 {
    [
        inherited::register,
        attributes::register,
        names::register,
        json::register_direct,
    ]
    .iter()
    .map(|register| register())
    .find(|&error| error != 0)
    .unwrap_or(0)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = module
        .function(wrap_function!(symfony_rust_normalize_object))
        .function(wrap_function!(symfony_rust_normalize_list));
    json::register(xml::register(csv::register(denormalize::register(module))))
}
