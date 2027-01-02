//! The two loops of `AbstractObjectNormalizer::normalize()` for the normalizers
//! that extend it. Rust reads the attributes, then gives their values to the
//! serializer. It calls the same methods in the same order as PHP, without the
//! PHP code between them.
use super::inherited::{FIELDS, Inherited, direct, inherited, parent_key, plain, remembered};
use super::names::converted;
use super::{
    DISCRIMINATOR, KINDS, Nested, SERIALIZER, SERIALIZER_LAYOUT, add, array_of, class_name, empty,
    find, find_bytes, is, kind,
};
use crate::frameless::{Function, arguments};
use crate::registry::{copy, insert, pending_exception};
use crate::values::{Layout, declared_field, visit};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult, throw_object};
use ext_php_rs::ffi::{
    IS_ARRAY, IS_NULL, IS_OBJECT, IS_UNDEF, zend_array_dup, zend_call_known_function,
    zend_class_entry, zend_execute_data, zend_function, zend_hash_index_find, zend_hash_str_find,
};
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals, ce};
use std::cell::Cell;
use std::mem::ManuallyDrop;

const LOGIC: &str = r"Symfony\Component\Serializer\Exception\LogicException";
const DISCRIMINATORS: &[u8] =
    b"Symfony\\Component\\Serializer\\Mapping\\ClassDiscriminatorFromClassMetadata";
const INTERFACE: &str = r"Symfony\Component\Serializer\Normalizer\NormalizerInterface";
const UNINITIALIZED: &[u8] =
    b"Symfony\\Component\\PropertyAccess\\Exception\\UninitializedPropertyException";

thread_local! {
    static RESOLVER: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
}

pub(super) fn reset() {
    RESOLVER.set(Layout::EMPTY);
}

/// The method that an object has, even a protected one.
fn method(object: &Zval, name: &[u8]) -> PhpResult<*mut zend_function> {
    let find = || {
        // SAFETY: A live object keeps its class, which owns its methods.
        unsafe {
            let class = object.object()?.ce.as_ref()?;
            zend_hash_str_find(&class.function_table, name.as_ptr().cast(), name.len())
                .as_ref()
                .map(|entry| entry.value.ptr.cast::<zend_function>())
        }
    };
    find().ok_or_else(|| PhpException::from("Missing serializer method."))
}

/// The last method found, since the objects of a loop rarely change.
#[derive(Clone, Copy)]
struct Memory(*const zend_class_entry, *mut zend_function);

impl Memory {
    const EMPTY: Self = Self(std::ptr::null(), std::ptr::null_mut());

    fn method(&mut self, object: &Zval, name: &[u8]) -> PhpResult<*mut zend_function> {
        let class = object
            .object()
            .map_or(std::ptr::null(), |object| object.ce.cast_const());
        if class.is_null() || !std::ptr::eq(self.0, class) {
            *self = Self(class, method(object, name)?);
        }
        Ok(self.1)
    }
}

/// Call a method. The caller keeps the object and the arguments alive.
fn call<const N: usize>(
    method: *mut zend_function,
    object: &Zval,
    arguments: [&Zval; N],
) -> PhpResult<Zval> {
    let mut result = Zval::null();
    // SAFETY: Zend copies the arguments into the frame of the method, so these
    // ones do not need their own references. The method belongs to the class
    // of the object, and the result starts as an empty value.
    unsafe {
        let mut arguments =
            arguments.map(|argument| ManuallyDrop::new(std::ptr::read(argument.dereference())));
        if let Some(object) = object.object() {
            zend_call_known_function(
                method,
                std::ptr::from_ref(object).cast_mut(),
                object.ce,
                &raw mut result,
                N as u32,
                arguments.as_mut_ptr().cast(),
                std::ptr::null_mut(),
            );
        }
    }
    pending_exception()?;
    if result.is_reference() {
        result = copy(&result);
    }
    Ok(result)
}

/// Give a value to the callback of its attribute, as the normalizer does.
pub(super) fn callback(normalizer: &Zval, arguments: [&Zval; 5]) -> PhpResult<Zval> {
    call(
        method(normalizer, b"applycallbacks")?,
        normalizer,
        arguments,
    )
}

