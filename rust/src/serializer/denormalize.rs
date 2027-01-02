use ext_php_rs::ffi::{
    IS_LONG, IS_OBJECT, IS_STRING, ZEND_ACC_PUBLIC, ZEND_ACC_STATIC, ZEND_USER_FUNCTION,
    zend_call_known_function, zend_property_info,
};
use ext_php_rs::types::ZendObject;
use ext_php_rs::zend::{ClassEntry, Function};

use super::*;

unsafe extern "C" {
    fn object_init_ex(object: *mut Zval, class: *mut ClassEntry) -> std::ffi::c_int;
    fn zend_enum_get_case_by_value(
        result: *mut *mut ZendObject,
        class: *mut ClassEntry,
        number: i64,
        text: *mut ZendStr,
        quiet: bool,
    ) -> std::ffi::c_int;
}

// Checked against the headers of the PHP used for this build.
const ENUM: u32 = 1 << 28;
const READONLY: u32 = 1 << 7;
const VIRTUAL: u32 = 1 << 9;
const SET_VISIBILITY: u32 = 7 << 10;
// Unknown keys come from the input. Do not store an unlimited number.
const KEYS: usize = 256;
/// How many values Rust prepares after one that will probably stop PHP.
const AFTER_ERROR: usize = 32;
const FIRST: i64 = 1;

const PATH: &str = "deserialization_path";
// Serializer shares this list of errors by reference with the whole graph.
const ERRORS: &str = "not_normalizable_value_exceptions";
const ENUMS: &str = r"Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer";
const INVALID: &str = r"Symfony\Component\Serializer\Exception\NotNormalizableValueException";
const MISSING: &str =
    r"Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException";
const DEEP: &str = "deep_object_to_populate";
const UNINITIALIZED: &str =
    r"Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException";
const UNION: &str = "_union_member";
const POPULATE: &str = "object_to_populate";
const TYPE: &str = r"Symfony\Component\TypeInfo\Type\";
const NO_PROPERTY: &str = r"Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException";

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
// scalar name, whether null is accepted, whether the write is direct and the
// options of the attribute.
const UNSUPPORTED: i64 = -1;
const IGNORED: i64 = 0;
const RAW: i64 = 1;
const SCALAR: i64 = 2;
const ARRAY: i64 = 3;
const LIST: i64 = 4;
const OBJECTS: i64 = 5;
// Arrays of objects, by accepted keys.
const ANY_KEYS: i64 = 6;
const INT_KEYS: i64 = 7;
const TEXT_KEYS: i64 = 8;
const IN_ORDER: i64 = 9;
// Several scalars, separated by "|".
const UNION_OF: i64 = 10;
// The class of a parameter without a known type.
const ARGUMENT: i64 = 11;

const ARGUMENTS: &str = "default_constructor_arguments";

