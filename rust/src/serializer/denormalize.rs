use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    ZEND_ACC_PUBLIC, ZEND_ACC_STATIC, zend_call_known_function, zend_property_info,
};
use ext_php_rs::types::ZendObject;
use ext_php_rs::zend::ClassEntry;

use super::*;

// Checked against the headers of the PHP used for this build.
const READONLY: u32 = 1 << 7;
const VIRTUAL: u32 = 1 << 9;
const SET_VISIBILITY: u32 = 7 << 10;
// Unknown keys come from the input. Do not store an unlimited number.
const KEYS: usize = 256;

const PATH: &str = "deserialization_path";
const UNION: &str = "_union_member";
const TYPE: &str = r"Symfony\Component\TypeInfo\Type\";

#[derive(Clone, Copy, PartialEq)]
enum Scalar {
    Int,
    Text,
    Float,
    Bool,
    Mixed,
}

impl Scalar {
    fn parse(name: &str) -> Option<Self> {
        Some(match name {
            "int" => Self::Int,
            "string" => Self::Text,
            "float" => Self::Float,
            "bool" => Self::Bool,
            "mixed" => Self::Mixed,
            _ => return None,
        })
    }

    fn accepts(self, value: &Zval) -> bool {
        match self {
            Self::Int => value.is_long(),
            Self::Text => value.is_string(),
            Self::Float => value.is_double(),
            Self::Bool => value.is_bool(),
            Self::Mixed => true,
        }
    }
}

// The first field of a row. The others are the attribute, the class or the
// scalar name, whether null is accepted and whether the write is direct.
const IGNORED: i64 = 0;
const RAW: i64 = 1;
const SCALAR: i64 = 2;
const ARRAY: i64 = 3;
const LIST: i64 = 4;
const OBJECTS: i64 = 5;

enum Step {
    Keep(Zval),
    Nested(Zval, String),
    Builtin(Zval, String, Zval),
}

struct Write {
    attribute: Zval,
    direct: bool,
    step: Step,
}

struct Denormalizer<'a> {
    base: Run<'a>,
    json: bool,
    // The context of the current object, as in denormalize().
    context: Zval,
    ready: bool,
    depth: usize,
}

pub(super) fn text(value: &str) -> PhpResult<Zval> {
    value.into_zval(false).map_err(Into::into)
}

fn put(context: &mut Zval, name: &str, value: Zval) -> PhpResult {
    insert(context, &text(name)?, value)
}

fn options(context: &ZendHashTable) -> Option<String> {
    let mut result = String::new();
    let plain = visit(context, |entry| {
        let value = entry.value;
        match entry.key.and_then(|key| key.as_str().ok()) {
            Some("groups") => group_key(value.dereference(), &mut result),
            Some("cache_key") => value.str().is_some_and(|key| !matches!(key, "" | "0")),
            Some(PATH) => value.is_string(),
            Some("key_type" | "value_type" | "_read_attributes" | UNION) => true,
            Some("enable_type_conversion") => value.bool() == Some(false),
            Some(name) => neutral(name),
            None => false,
        }
    });
    plain.then_some(result)
}

