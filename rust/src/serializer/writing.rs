//! Setters, and methods that add one item, for the attributes of an object.
use super::{ACCESSOR, caught, class_name, getter, inherited_field, is, scoped};
use super::{call, copy, entry, pending_exception, traversable};
use crate::values::declared_field;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::ffi::{
    ZEND_ACC_ABSTRACT, ZEND_ACC_DEPRECATED, ZEND_ACC_PUBLIC, ZEND_ACC_STATIC, ZEND_USER_FUNCTION,
    zend_call_known_function, zend_function, zend_hash_str_find, zend_type,
};
use ext_php_rs::prelude::{PhpException, PhpResult};
use ext_php_rs::types::{ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;

const INFO: &str = r"Symfony\Component\PropertyInfo\PropertyWriteInfo";
const INVALID: &str = r"Symfony\Component\Serializer\Exception\NotNormalizableValueException";
const NO_PROPERTY: &str = r"Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException";
const ARGUMENT: &str = r"Symfony\Component\PropertyAccess\Exception\InvalidArgumentException";
const WRONG_TYPE: &str = r"Symfony\Component\PropertyAccess\Exception\InvalidTypeException";
const VARIADIC: u32 = 1 << 14;
/// The mark of a single class name in a type, and the one of a list or a name
/// that is not resolved yet.
const CLASS_NAME: u32 = 1 << 24;
const OTHER_NAMES: u32 = 1 << 22 | 1 << 23;
/// By reference, or variadic.
const PASSING: u32 = 7 << 25;
const BASIC_TYPES: u32 = (1 << 18) - 1;

/// How the accessor writes an attribute, when only its class decides it: the
/// names of the method for one value, of the one for an array and of the one that
/// adds an item, or false. Null leaves the checks to the normalizer.
pub(super) fn decide(
    normalizer: &Zval,
    accessor: &Zval,
    entry: &ClassEntry,
    attribute: &Zval,
    format: &Zval,
    context: &Zval,
) -> PhpResult<Zval> {
    let name = attribute.str().unwrap_or_default();
    let plain = |byte: u8| byte.is_ascii_alphanumeric() || byte == b'_';
    let method = name.replace('_', "").to_ascii_lowercase();
    // The normalizer looks for another way to write if a method has this name.
    let named = entry
        .function_table
        .iter()
        .any(|(known, _)| known.to_string().eq_ignore_ascii_case(&method));
    if !name.bytes().all(plain) || named || !is(accessor, &[ACCESSOR]) {
        return Ok(Zval::null());
    }
    let class = entry.name().unwrap_or_default().into_zval(false)?;
    let excluded = scoped(
        normalizer,
        "isAdderOfExcludedCollection",
        vec![&class, attribute, format, context],
    )?;
    if excluded.bool() != Some(false) {
        return Ok(Zval::null());
    }
    let mut result = Zval::new_array();
    let mut adder = Zval::from(false);
    for value in [Zval::null(), Zval::new_array()] {
        let info = scoped(accessor, "getWriteInfo", vec![&class, attribute, &value])?;
        let info = |name| is(&info, &[INFO]).then(|| declared_field(&info, INFO, name))?;
        let lower = |name: &Zval| {
            let name = name.str().unwrap_or_default().to_ascii_lowercase();
            name.into_zval(false)
        };
        let method = match info("type").and_then(Zval::str) {
            Some("method") => lower(info("name").unwrap_or(&Zval::null()))?,
            Some("adder_and_remover") => {
                if let Some(name) =
                    info("adderInfo").and_then(|info| declared_field(info, INFO, "name"))
                {
                    adder = lower(name)?;
                }
                Zval::from(false)
            }
            _ => Zval::from(false),
        };
        crate::listener_array(&mut result)?.push(method)?;
    }
    crate::listener_array(&mut result)?.push(adder)?;
    Ok(result)
}

/// A public method of an object that takes one value.
fn method<'a>(object: &'a ZendObject, name: &Zval) -> Option<&'a zend_function> {
    let name = name.zend_str()?.as_bytes();
    let blocked = ZEND_ACC_STATIC | ZEND_ACC_ABSTRACT | ZEND_ACC_DEPRECATED | VARIADIC;
    // SAFETY: A live object keeps its class, which owns its methods.
    let method = unsafe {
        zend_hash_str_find(
            &object.ce.as_ref()?.function_table,
            name.as_ptr().cast(),
            name.len(),
        )
        .as_ref()?
        .value
        .ptr
        .cast::<zend_function>()
        .as_ref()?
    };
    // SAFETY: Every function starts with the common fields.
    let common = unsafe { &method.common };
    // SAFETY: The same.
    let user = u32::from(unsafe { method.type_ }) == ZEND_USER_FUNCTION;
    (user
        && common.fn_flags & blocked == 0
        && common.fn_flags & ZEND_ACC_PUBLIC != 0
        && common.required_num_args <= 1)
        .then_some(method)
}