enum Step {
    Keep(Zval),
    Nested(Zval, String),
    Builtin(Zval, String, Zval),
    Items(Vec<(Zval, Step)>),
    // PHP converts or rejects this value of a property of the class.
    Property(Zval, Zval),
    // The same for a parameter of the constructor, given by its position.
    Parameter(Zval, Zval, usize),
    // The error of a value that has not the scalar type of its attribute: the class,
    // the expected types and the type of the value.
    Wrong(Zval, Vec<String>, &'static str),
    // The error of a missing argument.
    Missing(Zval, usize),
    // A missing argument whose default value is an expression.
    Default(Zval, usize),
    // An object for a parameter without a known type. With true, it becomes null
    // when its constructor misses an argument.
    Argument(Box<Step>, bool),
}

struct Write {
    attribute: Zval,
    // True for the property itself, or the methods that writing::decide() chose.
    target: Zval,
    step: Step,
    // The options of the attribute, or null.
    own: Zval,
    // Whether the attribute has a type.
    typed: bool,
}

struct Choices {
    groups: String,
    attributes: Option<Zval>,
    callbacks: bool,
    defaults: bool,
    collect: bool,
    convert: Option<bool>,
    filter: bool,
    extra: Option<bool>,
    require: bool,
    deep: bool,
    // The object that receives the values, instead of a new one.
    target: Option<Zval>,
}

struct Denormalizer {
    base: Run,
    json: bool,
    xml: bool,
    // XML and CSV, where an empty string can mean null.
    markup: bool,
    // Whether strings are converted to the type of the attribute.
    convert: bool,
    // Whether "on", "yes" and similar strings are accepted as booleans.
    filter: bool,
    // Whether some attributes have a callback.
    callbacks: bool,
    // Whether the context gives some missing arguments.
    defaults: bool,
    // Whether invalid values are added to a list instead of thrown.
    collect: bool,
    // The option of this call, before the one of the normalizer.
    extra: Option<bool>,
    // The context of the current object, as in denormalize().
    context: Zval,
    // The object that receives the values, until the first object is read.
    target: Option<Zval>,
    // Whether an argument that accepts null can still be missing.
    require: bool,
    // Whether the objects in the attributes also receive the values.
    deep: bool,
    // What the attribute contains, with the option above.
    current: Option<Zval>,
    ready: bool,
    depth: usize,
    // The last class whose attributes were listed, this list, and the type
    // property that it must not write.
    allowed: (Zval, Zval, Zval),
}

pub(super) fn text(value: &str) -> PhpResult<Zval> {
    value.into_zval(false).map_err(Into::into)
}

fn put(context: &mut Zval, name: &str, value: Zval) -> PhpResult {
    insert(context, &text(name)?, value)
}

fn options(context: &ZendHashTable) -> Option<Choices> {
    let mut result = Choices {
        groups: String::new(),
        attributes: None,
        callbacks: false,
        defaults: false,
        collect: false,
        convert: None,
        filter: false,
        extra: None,
        require: false,
        deep: false,
        target: None,
    };
    let mut ignored = String::new();
    let plain = visit(context, |entry| {
        let value = entry.value;
        match entry.key.and_then(|key| key.as_str().ok()) {
            Some("groups") => group_key(value.dereference(), &mut result.groups),
            Some("ignored_attributes") => ignored_key(value.dereference(), &mut ignored),
            Some(ATTRIBUTES) => {
                let value = value.dereference();
                result.attributes = Some(copy(value));
                value.is_null() || selectable(value, 0)
            }
            Some("cache_key") => {
                value.bool() == Some(false)
                    || value.str().is_some_and(|key| !matches!(key, "" | "0"))
            }
            // The constructor and the properties extend the path "0" differently.
            Some(PATH) => value.str().is_some_and(|path| path != "0"),
            Some("key_type" | "value_type" | "_read_attributes" | UNION) => true,
            Some("enable_type_conversion") => {
                result.convert = value.bool();
                value.is_bool()
            }
            Some("filter_bool") => {
                result.filter = value.bool() == Some(true);
                value.is_bool()
            }
            Some(ERRORS) => {
                result.collect = true;
                value.is_reference() && value.dereference().is_array()
            }
            // PHP builds the objects that have unknown keys.
            Some("extra_attributes_exceptions") => true,
            Some(POPULATE) => {
                let value = value.dereference();
                result.target = value.is_object().then(|| copy(value));
                value.is_object() || value.is_null()
            }
            Some("require_all_properties") => {
                result.require = value.bool() == Some(true);
                value.is_bool() || value.is_null()
            }
            Some(DEEP) => {
                result.deep = value.bool() == Some(true);
                value.is_bool() || value.is_null()
            }
            Some("callbacks") => {
                let callbacks = callbacks(value.dereference());
                result.callbacks = callbacks.is_some();
                callbacks != Some(false)
            }
            Some(ARGUMENTS) => {
                let value = value.dereference();
                result.defaults = !value.is_null();
                let given = |class: &Zval| class.is_null() || class.is_array();
                value.is_null()
                    || value.array().is_some_and(|classes| {
                        visit(classes, |class| given(class.value.dereference()))
                    })
            }
            // PHP receives every value that does not match its type.
            Some("disable_type_enforcement") => value.is_bool(),
            Some("allow_extra_attributes") => {
                result.extra = value.bool();
                value.is_bool()
            }
            Some(name) => neutral(name),
            None => false,
        }
    });
    // PHP converts the argument that its callback returns.
    let plain = plain && !(result.callbacks && result.filter);
    // PHP also gives the current values to the callbacks.
    let plain = plain && !(result.callbacks && result.deep);
    result.groups.push_str(&ignored);
    if let Some(extra) = result.extra {
        // The rows of a plan depend on this option.
        result
            .groups
            .push_str(if extra { "\x01+" } else { "\x01-" });
    }
    if result.require {
        result.groups.push_str("\x01r");
    }
    plain.then_some(result)
}

// The key of the plan of a class. The parent is the class whose map gave it.
fn plan_key(class: &str, parent: Option<&str>, groups: &str) -> String {
    match parent {
        Some(parent) => ["m", parent, class, groups].join("\0"),
        None => ["d", class, groups].join("\0"),
    }
}

fn stored(normalizer: &Zval, key: &str) -> Option<Zval> {
    let [_, _, plans] = own(normalizer)?;
    find_bytes(plans.array()?, key.as_bytes()).map(copy)
}

impl Denormalizer {
    // Follow the order in which denormalize() completes its context.
    fn prepare(&mut self) -> PhpResult {
        if self.ready {
            return Ok(());
        }
        self.ready = true;
        let mut context = copy(&self.context);
        // Neither the key of the cache nor the children use this option.
        drop(crate::registry::remove(&mut context, &text(POPULATE)?)?);
        put(&mut context, "_read_attributes", Zval::from(false))?;
        if context
            .array()
            .is_some_and(|array| array.get("cache_key").is_none())
        {
            let key = scoped(
                &self.base.normalizer,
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
            put(
                &mut context,
                "enable_type_conversion",
                Zval::from(self.convert),
            )?;
        }
        self.context = context;
        Ok(())
    }

    fn attribute_context(&mut self, attribute: &Zval, own: &Zval, child: bool) -> PhpResult<Zval> {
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
        merge(&mut context, own)?;
        if let Some(current) = &self.current {
            put(&mut context, POPULATE, copy(current))?;
        }
        if child {
            // PHP has no key when it cannot serialize an option, such as a closure.
            let key = match read("cache_key") {
                Some(key) => text(&format!("{key}-{attribute}"))?,
                None => Zval::from(false),
            };
            put(&mut context, "cache_key", key)?;
            if let Some(below) = self.base.options.below(&text(&attribute)?) {
                limit(&mut context, below)?;
            }
        }
        Ok(context)
    }

    fn cached(&self, key: &Zval) -> Option<Zval> {
        let [_, _, plans] = own(&self.base.normalizer)?;
        let plans = plans.array()?;
        lookup_string(plans, key).map(copy)
    }

    // The rows of a class, or its discriminator map as a list. Without an
    // array, PHP must build the objects.
    fn class_plan(
        &mut self,
        class: &str,
        parent: Option<&str>,
        key: &Zval,
        plan: Option<Zval>,
    ) -> PhpResult<Zval> {
        // PHP-FPM builds the plans again for each request, and a plan costs
        // more than one object. PHP handles the first object of each class.
        let seen = match plan {
            Some(plan) if plan.is_long() => plan.long().unwrap_or_default(),
            Some(plan) => return Ok(plan),
            None if parent.is_some() => FIRST,
            None => 0,
        };
        if seen < FIRST {
            self.base.store(key, (seen + 1).into_zval(false)?)?;
            return Ok(Zval::null());
        }
        let plan = self.new_plan(class, parent)?;
        self.base.store(key, copy(&plan))?;
        Ok(plan)
    }

    fn new_plan(&mut self, class: &str, parent: Option<&str>) -> PhpResult<Zval> {
        let Some(entry) = ClassEntry::try_find(class).filter(|entry| entry.name() == Some(class))
        else {
            return Ok(Zval::null());
        };
        if parent.is_none()
            && let Some(map) = self.map(class)?
        {
            return Ok(map);
        }
        let mut plan = Zval::null();
        if self.supported(class, entry, parent)?
            && let Some(paths) = self.paths(class, parent)?
            && let Some(parameters) = self.parameters(class, entry)?
        {
            // The input cannot use the empty key, nor an integer.
            plan = Zval::new_array();
            insert(&mut plan, &text("")?, parameters)?;
            if !empty(Some(&paths)) {
                crate::listener_array(&mut plan)?.push(paths)?;
            }
        }
        Ok(plan)
    }

    // The key, property, default type and classes of a discriminator map.
    fn map(&mut self, class: &str) -> PhpResult<Option<Zval>> {
        if !self.base.known()? {
            return Ok(None);
        }
        let Some(resolver) = self.base.resolver() else {
            return Ok(None);
        };
        let mapping = call(&resolver, c"getmappingforclass", [text(class)?])?;
        if mapping.is_null() {
            return Ok(None);
        }
        if !is(&mapping, &[DISCRIMINATOR]) {
            return Ok(Some(Zval::null()));
        }
        self.prepare()?;
        let property = call(&mapping, c"gettypeproperty", [])?;
        let key = match self.base.field("nameConverter").filter(|it| !it.is_null()) {
            Some(converter) => call(
                &copy(converter),
                c"normalize",
                [
                    copy(&property),
                    text(class)?,
                    copy(&self.base.format),
                    copy(&self.context),
                ],
            )?,
            None => copy(&property),
        };
        let mut map = Zval::new_array();
        for value in [
            key,
            property,
            call(&mapping, c"getdefaulttype", [])?,
            call(&mapping, c"gettypesmapping", [])?,
        ] {
            crate::listener_array(&mut map)?.push(value)?;
        }
        Ok(Some(map))
    }

    fn supported(
        &mut self,
        class: &str,
        entry: &ClassEntry,
        parent: Option<&str>,
    ) -> PhpResult<bool> {
        // Interfaces, traits, enumerations and both kinds of abstract class.
        const BLOCKED: u32 = 1 | 1 << 1 | 1 << 4 | 1 << 6 | ENUM;
        // SAFETY: Zend owns the optional constructor of the linked class.
        let constructor = unsafe { entry.constructor.as_ref() }.is_none_or(|method| {
            // SAFETY: Every function starts with the common fields.
            let common = unsafe { &method.common };
            common.fn_flags & ZEND_ACC_PUBLIC != 0
                // Variadic functions do not count their last parameter.
                && common.fn_flags & (1 << 14) == 0
        });
        if class == "stdClass"
            || entry.type_ as u8 != 2
            || entry.ce_flags & BLOCKED != 0
            || !constructor
            || !self.base.known()?
            // PHP rejects these options, even without data.
            || !self.extra() && self.base.field("classMetadataFactory").is_none_or(Zval::is_null)
        {
            return Ok(false);
        }
        let name = text(class)?;
        if let Some(resolver) = self.base.resolver() {
            // PHP follows a map inside another one.
            if parent.is_some_and(|parent| parent != class)
                && !call(&resolver, c"getmappingforclass", [copy(&name)])?.is_null()
            {
                return Ok(false);
            }
            let property = self.type_property(&name)?;
            if !property.is_null() {
                scoped(
                    &self.base.normalizer,
                    "isDiscriminatorTypeProperty",
                    vec![&name, &property],
                )?;
                let properties = self
                    .base
                    .field("typePropertiesCache")
                    .and_then(Zval::array)
                    .and_then(|known| find_bytes(known, class.as_bytes()))
                    .and_then(Zval::array);
                if properties.map(ZendHashTable::len) != Some(1) {
                    return Ok(false);
                }
            }
        }
        Ok(true)
    }

    // The keys in the input and the paths of the attributes with a
    // #[SerializedPath], one after the other. None leaves the class to PHP.
    fn paths(&mut self, class: &str, parent: Option<&str>) -> PhpResult<Option<Zval>> {
        self.prepare()?;
        let class_name = text(class)?;
        let normalizer = &self.base.normalizer;
        let nested = scoped(
            normalizer,
            "getNestedAttributes",
            vec![&class_name, &self.context],
        )?;
        let mut result = Zval::new_array();
        let Some(nested) = nested.array().filter(|nested| !nested.is_empty()) else {
            return Ok(Some(result));
        };
        // A path can change the type that the class reads from its own map.
        if parent == Some(class) {
            return Ok(None);
        }
        let groups = scoped(normalizer, "getGroups", vec![&self.context])?;
        let factory = self.base.field("classMetadataFactory").map(copy);
        let metadata = call(
            &factory.unwrap_or_default(),
            c"getmetadatafor",
            [copy(&class_name)],
        )?;
        let metadata = call(&metadata, c"getattributesmetadata", [])?;
        for (attribute, _) in nested {
            let Some(metadata) = metadata.array().and_then(|known| known.get(attribute)) else {
                return Ok(None);
            };
            // PHP rejects an attribute with a name and a path.
            if !is(metadata, &[METADATA])
                || !empty(declared_field(metadata, METADATA, "serializedNames"))
                    && !call(metadata, c"getserializedname", [copy(&groups)])?.is_null()
            {
                return Ok(None);
            }
        }
        let converter = self.base.field("nameConverter").map(copy);
        let converter = converter.filter(|it| !it.is_null());
        for (attribute, path) in nested {
            let attribute = crate::subscriber::event_name(attribute)?;
            let mut key = copy(&attribute);
            if let Some(converter) = &converter {
                let name = |method, value: &Zval| {
                    let (format, context) = (copy(&self.base.format), copy(&self.context));
                    let arguments = [copy(value), copy(&class_name), format, context];
                    convert(converter, method, arguments)
                };
                let Some(found) = name(c"normalize", &attribute)? else {
                    return Ok(None);
                };
                key = found;
                if name(c"denormalize", &key)?.and_then(|name| name.string()) != attribute.string()
                {
                    return Ok(None);
                }
            }
            let known = result.array().into_iter().flat_map(ZendHashTable::values);
            let known = known.step_by(2).any(|known| known.str() == key.str());
            let Some(path) = path_keys(path).filter(|_| key.is_string() && !known) else {
                return Ok(None);
            };
            let result = crate::listener_array(&mut result)?;
            result.push(key)?;
            result.push(path)?;
        }
        Ok(Some(result))
    }

    // The property with the type of a class in a discriminator map, or null.
    fn type_property(&self, class: &Zval) -> PhpResult<Zval> {
        let Some(resolver) = self.base.resolver() else {
            return Ok(Zval::null());
        };
        let mapping = call(&resolver, c"getmappingformappedobject", [copy(class)])?;
        if mapping.is_null() {
            return Ok(mapping);
        }
        call(&mapping, c"gettypeproperty", [])
    }

    // Whether the metadata excludes the type property, which the list has.
    fn excludes(&self, class: &Zval, property: &Zval, context: &Zval) -> PhpResult<bool> {
        let normalizer = &self.base.normalizer;
        let metadata = scoped(normalizer, "getAttributeMetadata", vec![class, property])?;
        if metadata.is_null() {
            return Ok(false);
        }
        if call(&metadata, c"isignored", [])?.bool() == Some(true) {
            return Ok(true);
        }
        let own = call(&metadata, c"getgroups", [])?;
        let groups = scoped(normalizer, "getGroups", vec![context])?;
        let (Some(own), Some(groups)) = (own.array(), groups.array()) else {
            return Ok(false);
        };
        let shared = |group: &Zval| {
            group.str() == Some("*") || own.values().any(|name| name.str() == group.str())
        };
        Ok(!own.is_empty() && !groups.is_empty() && !groups.values().any(shared))
    }

    fn allows(&mut self, class: &Zval, attribute: &Zval, context: &Zval) -> PhpResult<bool> {
        if self.allowed.0.str() != class.str() {
            let allowed = scoped(
                &self.base.normalizer,
                "getAllowedAttributes",
                vec![class, context, &true],
            )?;
            let mut excluded = Zval::null();
            if allowed.is_array() {
                let property = self.type_property(class)?;
                if !property.is_null() && self.excludes(class, &property, context)? {
                    excluded = property;
                }
            }
            self.allowed = (copy(class), allowed, excluded);
        }
        let (_, allowed, excluded) = &self.allowed;
        if excluded.is_string() && excluded.str() == attribute.str() {
            return Ok(false);
        }
        let normalizer = &self.base.normalizer;
        let listed = allowed.bool() == Some(false)
            || allowed
                .array()
                .is_some_and(|names| names.values().any(|name| name.str() == attribute.str()));
        let format = &self.base.format;
        Ok(listed
            && scoped(
                normalizer,
                "isAllowedAttribute",
                vec![class, attribute, format, context],
            )?
            .bool()
                == Some(true))
    }

    // The options that the metadata adds for this attribute, or null. None
    // leaves the class to PHP.
    fn own(&self, class: &Zval, attribute: &Zval, context: &Zval) -> PhpResult<Option<Zval>> {
        let normalizer = &self.base.normalizer;
        let metadata = scoped(normalizer, "getAttributeMetadata", vec![class, attribute])?;
        if metadata.is_null() {
            return Ok(Some(Zval::null()));
        }
        if !is(&metadata, &[METADATA]) {
            return Ok(None);
        }
        let groups = scoped(normalizer, "getGroups", vec![context])?;
        let options = call(&metadata, c"getdenormalizationcontextforgroups", [groups])?;
        Ok(match empty(Some(&options)) {
            true => Some(Zval::null()),
            false => date_options(&options).then_some(options),
        })
    }

    // One row per constructor parameter. None leaves the class to PHP.
    fn parameters(&mut self, class: &str, entry: &ClassEntry) -> PhpResult<Option<Zval>> {
        let mut rows = Zval::new_array();
        // SAFETY: Zend owns the optional constructor of the linked class.
        let count = unsafe { entry.constructor.as_ref() }.map_or(0, |method| {
            // SAFETY: Every function starts with the common fields.
            unsafe { method.common.num_args }
        });
        if count == 0 {
            return Ok(Some(rows));
        }
        self.prepare()?;
        let context = copy(&self.context);
        let name = text(class)?;
        let converter = self
            .base
            .field("nameConverter")
            .map(copy)
            .unwrap_or_default();
        let constructor = call(&reflection(&name)?, c"getconstructor", [])?;
        let parameters = call(&constructor, c"getparameters", [])?;
        let Some(parameters) = parameters.array() else {
            return Ok(None);
        };
        for (position, parameter) in parameters.values().enumerate() {
            let truth =
                |method| Ok::<_, PhpException>(call(parameter, method, [])?.bool() == Some(true));
            let attribute = call(parameter, c"getname", [])?;
            if truth(c"ispassedbyreference")? || truth(c"isvariadic")? {
                return Ok(None);
            }
            let Some(own) = self.own(&name, &attribute, &context)? else {
                return Ok(None);
            };
            let key = if converter.is_null() {
                copy(&attribute)
            } else {
                let arguments = [
                    copy(&attribute),
                    copy(&name),
                    copy(&self.base.format),
                    copy(&context),
                ];
                match convert(&converter, c"normalize", arguments)? {
                    Some(key) => key,
                    None => return Ok(None),
                }
            };
            if !matches!(
                crate::registry::key(&key)?,
                ext_php_rs::types::ArrayKey::ZendString(_)
            ) || key.str() == Some("")
            {
                return Ok(None);
            }
            let optional = truth(c"isdefaultvalueavailable")?;
            let nulls = truth(c"allowsnull")?;
            let typed = truth(c"hastype")?;
            let default = if optional {
                literal(entry, position)
                    .then(|| call(parameter, c"getdefaultvalue", []))
                    .transpose()?
            } else {
                Some(Zval::null())
            };
            let allowed = self.allows(&name, &attribute, &context)?;
            let mut form = None;
            if allowed {
                let kind = scoped(&self.base.normalizer, "getType", vec![&name, &attribute])?;
                let declared = call(parameter, c"gettype", [])?;
                if kind.is_null() {
                    form = untyped(&declared, nulls)?;
                }
                let declared = if declared.is_null() {
                    String::new()
                } else {
                    call(&declared, c"__tostring", [])?
                        .string()
                        .unwrap_or_default()
                };
                if !kind.is_null() {
                    form = describe(kind)?.filter(|(kind, detail, _)| {
                        if *kind == UNION_OF && declared.contains('|') {
                            return members(&declared) == members(detail.str().unwrap_or_default());
                        }
                        let expected = if matches!(*kind, ARRAY | LIST | ANY_KEYS..=IN_ORDER) {
                            Some("array")
                        } else {
                            detail.str()
                        };
                        let declared = declared.strip_prefix('?').unwrap_or(&declared);
                        matches!(declared, "" | "mixed") || Some(declared) == expected
                    });
                }
            }
            let (kind, detail, nullable) = form.unwrap_or((UNSUPPORTED, Zval::null(), false));
            let mut row = row(kind, &attribute, detail, nullable, Zval::from(allowed), own)?;
            let values = crate::listener_array(&mut row)?;
            values.push(key)?;
            values.push(Zval::from(nulls))?;
            // Without a type, PHP reports the missing argument.
            // Null means that PHP must evaluate the default value each time.
            values.push(match default {
                Some(_) => Zval::from(optional || typed && nulls && !self.require),
                None => Zval::null(),
            })?;
            values.push(default.unwrap_or_default())?;
            crate::listener_array(&mut rows)?.push(row)?;
        }
        Ok(Some(rows))
    }

    fn extra(&self) -> bool {
        if let Some(extra) = self.extra {
            return extra;
        }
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
        let normalizer = &copy(&self.base.normalizer);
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
                let arguments = [copy(value), copy(&name), copy(&format), copy(&context)];
                convert(&converter, method, arguments)
            };
            let Some(converted) = convert(c"denormalize", key)? else {
                return Ok(None);
            };
            attribute = converted;
            if attribute.str() == key.str()
                && convert(c"normalize", &attribute)?.and_then(|name| name.string())
                    != attribute.string()
            {
                return Ok(None);
            }
        }
        if !attribute.is_string() {
            return Ok(None);
        }
        if !self.allows(&name, &attribute, &context)? {
            let excluded = &self.allowed.2;
            let excluded = excluded.is_string() && excluded.str() == attribute.str();
            let ignored = excluded || self.extra();
            return ignored
                .then(|| {
                    let none = Zval::null();
                    row(
                        IGNORED,
                        &attribute,
                        none,
                        false,
                        Zval::from(false),
                        Zval::null(),
                    )
                })
                .transpose();
        }
        // The row must not depend on the names of the callbacks.
        let mut common = copy(&context);
        drop(crate::registry::remove(&mut common, &text("callbacks")?)?);
        let declared = scoped(
            normalizer,
            "getAttributeForMetadata",
            vec![&name, &attribute, &common],
        )?;
        let Some(own) = self.own(&name, &declared, &context)? else {
            return Ok(None);
        };
        let direct = direct(entry, &attribute)
            && access::standard(&self.base.accessor, "writeInfoExtractor")
            && access::writes(&self.base.accessor, &name, &attribute, "property")?;
        let mut kind = scoped(normalizer, "getType", vec![&name, &attribute])?;
        if kind.is_null() {
            if self.ignored(entry, &attribute)
                && access::writes(&self.base.accessor, &name, &attribute, "none")?
            {
                let none = Zval::null();
                return row(IGNORED, &attribute, none, false, Zval::from(false), own).map(Some);
            }
            let target = self.target(direct, entry, &attribute, &context)?;
            return row(RAW, &attribute, Zval::null(), true, target, own).map(Some);
        }
        kind = scoped(
            normalizer,
            "adaptTypeToWriteTarget",
            vec![&kind, &name, &attribute, &context],
        )?;
        let Some((kind, detail, nullable)) = describe(kind)? else {
            return Ok(None);
        };
        let target = self.target(direct, entry, &attribute, &context)?;
        row(kind, &attribute, detail, nullable, target, own).map(Some)
    }