impl Denormalizer<'_> {
    // Follow the order in which denormalize() completes its context.
    fn prepare(&mut self) -> PhpResult {
        if self.ready {
            return Ok(());
        }
        self.ready = true;
        let mut context = copy(&self.context);
        put(&mut context, "_read_attributes", Zval::from(false))?;
        if context
            .array()
            .is_some_and(|array| array.get("cache_key").is_none())
        {
            let key = scoped(
                self.base.normalizer,
                "getCacheKey",
                vec![&self.base.format, &context],
            )?;
            put(&mut context, "cache_key", key)?;
        }
        for name in ["key_type", "value_type", UNION] {
            drop(crate::registry::remove(&mut context, &text(name)?)?);
        }
        if context
            .array()
            .is_some_and(|array| array.get("enable_type_conversion").is_none())
        {
            put(&mut context, "enable_type_conversion", Zval::from(false))?;
        }
        self.context = context;
        Ok(())
    }

    fn attribute_context(&mut self, attribute: &Zval, child: bool) -> PhpResult<Zval> {
        self.prepare()?;
        let mut context = copy(&self.context);
        let read = |name| {
            self.context
                .array()
                .and_then(|context| context.get(name))
                .and_then(|value| value.dereference().string())
        };
        let attribute = attribute.string().unwrap_or_default();
        let path = match read(PATH) {
            Some(path) if !matches!(path.as_str(), "" | "0") => format!("{path}.{attribute}"),
            _ => attribute.clone(),
        };
        put(&mut context, PATH, text(&path)?)?;
        if child {
            let key = read("cache_key").ok_or_else(|| PhpException::from("Missing cache key."))?;
            put(
                &mut context,
                "cache_key",
                text(&format!("{key}-{attribute}"))?,
            )?;
        }
        Ok(context)
    }

    fn cached(&self, key: &Zval) -> Option<Zval> {
        let plans = self.base.field("normalizationPlans")?.array()?;
        lookup_string(plans, key).map(copy)
    }

    // The rows of a class. Null means that PHP must build its objects.
    fn class_plan(&mut self, class: &str, entry: &ClassEntry) -> PhpResult<(Zval, bool)> {
        let key = text(&format!("d\0{class}\0{}", self.base.options.groups))?;
        if let Some(plan) = self.cached(&key) {
            let supported = plan.is_array();
            return Ok((key, supported));
        }
        let supported = self.supported(class, entry)?;
        let plan = if supported {
            Zval::new_array()
        } else {
            Zval::null()
        };
        self.base.store(&key, plan)?;
        Ok((key, supported))
    }

    fn supported(&mut self, class: &str, entry: &ClassEntry) -> PhpResult<bool> {
        // Interfaces, traits, enumerations and both kinds of abstract class.
        const BLOCKED: u32 = 1 | 1 << 1 | 1 << 4 | 1 << 6 | 1 << 28;
        // SAFETY: Zend owns the optional constructor of the linked class.
        let constructor = unsafe { entry.constructor.as_ref() }.is_none_or(|method| {
            // SAFETY: Every function starts with the common fields.
            let common = unsafe { &method.common };
            common.num_args == 0 && common.fn_flags & ZEND_ACC_PUBLIC != 0
                // Variadic functions do not count their last parameter.
                && common.fn_flags & (1 << 14) == 0
        });
        if class == "stdClass"
            || u32::from(entry.type_.unsigned_abs()) != 2
            || entry.ce_flags & BLOCKED != 0
            || !constructor
            || !self.base.known()?
            // PHP rejects these options, even without data.
            || !self.extra() && self.base.field("classMetadataFactory").is_none_or(Zval::is_null)
        {
            return Ok(false);
        }
        let name = text(class)?;
        if let Some(resolver) = self.base.resolver()
            && (!call(&resolver, c"getmappingforclass", [copy(&name)])?.is_null()
                || !call(&resolver, c"getmappingformappedobject", [copy(&name)])?.is_null())
        {
            return Ok(false);
        }
        self.prepare()?;
        let nested = scoped(
            self.base.normalizer,
            "getNestedAttributes",
            vec![&name, &self.context],
        )?;
        Ok(empty(Some(&nested)))
    }

    fn extra(&self) -> bool {
        self.base
            .field("defaultContext")
            .and_then(Zval::array)
            .and_then(|options| options.get("allow_extra_attributes"))
            .is_some_and(|allowed| allowed.dereference().bool() == Some(true))
    }

    fn row(&mut self, plan: &Zval, class: &str, entry: &ClassEntry, key: &Zval) -> PhpResult<Zval> {
        let known = self.cached(plan).unwrap_or_default();
        let count = known.array().map_or(0, ZendHashTable::len);
        if let Some(row) = known.array().and_then(|rows| lookup_string(rows, key)) {
            return Ok(copy(row));
        }
        if count >= KEYS {
            return Ok(Zval::null());
        }
        drop(known);
        let row = self.build(class, entry, key)?.unwrap_or_default();
        if let Some(mut rows) = self.cached(plan) {
            // This replaces the array that the normalizer holds. The rows
            // contain no objects, so the old one runs no destructor.
            insert(&mut rows, key, copy(&row))?;
            self.base.store(plan, rows)?;
        }
        Ok(row)
    }

    fn build(&mut self, class: &str, entry: &ClassEntry, key: &Zval) -> PhpResult<Option<Zval>> {
        self.prepare()?;
        let normalizer = self.base.normalizer;
        let context = copy(&self.context);
        let format = copy(&self.base.format);
        let name = text(class)?;
        let converter = self
            .base
            .field("nameConverter")
            .map(copy)
            .unwrap_or_default();
        let mut attribute = copy(key);
        if !converter.is_null() {
            let convert = |method, value: &Zval| {
                call(
                    &converter,
                    method,
                    [copy(value), copy(&name), copy(&format), copy(&context)],
                )
            };
            attribute = convert(c"denormalize", key)?;
            if attribute.str() == key.str()
                && convert(c"normalize", &attribute)?.str() != attribute.str()
            {
                return Ok(None);
            }
        }
        if !attribute.is_string() {
            return Ok(None);
        }
        let allowed = scoped(
            normalizer,
            "getAllowedAttributes",
            vec![&name, &context, &true],
        )?;
        let listed = allowed.bool() == Some(false)
            || allowed
                .array()
                .is_some_and(|names| names.values().any(|name| name.str() == attribute.str()));
        if !listed
            || scoped(
                normalizer,
                "isAllowedAttribute",
                vec![&name, &attribute, &format, &context],
            )?
            .bool()
                != Some(true)
        {
            let ignored = self.extra();
            return ignored
                .then(|| row(IGNORED, &attribute, Zval::null(), false, false))
                .transpose();
        }
        let declared = scoped(
            normalizer,
            "getAttributeForMetadata",
            vec![&name, &attribute, &context],
        )?;
        let metadata = scoped(normalizer, "getAttributeMetadata", vec![&name, &declared])?;
        if !metadata.is_null() {
            let groups = scoped(normalizer, "getGroups", vec![&context])?;
            if !is(
                &metadata,
                &[r"Symfony\Component\Serializer\Mapping\AttributeMetadata"],
            ) || !empty(Some(&call(
                &metadata,
                c"getdenormalizationcontextforgroups",
                [groups],
            )?)) {
                return Ok(None);
            }
        }
        let direct = direct(entry, &attribute);
        let mut kind = scoped(normalizer, "getType", vec![&name, &attribute])?;
        if kind.is_null() {
            return row(RAW, &attribute, Zval::null(), true, direct).map(Some);
        }
        kind = scoped(
            normalizer,
            "adaptTypeToWriteTarget",
            vec![&kind, &name, &attribute, &context],
        )?;
        let known = |value: &Zval, name: &str| {
            super::class(value).is_some_and(|class| class.strip_prefix(TYPE) == Some(name))
        };
        let nullable = known(&kind, "NullableType");
        if nullable {
            kind = call(&kind, c"getwrappedtype", [])?;
        }
        let label = call(&kind, c"__tostring", [])?.string().unwrap_or_default();
        let (kind, detail) = if known(&kind, "BuiltinType") {
            match label.as_str() {
                "array" => (ARRAY, text("mixed")?),
                "mixed" | "int" | "string" | "float" | "bool" => (SCALAR, text(&label)?),
                _ => return Ok(None),
            }
        } else if known(&kind, "CollectionType") {
            let value = call(&kind, c"getcollectionvaluetype", [])?;
            let value = if known(&value, "BuiltinType") {
                call(&value, c"__tostring", [])?
                    .string()
                    .unwrap_or_default()
            } else {
                String::new()
            };
            let list = call(&kind, c"islist", [])?.bool() == Some(true);
            if Scalar::parse(&value).is_none()
                || !(label == "array" || label.starts_with("array<") || label.starts_with("list<"))
            {
                return Ok(None);
            }
            (if list { LIST } else { ARRAY }, text(&value)?)
        } else if known(&kind, "ObjectType") || known(&kind, "BackedEnumType") {
            (OBJECTS, call(&kind, c"getclassname", [])?)
        } else {
            return Ok(None);
        };
        row(kind, &attribute, detail, nullable, direct).map(Some)
    }

    // Decide how to write a value before running any user code. None leaves
    // the whole object to PHP.
    fn step(&self, row: &[Zval], value: &Zval) -> Option<Step> {
        let value = value.dereference();
        let (kind, detail) = (row[0].long()?, row[2].str().unwrap_or_default());
        if kind == RAW {
            return Some(Step::Keep(copy(value)));
        }
        if value.is_null() && (row[3].bool() == Some(true)) {
            return Some(Step::Keep(Zval::null()));
        }
        match kind {
            SCALAR => {
                let scalar = Scalar::parse(detail)?;
                if scalar == Scalar::Float && self.json && value.is_long() {
                    return Some(Step::Keep(Zval::from(value.long()? as f64)));
                }
                scalar.accepts(value).then(|| Step::Keep(copy(value)))
            }
            ARRAY | LIST => {
                let scalar = Scalar::parse(detail)?;
                let items = value.array()?;
                let mut next = 0;
                visit(items, |entry| {
                    let ordered = entry.key.is_none() && entry.index == next;
                    next += 1;
                    (kind == ARRAY || ordered) && scalar.accepts(entry.value.dereference())
                })
                .then(|| Step::Keep(copy(value)))
            }
            OBJECTS => {
                if value.is_object() {
                    return None;
                }
                let normalizer = self.base.selected_in("denormalizerCache", detail)??;
                if is(
                    normalizer,
                    &[
                        r"Symfony\Component\Serializer\Normalizer\DateTimeNormalizer",
                        r"Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer",
                    ],
                ) {
                    return Some(Step::Builtin(
                        copy(value),
                        detail.to_owned(),
                        copy(normalizer),
                    ));
                }
                (value.is_array() && same(normalizer, self.base.normalizer))
                    .then(|| Step::Nested(copy(value), detail.to_owned()))
            }
            _ => None,
        }
    }

    fn apply(&mut self, data: &Zval, class: &str) -> PhpResult<Option<Zval>> {
        let Some(entries) = data.array().filter(|_| self.depth < DEPTH) else {
            return Ok(None);
        };
        let Some(entry) = ClassEntry::try_find(class) else {
            return Ok(None);
        };
        if entry.name() != Some(class) {
            return Ok(None);
        }
        let (plan, supported) = self.class_plan(class, entry)?;
        if !supported {
            return Ok(None);
        }
        let mut writes = Vec::with_capacity(entries.len());
        for (key, value) in entries.iter() {
            let key = crate::subscriber::event_name(key)?;
            if !key.is_string() || key.str() == Some("") {
                return Ok(None);
            }
            let row = self.row(&plan, class, entry, &key)?;
            let Some(row) = row.array().and_then(packed).filter(|row| row.len() == 5) else {
                return Ok(None);
            };
            if row[0].long() == Some(IGNORED) {
                continue;
            }
            let Some(step) = self.step(row, value) else {
                return Ok(None);
            };
            writes.push(Write {
                attribute: copy(&row[1]),
                direct: row[4].bool() == Some(true),
                step,
            });
        }
        let object = create(entry)?;
        for write in writes {
            let value = match write.step {
                Step::Keep(value) => value,
                Step::Builtin(value, class, normalizer) => {
                    let context = self.attribute_context(&write.attribute, false)?;
                    call(
                        &normalizer,
                        c"denormalize",
                        [value, text(&class)?, copy(&self.base.format), context],
                    )?
                }
                Step::Nested(value, class) => self.nested(&write.attribute, value, &class)?,
            };
            if write.direct && assign(&object, &write.attribute, &value)? {
                continue;
            }
            let context = self.attribute_context(&write.attribute, false)?;
            scoped(
                self.base.normalizer,
                "setAttributeValue",
                vec![
                    &object,
                    &write.attribute,
                    &value,
                    &self.base.format,
                    &context,
                ],
            )?;
        }
        Ok(Some(object))
    }

    fn nested(&mut self, attribute: &Zval, value: Zval, class: &str) -> PhpResult<Zval> {
        let context = self.attribute_context(attribute, true)?;
        let parent = std::mem::replace(&mut self.context, copy(&context));
        self.depth += 1;
        let result = self.apply(&value, class);
        self.depth -= 1;
        self.context = parent;
        if let Some(object) = result? {
            return Ok(object);
        }
        call(
            &self.base.serializer,
            c"denormalize",
            [value, text(class)?, copy(&self.base.format), context],
        )
    }
}

