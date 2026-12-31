//! What the normalizers that extend `AbstractObjectNormalizer`, such as those
//! of API Platform, inherit from it. The methods that have no effect are
//! skipped, once Rust has checked that nothing overrides them. The two loops
//! over the attributes are in `attributes.rs`.
use super::{KINDS, METADATA, SERIALIZER, class_name, empty, find, find_bytes, kind};
use crate::registry::copy;
use crate::values::{Layout, lookup_string, slot, visit};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    IS_ARRAY, IS_FALSE, IS_LONG, IS_NULL, IS_TRUE, zend_array_dup, zend_class_entry, zend_function,
    zend_hash_str_find, zend_read_static_property,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use std::cell::Cell;

const NORMALIZER: &[u8] = b"Symfony\\Component\\Serializer\\Normalizer\\AbstractObjectNormalizer";
const PARENT: &[u8] = b"Symfony\\Component\\Serializer\\Normalizer\\AbstractNormalizer";
const CLASS: &str = r"Symfony\Component\Serializer\Mapping\ClassMetadata";
const CACHED: &[u8] =
    b"Symfony\\Component\\Serializer\\Mapping\\Factory\\CacheClassMetadataFactory";
const LOADER: &[u8] = b"Symfony\\Component\\Serializer\\Mapping\\Factory\\ClassMetadataFactory";
const SHARED: &[u8] =
    b"Symfony\\Component\\Serializer\\Mapping\\Factory\\SharedClassMetadataFactory";
/// The attributes have no context, callback or path of their own.
const PLAIN: i64 = 1;
/// No normalizer supports the values that are not objects.
const DIRECT: i64 = 2;
/// Deeper arrays are left to PHP.
const DEPTH: usize = 32;

/// What a class of normalizers inherits, valid until the end of the request.
#[derive(Clone, Copy)]
pub(super) struct Inherited {
    class: *const zend_class_entry,
    contexts: bool,
    pub(super) children: bool,
    // The offsets of the properties in FIELDS.
    offsets: [usize; FIELDS.len()],
}

pub(super) const FIELDS: [&str; 5] = [
    "defaultContext",
    "classMetadataFactory",
    "serializer",
    "nameConverter",
    "classDiscriminatorResolver",
];

impl Inherited {
    /// The properties of a normalizer of this class, in the order of FIELDS.
    pub(super) fn fields<'a>(&self, normalizer: &'a ZendObject) -> [&'a Zval; FIELDS.len()] {
        // SAFETY: The offsets belong to this exact class. A lazy object has
        // undefined slots, which no reader accepts.
        self.offsets
            .map(|offset| unsafe { slot(normalizer, offset) })
    }

    /// One of these properties.
    pub(super) fn field<'a>(&self, normalizer: &'a ZendObject, index: usize) -> &'a Zval {
        // SAFETY: As above.
        unsafe { slot(normalizer, self.offsets[index]) }
    }
}

thread_local! {
    static INHERITED: Cell<Inherited> = const { Cell::new(NONE) };
    static ATTRIBUTE: Cell<Layout<2>> = const { Cell::new(Layout::EMPTY) };
    static CACHE: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static METADATA_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static CACHED_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static LOADER_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static SHARED_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
}

const NONE: Inherited = Inherited {
    class: std::ptr::null(),
    contexts: false,
    children: false,
    offsets: [0; FIELDS.len()],
};

pub(super) fn reset() {
    INHERITED.set(NONE);
    ATTRIBUTE.set(Layout::EMPTY);
    for layout in [
        &CACHE,
        &METADATA_LAYOUT,
        &CACHED_LAYOUT,
        &LOADER_LAYOUT,
        &SHARED_LAYOUT,
    ] {
        layout.set(Layout::EMPTY);
    }
}