/// Whether an attribute without a value caused the exception.
fn uninitialized() -> bool {
    ExecutorGlobals::get().exception().is_some_and(|error| {
        // SAFETY: A live object keeps its class, and a class its parents.
        std::iter::successors(unsafe { error.ce.as_ref() }, |class| class.parent()).any(|class| {
            class
                .name()
                .is_some_and(|name| name.as_bytes() == UNINITIALIZED)
        })
    })
}

fn undefined(value: &Zval) -> bool {
    // SAFETY: Every slot has its type.
    u32::from(unsafe { value.u1.v.type_ }) == IS_UNDEF
}

#[cold]
fn unset(index: usize) -> PhpException {
    let class = match FIELDS[index] {
        "classDiscriminatorResolver" => "AbstractObjectNormalizer",
        _ => "AbstractNormalizer",
    };
    let name = FIELDS[index];
    PhpException::new(
        format!(
            r"Typed property Symfony\Component\Serializer\Normalizer\{class}::${name} must not be accessed before initialization"
        ),
        0,
        ce::error(),
    )
}

/// The value of an option, in the context or in the default one.
fn option<'a>(context: &'a Zval, defaults: &'a Zval, name: &[u8]) -> Option<&'a Zval> {
    [context, defaults]
        .into_iter()
        .filter_map(|options| find_bytes(options.array()?, name))
        .find(|value| !value.is_null())
}

fn enabled(context: &Zval, defaults: &Zval, name: &[u8], otherwise: bool) -> bool {
    option(context, defaults, name).map_or(otherwise, Zval::coerce_to_bool)
}

/// Whether PHP could use a name as an integer key.
fn numeric(name: &[u8]) -> bool {
    matches!(name, [b'-' | b'0'..=b'9', ..])
}

/// The key that an array has for a name.
fn key(name: Zval) -> Zval {
    let index = name
        .zend_str()
        .filter(|name| numeric(name.as_bytes()))
        .map(ArrayKey::from);
    match index {
        Some(ArrayKey::Long(index)) => {
            let mut key = Zval::new();
            key.set_long(index);
            key
        }
        _ => name,
    }
}

/// The name that a parameter of type string receives for an integer key.
fn text(key: &Zval) -> Option<Zval> {
    let index = key.long()?;
    let mut name = Zval::new();
    name.set_zend_string(ZendStr::new(itoa::Buffer::new().format(index), false));
    Some(name)
}

/// Add a value to the result, under a name that PHP can convert to an integer.
fn put(result: &mut Zval, name: &Zval, value: Zval) -> PhpResult {
    match name.zend_str() {
        Some(key) if !numeric(key.as_bytes()) => add(result, Some(key), 0, value),
        _ => insert(result, name, value),
    }
}

fn bytes(name: &Zval) -> &[u8] {
    name.zend_str().map_or(&[], |name| name.as_bytes())
}

/// Whether some names are the same. Most names differ by their length, their
/// first byte or their last one.
fn repeated<'a>(names: impl Iterator<Item = &'a [u8]> + Clone) -> bool {
    let mut seen = 0_u128;
    names.clone().enumerate().any(|(index, name)| {
        let mark = match name {
            [first, .., last] => name.len() + usize::from(*first) * 5 + usize::from(*last) * 11,
            _ => name.len(),
        };
        let mark = 1 << (mark % 128);
        let known = seen & mark != 0;
        seen |= mark;
        known && names.clone().take(index).any(|other| other == name)
    })
}

/// The cache keys of the values of one object, which have the same start.
struct Keys {
    text: Vec<u8>,
    start: usize,
}

impl Keys {
    fn new(parent: &[u8]) -> Self {
        let mut text = Vec::with_capacity(parent.len() + 32);
        text.extend(parent);
        text.push(b'-');
        Self {
            start: text.len(),
            text,
        }
    }

    fn of(&mut self, name: &[u8]) -> &[u8] {
        self.text.truncate(self.start);
        self.text.extend(name);
        &self.text
    }
}

/// The contexts of the values of one object. They differ by their cache key,
/// so they share one array as long as nobody else keeps it.
struct Contexts {
    /// None if PHP must create them, even for a value that does not need one.
    keys: Option<Option<Keys>>,
    /// Whether an option selects the attributes of the values.
    nested: bool,
    current: Zval,
    /// Whether Rust created the current one, from the context of the object.
    shared: bool,
    // The methods that ask whether a value is supported, and that name it.
    supports: Memory,
    names: Memory,
}