fn row(kind: i64, attribute: &Zval, detail: Zval, nullable: bool, direct: bool) -> PhpResult<Zval> {
    let mut row = Zval::new_array();
    let values = crate::listener_array(&mut row)?;
    for value in [
        kind.into_zval(false)?,
        copy(attribute),
        detail,
        Zval::from(nullable),
        Zval::from(direct),
    ] {
        values.push(value)?;
    }
    Ok(row)
}

// A writable public property without another way to write it.
fn direct(entry: &ClassEntry, attribute: &Zval) -> bool {
    let Some(info) = attribute
        .str()
        .and_then(|name| entry.properties_info.get(name))
    else {
        return false;
    };
    // SAFETY: Zend stores property descriptors in this table.
    let Some(info) = (unsafe {
        info.ptr::<zend_property_info>()
            .and_then(|info| info.as_ref())
    }) else {
        return false;
    };
    let blocked = ZEND_ACC_STATIC | READONLY | VIRTUAL | SET_VISIBILITY;
    let name: Vec<u8> = attribute
        .str()
        .unwrap_or_default()
        .bytes()
        .filter(|byte| *byte != b'_')
        .map(|byte| byte.to_ascii_lowercase())
        .collect();
    info.flags & ZEND_ACC_PUBLIC != 0
        && info.flags & blocked == 0
        && info.hooks.is_null()
        && !entry.function_table.iter().any(|(method, _)| {
            let method = method.to_string().replace('_', "").to_ascii_lowercase();
            method.starts_with("add") || method.as_bytes().ends_with(&name)
        })
}