/// Whether a class still has the method that this parent declares.
fn keeps(class: &zend_class_entry, method: &[u8], parent: &[u8]) -> bool {
    // SAFETY: The class owns its methods, and each method keeps its scope.
    unsafe {
        zend_hash_str_find(&class.function_table, method.as_ptr().cast(), method.len())
            .as_ref()
            .and_then(|entry| entry.value.ptr.cast::<zend_function>().as_ref())
            .and_then(|method| method.common.scope.as_ref())
            .and_then(|scope| scope.name.as_ref())
            .is_some_and(|name| name.as_bytes() == parent)
    }
}

/// What the class of a normalizer inherits, with the properties in FIELDS.
pub(super) fn inherited(normalizer: &Zval) -> Option<(Inherited, [&Zval; FIELDS.len()])> {
    let object = normalizer.object()?;
    let mut known = INHERITED.get();
    if !std::ptr::eq(known.class, object.ce) {
        // SAFETY: A live object keeps its class.
        let entry = unsafe { object.ce.as_ref()? };
        let mut offsets = [0; FIELDS.len()];
        for (offset, name) in offsets.iter_mut().zip(FIELDS) {
            let slot = std::ptr::from_ref(super::inherited_slot(normalizer, name)?);
            *offset = slot.addr() - std::ptr::from_ref(object).addr();
        }
        known = Inherited {
            class: object.ce,
            contexts: keeps(entry, b"getattributenormalizationcontext", NORMALIZER)
                && keeps(entry, b"getattributemetadata", PARENT)
                && keeps(entry, b"getgroups", PARENT),
            children: keeps(entry, b"createchildcontext", NORMALIZER),
            offsets,
        };
        INHERITED.set(known);
    }
    Some((known, known.fields(object)))
}

/// The metadata of a class in the memory of its factory, without a call to
/// its loader or to the factory that it decorates. None if there are none yet.
fn loaded<'a>(factory: &'a Zval, class: &ZendStr) -> Option<&'a Zval> {
    let classes = if let Some([key]) =
        SHARED_LAYOUT.with(|layout| Layout::read(layout, factory, SHARED, ["key"]))
    {
        // SAFETY: The factory keeps its class, which owns the array. This
        // property has no constant, so its read runs no PHP code.
        let loaded = unsafe {
            zend_read_static_property(factory.object()?.ce, c"loaded".as_ptr(), 6, true).as_ref()?
        };
        lookup_string(loaded.dereference().array()?, key)?
    } else {
        [(&CACHED_LAYOUT, CACHED), (&LOADER_LAYOUT, LOADER)]
            .into_iter()
            .find_map(|(layout, class)| {
                layout.with(|layout| Layout::read(layout, factory, class, ["loadedClasses"]))
            })?[0]
    };
    find(classes.array()?, class).filter(|metadata| metadata.is_object())
}

/// The metadata of the attributes, from metadata without code of its own.
fn attributes_metadata(metadata: &Zval) -> Option<&ZendHashTable> {
    METADATA_LAYOUT
        .with(|layout| Layout::read(layout, metadata, CLASS.as_bytes(), ["attributesMetadata"]))?[0]
        .array()
}

fn without_callbacks(context: &ZendHashTable) -> bool {
    find_bytes(context, b"callbacks")
        .is_none_or(|callbacks| callbacks.is_null() || empty(Some(callbacks)))
}

/// Whether `getGroups()` accepts the groups.
fn valid_groups(context: &ZendHashTable) -> bool {
    find_bytes(context, b"groups").is_none_or(|groups| !groups.is_object() && !groups.is_resource())
}