/// Whether the first parameter takes this value without a conversion.
fn accepts(method: &zend_function, value: &Zval) -> bool {
    // The accessor tries the other class of dates after a type error.
    let date = is(value, &["DateTime", "DateTimeImmutable"]);
    // SAFETY: The function owns one description for each of its parameters.
    let declared: &zend_type = unsafe {
        if method.common.num_args == 0 {
            return !date;
        }
        &(*method.op_array.arg_info).type_
    };
    let mask = declared.type_mask;
    if mask & PASSING != 0 {
        return false;
    }
    let names = mask & (CLASS_NAME | OTHER_NAMES);
    // SAFETY: Every value has its type.
    let kind = unsafe { value.u1.v.type_ };
    if !date && (names == 0 && mask & BASIC_TYPES == 0 || mask & BASIC_TYPES & (1 << kind) != 0) {
        return true;
    }
    // SAFETY: This mark means that the pointer is the name of a class.
    names == CLASS_NAME
        && unsafe { declared.ptr.cast::<ZendStr>().as_ref() }
            .zip(class_name(value))
            .is_some_and(|(name, class)| name.as_bytes().eq_ignore_ascii_case(class.as_bytes()))
}

fn run(object: &ZendObject, method: &zend_function, value: &Zval) -> PhpResult {
    let mut argument = copy(value);
    let mut returned = Zval::null();
    // SAFETY: The caller holds the object, and the method belongs to its class.
    unsafe {
        zend_call_known_function(
            std::ptr::from_ref(method).cast_mut(),
            std::ptr::from_ref(object).cast_mut(),
            object.ce,
            &raw mut returned,
            1,
            &raw mut argument,
            std::ptr::null_mut(),
        );
    }
    pending_exception()
}

/// Write a value in the way that `decide()` has chosen. The path only serves for
/// an error.
pub(super) fn write(
    accessor: &Zval,
    object: &Zval,
    attribute: &Zval,
    methods: &[Zval],
    value: &Zval,
    path: impl FnOnce() -> String,
) -> PhpResult {
    let owner = copy(object);
    let (Some(target), [one, many, adder]) = (owner.object(), methods) else {
        return Err(PhpException::from("Missing object to write."));
    };
    let setter = if value.is_array() { many } else { one };
    if let Some(method) = method(target, setter)
        && accepts(method, value)
    {
        return match run(target, method, value) {
            Err(error) => translated(accessor, object, attribute, setter, value, path, error),
            done => done,
        };
    }
    if let (Some(items), Some(method)) = (value.array(), method(target, adder))
        && let Some(reading) = getter::decide(accessor, object, attribute)
        && reading
            .long()
            .and_then(|reading| getter::read(object, reading))
            .is_some_and(|previous| {
                previous.is_null() || previous.array().is_some_and(|items| items.is_empty())
            })
        && items
            .values()
            .all(|item| !item.is_reference() && accepts(method, item))
    {
        for item in items.values() {
            if let Err(error) = run(target, method, item) {
                return translated(accessor, object, attribute, adder, value, path, error);
            }
        }
        return Ok(());
    }
    // The accessor takes the object by reference.
    let mut holder = Zval::new_array();
    crate::listener_array(&mut holder)?.push(copy(object))?;
    let target = crate::registry::entry_reference(&mut holder, &0_i64.into_zval(false)?)?;
    match call(
        accessor,
        c"setvalue",
        [target, copy(attribute), copy(value)],
    ) {
        Err(error) => refused(object, attribute, value, path, error),
        Ok(_) => Ok(()),
    }
}

