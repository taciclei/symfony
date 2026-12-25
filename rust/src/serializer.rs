use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::ExecutorGlobals;
use std::ffi::{CStr, c_char};

use crate::registry::{copy, insert, pending_exception};
use crate::values::{declared_field, lookup_string, packed, visit};

mod denormalize;

const OBJECT: &str = r"Symfony\Component\Serializer\Normalizer\ObjectNormalizer";
const SERIALIZER: &str = r"Symfony\Component\Serializer\Serializer";
const COUNTERS: &str = "circular_reference_limit_counters";
// Leave deeper graphs to PHP, which checks its own stack limit.
const DEPTH: usize = 64;

unsafe extern "C" {
    fn symfony_zend_inherited_field(
        receiver: *const Zval,
        name: *const c_char,
        length: usize,
    ) -> *const Zval;
    fn symfony_zend_public_slot(value: *const Zval, name: *const ZendStr) -> *const Zval;
    fn symfony_zend_property_method(value: *const Zval, name: *const ZendStr) -> bool;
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

fn is(value: &Zval, names: &[&str]) -> bool {
    class(value).is_some_and(|class| names.contains(&class.as_str()))
}

fn call<const N: usize>(receiver: &Zval, name: &CStr, mut args: [Zval; N]) -> PhpResult<Zval> {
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

// The caller checks that the normalizer is an ObjectNormalizer.
fn inherited<'a>(normalizer: &'a Zval, name: &'static str) -> Option<&'a Zval> {
    // SAFETY: The object owns the slot. The borrow ends before PHP code runs.
    unsafe {
        symfony_zend_inherited_field(normalizer.dereference(), name.as_ptr().cast(), name.len())
            .as_ref()
    }
    .map(Zval::dereference)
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

// Options read by the encoders and the date normalizer only.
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
    )
}

fn default_options(options: &ZendHashTable) -> bool {
    visit(options, |entry| {
        let value = entry.value.dereference();
        match entry.key.and_then(|key| key.as_str().ok()) {
            Some("allow_extra_attributes") => true,
            Some("circular_reference_handler") => value.is_null(),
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

struct Options {
    groups: String,
    skip_null: bool,
}

fn group_key(value: &Zval, key: &mut String) -> bool {
    key.push('g');
    let mut add = |group: &Zval| {
        group.str().is_some_and(|group| {
            key.push('\0');
            key.push_str(group);
            !group.contains('\0')
        })
    };
    match value.array() {
        Some(groups) => visit(groups, |group| add(group.value.dereference())),
        None => add(value),
    }
}

fn options(context: &ZendHashTable) -> Option<Options> {
    let mut result = Options {
        groups: String::new(),
        skip_null: false,
    };
    let plain = visit(context, |entry| {
        let value = entry.value.dereference();
        match entry.key.and_then(|key| key.as_str().ok()) {
            Some("groups") => group_key(value, &mut result.groups),
            Some("skip_null_values") => {
                result.skip_null = value.bool() == Some(true);
                value.is_bool()
            }
            Some("_read_attributes") => value.bool() == Some(true),
            Some("cache_key") => value.str().is_some_and(|key| !matches!(key, "" | "0")),
            Some(COUNTERS) => value.is_array(),
            Some(name) => neutral(name),
            None => false,
        }
    });
    plain.then_some(result)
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

struct Run<'a> {
    normalizer: &'a Zval,
    serializer: Zval,
    accessor: Zval,
    format: Zval,
    context: Zval,
    options: Options,
    // Objects and attributes from the root to the current value.
    path: Vec<(i64, Option<Zval>)>,
    scalars: [Option<bool>; 6],
}

impl<'a> Run<'a> {
    fn open(normalizer: &'a Zval, format: &Zval, context: &Zval, options: Options) -> Option<Self> {
        if !is(normalizer, &[OBJECT]) {
            return None;
        }
        let serializer = copy(inherited(normalizer, "serializer")?);
        let accessor = copy(inherited(normalizer, "propertyAccessor")?);
        (is(&serializer, &[SERIALIZER])
            && is(
                &accessor,
                &[r"Symfony\Component\PropertyAccess\PropertyAccessor"],
            ))
        .then(|| Self {
            normalizer,
            serializer,
            accessor,
            format: copy(format),
            context: copy(context),
            options,
            path: Vec::new(),
            scalars: [None; 6],
        })
    }

    fn field(&self, name: &'static str) -> Option<&Zval> {
        inherited(self.normalizer, name)
    }

    // The context that normalize() would hold for the current path.
    fn child_context(&self) -> PhpResult<Zval> {
        let mut context = copy(&self.context);
        for name in ["_read_attributes", "cache_key"] {
            let known = context
                .array()
                .is_some_and(|array| array.get(name).is_some());
            if !known {
                let value = if name == "cache_key" {
                    scoped(self.normalizer, "getCacheKey", vec![&self.format, &context])?
                } else {
                    Zval::from(true)
                };
                insert(&mut context, &name.into_zval(false)?, value)?;
            }
        }
        let name = COUNTERS.into_zval(false)?;
        let mut counters = crate::registry::get(&context, &name)?.unwrap_or_else(Zval::new_array);
        let mut key = crate::registry::get(&context, &"cache_key".into_zval(false)?)?
            .and_then(|key| key.string())
            .ok_or_else(|| PhpException::from("Missing cache key."))?;
        for (id, attribute) in &self.path {
            insert(
                &mut counters,
                &id.into_zval(false)?,
                1_i64.into_zval(false)?,
            )?;
            if let Some(attribute) = attribute.as_ref().and_then(Zval::string) {
                key.push('-');
                key.push_str(&attribute);
            }
        }
        insert(&mut context, &name, counters)?;
        insert(
            &mut context,
            &"cache_key".into_zval(false)?,
            key.into_zval(false)?,
        )?;
        Ok(context)
    }

    // Null means that this class needs the PHP implementation.
    fn plan(&self, data: &Zval) -> PhpResult<Zval> {
        let name = class(data).unwrap_or_default();
        let key = format!("{name}\0{}", self.options.groups).into_zval(false)?;
        if let Some(plan) = self
            .field("normalizationPlans")
            .and_then(Zval::array)
            .and_then(|plans| lookup_string(plans, &key))
        {
            return Ok(copy(plan));
        }
        let plan = self.build(data, &name)?.unwrap_or_else(Zval::null);
        self.store(&key, copy(&plan))?;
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
                insert(plans, key, plan)?;
            }
        }
        Ok(())
    }

    fn build(&self, data: &Zval, name: &str) -> PhpResult<Option<Zval>> {
        if name == "stdClass" || !self.known()? {
            return Ok(None);
        }
        if let Some(resolver) = self.resolver()
            && !call(&resolver, c"getmappingformappedobject", [copy(data)])?.is_null()
        {
            return Ok(None);
        }
        let context = self.child_context()?;
        let attributes = scoped(
            self.normalizer,
            "getAttributes",
            vec![data, &self.format, &context],
        )?;
        let groups = scoped(self.normalizer, "getGroups", vec![&context])?;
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
        for attribute in attributes.values() {
            let attribute = copy(attribute);
            if !attribute.is_string() {
                return Ok(None);
            }
            if let Some(metadata) = lookup_string(metadata, &attribute)
                && (!is(
                    metadata,
                    &[r"Symfony\Component\Serializer\Mapping\AttributeMetadata"],
                ) || !empty(Some(&call(
                    metadata,
                    c"getnormalizationcontextforgroups",
                    [copy(&groups)],
                )?)) || !call(metadata, c"getserializedpath", [copy(&groups)])?.is_null())
            {
                return Ok(None);
            }
            let name = if converter.is_null() {
                copy(&attribute)
            } else {
                call(
                    &converter,
                    c"normalize",
                    [
                        copy(&attribute),
                        name.into_zval(false)?,
                        copy(&self.format),
                        copy(&context),
                    ],
                )?
            };
            if !name.is_string()
                || !matches!(
                    crate::registry::key(&name)?,
                    ext_php_rs::types::ArrayKey::ZendString(_)
                )
            {
                return Ok(None);
            }
            let direct = attribute.zend_str().is_some_and(|name| {
                // SAFETY: The object owns its class. No PHP code runs.
                !unsafe { symfony_zend_property_method(data.dereference(), name) }
            });
            for value in [attribute, name, Zval::from(direct)] {
                crate::listener_array(&mut plan)?.push(value)?;
            }
        }
        Ok(Some(plan))
    }

    // Read the normalizer that getNormalizer() has selected for a type.
    fn selected(&self, name: &str) -> Option<Option<&Zval>> {
        self.selected_in("normalizerCache", name)
    }

    fn selected_in(&self, cache: &'static str, name: &str) -> Option<Option<&Zval>> {
        if self.cache(cache, name)?.is_empty() {
            return Some(None);
        }
        let (normalizer, supported) = self.first_in(cache, name)?;
        supported.then_some(Some(normalizer))
    }

    fn cache(&self, cache: &'static str, name: &str) -> Option<&ZendHashTable> {
        let format = self.format.str().unwrap_or_default();
        declared_field(&self.serializer, SERIALIZER, cache)?
            .array()?
            .get(format)?
            .dereference()
            .array()?
            .get(name)?
            .dereference()
            .array()
    }

    // The first normalizer to ask, and whether its answer is already known.
    fn first_in(&self, cache: &'static str, name: &str) -> Option<(&Zval, bool)> {
        let normalizers = declared_field(&self.serializer, SERIALIZER, "normalizers")?.array()?;
        for (key, supported) in self.cache(cache, name)?.iter() {
            let normalizer = normalizers.get(key)?.dereference();
            let supported = supported.dereference().bool() == Some(true);
            // It only acts on an option that the accepted contexts exclude.
            if supported
                || !is(
                    normalizer,
                    &[r"Symfony\Component\Serializer\Normalizer\UnwrappingDenormalizer"],
                )
            {
                return Some((normalizer, supported));
            }
        }
        None
    }

    fn php(&self, value: Zval) -> PhpResult<Zval> {
        let context = self.child_context()?;
        call(
            &self.serializer,
            c"normalize",
            [value, copy(&self.format), context],
        )
    }

    fn value(&mut self, value: Zval) -> PhpResult<Zval> {
        let (kind, name) = match () {
            () if value.is_null() => (0, "native-NULL"),
            () if value.is_bool() => (1, "native-boolean"),
            () if value.is_long() => (2, "native-integer"),
            () if value.is_double() => (3, "native-double"),
            () if value.is_string() => (4, "native-string"),
            () if value.is_array() => (5, "native-array"),
            () => return self.object(value),
        };
        let plain = match self.scalars[kind] {
            Some(plain) => plain,
            None => matches!(self.selected(name), Some(None)),
        };
        if !plain {
            return self.php(value);
        }
        self.scalars[kind] = Some(true);
        let Some(array) = value.array() else {
            return Ok(value);
        };
        if array.is_empty()
            || !declared_field(&self.serializer, SERIALIZER, "defaultContext")
                .and_then(Zval::array)
                .is_some_and(ZendHashTable::is_empty)
        {
            return self.php(copy(&value));
        }
        let mut result = Zval::new_array();
        // The owned value roots the table while its items run PHP code.
        for (key, item) in array.iter() {
            let item = self.value(copy(item))?;
            crate::listener_array(&mut result)?.insert(key, item)?;
        }
        Ok(result)
    }

    fn object(&mut self, value: Zval) -> PhpResult<Zval> {
        let selected = class(&value)
            .and_then(|name| self.selected(&name))
            .flatten()
            .map(copy);
        let Some(normalizer) = selected else {
            return self.php(value);
        };
        if is(
            &normalizer,
            &[
                r"Symfony\Component\Serializer\Normalizer\DateTimeNormalizer",
                r"Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer",
            ],
        ) {
            // These two only read the options of the caller.
            return call(
                &normalizer,
                c"normalize",
                [value, copy(&self.format), copy(&self.context)],
            );
        }
        if same(&normalizer, self.normalizer)
            && let Some(result) = self.apply(&value)?
        {
            return Ok(result);
        }
        self.php(value)
    }

    // Read every attribute before normalizing the first one, as PHP does.
    fn apply(&mut self, data: &Zval) -> PhpResult<Option<Zval>> {
        let Some(id) = data
            .dereference()
            .object()
            .map(|object| i64::from(object.handle))
        else {
            return Ok(None);
        };
        if self.path.len() >= DEPTH
            || self.path.iter().any(|(seen, _)| *seen == id)
            || self.counted(id)
        {
            return Ok(None);
        }
        let plan = self.plan(data)?;
        let Some(rows) = plan.array().and_then(packed) else {
            return Ok(None);
        };
        let mut values = Vec::with_capacity(rows.len() / 3);
        for row in rows.as_chunks::<3>().0 {
            let slot = row[0]
                .zend_str()
                .filter(|_| row[2].bool() == Some(true))
                .and_then(|name| {
                    // SAFETY: The value is copied before any PHP code runs.
                    unsafe { symfony_zend_public_slot(data.dereference(), name).as_ref() }
                });
            let value = if let Some(slot) = slot {
                copy(slot)
            } else {
                match call(&self.accessor, c"getvalue", [copy(data), copy(&row[0])]) {
                    Ok(value) => value,
                    Err(error) => {
                        if !uninitialized() {
                            return Err(error);
                        }
                        drop(ExecutorGlobals::take_exception());
                        continue;
                    }
                }
            };
            values.push((row, value));
        }
        self.path.push((id, None));
        let mut result = Zval::new_array();
        for (row, value) in values {
            if let Some(last) = self.path.last_mut() {
                last.1 = Some(copy(&row[0]));
            }
            let value = self.value(value)?;
            if !(self.options.skip_null && value.is_null()) {
                insert(&mut result, &row[1], value)?;
            }
        }
        self.path.pop();
        Ok(Some(result))
    }

    fn counted(&self, id: i64) -> bool {
        self.context
            .array()
            .and_then(|context| context.get(COUNTERS))
            .and_then(|counters| counters.dereference().array())
            .is_some_and(|counters| counters.get_index(id).is_some())
    }
}

fn same(left: &Zval, right: &Zval) -> bool {
    match (left.dereference().object(), right.dereference().object()) {
        (Some(left), Some(right)) => std::ptr::eq(left, right),
        _ => false,
    }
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

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    denormalize::register(module.function(wrap_function!(symfony_rust_normalize_object)))
}
