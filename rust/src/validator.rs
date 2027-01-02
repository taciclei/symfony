//! Validate a whole object in one call, and describe each violation for PHP.
//! Every case that is not certain is left to PHP before anything runs.
use crate::registry::copy;
use crate::values::{Entry, Layout, builtin_function, lookup_string, packed, slot, visit};
use ext_php_rs::ffi::{
    ZEND_ACC_PRIVATE, ZEND_ACC_STATIC, std_object_handlers, zend_hash_find, zend_hash_str_find,
    zend_property_info, zend_read_static_property,
};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals, Function};
use std::cell::{Cell, RefCell};
use std::collections::{HashMap, HashSet};
use std::ffi::{CStr, c_char, c_int, c_void};
use std::thread::LocalKey;

mod codes;
mod constraints;
mod formats;
mod nodes;
mod text;
mod url;
mod violations;

use constraints::{Check, Field, Parts, Reason};
use nodes::{Marks, Memory};
use violations::{Failure, Path, Step, list, option};

const VALIDATOR: &[u8] = br"Symfony\Component\Validator\Validator\RecursiveValidator";
const CONTEXTS: &[u8] = br"Symfony\Component\Validator\Context\ExecutionContextFactory";
const METADATA: &[u8] = br"Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory";
const SHARED: &[u8] = br"Symfony\Component\Validator\Mapping\Factory\SharedMetadataFactory";
const VALIDATORS: &[u8] = br"Symfony\Component\Validator\ConstraintValidatorFactory";
const SERVICES: &[u8] = br"Symfony\Component\Validator\ContainerConstraintValidatorFactory";
const INITIALIZER: &[u8] = br"Symfony\Bridge\Doctrine\Validator\DoctrineInitializer";
const CLASS: &[u8] = br"Symfony\Component\Validator\Mapping\ClassMetadata";
const PROPERTY: &[u8] = br"Symfony\Component\Validator\Mapping\PropertyMetadata";

/// These translators, with their standard formatter and a loaded catalogue, run
/// no code that can reach the validated objects.
const VALID: &[u8] = br"Symfony\Component\Validator\Constraints\Valid";
const TRANSLATOR: &[u8] = br"Symfony\Component\Translation\Translator";
const SERVICE: &[u8] = br"Symfony\Component\Translation\DependencyInjection\Translator";
const FORMATTER: &[u8] = br"Symfony\Component\Translation\Formatter\MessageFormatter";
const INTL: &[u8] = br"Symfony\Component\Translation\Formatter\IntlFormatter";
const IDENTITY: &[u8] = br"Symfony\Component\Translation\IdentityTranslator";
/// The class that ValidatorBuilder declares.
const ANONYMOUS: &[u8] = b"Symfony\\Contracts\\Translation\\TranslatorInterface@anonymous\0";
const BUILDER: &str = r"symfony\component\validator\validatorbuilder";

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
const FOR_OBJECT: u64 = 1;
const FOR_PROPERTY: u64 = 1 << 1;
const FOR_BYTES: u64 = 1 << 2;
const FOR_LENGTH: u64 = 1 << 3;
const FOR_EMAIL: u64 = 1 << 4;
const FOR_REGEX: u64 = 1 << 5;
const FOR_RANGE: u64 = 1 << 6;
const FOR_RANGE_TEXT: u64 = 1 << 7;
const FOR_TYPE: u64 = 1 << 8;
const FOR_LIST: u64 = 1 << 9;
// The ones that it only calls for a violation.
const FOR_NUMBER: u64 = 1 << 10;
const FOR_KIND: u64 = 1 << 11;
const FOR_CHOICES: u64 = 1 << 12;
const FOR_TYPES: u64 = 1 << 13;
const FOR_UUID: u64 = 1 << 14;
const FOR_UUID_LOOSE: u64 = 1 << 15;
const FOR_UUID_VARIANT: u64 = 1 << 16;
const FOR_ULID: u64 = 1 << 17;
const FOR_ULID_PATTERN: u64 = 1 << 18;
const FOR_URL: u64 = 1 << 19;
const FOR_URL_LIST: u64 = 1 << 20;
const FOR_URL_RELATIVE: u64 = 1 << 21;
const FOR_URL_HOST: u64 = 1 << 22;
const FOR_URL_IP: u64 = 1 << 23;
const FOR_DATE: u64 = 1 << 24;
const FOR_DAY: u64 = 1 << 25;
const FOR_JSON: u64 = 1 << 26;
const FOR_IP: u64 = 1 << 27;
const FOR_UNIQUE: u64 = 1 << 28;
const FOR_TIME: u64 = 1 << 29;
const FOR_DATETIME: u64 = 1 << 30;
const FOR_LUHN: u64 = 1 << 31;
const FOR_IBAN: u64 = 1 << 32;
const FOR_BIC: u64 = 1 << 33;
const FOR_ISBN: u64 = 1 << 34;
const FOR_HOSTNAME: u64 = 1 << 35;
const FOR_MAC: u64 = 1 << 36;
const FOR_CARD: u64 = 1 << 37;
const FOR_CIDR: u64 = 1 << 38;
const FOR_DIVISIBLE: u64 = 1 << 39;
const FOR_LOCALE: u64 = 1 << 40;
const FOR_ZONE: u64 = 1 << 41;

/// PHP reads a longer text itself if it has to validate the object anyway.
const LONG: usize = 1 << 12;
/// The classes whose refusals Rust counts.
const REFUSALS: usize = 16;
/// The refusals in a row before Rust leaves the next values of a class to PHP.
const TRIES: u32 = 4;
/// The most values that Rust leaves to PHP before it tries again.
const SKIPS: u32 = 64;
/// HASH_FLAG_PACKED
const PACKED: u32 = 1 << 2;
/// The reflections that Rust remembers.
const READS: usize = 1 << 16;