    fn target(
        &self,
        direct: bool,
        entry: &ClassEntry,
        attribute: &Zval,
        context: &Zval,
    ) -> PhpResult<Zval> {
        if direct {
            return Ok(Zval::from(true));
        }
        let (normalizer, accessor) = (&self.base.normalizer, &self.base.accessor);
        if !access::standard(accessor, "writeInfoExtractor") {
            return Ok(Zval::null());
        }
        writing::decide(
            normalizer,
            accessor,
            entry,
            attribute,
            &self.base.format,
            context,
        )
    }

    // Whether nothing in the class can write this attribute, usually the type
    // of a discriminator map. PHP asks the accessor and ignores its answer.
    fn ignored(&self, entry: &ClassEntry, attribute: &Zval) -> bool {
        const DYNAMIC: u32 = 1 << 15;
        let name = attribute.str().unwrap_or_default();
        name.bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || byte == b'_')
            && entry.ce_flags & DYNAMIC == 0
            && entry.__set.is_null()
            && entry.__call.is_null()
            && entry.properties_info.get(name).is_none()
            && !written_by_method(entry, name)
            && access::standard(&self.base.accessor, "writeInfoExtractor")
    }

    // Decide how to write a value before running any user code. None leaves
    // the whole object to PHP.
    fn step(&self, row: &[Zval], value: &Zval) -> Option<Step> {
        let value = value.dereference();
        let (kind, detail) = (row[0].long()?, row[2].str().unwrap_or_default());
        if kind == RAW {
            return (!self.filter || detail != "bool").then(|| Step::Keep(copy(value)));
        }
        if kind == ARGUMENT {
            let step = self.object_step(value, detail)?;
            return Some(Step::Argument(Box::new(step), row[3].bool() == Some(true)));
        }
        if value.is_null() && (row[3].bool() == Some(true)) {
            return Some(Step::Keep(Zval::null()));
        }
        let blank = value.str() == Some("");
        if blank && self.convert {
            match kind {
                // XML puts a single element in an array instead.
                ARRAY if !self.xml || detail == "mixed" => {
                    return Some(Step::Keep(Zval::new_array()));
                }
                LIST | ANY_KEYS..=IN_ORDER if !self.xml => {
                    return Some(Step::Keep(Zval::new_array()));
                }
                _ => {}
            }
        }
        if blank && self.markup && row[3].bool() == Some(true) {
            let null = match kind {
                SCALAR => !matches!(
                    (Scalar::parse(detail)?, self.filter),
                    (Scalar::Text | Scalar::Mixed, _) | (Scalar::Bool, true)
                ),
                OBJECTS => {
                    let normalizer = self.base.selected_in("denormalizerCache", detail)??;
                    // An enumeration can have an empty case.
                    if !is(normalizer, &[DATES]) {
                        return None;
                    }
                    true
                }
                _ => false,
            };
            if null {
                return Some(Step::Keep(Zval::null()));
            }
        }
        match kind {
            SCALAR => self.scalar(Scalar::parse(detail)?, value).map(Step::Keep),
            ARRAY | LIST => {
                let scalar = Scalar::parse(detail)?;
                let Some(items) = value.array() else {
                    if !self.xml || scalar == Scalar::Mixed {
                        return None;
                    }
                    let mut result = Zval::new_array();
                    let value = self.scalar(scalar, value)?;
                    crate::listener_array(&mut result).ok()?.push(value).ok()?;
                    return Some(Step::Keep(result));
                };
                if self.xml && scalar != Scalar::Mixed && !indexed(items) {
                    return None;
                }
                if (self.convert || self.filter || self.json) && scalar != Scalar::Mixed {
                    return self.scalars(items, scalar, kind == LIST, value);
                }
                let mut next = 0;
                visit(items, |entry| {
                    let ordered = entry.key.is_none() && entry.index == next;
                    next += 1;
                    (kind == ARRAY || ordered) && scalar.accepts(entry.value.dereference())
                })
                .then(|| Step::Keep(copy(value)))
            }
            OBJECTS => self.object_step(value, detail),
            UNION_OF => self.member(detail, value).map(Step::Keep),
            ANY_KEYS..=IN_ORDER => {
                if !self.arrays(detail) {
                    return None;
                }
                // XML does not distinguish one element from a list of one.
                if self.xml && !value.array().is_some_and(indexed) {
                    if kind == TEXT_KEYS || value.array().is_some_and(ZendHashTable::is_empty) {
                        return None;
                    }
                    let step = self.object_step(value, detail)?;
                    return Some(Step::Items(vec![(0_i64.into_zval(false).ok()?, step)]));
                }
                let items = value.array()?;
                let mut steps = Vec::with_capacity(items.len());
                visit(items, |entry| {
                    let accepted = match kind {
                        INT_KEYS => entry.key.is_none(),
                        TEXT_KEYS => entry.key.is_some(),
                        IN_ORDER => entry.key.is_none() && entry.index == steps.len() as u64,
                        _ => true,
                    };
                    let key = match entry.key {
                        Some(key) => key.as_str().ok().and_then(|key| text(key).ok()),
                        None => (entry.index as i64).into_zval(false).ok(),
                    };
                    let step = self.object_step(entry.value.dereference(), detail);
                    match (key, step) {
                        (Some(key), Some(step)) if accepted => {
                            steps.push((key, step));
                            true
                        }
                        _ => false,
                    }
                })
                .then_some(Step::Items(steps))
            }
            _ => None,
        }
    }

    // A value of one of these types. PHP converts the others in its own order.
    fn member(&self, names: &str, value: &Zval) -> Option<Zval> {
        if self.markup || self.convert && value.is_string() || self.filter {
            return None;
        }
        let accepted = |scalar: Scalar| scalar.accepts(value);
        if names.split('|').filter_map(Scalar::parse).any(accepted) {
            return Some(copy(value));
        }
        let float = names.split('|').any(|name| name == "float");
        float.then(|| self.scalar(Scalar::Float, value)).flatten()
    }

    // The value in the type of the attribute, or None if PHP must decide.
    // The types that an error names, and the one of the value, if PHP only compares
    // the type of this value.
    fn wrong(&self, row: &[Zval], value: &Zval) -> Option<(Vec<String>, &'static str)> {
        const ENFORCEMENT: &str = "disable_type_enforcement";
        let value = value.dereference();
        let (detail, nullable) = (row[2].str()?, row[3].bool()?);
        let scalar = Scalar::parse(detail).filter(|scalar| *scalar != Scalar::Mixed)?;
        let given = match () {
            () if value.is_null() && !nullable => "null",
            () if value.is_bool() => "bool",
            () if value.is_long() => "int",
            () if value.is_double() => "float",
            () if value.is_string() => "string",
            () if value.is_array() => "array",
            () => return None,
        };
        let filtered = self.filter && scalar == Scalar::Bool;
        if row[0].long() != Some(SCALAR) || self.markup || self.convert || filtered {
            return None;
        }
        let option = |options: &Zval| options.array()?.get(ENFORCEMENT).map(copy);
        let free = option(&self.context)
            .filter(|free| !free.is_null())
            .or_else(|| option(self.base.field("defaultContext")?));
        if free.is_some_and(|free| !free.is_null() && free.bool() != Some(false)) {
            return None;
        }
        let mut types = vec![detail.to_owned()];
        if nullable {
            types.push("null".to_owned());
            types.sort_unstable();
        }
        Some((types, given))
    }

    fn scalar(&self, scalar: Scalar, value: &Zval) -> Option<Zval> {
        if scalar.accepts(value) {
            return Some(copy(value));
        }
        match (scalar, value.str()) {
            (Scalar::Float, None) if self.json || self.xml => {
                value.long().map(|value| Zval::from(value as f64))
            }
            (Scalar::Text, None) if self.xml => text(&value.long()?.to_string()).ok(),
            (Scalar::Int, Some(value)) if self.convert => {
                let digits = value.strip_prefix('-').unwrap_or(value);
                if !digits.bytes().all(|byte| byte.is_ascii_digit()) {
                    return None;
                }
                value.parse::<i64>().ok()?.into_zval(false).ok()
            }
            (Scalar::Float, Some(value)) if self.convert => {
                let digits = value.strip_prefix('-').unwrap_or(value);
                let plain = |byte: u8| byte.is_ascii_digit() || byte == b'.';
                if !digits.bytes().all(plain) {
                    return None;
                }
                value.parse::<f64>().ok().map(Zval::from)
            }
            (Scalar::Bool, Some(value)) => {
                let known = |names: &[&str]| {
                    names.iter().any(|name| {
                        if self.filter {
                            name.eq_ignore_ascii_case(value)
                        } else {
                            *name == value
                        }
                    })
                };
                if !self.convert && !self.filter {
                    None
                } else if known(&["1", "true"]) || self.filter && known(&["on", "yes"]) {
                    Some(Zval::from(true))
                } else if known(&["0", "false"]) || self.filter && known(&["off", "no", ""]) {
                    Some(Zval::from(false))
                } else {
                    None
                }
            }
            (Scalar::Bool, None) if self.filter => match value.long()? {
                0 => Some(Zval::from(false)),
                1 => Some(Zval::from(true)),
                _ => None,
            },
            _ => None,
        }
    }

    fn scalars(
        &self,
        items: &ZendHashTable,
        scalar: Scalar,
        list: bool,
        value: &Zval,
    ) -> Option<Step> {
        let mut same = true;
        let mut next = 0;
        let valid = visit(items, |entry| {
            let ordered = entry.key.is_none() && entry.index == next;
            next += 1;
            let value = entry.value.dereference();
            let accepted = scalar.accepts(value);
            same &= accepted;
            // Do not copy a list that PHP refuses. A text is only read once.
            let known = accepted || self.convert || self.scalar(scalar, value).is_some();
            known && (ordered || !list)
        });
        if !valid {
            return None;
        }
        if same {
            return Some(Step::Keep(copy(value)));
        }
        let mut result = Zval::new_array();
        for (key, value) in items.iter() {
            let key = crate::subscriber::event_name(key).ok()?;
            let value = self.scalar(scalar, value.dereference())?;
            insert(&mut result, &key, value).ok()?;
        }
        Some(Step::Keep(result))
    }

    fn object_step(&self, value: &Zval, class: &str) -> Option<Step> {
        if value.is_object() {
            return None;
        }
        let normalizer = self.base.selected_in("denormalizerCache", class)??;
        if is(
            normalizer,
            &[
                DATES,
                ENUMS,
                r"Symfony\Component\Serializer\Normalizer\UidNormalizer",
            ],
        ) {
            return Some(Step::Builtin(
                copy(value),
                class.to_owned(),
                copy(normalizer),
            ));
        }
        (value.is_array() && same(normalizer, &self.base.normalizer))
            .then(|| Step::Nested(copy(value), class.to_owned()))
    }

    // Whether the serializer gives arrays of this class to ArrayDenormalizer.
    fn arrays(&self, class: &str) -> bool {
        const ARRAYS: &str = r"Symfony\Component\Serializer\Normalizer\ArrayDenormalizer";
        self.base
            .first_in("denormalizerCache", &format!("{class}[]"))
            .is_some_and(|(normalizer, _)| {
                is(normalizer, &[ARRAYS])
                    && declared_field(normalizer, ARRAYS, "denormalizer")
                        .is_some_and(|serializer| same(serializer, &self.base.serializer))
            })
    }

    fn apply(&mut self, data: &Zval, class: &str) -> PhpResult<Option<Zval>> {
        self.find_and_apply(data, class, None)
    }

    fn find_and_apply(
        &mut self,
        data: &Zval,
        class: &str,
        parent: Option<&str>,
    ) -> PhpResult<Option<Zval>> {
        let key = plan_key(class, parent, &self.base.options.groups);
        let plan = stored(&self.base.normalizer, &key);
        self.apply_to(data, class, parent, &key, plan)
    }

    fn apply_to(
        &mut self,
        data: &Zval,
        class: &str,
        parent: Option<&str>,
        key: &str,
        plan: Option<Zval>,
    ) -> PhpResult<Option<Zval>> {
        let Some(entries) = data.array().filter(|_| self.depth < DEPTH) else {
            return Ok(None);
        };
        let key = text(key)?;
        let known = self.class_plan(class, parent, &key, plan)?;
        let Some(rows) = known.array() else {
            return Ok(None);
        };
        let target = self.target.take();
        if let Some(map) = packed(rows) {
            // The class of an existing object replaces the map.
            if target.is_some() {
                return Ok(None);
            }
            return match mapped(map, entries) {
                Some(mapped) => self.find_and_apply(data, &mapped, Some(class)),
                None => Ok(None),
            };
        }
        let Some(entry) = ClassEntry::try_find(class) else {
            return Ok(None);
        };
        let parameters = rows.get("").map(copy).unwrap_or_default();
        let paths = rows.get_index(0).map(copy).unwrap_or_default();
        drop(known);
        let mut parameters = parameters.array().and_then(packed).unwrap_or_default();
        if target.is_some() {
            // Every value is written, also those of the constructor.
            parameters = &[];
        }
        let gathered = match paths.array().and_then(packed) {
            Some(paths) => {
                let Some((mut first, rest)) = gather(data, paths)? else {
                    return Ok(None);
                };
                // PHP reports a missing argument.
                let missing = |row: &Zval| {
                    let row = row.array().and_then(packed).unwrap_or_default();
                    row.len() == 10
                        && self.argument(class, &row[6]).is_none()
                        && row[8].bool() == Some(false)
                        && [&first, &rest]
                            .iter()
                            .all(|values| find_key(values, &row[6]).is_none())
                };
                if !self.collect && parameters.iter().any(missing) || !append(&mut first, &rest)? {
                    return Ok(None);
                }
                first
            }
            None => Zval::null(),
        };
        let entries = gathered.array().unwrap_or(entries);
        let name = text(class)?;
        let mut arguments = Vec::with_capacity(parameters.len());
        // The arguments by name, once one of them is missing.
        let mut named = None;
        for (position, row) in parameters.iter().enumerate() {
            let Some(row) = row.array().and_then(packed).filter(|row| row.len() == 10) else {
                return Ok(None);
            };
            let provided = row[4].bool() == Some(true);
            let value = lookup_string(entries, &row[6]).filter(|_| provided);
            let given = match value {
                Some(_) => None,
                None => self.argument(class, &row[6]),
            };
            let step = match value {
                None if given.is_some() => given.map(Step::Keep),
                // PHP evaluates it at this point, each time.
                None if row[8].is_null() => Some(Step::Default(copy(&name), position)),
                Some(value) if value.is_null() && row[7].bool() == Some(true) => {
                    Some(Step::Keep(Zval::null()))
                }
                Some(value) if value.is_null() => None,
                Some(value) => self.step(row, value),
                None if row[8].bool() == Some(true) => Some(Step::Keep(copy(&row[9]))),
                None => None,
            };
            let step = match (step, value) {
                (Some(step), _) => step,
                (None, Some(value)) if row[0].long() > Some(IGNORED) => {
                    // The arguments before this one are already prepared.
                    let prepared = parameters[..position]
                        .iter()
                        .filter_map(|row| lookup_string(entries, row.array()?.get_index(6)?));
                    let prepared = prepared.map(weight).sum::<usize>() + weight(value);
                    if !self.collect && !few(entries, 0, prepared) {
                        return Ok(None);
                    }
                    match self.wrong(row, value) {
                        Some((types, given)) => Step::Wrong(copy(&name), types, given),
                        None => Step::Parameter(copy(value), copy(&name), position),
                    }
                }
                (None, None) if self.collect => {
                    named = Some(Zval::new_array());
                    Step::Missing(copy(&name), position)
                }
                _ => return Ok(None),
            };
            let mut called = value.is_some_and(|value| !value.is_null())
                && self.callbacks
                && has_callback(&self.context, &row[1]);
            let step = match (step, value) {
                // PHP does not call it if the object becomes null.
                (Step::Argument(..), Some(value)) if called => {
                    Step::Parameter(copy(value), copy(&name), position)
                }
                (step, _) => step,
            };
            // PHP calls it for the values that it reads.
            called &= !matches!(step, Step::Parameter(..));
            // An invalid argument reaches the constructor unchanged.
            let raw = value.map(copy).unwrap_or_default();
            arguments.push((copy(&row[1]), step, copy(&row[5]), raw, called));
        }
        let Some(writes) = self.writes(&key, entry, entries, parameters)? else {
            return Ok(None);
        };
        if let Some(object) = target {
            return self.write(&object, entry, writes).map(|()| Some(object));
        }
        let errors = self.errors();
        let mut values = Vec::with_capacity(arguments.len());
        for (attribute, step, own, raw, called) in arguments {
            let missing = matches!(step, Step::Missing(..));
            let default = matches!(step, Step::Default(..));
            let mut value = self.run(&attribute, &own, step);
            if called {
                value = value.and_then(|value| self.callback(entry, &attribute, &own, value));
            }
            let value = if default {
                value?
            } else {
                self.caught(value)?.unwrap_or(raw)
            };
            match &mut named {
                Some(_) if missing => {}
                Some(named) => insert(named, &attribute, value)?,
                None => values.push(value),
            }
        }
        let created = match named {
            // PHP reads the given arguments before it reports the missing one.
            Some(named) => call(&reflection(&name)?, c"newinstanceargs", [named]),
            None => create(entry, &mut values),
        };
        let created = match created {
            Err(error) if self.collect => {
                self.refused(entry, error, errors)?;
                None
            }
            result => Some(result?),
        };
        if let Some(object) = created {
            return self.write(&object, entry, writes).map(|()| Some(object));
        }
        // PHP also writes the arguments of a refused constructor as properties.
        let object = blank(entry)?;
        match self.writes(&key, entry, entries, &[])? {
            Some(writes) => self.write(&object, entry, writes)?,
            None => return self.populate(data, class, object).map(Some),
        }
        Ok(Some(object))
    }

    // The values that are not arguments of the constructor. None leaves the
    // object to PHP.
    fn writes(
        &mut self,
        plan: &Zval,
        entry: &ClassEntry,
        entries: &ZendHashTable,
        parameters: &[Zval],
    ) -> PhpResult<Option<Vec<Write>>> {
        let class = entry.name().unwrap_or_default();
        let mut writes = Vec::with_capacity(entries.len());
        for (position, (key, value)) in entries.iter().enumerate() {
            let key = crate::subscriber::event_name(key)?;
            if !key.is_string() || key.str() == Some("") {
                return Ok(None);
            }
            let consumed = parameters.iter().filter_map(Zval::array).any(|row| {
                row.get_index(4).and_then(Zval::bool) == Some(true)
                    && row.get_index(6).and_then(Zval::str) == key.str()
            });
            if consumed {
                continue;
            }
            let Ok(row) = self.row(plan, class, entry, &key) else {
                // PHP reports a wrong mapping after it has created the object.
                drop(caught()?);
                return Ok(None);
            };
            let Some(row) = row.array().and_then(packed).filter(|row| row.len() == 6) else {
                return Ok(None);
            };
            let ignored = row[0].long() == Some(IGNORED);
            if self.callbacks
                && (self.ambiguous(&row[1], &row[5])
                    // PHP also calls it for a property that nothing can write.
                    || ignored && has_callback(&self.context, &row[1]))
            {
                return Ok(None);
            }
            if ignored {
                continue;
            }
            let step = match self.step(row, value) {
                Some(step) => step,
                // Without the collection, PHP usually stops at this value.
                None if !self.collect && !few(entries, position + 1, 0) => return Ok(None),
                None => match self.wrong(row, value) {
                    Some((types, given)) => Step::Wrong(text(class)?, types, given),
                    None => Step::Property(copy(value.dereference()), text(class)?),
                },
            };
            writes.push(Write {
                attribute: copy(&row[1]),
                target: copy(&row[4]),
                step,
                own: copy(&row[5]),
                typed: row[0].long() != Some(RAW),
            });
        }
        Ok(Some(writes))
    }

    // The argument that the context gives in place of a missing one.
    fn argument(&self, class: &str, key: &Zval) -> Option<Zval> {
        if !self.defaults {
            return None;
        }
        let classes = find_bytes(self.context.array()?, ARGUMENTS.as_bytes())?;
        let values = find_bytes(classes.dereference().array()?, class.as_bytes())?;
        lookup_string(values.dereference().array()?, key).map(copy)
    }

    // The value that the callback of an attribute returns.
    #[cold]
    #[inline(never)]
    fn callback(
        &mut self,
        entry: &ClassEntry,
        attribute: &Zval,
        own: &Zval,
        value: Zval,
    ) -> PhpResult<Zval> {
        let context = self.attribute_context(attribute, own, false)?;
        let class = text(entry.name().unwrap_or_default())?;
        attributes::callback(
            &self.base.normalizer,
            [&value, &class, attribute, &self.base.format, &context],
        )
    }

    // Whether PHP could find the callback of this property under another
    // spelling, or other options with this one.
    #[cold]
    #[inline(never)]
    fn ambiguous(&self, attribute: &Zval, own: &Zval) -> bool {
        if has_callback(&self.context, attribute) {
            return !own.is_null();
        }
        let fold = |name: &str| name.replace(['_', ' '], "").to_ascii_lowercase();
        let name = fold(attribute.str().unwrap_or_default());
        let callbacks = entry(&self.context, "callbacks").and_then(Zval::array);
        callbacks.is_some_and(|callbacks| {
            !visit(callbacks, |entry| {
                entry
                    .key
                    .and_then(|key| key.as_str().ok())
                    .is_none_or(|key| fold(key) != name)
            })
        })
    }

    fn write(&mut self, object: &Zval, entry: &ClassEntry, writes: Vec<Write>) -> PhpResult {
        for write in writes {
            if self.deep {
                self.current = match write.typed {
                    true => self.current(object, &write)?,
                    false => None,
                };
            }
            let value = self.run(&write.attribute, &write.own, write.step);
            let Some(mut value) = self.caught(value)? else {
                continue;
            };
            if self.callbacks && has_callback(&self.context, &write.attribute) {
                value = self.callback(entry, &write.attribute, &write.own, value)?;
            }
            let direct = write.target.bool() == Some(true);
            if direct && assign(object, &write.attribute, &value)? {
                continue;
            }
            if let Some(methods) = write.target.array().and_then(packed)
                && writing::supports(&value)
            {
                let attribute = write.attribute.str().unwrap_or_default();
                let result = writing::write(
                    &self.base.accessor,
                    object,
                    &write.attribute,
                    methods,
                    &value,
                    || self.path(attribute),
                );
                self.caught(result.map(|()| Zval::null()))?;
                continue;
            }
            let context = self.attribute_context(&write.attribute, &write.own, false)?;
            let result = scoped(
                &self.base.normalizer,
                "setAttributeValue",
                vec![
                    object,
                    &write.attribute,
                    &value,
                    &self.base.format,
                    &context,
                ],
            );
            self.caught(result)?;
        }
        Ok(())
    }

    // What PHP gives to the normalizer of an attribute. It reads every one.
    #[cold]
    #[inline(never)]
    fn current(&self, object: &Zval, write: &Write) -> PhpResult<Option<Zval>> {
        let direct = write.target.bool() == Some(true);
        if direct && matches!(write.step, Step::Keep(_)) {
            return Ok(None);
        }
        let accessor = &self.base.accessor;
        if let Some(value) = crate::property_access::peek(accessor, object, &write.attribute) {
            return Ok(Some(value));
        }
        // PHP knows the type without this getter.
        let class = text(
            object
                .object()
                .and_then(|object| object.get_class_entry().name())
                .unwrap_or_default(),
        )?;
        let property = self.type_property(&class)?;
        if property.is_string() && property.str() == write.attribute.str() {
            return Ok(None);
        }
        let error = match call(
            accessor,
            c"getvalue",
            [copy(object), copy(&write.attribute)],
        ) {
            Err(error) => error,
            value => return value.map(Some),
        };
        if let Err(error) = thrown(NO_PROPERTY, error) {
            thrown(UNINITIALIZED, error)?;
        }
        Ok(None)
    }

    fn populate(&mut self, data: &Zval, class: &str, object: Zval) -> PhpResult<Zval> {
        let mut context = copy(&self.context);
        put(&mut context, "object_to_populate", object)?;
        call(
            &self.base.normalizer,
            c"denormalize",
            [copy(data), text(class)?, copy(&self.base.format), context],
        )
    }

    fn errors(&self) -> usize {
        self.context
            .array()
            .and_then(|context| context.get(ERRORS))
            .and_then(|errors| errors.dereference().array())
            .map_or(0, ZendHashTable::len)
    }

    fn report(&mut self, error: Zval) -> PhpResult {
        let mut errors = crate::registry::entry_reference(&mut self.context, &text(ERRORS)?)?;
        crate::listener_array(&mut errors)?.push(error)?;
        Ok(())
    }

    // Without a value, the error is in the list and the next attribute follows.
    fn caught(&mut self, result: PhpResult<Zval>) -> PhpResult<Option<Zval>> {
        match result {
            Err(error) if self.collect => {
                self.report(thrown(INVALID, error)?)?;
                Ok(None)
            }
            result => result.map(Some),
        }
    }

    // The same error as validateAndDenormalize().
    fn mismatch(
        &self,
        attribute: &Zval,
        class: &Zval,
        types: &[String],
        given: &str,
    ) -> PhpResult<Zval> {
        let attribute = attribute.str().unwrap_or_default();
        let message = format!(
            "The type of the \"{attribute}\" attribute for class \"{}\" must be one of \"{}\" (\"{given}\" given).",
            class.str().unwrap_or_default(),
            types.join("\", \""),
        );
        let class = ClassEntry::try_find(INVALID)
            .ok_or_else(|| PhpException::from("Missing serializer exception."))?;
        let error = ZendObject::new(class).into_zval(false)?;
        let arguments = [
            text(&message)?,
            0_i64.into_zval(false)?,
            Zval::null(),
            text(given)?,
            types.to_vec().into_zval(false)?,
            text(&self.path(attribute))?,
            Zval::from(false),
        ];
        call(&error, c"__construct", arguments)?;
        ext_php_rs::exception::throw_object(error)?;
        Err(PhpException::from(message))
    }

    // The path of an attribute of the current object.
    fn path(&self, attribute: &str) -> String {
        let path = self.context.array().and_then(|context| context.get(PATH));
        match path.and_then(|path| path.dereference().str()) {
            Some(path) if !matches!(path, "" | "0") => format!("{path}.{attribute}"),
            _ => attribute.to_owned(),
        }
    }

    // The constructor refused its arguments. Report it unless one of them is
    // already in the list.
    fn refused(
        &mut self,
        entry: &'static ClassEntry,
        error: PhpException,
        errors: usize,
    ) -> PhpResult {
        let error = thrown("TypeError", error)?;
        if self.errors() == errors {
            let message = call(&error, c"getmessage", [])?;
            let message = format!(
                "Failed to create an instance of \"{}\" from constructor: {}",
                entry.name().unwrap_or_default(),
                message.string().unwrap_or_default()
            );
            let types = vec!["unknown".to_owned()];
            let report = unexpected(&message, types, &self.context, false, &error)?;
            self.report(report)?;
        }
        Ok(())
    }

    // The error of validateAndDenormalize() has its exact message and types.
    fn php(&mut self, attribute: &Zval, own: &Zval, step: Step) -> PhpResult<Zval> {
        let context = self.attribute_context(attribute, own, false)?;
        let normalizer = &self.base.normalizer;
        let format = &self.base.format;
        match step {
            Step::Property(value, class) => {
                let kind = scoped(normalizer, "getType", vec![&class, attribute])?;
                let kind = scoped(
                    normalizer,
                    "adaptTypeToWriteTarget",
                    vec![&kind, &class, attribute, &context],
                )?;
                scoped(
                    normalizer,
                    "validateAndDenormalize",
                    vec![&kind, &class, attribute, &value, format, &context],
                )
            }
            Step::Parameter(value, class, position) => {
                let class = reflection(&class)?;
                let parameter = parameter(&class, position)?;
                scoped(
                    normalizer,
                    "denormalizeParameter",
                    vec![&class, &parameter, attribute, &value, &context, format],
                )
            }
            Step::Default(class, position) => {
                let parameter = parameter(&reflection(&class)?, position)?;
                call(&parameter, c"getdefaultvalue", [])
            }
            Step::Missing(class, position) => {
                let parameter = parameter(&reflection(&class)?, position)?;
                let kind = call(&parameter, c"gettype", [])?;
                let mut names = Vec::new();
                if is(&kind, &["ReflectionUnionType"]) {
                    let kinds = call(&kind, c"gettypes", [])?;
                    for kind in kinds.array().into_iter().flat_map(ZendHashTable::values) {
                        names.extend(call(kind, c"__tostring", [])?.string());
                    }
                } else if kind.is_null() {
                    names.push("unknown".to_owned());
                } else {
                    names.extend(call(&kind, c"__tostring", [])?.string());
                }
                let message = format!(
                    "Failed to create object because the class misses the \"{}\" property.",
                    attribute.str().unwrap_or_default()
                );
                let error = unexpected(&message, names, &context, true, &Zval::null())?;
                self.report(error)?;
                Ok(Zval::null())
            }
            step => self.run(attribute, own, step),
        }
    }

    fn run(&mut self, attribute: &Zval, own: &Zval, step: Step) -> PhpResult<Zval> {
        match step {
            Step::Keep(value) => Ok(value),
            Step::Items(items) => {
                let mut result = Zval::new_array();
                if items.is_empty() {
                    return Ok(result);
                }
                let shared = self.attribute_context(attribute, own, true)?;
                let path = shared
                    .array()
                    .and_then(|context| context.get(PATH))
                    .and_then(Zval::string)
                    .unwrap_or_default();
                for (key, step) in items {
                    let mut context = copy(&shared);
                    let name = match key.long() {
                        Some(index) => index.to_string(),
                        None => key.string().unwrap_or_default(),
                    };
                    put(&mut context, PATH, text(&format!("{path}[{name}]"))?)?;
                    let value = self.object(step, context)?;
                    insert(&mut result, &key, value)?;
                }
                Ok(result)
            }
            Step::Wrong(class, types, given) => self.mismatch(attribute, &class, &types, given),
            step @ (Step::Property(..)
            | Step::Parameter(..)
            | Step::Missing(..)
            | Step::Default(..)) => self.php(attribute, own, step),
            Step::Argument(step, nulls) => {
                let error = match self.run(attribute, own, *step) {
                    Err(error) => error,
                    result => return result,
                };
                let error = if nulls {
                    match thrown(MISSING, error) {
                        Ok(_) => return Ok(Zval::null()),
                        Err(error) => error,
                    }
                } else {
                    error
                };
                let previous = thrown("ReflectionException", error)?;
                Err(unknown_class(attribute, previous)?)
            }
            step => {
                if let Step::Builtin(value, class, normalizer) = &step
                    && let Some(value) = self.builtin(own, value, class, normalizer)
                {
                    return Ok(value);
                }
                let nested = matches!(step, Step::Nested(..));
                let context = self.attribute_context(attribute, own, nested)?;
                self.object(step, context)
            }
        }
    }

    // The object for a valid value. PHP reads the others again, for their errors.
    fn builtin(&self, own: &Zval, value: &Zval, class: &str, normalizer: &Zval) -> Option<Zval> {
        if is(normalizer, &[ENUMS]) {
            return case(class, value);
        }
        // The characters that trim() removes.
        let space = |byte: u8| matches!(byte, b' ' | b'\t' | b'\n' | b'\r' | 0 | 11);
        if !is(normalizer, &[DATES]) || value.str()?.bytes().all(space) {
            return None;
        }
        let defaults = date_defaults(normalizer)?.array()?;
        // An option of the attribute replaces the one of the context.
        let given = |name: &str| {
            [own, &self.context]
                .into_iter()
                .find_map(|options| find_bytes(options.array()?, name.as_bytes()))
                .filter(|value| !value.is_null())
        };
        let option = |name: &str| given(name).or_else(|| find_bytes(defaults, name.as_bytes()));
        if option("datetime_timezone").is_some_and(|zone| !zone.is_null()) {
            return None;
        }
        date::read(value, option("datetime_format")?, class)
    }

    fn object(&mut self, step: Step, context: Zval) -> PhpResult<Zval> {
        if let Step::Builtin(value, class, normalizer) = &step
            && let Some(value) = self.builtin(&context, value, class, normalizer)
        {
            return Ok(value);
        }
        match step {
            Step::Builtin(value, class, normalizer) => call(
                &normalizer,
                c"denormalize",
                [value, text(&class)?, copy(&self.base.format), context],
            ),
            Step::Nested(value, class) => self.nested(value, &class, context),
            step => self.run(&Zval::null(), &Zval::null(), step),
        }
    }

    fn nested(&mut self, value: Zval, class: &str, context: Zval) -> PhpResult<Zval> {
        let mut inner = copy(&context);
        let current = self.current.take();
        if self.deep {
            let target = entry(&context, POPULATE).filter(|target| target.is_object());
            // PHP chooses the class of the other objects.
            if target.is_some_and(|target| !plain(target, class)) {
                let result = self.delegate(value, class, context);
                self.current = current;
                return result;
            }
            self.target = target.map(copy);
            drop(crate::registry::remove(&mut inner, &text(POPULATE)?)?);
        }
        let parent = std::mem::replace(&mut self.context, inner);
        let level = self.base.options.attributes.take();
        let limited = level.is_some();
        if limited {
            // The same class can have other attributes at this level.
            self.allowed = Default::default();
            let chosen = entry(&context, ATTRIBUTES).map(copy);
            self.base.options.select(chosen.unwrap_or_default());
        }
        self.depth += 1;
        let result = self.apply(&value, class);
        self.depth -= 1;
        self.target = None;
        self.current = current;
        self.context = parent;
        if limited {
            self.allowed = Default::default();
            self.base.options.restore(level);
        }
        if let Some(object) = result? {
            return Ok(object);
        }
        self.delegate(value, class, context)
    }

    fn delegate(&self, value: Zval, class: &str, context: Zval) -> PhpResult<Zval> {
        call(
            &self.base.serializer,
            c"denormalize",
            [value, text(class)?, copy(&self.base.format), context],
        )
    }
}