impl Contexts {
    fn new(inherited: &Inherited, context: &Zval) -> Self {
        let options = context.array().filter(|_| inherited.children);
        Self {
            keys: options
                .and_then(parent_key)
                .map(|parent| parent.map(Keys::new)),
            nested: options.is_none_or(|options| find_bytes(options, b"attributes").is_some()),
            current: Zval::null(),
            shared: false,
            supports: Memory::EMPTY,
            names: Memory::EMPTY,
        }
    }

    /// Whether Rust creates the contexts, with these default options.
    fn known(&self, defaults: &Zval) -> bool {
        self.keys.is_some()
            && !self.nested
            && defaults.array().is_some_and(|defaults| {
                find_bytes(defaults, b"attributes").is_none_or(Zval::is_null)
            })
    }

    fn prepare(&mut self, context: &Zval, attribute: &Zval) {
        let Some(Some(keys)) = &mut self.keys else {
            self.current = copy(context);
            return;
        };
        let mut index = itoa::Buffer::new();
        let key = keys.of(match attribute.long() {
            Some(name) => index.format(name).as_bytes(),
            None => bytes(attribute),
        });
        let mut value = Zval::new();
        value.set_zend_string(ZendStr::new(key, false));
        // Nobody else can observe an array with one owner.
        let owned = self.shared
            && self
                .current
                .array()
                .is_some_and(|array| array.gc.refcount == 1);
        self.shared = true;
        if !owned && let Some(options) = context.array() {
            // SAFETY: The copy has one owner.
            let table =
                unsafe { ZBox::from_raw(zend_array_dup(std::ptr::from_ref(options).cast_mut())) };
            self.current.set_hashtable(table);
        }
        // SAFETY: The array has one owner. It has this key, like its source,
        // where the slot is not a reference.
        unsafe {
            if let Some(slot) = self
                .current
                .array()
                .and_then(|array| zend_hash_str_find(array, c"cache_key".as_ptr(), 9).as_mut())
            {
                *slot = value;
            }
        }
    }
}

struct Object<'a> {
    normalizer: &'a Zval,
    inherited: Inherited,
    data: &'a Zval,
    class: &'a Zval,
    format: &'a Zval,
    context: &'a Zval,
    type_property: Zval,
}