thread_local! {
    static VALIDATOR_LAYOUT: Cell<Layout<4>> = const { Cell::new(Layout::EMPTY) };
    static CONTEXTS_LAYOUT: Cell<Layout<2>> = const { Cell::new(Layout::EMPTY) };
    static METADATA_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static SHARED_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static VALIDATORS_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static SERVICES_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static CLASS_LAYOUT: Cell<Layout<5>> = const { Cell::new(Layout::EMPTY) };
    static PROPERTY_LAYOUT: Cell<Layout<7>> = const { Cell::new(Layout::EMPTY) };
    static CONSTRAINTS: RefCell<Vec<constraints::Known>> = const { RefCell::new(Vec::new()) };
    /// The size of the function table and the groups that nothing replaces.
    static FUNCTIONS: Cell<(u32, u64)> = const { Cell::new((0, 0)) };
    static STARTED: Cell<u64> = const { Cell::new(0) };
    /// The inherited properties that PHP has read. Each reflection stays alive,
    /// so that no other object can have the same address.
    static READ: RefCell<HashMap<*const ZendObject, Zval>> = RefCell::new(HashMap::new());
    static TRANSLATOR_LAYOUT: Cell<Layout<4>> = const { Cell::new(Layout::EMPTY) };
    static FORMATTER_LAYOUT: Cell<Layout<2>> = const { Cell::new(Layout::EMPTY) };
    /// Whether mbstring may remember another encoding than UTF-8.
    static ENCODINGS: Cell<bool> = const { Cell::new(false) };
    static REFUSED: Refusals = const { Cell::new([Refusal::NONE; REFUSALS]) };
    /// The same for the metadata of a property.
    static WAITING: Refusals = const { Cell::new([Refusal::NONE; REFUSALS]) };
    /// The same for a class whose properties are not worth a call.
    static USELESS: Refusals = const { Cell::new([Refusal::NONE; REFUSALS]) };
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
    TRANSLATOR_LAYOUT.set(Layout::EMPTY);
    FORMATTER_LAYOUT.set(Layout::EMPTY);
    drop(READ.take());
    ENCODINGS.set(false);
    REFUSED.set([Refusal::NONE; REFUSALS]);
    USELESS.set([Refusal::NONE; REFUSALS]);
    WAITING.set([Refusal::NONE; REFUSALS]);
    codes::reset();
    nodes::reset();
}

type Refusals = Cell<[Refusal; REFUSALS]>;

/// Rust should not read again and again values that it finally leaves to PHP.
#[derive(Clone, Copy)]
struct Refusal {
    /// The class of the value, or of the first object in an array.
    class: *const c_void,
    /// The refusals in a row.
    count: u32,
    /// How many next values PHP validates without Rust.
    skips: u32,
}

impl Refusal {
    const NONE: Self = Self {
        class: std::ptr::null(),
        count: 0,
        skips: 0,
    };

    fn class(value: &Zval) -> *const ClassEntry {
        first_object(value).map_or(std::ptr::null(), |object| object.ce)
    }

    /// Whether PHP validates this value alone.
    fn is_skipped<T>(table: &'static LocalKey<Refusals>, class: *const T) -> bool {
        let mut refusals = table.get();
        let refusal = refusals
            .iter_mut()
            .find(|refusal| refusal.skips != 0 && refusal.class == class.cast());
        let Some(refusal) = refusal else {
            return false;
        };
        refusal.skips -= 1;
        table.set(refusals);
        true
    }

    /// `certain` if the class has a constraint that Rust does not know.
    fn add<T>(table: &'static LocalKey<Refusals>, class: *const T, certain: bool) {
        let class: *const c_void = class.cast();
        let mut refusals = table.get();
        let position = refusals
            .iter()
            .position(|refusal| refusal.class == class)
            .unwrap_or_else(|| {
                refusals.rotate_right(1);
                refusals[0] = Self {
                    class,
                    ..Self::NONE
                };
                0
            });
        let refusal = &mut refusals[position];
        refusal.count = if certain {
            refusal.count.max(TRIES)
        } else {
            refusal.count
        } + 1;
        if refusal.count > TRIES {
            refusal.skips = (1 << (refusal.count - TRIES).min(6)).min(SKIPS);
        }
        table.set(refusals);
    }

    /// Whether PHP validates the next values of this property.
    fn is_waiting(metadata: &Zval) -> bool {
        let class = Self::metadata(metadata);
        WAITING
            .get()
            .iter()
            .any(|refusal| refusal.skips != 0 && refusal.class == class)
    }

    fn metadata(metadata: &Zval) -> *const c_void {
        metadata
            .object()
            .map_or(std::ptr::null(), |object| std::ptr::from_ref(object).cast())
    }

    fn skip(metadata: &Zval) {
        Self::is_skipped(&WAITING, Self::metadata(metadata));
    }

    fn wait(metadata: &Zval, certain: bool) {
        Self::add(&WAITING, Self::metadata(metadata), certain);
    }

    fn forget<T>(table: &'static LocalKey<Refusals>, class: *const T) {
        let mut refusals = table.get();
        if let Some(refusal) = refusals
            .iter_mut()
            .find(|refusal| refusal.count != 0 && refusal.class == class.cast())
        {
            refusal.count = 0;
            table.set(refusals);
        }
    }
}

unsafe extern "C" {
    fn symfony_zend_is_lazy(value: *const Zval) -> bool;
    /// Forget the last PCRE error, as a successful match does. False if the
    /// limits are too low for a match to be certain.
    fn symfony_zend_pcre_success() -> bool;
    fn symfony_zend_ascii_pcre() -> bool;
    fn zend_ini_long(name: *const c_char, length: usize, original: c_int) -> i64;
}