// The values at these paths, under the keys of their attributes, and the other
// values. None leaves an unusual value on a path to PHP.
fn gather(data: &Zval, paths: &[Zval]) -> PhpResult<Option<(Zval, Zval)>> {
    let mut rest = copy(data);
    let mut first = Zval::null();
    for [key, path] in paths.as_chunks::<2>().0 {
        let path = path.array().and_then(packed).unwrap_or_default();
        let value = match reach(&rest, path) {
            Some(Some(value)) => copy(value),
            Some(None) => continue,
            None => return Ok(None),
        };
        if first.is_null() {
            first = array_of(rest.array().map_or(0, ZendHashTable::len));
        }
        insert(&mut first, key, value)?;
        prune(&mut rest, path)?;
    }
    if first.is_null() {
        first = array_of(rest.array().map_or(0, ZendHashTable::len));
    }
    Ok(Some((first, rest)))
}

// Whether something else than an array is on the first path of a class. This
// is only a shortcut for gather().
fn blocked(plan: &Zval, data: &Zval) -> bool {
    plan.array()
        .and_then(|rows| rows.get_index(0)?.array()?.get_index(1)?.array())
        .and_then(packed)
        .is_some_and(|path| reach(data, path).is_none())
}

// Add the entries whose key is still free. PHP handles the integer keys.
fn append(first: &mut Zval, rest: &Zval) -> PhpResult<bool> {
    let table = crate::listener_array(first)?;
    Ok(rest.array().is_none_or(|rest| {
        visit(rest, |entry| {
            let Some(key) = entry.key else {
                return false;
            };
            let mut value = copy(entry.value);
            // SAFETY: The array is not shared. A free key takes over the value.
            let added =
                unsafe { zend_hash_add(table, std::ptr::from_ref(key).cast_mut(), &raw mut value) };
            if !added.is_null() {
                std::mem::forget(value);
            }
            true
        })
    }))
}