impl<'a> Object<'a> {
    /// A property, which can change each time that PHP code runs.
    fn slot(&self, index: usize) -> &'a Zval {
        self.normalizer.object().map_or(self.normalizer, |object| {
            self.inherited.field(object, index)
        })
    }

    fn defaults(&self) -> &'a Zval {
        self.slot(0)
    }

    /// A property that PHP cannot read once it is unset.
    fn field(&self, index: usize) -> PhpResult<&'a Zval> {
        let value = self.slot(index);
        if undefined(value) {
            return Err(unset(index));
        }
        Ok(value)
    }

    /// The first loop: read the attributes.
    fn read(&self, attributes: &ZendHashTable) -> PhpResult<Vec<(Zval, Zval)>> {
        let mut names = Vec::with_capacity(attributes.len());
        visit(attributes, |entry| {
            names.push(entry.value.dereference());
            true
        });
        let repeated = repeated(names.iter().map(|name| bytes(name)));
        let read = method(self.normalizer, b"getattributevalue")?;
        let mut values: Vec<(Zval, Zval)> = Vec::with_capacity(names.len());
        for name in names {
            let name = copy(name);
            let value = if self.type_property.zend_str().is_some_and(|property| {
                name.zend_str()
                    .is_some_and(|name| name.as_bytes() == property.as_bytes())
            }) {
                let resolver = copy(self.field(4)?);
                if resolver.is_null() {
                    Ok(resolver)
                } else {
                    call(
                        method(&resolver, b"gettypeformappedobject")?,
                        &resolver,
                        [self.data],
                    )
                }
            } else {
                call(
                    read,
                    self.normalizer,
                    [self.data, &name, self.format, self.context],
                )
            };
            let value = match value {
                Ok(value) => value,
                Err(error) => {
                    if uninitialized()
                        && enabled(
                            self.context,
                            self.defaults(),
                            b"skip_uninitialized_values",
                            true,
                        )
                    {
                        drop(ExecutorGlobals::take_exception());
                        continue;
                    }
                    return Err(error);
                }
            };
            // The attributes had no callbacks before the first one was read.
            let callbacks = self
                .defaults()
                .array()
                .and_then(|defaults| find_bytes(defaults, b"callbacks"))
                .is_some_and(Zval::coerce_to_bool);
            let value = if callbacks {
                call(
                    method(self.normalizer, b"applycallbacks")?,
                    self.normalizer,
                    [&value, self.data, &name, self.format, self.context],
                )?
            } else {
                value
            };
            // Only the array converts the names that are integers.
            let name = key(name);
            let same = |(other, _): &&mut (Zval, Zval)| match (name.zend_str(), other.zend_str()) {
                (Some(name), Some(other)) => name.as_bytes() == other.as_bytes(),
                _ => name.long() == other.long(),
            };
            match values.iter_mut().find(|other| repeated && same(other)) {
                Some((_, previous)) => drop(std::mem::replace(previous, value)),
                None => values.push((name, value)),
            }
        }
        Ok(values)
    }

    /// The second loop: normalize the values and name them.
    fn write(&self, stack: &[(Zval, Zval)]) -> PhpResult<Zval> {
        let mut result = array_of(stack.len());
        let mut contexts = Contexts::new(&self.inherited, self.context);
        for (name, value) in stack {
            let value = self.normalize(name, value, &mut contexts)?;
            if value.is_null() && enabled(self.context, self.defaults(), b"skip_null_values", false)
            {
                continue;
            }
            let converter = self.field(3)?;
            if converter.is_null() {
                put(&mut result, name, value)?;
                continue;
            }
            let text = text(name);
            let name = text.as_ref().unwrap_or(name);
            let known = converted(converter, name, self.class, self.context);
            if known.is_string() {
                put(&mut result, &known, value)?;
                continue;
            }
            let converter = copy(converter);
            let name = call(
                contexts.names.method(&converter, b"normalize")?,
                &converter,
                [name, self.class, self.format, self.context],
            )?;
            put(&mut result, &name, value)?;
        }
        Ok(result)
    }

    fn normalize(&self, name: &Zval, value: &Zval, contexts: &mut Contexts) -> PhpResult<Zval> {
        let serializer = self.field(2)?;
        let exact = services(serializer).is_some();
        if !exact && !normalizes(serializer) {
            if value.is_null() || value.is_scalar() {
                return Ok(copy(value));
            }
            return Err(not_normalizer(name));
        }
        // A value that needs no normalizer needs no context either.
        let mut next =
            (exact && contexts.keys.is_some()).then(|| step(serializer, value, self.format));
        if let Some(Step::Value) = next {
            return Ok(copy(value));
        }
        let serializer = if contexts.known(self.defaults()) {
            contexts.prepare(self.context, name);
            copy(serializer)
        } else {
            contexts.shared = false;
            contexts.current = call(
                method(self.normalizer, b"createchildcontext")?,
                self.normalizer,
                [self.context, name, self.format],
            )?;
            // PHP code may have changed the serializer and its normalizers.
            let serializer = copy(self.field(2)?);
            next = services(&serializer).map(|_| step(&serializer, value, self.format));
            serializer
        };
        if let Some(Step::Ask(known)) = next {
            return self.ask(&serializer, &known, value, contexts);
        }
        call(
            method(&serializer, b"normalize").map_err(|_| no_method(&serializer))?,
            &serializer,
            [value, self.format, &contexts.current],
        )
    }

    /// Ask the normalizers of a value, as an exact serializer does.
    fn ask(
        &self,
        serializer: &Zval,
        known: &Zval,
        value: &Zval,
        contexts: &mut Contexts,
    ) -> PhpResult<Zval> {
        let mut result = Ok(None);
        let known = known
            .array()
            .ok_or_else(|| PhpException::from("Missing normalizers."))?;
        visit(known, |entry| {
            result = (|| {
                let normalizer = services(serializer)
                    .and_then(|services| normalizer(services[0], entry.key, entry.index))
                    .map(copy)
                    .ok_or_else(|| PhpException::from("Missing normalizer."))?;
                if !entry.value.coerce_to_bool()
                    && !call(
                        contexts
                            .supports
                            .method(&normalizer, b"supportsnormalization")?,
                        &normalizer,
                        [value, self.format, &contexts.current],
                    )?
                    .coerce_to_bool()
                {
                    return Ok(None);
                }
                call(
                    method(&normalizer, b"normalize")?,
                    &normalizer,
                    [value, self.format, &contexts.current],
                )
                .map(Some)
            })();
            matches!(result, Ok(None))
        });
        Ok(result?.unwrap_or_else(|| copy(value)))
    }
}