/// A function of a namespace would replace the one that PHP calls. A new
/// declaration makes the table grow, so check again only then.
fn standard_functions() -> u64 {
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
        | group!(FOR_EMAIL | FOR_REGEX | FOR_ULID_PATTERN | FOR_URL | FOR_DATE, r"constraints\" "preg_match")
        | group!(FOR_RANGE | FOR_RANGE_TEXT, r"constraints\" "is_numeric")
        | group!(FOR_TYPE, r"constraints\" "strtolower")
        | group!(FOR_LIST, r"constraints\" "array_is_list")
        | group!(FOR_NUMBER, "" "is_nan")
        | group!(FOR_KIND, "" "get_debug_type")
        | group!(FOR_CHOICES, "" "implode")
        | group!(FOR_TYPES, r"constraints\" "implode")
        | group!(FOR_UUID, r"constraints\" "ctype_xdigit")
        | group!(FOR_UUID_LOOSE, r"constraints\" "trim")
        | group!(FOR_UUID_VARIANT, r"constraints\" "hexdec")
        | group!(FOR_ULID, r"constraints\" "strspn")
        | group!(FOR_URL_LIST, r"constraints\" "implode")
        | group!(FOR_URL_RELATIVE, r"constraints\" "str_replace")
        | group!(FOR_URL_HOST, r"constraints\" "parse_url", r"constraints\" "str_contains")
        | group!(FOR_URL_IP | FOR_IP, r"constraints\" "filter_var")
        | group!(FOR_DAY, r"constraints\" "checkdate")
        | group!(FOR_JSON, r"constraints\" "json_validate")
        | group!(FOR_UNIQUE, r"constraints\" "serialize")
        | group!(FOR_TIME, r"constraints\" "preg_match")
        | group!(FOR_DATETIME, r"constraints\" "str_contains", r"constraints\" "str_ends_with")
        | group!(FOR_LUHN, r"constraints\" "ctype_digit")
        | group!(FOR_IBAN, r"constraints\" "str_replace", r"constraints\" "strtoupper", r"constraints\" "ctype_alnum", r"constraints\" "substr", r"constraints\" "ctype_alpha", r"constraints\" "preg_match", r"constraints\" "str_split", r"constraints\" "ctype_upper")
        | group!(FOR_BIC, r"constraints\" "str_replace", r"constraints\" "ctype_alnum", r"constraints\" "substr", r"constraints\" "strtoupper")
        | group!(FOR_ISBN, r"constraints\" "str_replace", r"constraints\" "ctype_digit")
        | group!(FOR_HOSTNAME, r"constraints\" "filter_var", r"constraints\" "str_contains", r"constraints\" "substr", r"constraints\" "strrpos")
        | group!(FOR_MAC, r"constraints\" "filter_var", r"constraints\" "strtolower", r"constraints\" "str_replace")
        | group!(FOR_CARD, r"constraints\" "is_numeric", r"constraints\" "array_flip", r"constraints\" "array_intersect_key", r"constraints\" "preg_match")
        | group!(FOR_CIDR, r"constraints\" "explode", r"constraints\" "ctype_digit", r"constraints\" "filter_var")
        | group!(FOR_DIVISIBLE, r"constraints\" "is_numeric", r"constraints\" "abs")
        | group!(FOR_LOCALE, r"constraints\" "preg_match")
        | group!(FOR_ZONE, r"constraints\" "class_exists");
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

/// The same for a table that most often has only this key.
///
/// # Safety
///
/// The key must be a live string.
#[inline]
unsafe fn find_class(table: &ZendHashTable, key: *mut ZendStr) -> Option<&Zval> {
    // SAFETY: A table that is not packed has initialized buckets.
    unsafe {
        if table.nNumUsed == 1 && table.u.flags & PACKED == 0 {
            let bucket = &*table.__bindgen_anon_1.arData;
            if std::ptr::eq(bucket.key, key) {
                return Some(&bucket.val);
            }
        }
        find(table, key)
    }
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

/// Find a property that ReflectionProperty reads without any code.
#[inline(always)]
fn property_slot<'a>(object: &'a ZendObject, name: &Zval) -> Option<(&'a Zval, bool)> {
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
    Some((value, info.type_.type_mask != 0))
}

/// Read a property as PropertyMetadata does: without any value, a property with
/// a type is null. Refuse what warns or calls a magic method.
#[inline(always)]
fn property_value<'a>(object: &'a ZendObject, name: &Zval, null: &'a Zval) -> Option<&'a Zval> {
    let (value, typed) = property_slot(object, name)?;
    if value.get_type() != DataType::Undef {
        return Some(value);
    }
    // SAFETY: A live object keeps its class.
    let class = unsafe { object.ce.as_ref()? };
    (typed && class.__get.is_null() && class.__isset.is_null()).then_some(null)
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

fn class_metadata(metadata: &Zval) -> Option<[&Zval; 5]> {
    CLASS_LAYOUT.with(|cache| {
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
    })
}

fn property_metadata(metadata: &Zval) -> Option<[&Zval; 7]> {
    PROPERTY_LAYOUT.with(|cache| {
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
                "class",
                "reflMember",
            ],
        )
    })
}

/// `PART` if PHP validates another part of the value, so that the context counts.
struct Proof<'a, const PART: bool> {
    groups: Groups<'a>,
    metadata: &'a ZendHashTable,
    validators: &'a ZendHashTable,
    /// Copies of the cached layouts, which each object and property needs.
    classes: Layout<5>,
    properties: Layout<7>,
    known: &'a mut Vec<constraints::Known>,
    /// The validators that this call has already recognized.
    recognized: u64,
    functions: u64,
    /// Whether PHP has to validate the value, because it has to bind a function
    /// or to make the first read of a property. The proof only finds the others.
    pending: bool,
    /// Whether Rust does not know a constraint or the metadata of a class.
    open: bool,
    /// The translator of the violations, if the caller wants to describe them.
    translator: Option<&'a Zval>,
    failures: Vec<Failure>,
    /// The first violation of the current property.
    current: usize,
    /// Each constraint `All` that a value breaks, with the value and the group,
    /// and whether a JSON is still undecided.
    composites: HashMap<(*const ZendObject, *const Zval, Vec<u8>), bool>,
    objects: u32,
    seen: Seen,
    /// The visited objects in their order, if PHP has to initialize them.
    visited: Option<Vec<Zval>>,
    /// The objects that PHP has initialized and that remain to be visited.
    initialized: Option<&'a [Zval]>,
    /// The interfaces of objects that load without being lazy for the engine.
    proxies: [Option<&'a ClassEntry>; 2],
    /// What the context remembers, if PHP validates a part of the value.
    memory: Option<Memory<'a>>,
    marks: Option<Marks>,
    /// The functions that the object itself needs, without the nested ones.
    own: u64,
    /// The first reads of the properties of nested objects.
    reads: Vec<*const ZendObject>,
    /// The items of the lists that this proof has read.
    items: usize,
    /// The items of a list after which the proof stops if PHP has to bind a
    /// function anyway, and whether it has stopped.
    limit: usize,
    stopped: bool,
}

impl<'a, const PART: bool> Proof<'a, PART> {
    #[inline(always)]
    fn new(
        groups: Groups<'a>,
        metadata: &'a ZendHashTable,
        validators: &'a ZendHashTable,
        known: &'a mut Vec<constraints::Known>,
    ) -> Self {
        Self {
            groups,
            metadata,
            validators,
            classes: CLASS_LAYOUT.get(),
            properties: PROPERTY_LAYOUT.get(),
            known,
            recognized: 0,
            functions: 0,
            pending: false,
            open: false,
            translator: None,
            failures: Vec::new(),
            current: 0,
            composites: HashMap::new(),
            objects: OBJECTS,
            seen: Seen::new(),
            visited: None,
            initialized: None,
            proxies: [None; 2],
            memory: None,
            marks: None,
            own: 0,
            reads: Vec::new(),
            items: 0,
            limit: usize::MAX,
            stopped: false,
        }
    }
}

impl<const PART: bool> Proof<'_, PART> {
    fn object(&mut self, value: &Zval, path: Option<&Path>, depth: u32) -> Option<()> {
        let object = value.object()?;
        if PART && let Some(marks) = &mut self.marks {
            // SAFETY: A live object keeps its class, which owns its name.
            let metadata = unsafe { find(self.metadata, object.ce.as_ref()?.name)? };
            marks.set_node(value, object, metadata.dereference(), path);
        }
        self.objects = self.objects.checked_sub(1)?;
        if !self.seen.insert(object) {
            return Some(());
        }
        if PART
            && let Some(memory) = self.memory
            && let Some(names) = memory.objects.get_index(i64::from(object.handle))
        {
            return self.groups.are_in(names.array()?).then_some(());
        }
        if PART && let Some(marks) = &mut self.marks {
            marks.add_object(value);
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
        self.open = true;
        let [members, constraints, sequence, provider, traversal] =
            match self.classes.read_known(metadata) {
                Some(parts) => parts,
                None => class_metadata(metadata)?,
            };
        if !sequence.is_null()
            || provider.bool()?
            || !matches!(traversal.long()?, IMPLICIT | NONE)
            || !self.groups.select(constraints, |_, _| false)?
        {
            return None;
        }
        self.open = false;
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
            self.current = self.failures.len();
            entry.key.is_some()
                && entry
                    .value
                    .dereference()
                    .array()
                    .and_then(packed)
                    .is_some_and(|members| {
                        members
                            .iter()
                            .all(|member| self.property(object, member, path, depth).is_some())
                    })
        })
        .then_some(())
    }

    #[inline(always)]
    fn property(
        &mut self,
        object: &ZendObject,
        metadata: &Zval,
        parent: Option<&Path>,
        depth: u32,
    ) -> Option<()> {
        let Some(
            [
                name,
                constraints,
                cascading,
                traversal,
                groups,
                owner,
                reflections,
            ],
        ) = self
            .properties
            .read_known(metadata)
            .or_else(|| property_metadata(metadata))
        else {
            self.open = true;
            return None;
        };
        // SAFETY: A live object keeps its class, and a class its name.
        let class = unsafe { object.ce.as_ref()?.name };
        // SAFETY: The class owns its name.
        let reflection = unsafe { find_class(reflections.array()?, class)? }.dereference();
        let owner = owner.zend_str()?;
        // SAFETY: As above.
        let inherited = !std::ptr::eq(owner, class)
            && owner.as_bytes() != unsafe { class.as_ref()? }.as_bytes();
        if inherited && !was_read(reflection) {
            self.pending = true;
            if PART && depth != 0 {
                self.reads
                    .extend(reflection.object().map(std::ptr::from_ref));
            }
        }
        let path = Path {
            parent,
            step: Step::Property(name.zend_str()?),
        };
        let null = Zval::new();
        let value = property_value(object, name, &null)?;
        if PART && let Some(marks) = &mut self.marks {
            marks.set_node(value, object, metadata.dereference(), Some(&path));
            marks.set_property(object, name.zend_str()?)?;
        }
        let selected = self.groups;
        if !selected.select(constraints, |constraint, group| {
            self.constraint(constraint.dereference(), value, &path, group)
                .is_some()
        })? {
            return None;
        }
        if PART && depth == 0 {
            self.own = self.functions;
        }
        if cascading.long()? & CASCADE == 0 || value.is_null() {
            return Some(());
        }
        if !groups.is_null() || !matches!(traversal.long()?, IMPLICIT | NONE) {
            return None;
        }
        // The next metadata of this property can contain the same constraint.
        let current = self.current;
        let valid = if value.is_array() {
            self.objects_in(value.array()?, Some(&path), depth + 1)
        } else if depth < DEPTH {
            self.object(value, Some(&path), depth + 1)
        } else {
            None
        };
        self.current = current;
        valid
    }

    /// PHP ignores the other values of the array.
    fn objects_in(
        &mut self,
        values: &ZendHashTable,
        parent: Option<&Path>,
        depth: u32,
    ) -> Option<()> {
        if depth >= DEPTH {
            return None;
        }
        visit(values, |entry| {
            let value = entry.value.dereference();
            let path = Path {
                parent,
                step: entry.key.map_or(Step::Index(entry.index), Step::Key),
            };
            match value.get_type() {
                DataType::Array => value
                    .array()
                    .and_then(|values| self.objects_in(values, Some(&path), depth + 1)),
                DataType::Object(_) => self.object(value, Some(&path), depth + 1),
                _ => Some(()),
            }
            .is_some()
        })
        .then_some(())
    }

    fn constraint(
        &mut self,
        constraint: &Zval,
        value: &Zval,
        path: &Path,
        group: &[u8],
    ) -> Option<()> {
        if PART && let Some(marks) = &mut self.marks {
            let composite = constraints::is_composite(constraint);
            marks.add_constraint(constraint, composite.then_some(group), self.memory)?;
        }
        // PHP does not repeat a constraint that has failed in another group.
        let mut repeated = false;
        for failure in &self.failures[self.current..] {
            if failure.is_for(constraint, value) {
                if !failure.is_undecided() {
                    return Some(());
                }
                repeated = true;
            }
        }
        self.apply(constraint, value, path, group, false)?;
        if repeated && let Some(failure) = self.failures.last_mut() {
            failure.repeat();
        }
        Some(())
    }

    #[inline(never)]
    fn apply(
        &mut self,
        constraint: &Zval,
        value: &Zval,
        path: &Path,
        group: &[u8],
        nested: bool,
    ) -> Option<()> {
        let object = constraint.object()?;
        let Some(known) = constraints::Known::find(self.known, object) else {
            self.open = true;
            return None;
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
        match self.check(&known, object, value)? {
            Check::Valid => Some(()),
            Check::Failed(reason) => self.fail(constraint, object, value, path, reason),
            Check::Several(codes) => codes.into_iter().flatten().try_for_each(|code| {
                self.fail(constraint, object, value, path, Reason::Value(code))
            }),
            Check::Composite(parts) => {
                self.composite(constraint, value, path, group, parts, nested)
            }
        }
    }

    /// Apply `All`, or `Collection` with the flags of its fields.
    #[inline(never)]
    fn composite(
        &mut self,
        constraint: &Zval,
        value: &Zval,
        path: &Path,
        group: &[u8],
        parts: Parts,
        nested: bool,
    ) -> Option<()> {
        let object = constraint.object()?;
        let read = |proof: &mut Self| match parts {
            Parts::Fields(extra, missing) => {
                proof.fields(object, constraint, value, path, group, (extra, missing))
            }
            Parts::Items => proof.items(option(object, "constraints")?, value, path, group),
            Parts::Steps => proof.steps(option(object, "constraints")?, value, path, group),
        };
        // PHP checks it again in another group. It repeats one inside another
        // constraint, even for an array that several rows share.
        if nested {
            return read(self);
        }
        let key = (
            std::ptr::from_ref(object),
            std::ptr::from_ref(value),
            group.to_vec(),
        );
        if let Some(undecided) = self.composites.get(&key) {
            return (!undecided).then_some(());
        }
        let count = self.failures.len();
        read(self)?;
        if self.failures.len() != count {
            let undecided = self.failures[count..].iter().any(Failure::is_undecided);
            self.composites.insert(key, undecided);
        }
        Some(())
    }

    /// Apply the constraints of `All` to each item that is not an object. The
    /// older function leaves them to PHP.
    fn items(&mut self, constraints: &Zval, value: &Zval, path: &Path, group: &[u8]) -> Option<()> {
        self.translator?;
        let values = value.array()?;
        // A late refusal would waste the checks of a long list.
        if !visit(values, |entry| is_plain(entry.value.dereference())) {
            return None;
        }
        let selected = select(packed(constraints.array()?)?, group)?;
        self.items += values.len();
        let mut remaining = self.limit;
        visit(values, |entry| {
            if remaining == 0 && self.functions & !STARTED.get() != 0 {
                self.stopped = true;
                return false;
            }
            remaining = remaining.saturating_sub(1);
            let path = path.at(&entry);
            self.nested(&selected, entry.value.dereference(), &path, group)
                .is_some()
        })
        .then_some(())
    }

    /// Apply the constraints of `Sequentially` until one fails.
    fn steps(&mut self, constraints: &Zval, value: &Zval, path: &Path, group: &[u8]) -> Option<()> {
        self.translator?;
        if !is_plain(value) {
            return None;
        }
        let constraints = packed(constraints.array()?)?;
        for (index, constraint) in constraints.iter().enumerate() {
            let count = self.failures.len();
            let selected = select(std::slice::from_ref(constraint), group)?;
            self.nested(&selected, value, path, group)?;
            let Some(failures) = self.failures.get(count..).filter(|new| !new.is_empty()) else {
                continue;
            };
            // Only PHP knows yet whether the next constraint counts.
            return (index + 1 == constraints.len() || !failures.iter().all(Failure::is_undecided))
                .then_some(());
        }
        Some(())
    }

    /// Apply the constraints of each field of a `Collection`.
    fn fields(
        &mut self,
        object: &ZendObject,
        constraint: &Zval,
        value: &Zval,
        path: &Path,
        group: &[u8],
        (extra, missing): (bool, bool),
    ) -> Option<()> {
        self.translator?;
        let values = value.array()?;
        let fields = option(object, "fields")?.array()?;
        let field = |key: Option<&ZendStr>, index: u64| {
            key.map_or(Field::Index(index.cast_signed()), |key| Field::Text(key))
        };
        if !visit(fields, |entry| {
            let path = path.at(&entry);
            let expected = entry.value.dereference();
            let mut check = || {
                let required = constraints::is_required(expected)?;
                let Some(item) = same_key(values, &entry) else {
                    if required && !missing {
                        let reason = Reason::Missing(field(entry.key, entry.index));
                        self.fail(constraint, object, &Zval::null(), &path, reason)?;
                    }
                    return Some(());
                };
                let constraints = packed(option(expected.object()?, "constraints")?.array()?)?;
                if constraints.is_empty() {
                    return Some(());
                }
                let item = item.dereference();
                if !is_plain(item) {
                    return None;
                }
                self.nested(&select(constraints, group)?, item, &path, group)
            };
            check().is_some()
        }) {
            return None;
        }
        extra.then_some(()).or_else(|| {
            visit(values, |entry| {
                same_key(fields, &entry).is_some() || {
                    let path = path.at(&entry);
                    let reason = Reason::Extra(field(entry.key, entry.index));
                    self.fail(constraint, object, entry.value.dereference(), &path, reason)
                        .is_some()
                }
            })
            .then_some(())
        })
    }

    fn nested(
        &mut self,
        constraints: &[&Zval],
        item: &Zval,
        path: &Path,
        group: &[u8],
    ) -> Option<()> {
        constraints
            .iter()
            .try_for_each(|constraint| self.apply(constraint, item, path, group, true))
    }

    fn fail(
        &mut self,
        constraint: &Zval,
        object: &ZendObject,
        value: &Zval,
        path: &Path,
        reason: Reason,
    ) -> Option<()> {
        // PHP describes a resource itself.
        if value.is_resource()
            || (self.failures.is_empty() && !is_known_translator(self.translator?))
        {
            return None;
        }
        self.functions |= reason.functions(value, object)?;
        self.failures
            .push(Failure::new(constraint, value, path, reason));
        Some(())
    }
}

/// Whether PHP validates this item without its class and without any code.
fn is_plain(item: &Zval) -> bool {
    item.is_null() || item.is_scalar() || item.is_array()
}

/// The value of an array with the same key as this entry of another one.
fn same_key<'a>(values: &'a ZendHashTable, entry: &Entry) -> Option<&'a Zval> {
    match entry.key {
        // SAFETY: The other array owns this key.
        Some(key) => unsafe { find(values, std::ptr::from_ref(key).cast_mut()) },
        None => values.get_index(entry.index.cast_signed()),
    }
}

/// The constraints that PHP applies in this group. `Valid` has no group here.
fn select<'a>(constraints: &'a [Zval], group: &[u8]) -> Option<Vec<&'a Zval>> {
    let mut selected: Vec<&Zval> = Vec::with_capacity(constraints.len());
    for constraint in constraints {
        let constraint = constraint.dereference();
        if has_class(constraint, VALID) {
            continue;
        }
        let object = constraint.object()?;
        // PHP warns about the group "*", and ignores a repeated constraint.
        for name in packed(option(object, "groups")?.array()?)? {
            match name.dereference().zend_str()?.as_bytes() {
                b"*" => return None,
                name if name == group
                    && !selected.iter().any(|other| {
                        other
                            .object()
                            .is_some_and(|other| std::ptr::eq(other, object))
                    }) =>
                {
                    selected.push(constraint);
                }
                _ => (),
            }
        }
    }
    Some(selected)
}

/// The first read through reflection initializes a lazy object, unlike the next
/// ones. PHP makes it, and creates the reflection of an inherited property
/// before it reads this property.
fn was_read(reflection: &Zval) -> bool {
    let Some(object) = reflection.object() else {
        return false;
    };
    let released = READ.with_borrow_mut(|read| {
        if read.contains_key(&std::ptr::from_ref(object)) {
            return None;
        }
        let full = read.len() == READS;
        let released = if full {
            std::mem::take(read)
        } else {
            HashMap::new()
        };
        read.insert(object, copy(reflection));
        Some(released)
    });
    // The other reflections are released after the borrow of this table.
    released.is_none()
}

/// PHP has not made these reads after all.
fn forget_reads(reads: &[*const ZendObject]) {
    for read in reads {
        let released = READ.with_borrow_mut(|all| all.remove(read));
        drop(released);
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
        if let [name] = names
            && name.dereference().str() == Some("Default")
        {
            return Some(Self::Default);
        }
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

    /// Whether PHP has validated an object in all these groups.
    fn are_in(self, names: &ZendHashTable) -> bool {
        match self {
            Self::Default => names.get("Default").is_some(),
            Self::Named(groups) => groups
                .iter()
                .all(|group| lookup_string(names, group.dereference()).is_some()),
        }
    }

    /// Whether all the constraints of these groups pass the test.
    fn select(
        self,
        constraints: &Zval,
        mut test: impl FnMut(&Zval, &[u8]) -> bool,
    ) -> Option<bool> {
        let constraints = constraints.array()?;
        if constraints.is_empty() {
            return Some(true);
        }
        let mut all = |constraints: Option<&Zval>, group: &[u8]| match constraints {
            Some(constraints) => Some(
                packed(constraints.dereference().array()?)?
                    .iter()
                    .all(|constraint| test(constraint, group)),
            ),
            None => Some(true),
        };
        match self {
            Self::Default => all(constraints.get("Default"), b"Default"),
            Self::Named(names) => {
                for name in names {
                    let name = name.dereference();
                    if !all(
                        lookup_string(constraints, name),
                        name.zend_str()?.as_bytes(),
                    )? {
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

#[inline(always)]
fn has_class(value: &Zval, name: &[u8]) -> bool {
    value.object().is_some_and(|object| {
        // SAFETY: A live object keeps its class, and a class its name.
        unsafe { object.ce.as_ref().and_then(|class| class.name.as_ref()) }
            .is_some_and(|class| class.as_bytes() == name)
    })
}

/// Whether a call to this translator cannot change the validated objects.
fn is_known_translator(translator: &Zval) -> bool {
    // SAFETY: The translator is a live object.
    !unsafe { symfony_zend_is_lazy(translator) }
        && (has_class(translator, IDENTITY)
            || is_default_translator(translator) == Some(true)
            || is_standard_translator(translator) == Some(true))
}

/// Whether ValidatorBuilder has created this translator.
fn is_default_translator(translator: &Zval) -> Option<bool> {
    // SAFETY: A live object keeps its class, and a class its name. A class has
    // the name of its file if PHP code defines it, as both of these do.
    unsafe {
        let class = translator.object()?.ce.as_ref()?;
        if !class.name.as_ref()?.as_bytes().starts_with(ANONYMOUS) {
            return Some(false);
        }
        let builder = loaded_class(BUILDER)?;
        let file = |class: &ClassEntry| class.info.user.filename.as_ref();
        Some(file(class)?.as_bytes() == file(builder)?.as_bytes())
    }
}

/// Whether a translator only uses standard objects and what it has loaded.
fn is_standard_translator(translator: &Zval) -> Option<bool> {
    let read = |class| {
        TRANSLATOR_LAYOUT.with(|cache| {
            Layout::read(
                cache,
                translator,
                class,
                ["formatter", "catalogues", "locale", "globalParameters"],
            )
        })
    };
    let [formatter, catalogues, locale, parameters] = read(SERVICE).or_else(|| read(TRANSLATOR))?;
    let [selector, intl] = FORMATTER_LAYOUT
        .with(|cache| Layout::read(cache, formatter, FORMATTER, ["translator", "intlFormatter"]))?;
    Some(
        has_class(selector, IDENTITY)
            && has_class(intl, INTL)
            && lookup_string(catalogues.array()?, locale).is_some()
            && visit(parameters.array()?, |entry| {
                !entry.value.dereference().is_object()
            }),
    )
}

/// The translator of the contexts and its domain.
fn context_translator(contexts: &Zval) -> Option<[&Zval; 2]> {
    CONTEXTS_LAYOUT
        .with(|cache| {
            Layout::read(
                cache,
                contexts,
                CONTEXTS,
                ["translator", "translationDomain"],
            )
        })
        .filter(|[translator, _]| translator.is_object())
}

/// Forget the last PCRE error, as an address without error does. False if the
/// limits of PCRE are too low for the result of Rust to be certain.
fn forget_pattern_error() -> bool {
    // SAFETY: This only reads the limits of PCRE and clears its last error.
    unsafe { symfony_zend_pcre_success() }
}

/// Whether `forget_pattern_error()` will succeed, without any effect.
fn can_forget_pattern_error() -> bool {
    let limit = |name: &CStr| {
        // SAFETY: PHP only reads the name of the option.
        unsafe { zend_ini_long(name.as_ptr(), name.count_bytes(), 0) }
    };
    // SAFETY: This only reads the locale.
    let ascii = unsafe { symfony_zend_ascii_pcre() };
    ascii
        && limit(c"pcre.backtrack_limit") >= 1_000_000
        && limit(c"pcre.recursion_limit") >= 100_000
}

/// Leave the last encoding that mbstring remembers as PHP would, because the
/// notice about an encoding such as BASE64 depends on it.
fn leave_encoding(functions: u64) {
    if functions & FOR_BYTES != 0
        && ENCODINGS.take()
        && let Some(check) = Function::try_from_function("mb_check_encoding")
    {
        // This is the function of PHP, and it accepts this text.
        let _ = check.try_call(vec![&"", &"UTF-8"]);
    }
}

/// Why Rust leaves a value to PHP.
#[derive(Default)]
struct Cause {
    /// Rust will also refuse the next values.
    certain: bool,
    /// PHP has to bind a function, or to read a property first.
    first: bool,
    /// The proof has found such a property, even if it has failed later.
    pending: bool,
}

enum Outcome {
    Valid,
    /// The objects that PHP has to initialize before a second proof.
    Initialize(Vec<Zval>),
    /// The violations, the translator and its domain.
    Violations(Zval),
}

fn prove(
    validator: &Zval,
    value: &Zval,
    initialized: &Zval,
    groups: &Zval,
    describe: bool,
    cause: &mut Cause,
) -> Option<Outcome> {
    let value = value.dereference();
    let groups = Groups::read(groups.dereference())?;
    let [contexts, metadata, validators, initializers] = validator_parts(validator)?;
    let [translator, domain] = context_translator(contexts)?;
    let initialized = match initialized.array() {
        Some(objects) => Some(packed(objects)?),
        None => None,
    };
    let initialize = has_initializers(initializers)? && initialized.is_none();
    // The release of a copied object can run a destructor that validates, so do
    // not keep this cache borrowed.
    let mut known = CONSTRAINTS.take();
    let proved = (|known: &mut Vec<constraints::Known>| {
        let mut proof = Proof::<false>::new(
            groups,
            loaded_metadata(metadata)?,
            created_validators(validators)?,
            known,
        );
        // The objects of an invalid value are initialized too.
        proof.translator = (describe || initialize).then_some(translator);
        proof.initialized = initialized;
        if initialize {
            proof.visited = Some(Vec::new());
            proof.proxies = PROXIES.map(loaded_class);
        }
        let proved = match value.array() {
            Some(values) => proof.objects_in(values, None, 0),
            None => proof.object(value, None, 0),
        };
        cause.certain = proof.open;
        cause.pending = proof.pending;
        proved?;
        if proof.initialized.is_some_and(|rest| !rest.is_empty()) {
            return None;
        }
        Some((proof.functions, proof.visited, proof.failures))
    })(&mut known);
    CONSTRAINTS.set(known);
    let (functions, visited, failures) = proved?;
    can_replace(functions, &mut cause.first)?;
    if cause.pending {
        cause.first = true;
        return None;
    }
    if initialize {
        return visited.map(Outcome::Initialize);
    }
    // The function changes the last error, so nothing can refuse the value later.
    describe_all(functions, failures, translator, domain)
}

/// None if PHP has to call one of these functions.
fn can_replace(functions: u64, first: &mut bool) -> Option<()> {
    if functions & !standard_functions() != 0 {
        return None;
    }
    // PHP makes the first call to each function, so it binds this function. A
    // replacement declared later then has the same effect as before.
    let started = STARTED.get();
    if functions & !started != 0 {
        STARTED.set(started | functions);
        *first = true;
        return None;
    }
    Some(())
}

/// Describe what PHP would add, once nothing can refuse the value.
fn describe_all(
    functions: u64,
    failures: Vec<Failure>,
    translator: &Zval,
    domain: &Zval,
) -> Option<Outcome> {
    let failures = if functions & (FOR_JSON | FOR_DATETIME) != 0 {
        Failure::decide(failures)?
    } else {
        failures
    };
    let outcome = if failures.is_empty() {
        Outcome::Valid
    } else {
        let mut table = ZendHashTable::with_capacity(u32::try_from(failures.len()).ok()?);
        for failure in &failures {
            table.push(failure.describe()?).ok()?;
        }
        let mut violations = Zval::new();
        violations.set_hashtable(table);
        Outcome::Violations(list([violations, copy(translator), copy(domain)])?)
    };
    leave_encoding(functions);
    Some(outcome)
}

/// Validate a value that is not an object with explicit constraints.
fn prove_constraints(
    validator: &Zval,
    value: &Zval,
    constraints: &Zval,
    groups: &Zval,
    cause: &mut Cause,
) -> Option<Outcome> {
    let groups = Groups::read(groups)?;
    let [contexts, metadata, validators, initializers] = validator_parts(validator)?;
    let [translator, domain] = context_translator(contexts)?;
    let mut known = CONSTRAINTS.take();
    let proved = (|known: &mut Vec<constraints::Known>| {
        let list = match constraints.array() {
            Some(list) => packed(list)?,
            None => std::slice::from_ref(constraints),
        };
        // `Valid` is no constraint to apply, but asks for the objects of the value.
        let valid = |constraint: &Zval| has_class(constraint.dereference(), VALID);
        let cascades = list.iter().any(valid);
        // Do not read the value before an unknown constraint.
        if !list.iter().all(|constraint| {
            if valid(constraint) {
                constraints::cascades_always(constraint)
            } else {
                constraints::is_known(known, constraint.dereference())
            }
        }) {
            return None;
        }
        let validators = created_validators(validators)?;
        // Without any object to validate, this proof needs no metadata.
        let objects = if cascades { value.array() } else { None };
        let metadata = match objects {
            Some(_) if has_initializers(initializers)? => return None,
            Some(_) => loaded_metadata(metadata)?,
            None if cascades && !value.is_null() => return None,
            None => validators,
        };
        let mut proof = Proof::<false>::new(groups, metadata, validators, known);
        proof.translator = Some(translator);
        let path = Path {
            parent: None,
            step: Step::Start(b""),
        };
        proof.limit = FEW;
        // Without an object, PHP repeats a constraint in each of its groups.
        let apply = |proof: &mut Proof<false>, group: &[u8]| {
            let selected = select(list, group)?;
            proof.nested(&selected, value, &path, group)
        };
        let mut proved = match groups {
            Groups::Default => apply(&mut proof, b"Default"),
            Groups::Named(names) => names.iter().try_for_each(|name| {
                let name = name.dereference().zend_str()?;
                apply(&mut proof, name.as_bytes())
            }),
        };
        if let Some(objects) = objects {
            proved = proved.and_then(|()| proof.objects_in(objects, None, 0));
            cause.pending = proof.pending;
        }
        // Do not read a long list again and again.
        cause.certain = proof.items > FEW || proof.open;
        if proof.stopped {
            can_replace(proof.functions, &mut cause.first)?;
        }
        proved?;
        Some((proof.functions, proof.failures))
    })(&mut known);
    CONSTRAINTS.set(known);
    let (functions, failures) = proved?;
    can_replace(functions, &mut cause.first)?;
    if cause.pending {
        cause.first = true;
        return None;
    }
    describe_all(functions, failures, translator, domain)
}

/// Return whether the value is certainly valid, or the list of the objects that
/// PHP has to initialize before a second call.
#[php_function]
pub fn symfony_rust_validates(
    validator: &Zval,
    value: &Zval,
    initialized: &Zval,
    groups: Option<&Zval>,
) -> Zval {
    answer(
        validator,
        value,
        initialized,
        groups,
        false,
        &mut Cause::default(),
    )
}

/// The same, but an invalid value gives the list of its violations, with the
/// translator and its domain.
#[php_function]
pub fn symfony_rust_violations(
    validator: &Zval,
    value: &Zval,
    initialized: &Zval,
    groups: Option<&Zval>,
) -> Zval {
    answer(
        validator,
        value,
        initialized,
        groups,
        true,
        &mut Cause::default(),
    )
}

/// The value, or the first one of an array.
fn first_object(value: &Zval) -> Option<&ZendObject> {
    let Some(values) = value.array() else {
        return value.object();
    };
    let mut first = None;
    visit(values, |entry| {
        first = entry.value.dereference().object();
        false
    });
    first
}

/// The same, but null if Rust can validate some properties while PHP validates
/// the others. An empty list of initialized objects tells that
/// `symfony_rust_validates()` has already refused the value.
#[php_function]
pub fn symfony_rust_validate_value(
    validator: &Zval,
    value: &Zval,
    initialized: &Zval,
    groups: Option<&Zval>,
) -> Zval {
    codes::load();
    let mut cause = Cause::default();
    let mut result = Zval::new();
    result.set_bool(false);
    if initialized
        .array()
        .is_none_or(|objects| !objects.is_empty())
    {
        result = answer(validator, value, initialized, groups, true, &mut cause);
    }
    // PHP makes the first calls and reads, even of nested objects.
    if result.is_false() && !cause.first && !cause.pending {
        let null = Zval::new();
        let groups = groups.unwrap_or(&null).dereference();
        if nodes::has_properties(validator, value.dereference(), groups) {
            result.set_null();
        }
    }
    result
}

/// The same for a value with explicit constraints. An object is left to PHP.
#[php_function]
pub fn symfony_rust_validate_constraints(
    validator: &Zval,
    value: &Zval,
    constraints: &Zval,
    groups: Option<&Zval>,
) -> Zval {
    codes::load();
    let mut result = Zval::new();
    result.set_bool(false);
    let (value, constraints) = (value.dereference(), constraints.dereference());
    let first_constraint = match constraints.array() {
        Some(list) => packed(list).and_then(<[Zval]>::first),
        None => Some(constraints),
    };
    let Some(constraint) = first_constraint.and_then(|first| first.dereference().object()) else {
        return result;
    };
    // An application often creates a constraint for each value. A late refusal
    // of a long list costs more, so count these ones by the class.
    let long = value.array().is_some_and(|values| values.len() > FEW);
    let key: *const c_void = if long {
        constraint.ce.cast_const().cast()
    } else {
        std::ptr::from_ref(constraint).cast()
    };
    let mut cause = Cause::default();
    let outcome = if !is_plain(value) || Refusal::is_skipped(&WAITING, key) {
        None
    } else {
        let null = Zval::new();
        let groups = groups.unwrap_or(&null).dereference();
        let outcome = prove_constraints(validator, value, constraints, groups, &mut cause);
        match outcome {
            None if !cause.first => Refusal::add(&WAITING, key, cause.certain),
            Some(_) => Refusal::forget(&WAITING, key),
            None => (),
        }
        outcome
    };
    match outcome {
        Some(Outcome::Valid) => result.set_bool(true),
        Some(Outcome::Violations(violations)) => return violations,
        _ => {
            ENCODINGS.set(true);
            // PHP can still ask for the properties of the objects.
            let list = match constraints.array() {
                Some(list) => packed(list).unwrap_or_default(),
                None => std::slice::from_ref(constraints),
            };
            let null = Zval::new();
            if value.is_array()
                && !cause.first
                && !cause.pending
                && list
                    .iter()
                    .any(|constraint| has_class(constraint.dereference(), VALID))
                && nodes::has_properties(validator, value, groups.unwrap_or(&null).dereference())
            {
                result.set_null();
            }
        }
    }
    result
}

/// Whether the validator has initializers.
fn initializers_of(validator: &Zval) -> bool {
    validator_parts(validator)
        .and_then(|[.., initializers]| initializers.array())
        .is_some_and(|initializers| !initializers.is_empty())
}

fn validator_parts(validator: &Zval) -> Option<[&Zval; 4]> {
    VALIDATOR_LAYOUT.with(|cache| {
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
    })
}

fn answer(
    validator: &Zval,
    value: &Zval,
    initialized: &Zval,
    groups: Option<&Zval>,
    describe: bool,
    cause: &mut Cause,
) -> Zval {
    let mut result = Zval::new();
    let first_call = !initialized.is_array();
    // The first call of an application with initializers prepares the other one.
    let counted = describe || (first_call && initializers_of(validator));
    let class = if counted {
        Refusal::class(value.dereference())
    } else {
        std::ptr::null()
    };
    if counted && first_call && Refusal::is_skipped(&REFUSED, class) {
        ENCODINGS.set(true);
        result.set_bool(false);
        return result;
    }
    let outcome = prove(
        validator,
        value,
        initialized,
        groups.unwrap_or(&Zval::new()),
        describe,
        cause,
    );
    if counted {
        match &outcome {
            // PHP loads what is missing, so the next proof can succeed.
            None if !cause.first => Refusal::add(&REFUSED, class, cause.certain),
            Some(Outcome::Valid | Outcome::Violations(_)) => Refusal::forget(&REFUSED, class),
            _ => (),
        }
    }
    match outcome {
        None => {
            ENCODINGS.set(true);
            result.set_bool(false);
        }
        Some(Outcome::Valid) => result.set_bool(true),
        Some(Outcome::Violations(violations)) => return violations,
        Some(Outcome::Initialize(objects)) => {
            let mut table = ZendHashTable::new();
            // The release of the first references can start the garbage
            // collector, which is safe because no cache is borrowed here.
            for object in &objects {
                if table.push(copy(object)).is_err() {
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
    nodes::register(module)
        .function(wrap_function!(symfony_rust_validates))
        .function(wrap_function!(symfony_rust_violations))
        .function(wrap_function!(symfony_rust_validate_value))
        .function(wrap_function!(symfony_rust_validate_constraints))
}
