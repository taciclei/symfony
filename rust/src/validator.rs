//! Prove in one call that a whole object is valid. Every other case, including
//! each violation, is left to PHP before anything runs.
use crate::registry::copy;
use crate::values::{Layout, builtin_function, lookup_string, packed, slot, visit};
use ext_php_rs::ffi::{
    ZEND_ACC_PRIVATE, ZEND_ACC_STATIC, std_object_handlers, zend_hash_find, zend_hash_str_find,
    zend_property_info, zend_read_static_property,
};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals};
use std::cell::{Cell, RefCell};
use std::collections::HashSet;

mod constraints;
mod text;

const VALIDATOR: &[u8] = br"Symfony\Component\Validator\Validator\RecursiveValidator";
const CONTEXTS: &[u8] = br"Symfony\Component\Validator\Context\ExecutionContextFactory";
const METADATA: &[u8] = br"Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory";
const SHARED: &[u8] = br"Symfony\Component\Validator\Mapping\Factory\SharedMetadataFactory";
const VALIDATORS: &[u8] = br"Symfony\Component\Validator\ConstraintValidatorFactory";
const SERVICES: &[u8] = br"Symfony\Component\Validator\ContainerConstraintValidatorFactory";
const INITIALIZER: &[u8] = br"Symfony\Bridge\Doctrine\Validator\DoctrineInitializer";
const CLASS: &[u8] = br"Symfony\Component\Validator\Mapping\ClassMetadata";
const PROPERTY: &[u8] = br"Symfony\Component\Validator\Mapping\PropertyMetadata";

const PROXIES: [&str; 2] = [
    r"doctrine\persistence\proxy",
    r"proxymanager\proxy\ghostobjectinterface",
];

// The values of TraversalStrategy and CascadingStrategy.
const IMPLICIT: i64 = 1;
const NONE: i64 = 2;
const CASCADE: i64 = 2;

/// Deeper values can be a cycle.
const DEPTH: u32 = 32;
/// The visits of objects in one proof.
const OBJECTS: u32 = 10_000;
/// More objects than this need a hash table to recognize one of them.
const FEW: usize = 32;

// The groups of namespaced functions that PHP calls for a valid value.
const FOR_OBJECT: u32 = 1;
const FOR_PROPERTY: u32 = 1 << 1;
const FOR_BYTES: u32 = 1 << 2;
const FOR_LENGTH: u32 = 1 << 3;
const FOR_EMAIL: u32 = 1 << 4;
const FOR_REGEX: u32 = 1 << 5;
const FOR_RANGE: u32 = 1 << 6;
const FOR_RANGE_TEXT: u32 = 1 << 7;
const FOR_TYPE: u32 = 1 << 8;
const FOR_LIST: u32 = 1 << 9;

thread_local! {
    static VALIDATOR_LAYOUT: Cell<Layout<4>> = const { Cell::new(Layout::EMPTY) };
    static CONTEXTS_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static METADATA_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static SHARED_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static VALIDATORS_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static SERVICES_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static CLASS_LAYOUT: Cell<Layout<5>> = const { Cell::new(Layout::EMPTY) };
    static PROPERTY_LAYOUT: Cell<Layout<5>> = const { Cell::new(Layout::EMPTY) };
    static CONSTRAINTS: RefCell<Vec<constraints::Known>> = const { RefCell::new(Vec::new()) };
    /// The size of the function table and the groups that nothing replaces.
    static FUNCTIONS: Cell<(u32, u32)> = const { Cell::new((0, 0)) };
    static STARTED: Cell<u32> = const { Cell::new(0) };
}

/// Forget the classes and the functions of the request that ends.
pub(crate) fn reset() {
    VALIDATOR_LAYOUT.set(Layout::EMPTY);
    CONTEXTS_LAYOUT.set(Layout::EMPTY);
    METADATA_LAYOUT.set(Layout::EMPTY);
    SHARED_LAYOUT.set(Layout::EMPTY);
    VALIDATORS_LAYOUT.set(Layout::EMPTY);
    SERVICES_LAYOUT.set(Layout::EMPTY);
    CLASS_LAYOUT.set(Layout::EMPTY);
    PROPERTY_LAYOUT.set(Layout::EMPTY);
    CONSTRAINTS.with_borrow_mut(Vec::clear);
    FUNCTIONS.set((0, 0));
    STARTED.set(0);
}