/// Whether the accessor can write this value as `decide()` has found.
pub(super) fn supports(value: &Zval) -> bool {
    !traversable(value)
}

fn instance(error: &Zval, class: &str) -> bool {
    ClassEntry::try_find(class)
        .is_some_and(|class| error.object().is_some_and(|error| error.instance_of(class)))
}

/// The accessor translates a type error that the method itself has thrown.
fn translated(
    accessor: &Zval,
    object: &Zval,
    attribute: &Zval,
    method: &Zval,
    value: &Zval,
    path: impl FnOnce() -> String,
    error: PhpException,
) -> PhpResult {
    let Some(thrown) = caught()? else {
        return Err(error);
    };
    let thrown = thrown.into_zval(false)?;
    let own = instance(&thrown, "TypeError") && {
        let trace = inherited_field(&thrown, "trace")
            .map(copy)
            .unwrap_or_default();
        trace
            .array()
            .and_then(|trace| trace.get_index(0))
            .is_some_and(|frame| {
                entry(frame, "file").is_none()
                    && entry(frame, "function")
                        .and_then(Zval::str)
                        .zip(method.str())
                        .is_some_and(|(name, method)| name.eq_ignore_ascii_case(method))
            })
    };
    if own {
        let message = call(&thrown, c"getmessage", [])?;
        let mut frame = Zval::new_array();
        // SAFETY: The accessor is an object of a PHP class, which has a file.
        let file = unsafe {
            let class = accessor.dereference().object().map(|object| object.ce);
            class
                .and_then(|class| (*class).info.user.filename.as_ref())
                .map(|file| file.as_str().unwrap_or_default().to_owned())
        };
        crate::registry::insert(
            &mut frame,
            &"file".into_zval(false)?,
            file.unwrap_or_default().into_zval(false)?,
        )?;
        let mut trace = Zval::new_array();
        crate::listener_array(&mut trace)?.push(frame)?;
        if let Err(error) = scoped(
            accessor,
            "throwInvalidArgumentException",
            vec![&message, &trace, &0_i64, attribute, &thrown],
        ) {
            return refused(object, attribute, value, path, error);
        }
    }
    ext_php_rs::exception::throw_object(thrown)?;
    Err(error)
}

/// What the normalizer does with an error of the accessor.
fn refused(
    object: &Zval,
    attribute: &Zval,
    value: &Zval,
    path: impl FnOnce() -> String,
    error: PhpException,
) -> PhpResult {
    let Some(thrown) = caught()? else {
        return Err(error);
    };
    let thrown = thrown.into_zval(false)?;
    if instance(&thrown, NO_PROPERTY) {
        return Ok(());
    }
    if !instance(&thrown, ARGUMENT) {
        ext_php_rs::exception::throw_object(thrown)?;
        return Err(error);
    }
    let class = object
        .dereference()
        .object()
        .and_then(|object| object.get_class_name().ok())
        .unwrap_or_default();
    let message = format!(
        "Failed to denormalize attribute \"{}\" value for class \"{class}\": {}",
        attribute.str().unwrap_or_default(),
        call(&thrown, c"getmessage", [])?
            .string()
            .unwrap_or_default(),
    );
    let expected = if instance(&thrown, WRONG_TYPE) {
        inherited_field(&thrown, "expectedType")
            .and_then(Zval::string)
            .unwrap_or_default()
    } else {
        "unknown".to_owned()
    };
    let code = call(&thrown, c"getcode", [])?;
    let factory =
        ext_php_rs::zend::Function::try_from_method(INVALID, "createForUnexpectedDataType")
            .ok_or_else(|| PhpException::from("Missing serializer exception."))?;
    let (types, path) = (vec![expected], path());
    let error = factory.try_call(vec![&message, value, &types, &path, &false, &code, &thrown])?;
    ext_php_rs::exception::throw_object(error)?;
    Err(PhpException::from(message))
}