fn find_key<'a>(values: &'a Zval, key: &Zval) -> Option<&'a Zval> {
    lookup_string(values.array()?, key)
}

// The value at a path, if it exists. None means that something else than an
// array is in the way.
fn reach<'a>(data: &'a Zval, path: &[Zval]) -> Option<Option<&'a Zval>> {
    let mut current = data;
    for key in path {
        // PHP would write into a reference.
        let array = current.array().filter(|_| !current.is_reference())?;
        // SAFETY: The table owns the slot, and no PHP code runs.
        match unsafe { symfony_zend_bag_find(array, key).as_ref() } {
            Some(slot) => current = slot,
            None => return Some(None),
        }
    }
    Some(Some(current))
}

// Remove a value and the arrays that it leaves empty. Return whether the
// target is empty.
fn prune(target: &mut Zval, path: &[Zval]) -> PhpResult<bool> {
    let [key, rest @ ..] = path else {
        return Ok(true);
    };
    let table = crate::listener_array(target)?;
    if !rest.is_empty()
        && let Some(child) = table.get_mut(crate::registry::key(key)?)
        && !prune(child, rest)?
    {
        return Ok(false);
    }
    drop(table.remove(crate::registry::key(key)?));
    Ok(table.is_empty())
}

// How many steps a value needs. The nested values wait until they are read.
fn weight(value: &Zval) -> usize {
    1 + value.array().map_or(0, ZendHashTable::len)
}