/// The error of PHP for a serializer that cannot normalize.
fn no_method(serializer: &Zval) -> PhpException {
    let message = class_name(serializer).map_or_else(
        || "Call to a member function normalize() on null".to_owned(),
        |class| {
            // PHP stops at the first null byte, which an anonymous class has.
            let class = class.as_bytes().split(|&byte| byte == 0).next();
            let class = String::from_utf8_lossy(class.unwrap_or_default());
            format!("Call to undefined method {class}::normalize()")
        },
    );
    PhpException::new(message, 0, ce::error())
}

fn normalizes(serializer: &Zval) -> bool {
    serializer.object().is_some_and(|object| {
        ClassEntry::try_find(INTERFACE).is_some_and(|interface| object.instance_of(interface))
    })
}

/// Throw the error of PHP for a value that needs a normalizer. A name can
/// contain any byte.
fn not_normalizer(name: &Zval) -> PhpException {
    let throw = || {
        let message = [
            b"Cannot normalize attribute \"".as_slice(),
            bytes(text(name).as_ref().unwrap_or(name)),
            b"\" because the injected serializer is not a normalizer.",
        ]
        .concat();
        let mut value = Zval::new();
        value.set_zend_string(ZendStr::new(message, false));
        let class = ClassEntry::try_find(LOGIC)
            .ok_or_else(|| PhpException::from("Missing LogicException class."))?;
        let error = class.new().into_zval(false)?;
        call(method(&error, b"__construct")?, &error, [&value])?;
        throw_object(error)?;
        pending_exception()
    };
    throw()
        .err()
        .unwrap_or_else(|| PhpException::from("Missing exception."))
}