fn create(entry: &'static ClassEntry) -> PhpResult<Zval> {
    let object: ZBox<ZendObject> = ZendObject::new(entry);
    let mut result = object.into_zval(false)?;
    // SAFETY: The class has no required parameter. The result owns the new
    // object, and Zend releases it when the constructor throws.
    unsafe {
        if !entry.constructor.is_null()
            && let Some(object) = result.object_mut()
        {
            let mut returned = Zval::null();
            zend_call_known_function(
                entry.constructor,
                object,
                std::ptr::from_ref(entry).cast_mut(),
                &mut returned,
                0,
                std::ptr::null_mut(),
                std::ptr::null_mut(),
            );
        }
    }
    pending_exception()?;
    Ok(result)
}

// A failed write leaves the property unchanged. PHP repeats it to report it.
fn assign(object: &Zval, attribute: &Zval, value: &Zval) -> PhpResult<bool> {
    let mut target = copy(object);
    let mut value = copy(value);
    // SAFETY: Both values are owned here. The caller checked the property.
    unsafe {
        let (Some(object), Some(name)) = (target.object_mut(), attribute.zend_str()) else {
            return Ok(false);
        };
        let Some(write) = object
            .handlers
            .as_ref()
            .and_then(|handlers| handlers.write_property)
        else {
            return Ok(false);
        };
        write(
            object,
            std::ptr::from_ref(name).cast_mut(),
            &mut value,
            std::ptr::null_mut(),
        );
    }
    if pending_exception().is_ok() {
        return Ok(true);
    }
    drop(ExecutorGlobals::take_exception());
    Ok(false)
}

// Null leaves the whole object to PHP, before any user code has run.
#[php_function]
pub fn symfony_rust_denormalize_object(
    normalizer: &Zval,
    data: &Zval,
    class: &str,
    format: &Zval,
    context: &Zval,
) -> PhpResult<Option<Zval>> {
    let json = match format.str() {
        Some("xml" | "csv") => return Ok(None),
        Some(format) => format.contains("json"),
        None => false,
    };
    let Some(groups) = context
        .array()
        .and_then(options)
        .filter(|_| data.is_array())
    else {
        return Ok(None);
    };
    let options = Options {
        groups,
        skip_null: false,
    };
    let Some(base) = Run::open(normalizer, format, context, options) else {
        return Ok(None);
    };
    Denormalizer {
        json,
        context: copy(context),
        base,
        ready: false,
        depth: 0,
    }
    .apply(data, class)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_denormalize_object))
}