// Whether the entries from a position need few steps, besides the prepared ones.
fn few(entries: &ZendHashTable, from: usize, prepared: usize) -> bool {
    let limit = AFTER_ERROR + prepared;
    if entries.len() - from > limit {
        return false;
    }
    let mut position = 0;
    let mut steps = 0;
    visit(entries, |entry| {
        if position >= from {
            steps += weight(entry.value.dereference());
        }
        position += 1;
        steps <= limit
    })
}

fn unexpected(
    message: &str,
    types: Vec<String>,
    context: &Zval,
    readable: bool,
    previous: &Zval,
) -> PhpResult<Zval> {
    let path = context.array().and_then(|context| context.get(PATH));
    let path = path.map(copy).unwrap_or_default();
    let factory = Function::try_from_method(INVALID, "createForUnexpectedDataType")
        .ok_or_else(|| PhpException::from("Missing serializer exception."))?;
    let null = Zval::null();
    let arguments: Vec<&dyn ext_php_rs::convert::IntoZvalDyn> =
        vec![&message, &null, &types, &path, &readable, &0_i64, previous];
    Ok(factory.try_call(arguments)?)
}

fn parameter(class: &Zval, position: usize) -> PhpResult<Zval> {
    let constructor = call(class, c"getconstructor", [])?;
    let parameters = call(&constructor, c"getparameters", [])?;
    parameters
        .array()
        .and_then(|parameters| parameters.get_index(position as i64))
        .map(copy)
        .ok_or_else(|| PhpException::from("Missing constructor parameter."))
}