/// Check that the attributes of an object have no context, callback or path of
/// their own.
pub(super) fn plain(
    normalizer: &Zval,
    data: &Zval,
    class: &Zval,
    context: &Zval,
    attributes: &Zval,
) -> Option<()> {
    let (inherited, [defaults, factory, ..]) = inherited(normalizer)?;
    let defaults = defaults.array()?;
    let context = context.array()?;
    let name = class_name(data)?;
    // The metadata of the attributes belong to the class of the object.
    let valid = inherited.contexts
        && name.as_bytes() == class.zend_str()?.as_bytes()
        && without_callbacks(context)
        && without_callbacks(defaults)
        && valid_groups(context)
        && valid_groups(defaults);
    if !valid {
        return None;
    }
    let metadata = if factory.is_null() {
        None
    } else {
        Some(attributes_metadata(loaded(factory, name)?)?)
    };
    visit(attributes.array()?, |attribute| {
        let attribute = attribute.value.dereference();
        attribute.is_string()
            && metadata
                .and_then(|metadata| lookup_string(metadata, attribute))
                .is_none_or(|metadata| {
                    ATTRIBUTE
                        .with(|layout| {
                            Layout::read(
                                layout,
                                metadata,
                                METADATA.as_bytes(),
                                ["normalizationContexts", "serializedPaths"],
                            )
                        })
                        .is_some_and(|fields| fields.iter().all(|field| empty(Some(field))))
                })
    })
    .then_some(())
}

/// The normalizers that the serializer remembers for each type and format.
pub(super) fn remembered<'a>(cache: &'a Zval, format: &Zval) -> Option<&'a ZendHashTable> {
    let format = match format.zend_str() {
        Some(format) => format.as_bytes(),
        None if format.is_null() => b"",
        None => return None,
    };
    find_bytes(cache.array()?, format)?.array()
}

fn cache(serializer: &Zval) -> Option<&Zval> {
    let [cache] = CACHE.with(|layout| {
        Layout::read(
            layout,
            serializer,
            SERIALIZER.as_bytes(),
            ["normalizerCache"],
        )
    })?;
    Some(cache)
}

/// Whether the serializer returns such a value as it is.
pub(super) fn direct(value: &Zval, types: &ZendHashTable, depth: usize) -> bool {
    let Some(kind) = kind(value) else {
        return false;
    };
    if !empty(find_bytes(types, KINDS[kind].as_bytes())) {
        return false;
    }
    let Some(array) = value.array() else {
        return true;
    };
    // An option decides what an empty array becomes. PHP copies the others,
    // which gives them another next key once their last items are removed, and
    // moves their internal pointer back to the first item.
    let mut next = None;
    !array.is_empty()
        && array.nInternalPointer == 0
        && depth < DEPTH
        && visit(array, |entry| {
            if entry.key.is_none() {
                next = next.max(Some(entry.index.cast_signed()));
            }
            direct(entry.value, types, depth + 1)
        })
        && next.map_or(i64::MIN, |last: i64| last.saturating_add(1)) == array.nNextFreeElement
}

/// Whether some values of this format can skip the serializer.
fn simple(normalizer: &Zval, format: &Zval) -> Option<bool> {
    let (inherited, [_, _, serializer, ..]) = inherited(normalizer)?;
    let types = remembered(cache(serializer)?, format)?;
    let mut known = false;
    let simple = KINDS.iter().all(|kind| {
        find_bytes(types, kind.as_bytes()).is_none_or(|normalizers| {
            known = true;
            empty(Some(normalizers))
        })
    });
    Some(simple && known && inherited.children)
}

/// Tell which steps the attributes of an object do not need.
fn steps(
    normalizer: &Zval,
    data: &Zval,
    class: &Zval,
    format: &Zval,
    context: &Zval,
    _metadata: &Zval,
    attributes: &Zval,
) -> Zval {
    let mut result = Zval::new();
    result.set_long(
        if plain(normalizer, data, class, context, attributes).is_none() {
            0
        } else if simple(normalizer, format).unwrap_or(false) {
            PLAIN | DIRECT
        } else {
            PLAIN
        },
    );
    result
}

/// Whether an exact serializer returns this value as it is.
fn normalized(value: &Zval, serializer: &Zval, format: &Zval) -> Zval {
    let mut result = Zval::new();
    result.set_bool(
        cache(serializer)
            .and_then(|cache| remembered(cache, format))
            .is_some_and(|types| direct(value, types, 0)),
    );
    result
}