/// The properties of an exact serializer.
fn services(serializer: &Zval) -> Option<[&Zval; 4]> {
    SERIALIZER_LAYOUT.with(|layout| {
        Layout::read(
            layout,
            serializer,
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

fn normalizer<'a>(normalizers: &'a Zval, key: Option<&ZendStr>, index: u64) -> Option<&'a Zval> {
    let normalizers = normalizers.array()?;
    match key {
        Some(key) => find(normalizers, key),
        // SAFETY: The table owns the value, and no PHP code runs.
        None => unsafe { zend_hash_index_find(normalizers, index).as_ref() }.map(Zval::dereference),
    }
}

/// What an exact serializer does with a value.
enum Step {
    /// It returns it as it is.
    Value,
    /// It asks these normalizers, or returns a scalar if they all refuse it.
    Ask(Zval),
    /// Only its own code knows.
    Serializer,
}

/// Choose before any PHP code runs, because it must run once.
fn step(serializer: &Zval, value: &Zval, format: &Zval) -> Step {
    let read = || {
        let [normalizers, cache, ..] = services(serializer)?;
        let types = remembered(cache, format)?;
        let kind = kind(value);
        let known = match kind {
            Some(kind) => find_bytes(types, KINDS[kind].as_bytes())?,
            None => find(types, class_name(value)?)?,
        };
        let list = known.array()?;
        if list.is_empty() {
            let direct = kind.is_some() && (!value.is_array() || direct(value, types, 0));
            return direct.then_some(Step::Value);
        }
        let mut accepted = false;
        let complete = visit(list, |entry| {
            accepted |= entry.value.coerce_to_bool();
            normalizer(normalizers, entry.key, entry.index).is_some_and(Zval::is_object)
        });
        let scalar = kind.is_some() && !value.is_array();
        (complete && (accepted || scalar)).then(|| Step::Ask(copy(known)))
    };
    read().unwrap_or(Step::Serializer)
}

/// The attribute that holds the type of an object, or null.
fn type_property(resolver: &Zval, data: &Zval) -> PhpResult<Zval> {
    if resolver.is_null() {
        return Ok(Zval::null());
    }
    let known = || {
        let [mappings] = RESOLVER.with(|layout| {
            Layout::read(
                layout,
                resolver,
                DISCRIMINATORS,
                ["mappingForMappedObjectCache"],
            )
        })?;
        let mapping = find(mappings.array()?, class_name(data)?)?;
        if mapping.is_null() {
            return Some(Zval::null());
        }
        is(mapping, &[DISCRIMINATOR])
            .then(|| declared_field(mapping, DISCRIMINATOR, "typeProperty"))
            .flatten()
            .map(copy)
    };
    if let Some(property) = known() {
        return Ok(property);
    }
    let resolver = copy(resolver);
    let mapping = call(
        method(&resolver, b"getmappingformappedobject")?,
        &resolver,
        [data],
    )?;
    if mapping.is_null() {
        return Ok(mapping);
    }
    call(method(&mapping, b"gettypeproperty")?, &mapping, [])
}

fn normalize(
    [normalizer, data, class, format, context, attributes]: [&Zval; 6],
) -> PhpResult<Option<Zval>> {
    let ready = || {
        let (inherited, fields) = inherited(normalizer)?;
        let [defaults, factory, _, _, resolver] = fields;
        if fields.into_iter().any(undefined) {
            return None;
        }
        // PHP counts the levels, and reports a handler that is not callable.
        let deep = !factory.is_null() && enabled(context, defaults, b"enable_max_depth", false)
            || find_bytes(context.array()?, b"max_depth_handler")
                .is_some_and(|handler| !handler.is_null());
        if deep {
            return None;
        }
        plain(normalizer, data, class, context, attributes)?;
        Some((inherited, resolver, attributes.array()?))
    };
    let Some(_nested) = Nested::open() else {
        return Ok(None);
    };
    let Some((inherited, resolver, names)) = ready() else {
        return Ok(None);
    };
    // From here, PHP code can run.
    let object = Object {
        normalizer,
        inherited,
        data,
        class,
        format,
        context,
        type_property: type_property(resolver, data)?,
    };
    let stack = object.read(names)?;
    let result = object.write(&stack)?;
    if empty(Some(&result)) && enabled(context, object.defaults(), b"preserve_empty_objects", false)
    {
        let class = ClassEntry::try_find("ArrayObject")
            .ok_or_else(|| PhpException::from("Missing ArrayObject class."))?;
        return Ok(Some(class.new().into_zval(false)?));
    }
    Ok(Some(result))
}

unsafe extern "C" fn regular(frame: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend supplies the frame and an empty result.
    unsafe {
        let Some(arguments) = arguments(frame) else {
            return;
        };
        match normalize(arguments) {
            Ok(Some(value)) => result.write(value),
            Ok(None) => {}
            Err(error) => {
                if !ExecutorGlobals::has_exception() {
                    error.throw();
                }
            }
        }
    }
}

static NORMALIZE: Function<7> = Function::framed(
    c"symfony_rust_normalize_attributes",
    1 << IS_ARRAY | 1 << IS_NULL | 1 << IS_OBJECT,
    [
        c"",
        c"normalizer",
        c"data",
        c"class",
        c"format",
        c"context",
        c"attributes",
    ],
    regular,
);

pub(super) fn register() -> i32 {
    NORMALIZE.register()
}

#[cfg(test)]
mod tests {
    use super::{Keys, numeric, repeated};

    #[test]
    fn finds_repeated_names() {
        let names = |names: &'static [&str]| repeated(names.iter().map(|name| name.as_bytes()));
        assert!(!names(&[]));
        assert!(!names(&["", "a", "b", "ab", "acb", "adb"]));
        assert!(names(&["id", "name", "id"]));
        assert!(names(&["", "id", ""]));
        assert!(names(&["a", "a"]));
    }

    #[test]
    fn replaces_the_end_of_the_key() {
        let mut keys = Keys::new(b"root");
        assert_eq!(b"root-name", keys.of(b"name"));
        assert_eq!(b"root-", keys.of(b""));
        assert_eq!(b"root-id", keys.of(b"id"));
    }

    #[test]
    fn finds_possible_integers() {
        assert!(numeric(b"12") && numeric(b"-3") && numeric(b"0x"));
        assert!(!numeric(b"") && !numeric(b"a1") && !numeric(b" 1"));
    }
}