fn reflection(class: &Zval) -> PhpResult<Zval> {
    let reflection = ClassEntry::try_find("ReflectionClass")
        .ok_or_else(|| PhpException::from("Missing reflection."))?;
    let reflection = ZendObject::new(reflection).into_zval(false)?;
    call(&reflection, c"__construct", [copy(class)])?;
    Ok(reflection)
}

// The class that the map chooses. PHP reports the missing and wrong types.
fn mapped(map: &[Zval], entries: &ZendHashTable) -> Option<String> {
    let [key, property, default, classes] = map else {
        return None;
    };
    let find = |name| lookup_string(entries, name).filter(|value| !value.is_null());
    let kind = match (find(key), find(property)) {
        (Some(kind), _) => kind,
        // PHP triggers a deprecation for this key.
        (None, Some(_)) => return None,
        (None, None) => default,
    };
    kind.str()?;
    lookup_string(classes.array()?, kind)?.string()
}

// The sorted types of a declaration, without null.
fn members(names: &str) -> Vec<&str> {
    let mut names: Vec<_> = names.split('|').filter(|name| *name != "null").collect();
    names.sort_unstable();
    names
}

// Whether the first key is an integer.
fn indexed(items: &ZendHashTable) -> bool {
    let mut first = None;
    visit(items, |entry| {
        first = Some(entry.key.is_none());
        false
    });
    first == Some(true)
}

// Take the pending exception if it belongs to this class.
fn thrown(class: &str, error: PhpException) -> PhpResult<Zval> {
    let Some(exception) = caught()? else {
        return Err(error);
    };
    let expected = ClassEntry::try_find(class).is_some_and(|class| exception.instance_of(class));
    let exception = exception.into_zval(false)?;
    if expected {
        return Ok(exception);
    }
    ext_php_rs::exception::throw_object(exception)?;
    Err(error)
}

// How PHP reads a parameter when no extractor knows its type: it gives an object
// to the serializer, and the other values to the constructor.
fn untyped(declared: &Zval, nulls: bool) -> PhpResult<Option<(i64, Zval, bool)>> {
    if !is(declared, &["ReflectionNamedType"]) {
        return Ok(Some((RAW, Zval::null(), nulls)));
    }
    let name = call(declared, c"getname", [])?;
    if call(declared, c"isbuiltin", [])?.bool() == Some(true) {
        return Ok(Some((RAW, name, nulls)));
    }
    // The class may not be loaded yet. PHP also reports an unknown one.
    Ok(Some((ARGUMENT, name, nulls)))
}

// PHP hides the error of the reflection of a class behind this one.
fn unknown_class(attribute: &Zval, previous: Zval) -> PhpResult<PhpException> {
    const RUNTIME: &str = r"Symfony\Component\Serializer\Exception\RuntimeException";
    let message = format!(
        "Could not determine the class of the parameter \"{}\".",
        attribute.string().unwrap_or_default()
    );
    let class = ClassEntry::try_find(RUNTIME)
        .ok_or_else(|| PhpException::from("Missing serializer exception."))?;
    let error = ZendObject::new(class).into_zval(false)?;
    call(
        &error,
        c"__construct",
        [text(&message)?, 0_i64.into_zval(false)?, previous],
    )?;
    ext_php_rs::exception::throw_object(error)?;
    Ok(PhpException::from(message))
}