/// The normalizers that the serializer remembers for the type of a value.
fn normalizers(cache: &Zval, value: &Zval, format: &Zval) -> Zval {
    let read = || {
        let types = remembered(cache, format)?;
        let normalizers = match kind(value) {
            Some(kind) => find_bytes(types, KINDS[kind].as_bytes())?,
            // SAFETY: A live object keeps its class, and the class its name.
            None => find(types, unsafe {
                value.object()?.ce.as_ref()?.name.as_ref()?
            })?,
        };
        normalizers.is_array().then(|| copy(normalizers))
    };
    read().unwrap_or_else(Zval::null)
}

/// The cache key that starts the ones of the children, or `Some(None)` when
/// there is no cache. `None` if PHP must compute it, or if a reference shares it.
pub(super) fn parent_key(options: &ZendHashTable) -> Option<Option<&[u8]>> {
    // SAFETY: The table owns the slot, and no PHP code runs.
    let key = unsafe { zend_hash_str_find(options, c"cache_key".as_ptr(), 9).as_ref()? };
    if key.is_reference() {
        return None;
    }
    if key.is_false() {
        return Some(None);
    }
    let key = key.zend_str()?.as_bytes();
    (!matches!(key, b"" | b"0")).then_some(Some(key))
}

/// The context that `createChildContext()` gives to the value of an
/// attribute. Null leaves the call to PHP.
fn child(normalizer: &Zval, context: &Zval, attribute: &Zval) -> Zval {
    let read = || {
        let (inherited, [defaults, ..]) = inherited(normalizer)?;
        let options = context.array()?;
        let defaults = defaults.array()?;
        let attribute = attribute.zend_str()?.as_bytes();
        if !inherited.children
            || find_bytes(options, b"attributes").is_some()
            || find_bytes(defaults, b"attributes").is_some_and(|value| !value.is_null())
        {
            return None;
        }
        let Some(key) = parent_key(options)? else {
            return Some(copy(context));
        };
        let mut path = Vec::with_capacity(key.len() + 1 + attribute.len());
        path.extend(key);
        path.push(b'-');
        path.extend(attribute);
        let mut value = Zval::new();
        value.set_zend_string(ZendStr::new(path, false));
        // SAFETY: The copy has one owner. It already has this key, so the
        // new value takes the place of the previous one.
        let mut table =
            unsafe { ZBox::from_raw(zend_array_dup(std::ptr::from_ref(options).cast_mut())) };
        table.insert("cache_key", value).ok()?;
        let mut result = Zval::new();
        result.set_hashtable(table);
        Some(result)
    };
    read().unwrap_or_else(Zval::null)
}

crate::frameless::frameless!(
    STEPS,
    c"symfony_rust_attribute_steps",
    1 << IS_LONG,
    steps,
    normalizer: c"normalizer",
    data: c"data",
    class: c"class",
    format: c"format",
    context: c"context",
    metadata: c"metadata",
    attributes: c"attributes"
);
crate::frameless::frameless!(
    NORMALIZED,
    c"symfony_rust_is_normalized",
    1 << IS_TRUE | 1 << IS_FALSE,
    normalized,
    value: c"value",
    serializer: c"serializer",
    format: c"format"
);
crate::frameless::frameless!(
    NORMALIZERS,
    c"symfony_rust_known_normalizers",
    1 << IS_ARRAY | 1 << IS_NULL,
    normalizers,
    cache: c"cache",
    value: c"value",
    format: c"format"
);
crate::frameless::frameless!(
    CHILD,
    c"symfony_rust_child_context",
    1 << IS_ARRAY | 1 << IS_NULL,
    child,
    normalizer: c"normalizer",
    context: c"context",
    attribute: c"attribute"
);

pub(super) fn register() -> i32 {
    [&NORMALIZED, &NORMALIZERS, &CHILD]
        .into_iter()
        .map(|function| function.register())
        .chain([STEPS.register()])
        .find(|&error| error != 0)
        .unwrap_or(0)
}