unsafe extern "C" {
    fn symfony_zend_is_lazy(value: *const Zval) -> bool;
    /// Forget the last PCRE error, as a successful match does. False if the
    /// limits are too low for a match to be certain.
    fn symfony_zend_pcre_success() -> bool;
}

/// A function of a namespace would replace the one that PHP calls. A new
/// declaration makes the table grow, so check again only then.
fn standard_functions() -> u32 {
    let count = ExecutorGlobals::get()
        .function_table()
        .map_or(0, |table| table.nNumUsed);
    let (known, groups) = FUNCTIONS.get();
    if count != 0 && known == count {
        return groups;
    }
    macro_rules! group {
        ($group:expr, $($namespace:literal $name:literal),+) => {
            if $(builtin_function(
                concat!(r"symfony\component\validator\", $namespace, $name),
                $name,
            ))&&+ {
                $group
            } else {
                0
            }
        };
    }
    let groups = group!(FOR_OBJECT, r"mapping\factory\" "ltrim", r"mapping\" "array_keys", r"context\" "spl_object_id")
        | group!(FOR_PROPERTY, r"mapping\" "property_exists")
        | group!(FOR_BYTES, r"constraints\" "mb_check_encoding")
        | group!(FOR_LENGTH, r"constraints\" "mb_strlen")
        | group!(FOR_EMAIL | FOR_REGEX, r"constraints\" "preg_match")
        | group!(FOR_RANGE | FOR_RANGE_TEXT, r"constraints\" "is_numeric")
        | group!(FOR_TYPE, r"constraints\" "strtolower")
        | group!(FOR_LIST, r"constraints\" "array_is_list");
    FUNCTIONS.set((count, groups));
    groups
}

/// Find a key by the original pointer, because Zend stores its hash in it.
///
/// # Safety
///
/// The key must be a live string.
unsafe fn find(table: &ZendHashTable, key: *mut ZendStr) -> Option<&Zval> {
    // SAFETY: The caller provides a live key. The table owns the value.
    unsafe { zend_hash_find(table, key).as_ref() }
}

fn standard_property_reads(object: &ZendObject) -> bool {
    // SAFETY: Every object has handlers. The standard ones are static.
    unsafe {
        let standard = std::ptr::addr_of!(std_object_handlers);
        std::ptr::eq(object.handlers, standard)
            || (*object.handlers).read_property.map(|f| f as usize)
                == (*standard).read_property.map(|f| f as usize)
    }
}

/// Whether PHP converts the object to true, as it does by default.
fn standard_casts(object: &ZendObject) -> bool {
    // SAFETY: Every object has handlers. The standard ones are static.
    unsafe {
        let standard = std::ptr::addr_of!(std_object_handlers);
        std::ptr::eq(object.handlers, standard)
            || (*object.handlers).cast_object.map(|f| f as usize)
                == (*standard).cast_object.map(|f| f as usize)
    }
}

/// Read a property as ReflectionProperty does.
fn property_value<'a>(object: &'a ZendObject, name: &Zval) -> Option<&'a Zval> {
    // SAFETY: A live object keeps its class, which owns the descriptor.
    let class: &ClassEntry = unsafe { object.ce.as_ref()? };
    name.zend_str()?;
    // SAFETY: The name is a string, and this table only contains descriptors.
    let info = unsafe {
        find(&class.properties_info, name.value.str_)?
            .value
            .ptr
            .cast::<zend_property_info>()
            .as_ref()?
    };
    if info.flags & ZEND_ACC_STATIC != 0
        || (info.flags & ZEND_ACC_PRIVATE != 0 && !std::ptr::eq(info.ce, class))
        || !info.hooks.is_null()
    {
        return None;
    }
    // SAFETY: The descriptor belongs to the class of the object.
    let value = unsafe { slot(object, info.offset as usize) };
    (value.get_type() != DataType::Undef).then_some(value)
}

/// The objects that a proof has already visited. PHP also validates an object
/// only once, and no object can disappear because no PHP code runs.
struct Seen {
    few: [*const ZendObject; FEW],
    count: usize,
    many: HashSet<*const ZendObject>,
}

impl Seen {
    fn new() -> Self {
        Self {
            few: [std::ptr::null(); FEW],
            count: 0,
            many: HashSet::new(),
        }
    }

    /// False if the object was already there.
    fn insert(&mut self, object: *const ZendObject) -> bool {
        if self.few[..self.count].contains(&object) {
            return false;
        }
        if self.count < FEW {
            self.few[self.count] = object;
            self.count += 1;
            return true;
        }
        self.many.insert(object)
    }
}

struct Proof<'a> {
    groups: Groups<'a>,
    metadata: &'a ZendHashTable,
    validators: &'a ZendHashTable,
    known: &'a mut Vec<constraints::Known>,
    /// The validators that this call has already recognized.
    recognized: u32,
    functions: u32,
    matched: bool,
    objects: u32,
    seen: Seen,
    /// The visited objects in their order, if PHP has to initialize them.
    visited: Option<Vec<Zval>>,
    /// The objects that PHP has initialized and that remain to be visited.
    initialized: Option<&'a [Zval]>,
    /// The interfaces of objects that load without being lazy for the engine.
    proxies: [Option<&'a ClassEntry>; 2],
}

impl Proof<'_> {
    fn object(&mut self, value: &Zval, depth: u32) -> Option<()> {
        let object = value.object()?;
        self.objects = self.objects.checked_sub(1)?;
        if !self.seen.insert(object) {
            return Some(());
        }
        if let Some(visited) = &mut self.visited {
            if self
                .proxies
                .iter()
                .flatten()
                .any(|proxy| object.instance_of(proxy))
            {
                return None;
            }
            visited.push(copy(value));
        }
        // An initializer can attach another object, which PHP then initializes.
        if let Some(initialized) = &mut self.initialized {
            let (next, rest) = initialized.split_first()?;
            if !std::ptr::eq(next.object()?, object) {
                return None;
            }
            *initialized = rest;
        }
        // SAFETY: The value is a live object, which keeps its class.
        let (lazy, class) = unsafe { (symfony_zend_is_lazy(value), object.ce.as_ref()?) };
        if lazy || object.is_traversable() {
            return None;
        }
        // SAFETY: A class owns its name.
        let metadata = unsafe { find(self.metadata, class.name)? };
        let [members, constraints, sequence, provider, traversal] = CLASS_LAYOUT.with(|cache| {
            Layout::read(
                cache,
                metadata,
                CLASS,
                [
                    "members",
                    "constraintsByGroup",
                    "groupSequence",
                    "groupSequenceProvider",
                    "traversalStrategy",
                ],
            )
        })?;
        if !sequence.is_null()
            || provider.bool()?
            || !matches!(traversal.long()?, IMPLICIT | NONE)
            || !self.groups.select(constraints, |_| false)?
        {
            return None;
        }
        self.functions |= FOR_OBJECT;
        let members = members.array()?;
        if members.is_empty() {
            return Some(());
        }
        if !standard_property_reads(object) {
            return None;
        }
        self.functions |= FOR_PROPERTY;
        visit(members, |entry| {
            entry.key.is_some()
                && entry
                    .value
                    .dereference()
                    .array()
                    .and_then(packed)
                    .is_some_and(|members| {
                        members
                            .iter()
                            .all(|member| self.property(object, member, depth).is_some())
                    })
        })
        .then_some(())
    }

    fn property(&mut self, object: &ZendObject, metadata: &Zval, depth: u32) -> Option<()> {
        let [name, constraints, cascading, traversal, groups] = PROPERTY_LAYOUT.with(|cache| {
            Layout::read(
                cache,
                metadata,
                PROPERTY,
                [
                    "name",
                    "constraintsByGroup",
                    "cascadingStrategy",
                    "traversalStrategy",
                    "cascadeGroups",
                ],
            )
        })?;
        let value = property_value(object, name)?;
        let selected = self.groups;
        if !selected.select(constraints, |constraint| {
            self.constraint(constraint.dereference(), value).is_some()
        })? {
            return None;
        }
        if cascading.long()? & CASCADE == 0 || value.is_null() {
            return Some(());
        }
        if !groups.is_null() || !matches!(traversal.long()?, IMPLICIT | NONE) {
            return None;
        }
        if value.is_array() {
            self.objects_in(value.array()?, depth + 1)
        } else if depth < DEPTH {
            self.object(value, depth + 1)
        } else {
            None
        }
    }

    /// PHP ignores the other values of the array.
    fn objects_in(&mut self, values: &ZendHashTable, depth: u32) -> Option<()> {
        if depth >= DEPTH {
            return None;
        }
        visit(values, |entry| {
            let value = entry.value.dereference();
            match value.get_type() {
                DataType::Array => value
                    .array()
                    .and_then(|values| self.objects_in(values, depth + 1)),
                DataType::Object(_) => self.object(value, depth + 1),
                _ => Some(()),
            }
            .is_some()
        })
        .then_some(())
    }

    fn constraint(&mut self, constraint: &Zval, value: &Zval) -> Option<()> {
        let object = constraint.object()?;
        let known = match self.known.iter().find(|known| known.is(object.ce)) {
            Some(known) => *known,
            None => {
                let known = constraints::Known::resolve(object.ce)?;
                self.known.push(known);
                known
            }
        };
        let validator = known.validator();
        if self.recognized & validator.bit() == 0 {
            let instance = self.validators.get(validator.name())?.dereference();
            // SAFETY: A live object keeps its class, and a class its name.
            let name = unsafe { instance.object()?.ce.as_ref()?.name.as_ref()? };
            if name.as_bytes() != validator.name().as_bytes()
                // SAFETY: The instance is a live object.
                || unsafe { symfony_zend_is_lazy(instance) }
            {
                return None;
            }
            self.recognized |= validator.bit();
        }
        self.accepts(&known, object, value).then_some(())
    }
}

/// The groups that every object of a call is validated in.
#[derive(Clone, Copy)]
enum Groups<'a> {
    /// Constraint::DEFAULT_GROUP.
    Default,
    /// One name, or a list of names.
    Named(&'a [Zval]),
}

impl<'a> Groups<'a> {
    /// None for a sequence and for the names that PHP treats differently.
    fn read(groups: &'a Zval) -> Option<Self> {
        let names = match groups.array() {
            Some(names) => packed(names)?,
            None if groups.is_null() => return Some(Self::Default),
            None => std::slice::from_ref(groups),
        };
        // PHP uses the default group instead of an empty list or name, warns
        // about "*" and turns numeric names into integer keys.
        (!names.is_empty()
            && names.iter().all(|name| {
                name.dereference().zend_str().is_some_and(|name| {
                    !matches!(
                        name.as_bytes().first(),
                        None | Some(b'*' | b'-' | b'0'..=b'9')
                    )
                })
            }))
        .then_some(Self::Named(names))
    }

    /// Whether all the constraints of these groups pass the test.
    fn select(self, constraints: &Zval, mut test: impl FnMut(&Zval) -> bool) -> Option<bool> {
        let constraints = constraints.array()?;
        if constraints.is_empty() {
            return Some(true);
        }
        let mut all = |constraints: Option<&Zval>| match constraints {
            Some(constraints) => Some(
                packed(constraints.dereference().array()?)?
                    .iter()
                    .all(&mut test),
            ),
            None => Some(true),
        };
        match self {
            Self::Default => all(constraints.get("Default")),
            Self::Named(names) => {
                for name in names {
                    if !all(lookup_string(constraints, name.dereference()))? {
                        return Some(false);
                    }
                }
                Some(true)
            }
        }
    }
}

/// The validators that the factory has already created.
fn created_validators(factory: &Zval) -> Option<&ZendHashTable> {
    SERVICES_LAYOUT
        .with(|cache| Layout::read(cache, factory, SERVICES, ["validators"]))
        .or_else(|| {
            VALIDATORS_LAYOUT.with(|cache| Layout::read(cache, factory, VALIDATORS, ["validators"]))
        })?[0]
        .array()
}

/// The metadata that the factory has already loaded.
fn loaded_metadata(factory: &Zval) -> Option<&ZendHashTable> {
    if let Some([key]) = SHARED_LAYOUT.with(|cache| Layout::read(cache, factory, SHARED, ["key"])) {
        // SAFETY: The factory keeps its class. The property is an array without
        // constants, so this read runs no PHP code. The class owns the array.
        let loaded = unsafe {
            zend_read_static_property(factory.object()?.ce, c"loaded".as_ptr(), 6, true).as_ref()?
        };
        return lookup_string(loaded.dereference().array()?, key)?.array();
    }
    METADATA_LAYOUT.with(|cache| Layout::read(cache, factory, METADATA, ["loadedClasses"]))?[0]
        .array()
}

/// Find a class by its lowercase name without loading it.
fn loaded_class<'a>(name: &str) -> Option<&'a ClassEntry> {
    let globals = ExecutorGlobals::get();
    let classes = globals.class_table()?;
    // SAFETY: This table only contains classes, which outlive the proof
    // because no PHP code runs.
    unsafe {
        zend_hash_str_find(classes, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<ClassEntry>()
            .as_ref()
    }
}

/// Whether PHP has to call the initializers. Only the one of Doctrine is known
/// to do nothing when it is called again for the same object.
fn has_initializers(initializers: &Zval) -> Option<bool> {
    let initializers = initializers.array()?;
    visit(initializers, |entry| {
        let initializer = entry.value.dereference();
        initializer.object().is_some_and(|object| {
            // SAFETY: A live object keeps its class, and a class its name.
            unsafe { object.ce.as_ref().and_then(|class| class.name.as_ref()) }
                .is_some_and(|name| name.as_bytes() == INITIALIZER)
        })
    })
    .then_some(!initializers.is_empty())
}

/// Return the objects that PHP has to initialize before a second proof.
fn prove(
    validator: &Zval,
    value: &Zval,
    initialized: &Zval,
    groups: &Zval,
) -> Option<Option<Vec<Zval>>> {
    let groups = Groups::read(groups.dereference())?;
    let value = value.dereference();
    let [contexts, metadata, validators, initializers] = VALIDATOR_LAYOUT.with(|cache| {
        Layout::read(
            cache,
            validator,
            VALIDATOR,
            [
                "contextFactory",
                "metadataFactory",
                "validatorFactory",
                "objectInitializers",
            ],
        )
    })?;
    let [translator] =
        CONTEXTS_LAYOUT.with(|cache| Layout::read(cache, contexts, CONTEXTS, ["translator"]))?;
    if !translator.is_object() {
        return None;
    }
    let initialized = match initialized.array() {
        Some(objects) => Some(packed(objects)?),
        None => None,
    };
    let initialize = has_initializers(initializers)? && initialized.is_none();
    // The release of a copied object can run a destructor that validates, so do
    // not keep this cache borrowed.
    let mut known = CONSTRAINTS.take();
    let proved = (|known: &mut Vec<constraints::Known>| {
        let mut proof = Proof {
            groups,
            metadata: loaded_metadata(metadata)?,
            validators: created_validators(validators)?,
            known,
            recognized: 0,
            functions: 0,
            matched: false,
            objects: OBJECTS,
            seen: Seen::new(),
            visited: initialize.then(Vec::new),
            initialized,
            proxies: if initialize {
                PROXIES.map(loaded_class)
            } else {
                [None; 2]
            },
        };
        match value.array() {
            Some(values) => proof.objects_in(values, 0)?,
            None => proof.object(value, 0)?,
        }
        if proof.initialized.is_some_and(|rest| !rest.is_empty()) {
            return None;
        }
        Some((proof.matched, proof.functions, proof.visited))
    })(&mut known);
    CONSTRAINTS.set(known);
    let (matched, functions, visited) = proved?;
    if functions & !standard_functions() != 0 {
        return None;
    }
    // PHP makes the first call to each function, so it binds this function. A
    // replacement declared later then has the same effect as before.
    let started = STARTED.get();
    if functions & !started != 0 {
        STARTED.set(started | functions);
        return None;
    }
    if initialize {
        return Some(visited);
    }
    // SAFETY: This only reads the limits of PCRE and clears its last error.
    if matched && !unsafe { symfony_zend_pcre_success() } {
        return None;
    }
    Some(None)
}

#[php_function]
pub fn symfony_rust_validates(
    validator: &Zval,
    value: &Zval,
    initialized: &Zval,
    groups: Option<&Zval>,
) -> Zval {
    let mut result = Zval::new();
    match prove(
        validator,
        value,
        initialized,
        groups.unwrap_or(&Zval::new()),
    ) {
        None => result.set_bool(false),
        Some(None) => result.set_bool(true),
        Some(Some(objects)) => {
            let mut table = ZendHashTable::new();
            for object in objects {
                if table.push(object).is_err() {
                    result.set_bool(false);
                    return result;
                }
            }
            result.set_hashtable(table);
        }
    }
    result
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_validates))
}