// The case of a backed enumeration for a value of its type.
fn case(class: &str, value: &Zval) -> Option<Zval> {
    let entry = ClassEntry::try_find(class).filter(|entry| entry.ce_flags & ENUM != 0)?;
    let backing = entry.enum_backing_type;
    let (number, text) = match (value.long(), value.zend_str()) {
        (Some(number), _) if backing == IS_LONG => (number, std::ptr::null_mut()),
        (_, Some(text)) if backing == IS_STRING => (0, std::ptr::from_ref(text).cast_mut()),
        _ => return None,
    };
    let mut found = std::ptr::null_mut();
    // SAFETY: The enumeration owns its cases. Zend only reads the text, and counts
    // this reference to the case.
    unsafe {
        zend_enum_get_case_by_value(
            &raw mut found,
            std::ptr::from_ref(entry).cast_mut(),
            number,
            text,
            true,
        );
        pending_exception().ok()?;
        let mut result = Zval::null();
        result.set_object(found.as_mut()?);
        Some(result)
    }
}

// The usual forms of a resolved type: its kind, detail and nullability.
fn describe(mut kind: Zval) -> PhpResult<Option<(i64, Zval, bool)>> {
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
        if !(label == "array" || label.starts_with("array<") || label.starts_with("list<")) {
            return Ok(None);
        }
        let list = call(&kind, c"islist", [])?.bool() == Some(true);
        let value = call(&kind, c"getcollectionvaluetype", [])?;
        if known(&value, "ObjectType") || known(&value, "BackedEnumType") {
            let keys = call(&kind, c"getcollectionkeytype", [])?;
            let keys = call(&keys, c"__tostring", [])?.string().unwrap_or_default();
            let kind = match keys.as_str() {
                _ if list => IN_ORDER,
                "int|string" | "string|int" | "mixed" => ANY_KEYS,
                "int" => INT_KEYS,
                "string" => TEXT_KEYS,
                _ => return Ok(None),
            };
            (kind, call(&value, c"getclassname", [])?)
        } else {
            let value = call(&value, c"__tostring", [])?
                .string()
                .unwrap_or_default();
            if Scalar::parse(&value).is_none() {
                return Ok(None);
            }
            (if list { LIST } else { ARRAY }, text(&value)?)
        }
    } else if known(&kind, "UnionType") {
        let scalar = |name| Scalar::parse(name).is_some_and(|scalar| scalar != Scalar::Mixed);
        if !label.split('|').all(scalar) {
            return Ok(None);
        }
        (UNION_OF, text(&label)?)
    } else if known(&kind, "ObjectType") || known(&kind, "BackedEnumType") {
        (OBJECTS, call(&kind, c"getclassname", [])?)
    } else {
        return Ok(None);
    };
    Ok(Some((kind, detail, nullable)))
}

/// Whether the default value of a parameter is written as a value, and not as an
/// expression that PHP evaluates for each call: it can create an object, load a
/// class or report a deprecated constant.
fn literal(entry: &ClassEntry, position: usize) -> bool {
    const RECV_INIT: u8 = 64;
    const CONSTANT_AST: u8 = 11;
    // SAFETY: The class owns its constructor and the instructions. PHP stores the
    // literals at a distance from the instruction on 64-bit systems.
    unsafe {
        let Some(method) = entry.constructor.as_ref() else {
            return false;
        };
        if u32::from(method.type_) != ZEND_USER_FUNCTION || method.op_array.opcodes.is_null() {
            return false;
        }
        let code =
            std::slice::from_raw_parts(method.op_array.opcodes, method.op_array.last as usize);
        code.iter()
            .find(|one| one.opcode == RECV_INIT && one.op1.num as usize == position + 1)
            .and_then(|one| {
                let distance = one.op2.constant.cast_signed() as isize;
                std::ptr::from_ref(one)
                    .byte_offset(distance)
                    .cast::<Zval>()
                    .as_ref()
            })
            .is_some_and(|value| value.u1.v.type_ != CONSTANT_AST)
    }
}

fn row(
    kind: i64,
    attribute: &Zval,
    detail: Zval,
    nullable: bool,
    target: Zval,
    own: Zval,
) -> PhpResult<Zval> {
    let mut row = Zval::new_array();
    let values = crate::listener_array(&mut row)?;
    for value in [
        kind.into_zval(false)?,
        copy(attribute),
        detail,
        Zval::from(nullable),
        target,
        own,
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
    info.flags & ZEND_ACC_PUBLIC != 0
        && info.flags & blocked == 0
        && info.hooks.is_null()
        && !written_by_method(entry, attribute.str().unwrap_or_default())
        && !access::renamed(entry, attribute.str().unwrap_or_default())
}

fn written_by_method(entry: &ClassEntry, attribute: &str) -> bool {
    let name = attribute.replace('_', "").to_ascii_lowercase();
    entry.function_table.iter().any(|(method, _)| {
        let method = method.to_string().replace('_', "").to_ascii_lowercase();
        method.starts_with("add") || method.ends_with(&name)
    })
}

// The first object of a class also resolves the constants in its defaults.
fn blank(entry: &ClassEntry) -> PhpResult<Zval> {
    let mut object = Zval::null();
    // SAFETY: The result is a valid empty value. Zend reports a failure with
    // an exception.
    unsafe { object_init_ex(&mut object, std::ptr::from_ref(entry).cast_mut()) };
    pending_exception()?;
    Ok(object)
}

fn create(entry: &'static ClassEntry, arguments: &mut [Zval]) -> PhpResult<Zval> {
    let mut result = blank(entry)?;
    // SAFETY: The caller owns one argument per parameter. The result owns the new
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
                arguments.len() as u32,
                arguments.as_mut_ptr(),
                std::ptr::null_mut(),
            );
        }
    }
    pending_exception()?;
    Ok(result)
}

// Whether PHP would convert this object to a string to write it. The attribute
// is the name of a declared property.
fn stringable(entry: &ClassEntry, attribute: &Zval, value: &Zval) -> bool {
    // SAFETY: A live object keeps its class, which owns the descriptors.
    unsafe {
        value
            .object()
            .and_then(|value| value.ce.as_ref())
            .is_some_and(|class| !class.__tostring.is_null())
            && attribute
                .str()
                .and_then(|name| entry.properties_info.get(name))
                .and_then(|info| info.ptr::<zend_property_info>()?.as_ref())
                .is_some_and(|info| {
                    info.type_.type_mask & (1 << IS_STRING | 1 << IS_OBJECT) == 1 << IS_STRING
                })
    }
}

// A write that Zend refuses leaves the property unchanged. PHP repeats it to
// report it.
fn assign(object: &Zval, attribute: &Zval, value: &Zval) -> PhpResult<bool> {
    let mut target = copy(object);
    if target
        .object()
        .is_some_and(|object| stringable(object.get_class_entry(), attribute, value))
    {
        // PHP handles what __toString() throws, and must be the only one to call it.
        return Ok(false);
    }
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
    let Some(error) = caught()? else {
        return Ok(false);
    };
    let ignored = ClassEntry::try_find(NO_PROPERTY).is_some_and(|class| error.instance_of(class));
    let error = error.into_zval(false)?;
    let refused = is(&error, &["TypeError"])
        && call(&error, c"getmessage", [])?
            .zend_str()
            .is_some_and(|message| message.as_bytes().starts_with(b"Cannot assign "));
    if refused || ignored {
        return Ok(ignored);
    }
    // PHP code has thrown it, such as an error handler or the destructor of
    // the previous value. It must not run again.
    ext_php_rs::exception::throw_object(error)?;
    pending_exception()?;
    Ok(false)
}

// Whether an object has exactly this class, and is neither lazy nor a proxy.
fn plain(object: &Zval, class: &str) -> bool {
    const PROXY: &str = r"Doctrine\Persistence\Proxy";
    object.object().is_some_and(|object| {
        let entry = object.get_class_entry();
        entry.name() == Some(class)
            && !object.is_lazy()
            && !entry
                .interfaces()
                .into_iter()
                .flatten()
                .any(|interface| interface.name() == Some(PROXY))
    })
}

// Null leaves the whole object to PHP, before any user code has run.
#[php_function]
pub fn symfony_rust_denormalize_object(
    normalizer: &Zval,
    data: &Zval,
    class: &Zval,
    format: &Zval,
    context: &Zval,
) -> PhpResult<Option<Zval>> {
    // PHP handles a class name that is not UTF-8.
    let Some(class) = class.str() else {
        return Ok(None);
    };
    let json = match format.str() {
        Some(format) => format.contains("json"),
        None => false,
    };
    let Some(choices) = context
        .array()
        .and_then(options)
        .filter(|_| data.is_array())
    else {
        return Ok(None);
    };
    let xml = format.str() == Some("xml");
    let markup = xml || format.str() == Some("csv");
    let convert = choices.convert.unwrap_or(markup);
    if xml && !convert {
        return Ok(None);
    }
    if !is(normalizer, &[OBJECT]) {
        return Ok(None);
    }
    // PHP chooses the class of the other objects.
    if choices
        .target
        .as_ref()
        .is_some_and(|object| !plain(object, class))
    {
        return Ok(None);
    }
    let mut options = Options {
        shared: choices.groups.len(),
        groups: choices.groups,
        ..Options::default()
    };
    options.restore(choices.attributes);
    let key = plan_key(class, None, &options.groups);
    let plan = stored(normalizer, &key);
    // PHP builds the objects of this class, or reports the value in the way.
    if plan
        .as_ref()
        .is_some_and(|plan| plan.is_null() || blocked(plan, data))
    {
        return Ok(None);
    }
    let Some(base) = Run::open(normalizer, format, context, options) else {
        return Ok(None);
    };
    Denormalizer {
        json,
        xml,
        markup,
        convert,
        filter: choices.filter,
        callbacks: choices.callbacks,
        defaults: choices.defaults,
        collect: choices.collect,
        extra: choices.extra,
        require: choices.require,
        deep: choices.deep,
        current: None,
        context: copy(context),
        target: choices.target,
        base,
        ready: false,
        depth: 0,
        allowed: Default::default(),
    }
    .apply_to(data, class, None, &key, plan)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_denormalize_object))
}
