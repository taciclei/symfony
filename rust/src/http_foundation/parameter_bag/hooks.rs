//! Read a ParameterBag whose property has a hook, and refuse a value that is
//! not an array, without a second PHP frame.

use std::cell::Cell;
use std::mem::{ManuallyDrop, MaybeUninit, offset_of};
use std::ptr;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{
    IS_PTR, IS_STRING, IS_STRING_EX, ZEND_ACC_ANON_CLASS, ZEND_ACC_STATIC, zend_function,
    zend_hash_str_find, zend_property_info,
};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendEmptyArray, ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ce};

use crate::http_foundation::BuiltinSite;
use crate::registry::{copy, pending_exception};
use crate::values::{lookup_string, slot};

unsafe extern "C" {
    #[link_name = "symfony_zend_route_map_observed"]
    fn execution_observed() -> bool;
    fn zend_call_known_function(
        function: *mut zend_function,
        object: *mut ZendObject,
        scope: *mut ClassEntry,
        result: *mut Zval,
        count: u32,
        arguments: *mut Zval,
        names: *mut ZendHashTable,
    );
    fn zend_throw_exception_internal(exception: *mut ZendObject);
}

const BAG: &[u8] = br"Symfony\Component\HttpFoundation\ParameterBag";
const EXCEPTION: &str = r"Symfony\Component\HttpFoundation\Exception\BadRequestException";
const IS_STR_INTERNED: u32 = 1 << 6;

// The order of symfony_parameter_method in zend_bridge.c.
const GET: i32 = 2;
const HAS: i32 = 3;

/// Where a class keeps its parameters: a getter or a declared slot.
#[derive(Clone, Copy)]
struct Source {
    class: *const ClassEntry,
    getter: *mut zend_function,
    offset: usize,
}

/// What `throw new BadRequestException()` uses in readArrayScoped().
#[derive(Clone, Copy)]
struct Site {
    class: &'static ClassEntry,
    file: *mut ZendStr,
    line: i64,
    fields: [usize; 3],
}

thread_local! {
    static SOURCE: Cell<Option<Source>> = const { Cell::new(None) };
    static SITE: Cell<Option<Site>> = const { Cell::new(None) };
}

/// Classes live as long as the request.
pub(in crate::http_foundation) fn reset() {
    SOURCE.set(None);
    SITE.set(None);
}

fn find<T>(table: &ZendHashTable, name: &str) -> Option<*mut T> {
    // SAFETY: The lookup reads the exact bytes of the name.
    unsafe { zend_hash_str_find(table, name.as_ptr().cast(), name.len()).as_ref() }
        .filter(|value| {
            // SAFETY: The table owns an initialized entry.
            u32::from(unsafe { value.u1.v.type_ }) == IS_PTR
        })
        // SAFETY: Checked above. Class tables store pointers only.
        .map(|value| unsafe { value.value.ptr.cast() })
}

#[cold]
fn source(class: *mut ClassEntry, scope: &ClassEntry) -> Option<Source> {
    // SAFETY: A live class owns its name and its descriptors.
    unsafe {
        if scope.name.as_ref()?.as_bytes() != BAG {
            return None;
        }
        let info = find::<zend_property_info>(&(*class).properties_info, "parameters")?.as_ref()?;
        let getter = info.hooks.as_ref().map_or(ptr::null_mut(), |hooks| {
            *ptr::from_ref(hooks).cast::<*mut zend_function>()
        });
        let offset = info.offset as usize;
        if info.flags & ZEND_ACC_STATIC != 0
            || getter.is_null() && offset < offset_of!(ZendObject, properties_table)
        {
            return None;
        }
        Some(Source {
            class,
            getter,
            offset,
        })
    }
}

#[cold]
fn site(scope: &ClassEntry) -> Option<Site> {
    let class = ClassEntry::try_find(EXCEPTION)?;
    let field = |name| {
        find::<zend_property_info>(&ce::exception().properties_info, name)
            // SAFETY: Exception is an internal class.
            .map(|info| unsafe { (*info).offset as usize })
    };
    let fields = [field("message")?, field("file")?, field("line")?];
    let reader = find::<zend_function>(&scope.function_table, "readarrayscoped")?;
    // SAFETY: The method is written in PHP, and throws in its last statement.
    let code = unsafe { &(*reader).op_array };
    Some(Site {
        class,
        file: code.filename,
        line: i64::from(code.line_end) - 1,
        fields,
    })
}

/// A function of the namespace replaces the one that PHP calls.
fn debug_type(value: &Zval) -> PhpResult<Zval> {
    let name = if BuiltinSite::ParameterArrayType.standard(true) {
        "get_debug_type"
    } else {
        r"Symfony\Component\HttpFoundation\get_debug_type"
    };
    Ok(name.into_zval(false)?.try_call(vec![value])?)
}

/// The name of an ordinary class. PHP describes an anonymous one by its parent.
fn class_name(value: &Zval) -> &[u8] {
    value
        .object()
        // SAFETY: A live object keeps its class, which owns its name.
        .and_then(|object| unsafe { object.ce.as_ref() })
        .filter(|class| class.ce_flags & ZEND_ACC_ANON_CLASS == 0)
        // SAFETY: See above.
        .and_then(|class| unsafe { class.name.as_ref() })
        .map_or(b"", |name| name.as_bytes())
}

fn message(key: &Zval, value: &Zval) -> PhpResult<Zval> {
    let name: &[u8] = match value.get_type() {
        _ if !BuiltinSite::ParameterArrayType.standard(true) => b"",
        DataType::True | DataType::False => b"bool",
        DataType::Long => b"int",
        DataType::Double => b"float",
        DataType::String => b"string",
        DataType::Object(_) => class_name(value),
        _ => b"",
    };
    let result = if name.is_empty() {
        debug_type(value)?
    } else {
        Zval::null()
    };
    pending_exception()?;
    let name = result.zend_str().map_or(name, |name| name.as_bytes());
    let parts: [&[u8]; 5] = [
        b"Unexpected value for parameter \"",
        key.zend_str().map_or(&b""[..], |key| key.as_bytes()),
        b"\": expecting \"array\", got \"",
        name,
        b"\".",
    ];
    let length = parts.iter().map(|part| part.len()).sum();
    let mut text = Zval::new();
    let mut local = [0; 192];
    if let Some(buffer) = local.get_mut(..length) {
        let mut used = 0;
        for part in parts {
            buffer[used..used + part.len()].copy_from_slice(part);
            used += part.len();
        }
        text.set_zend_string(ZendStr::new(&*buffer, false));
    } else {
        text.set_zend_string(ZendStr::new(parts.concat(), false));
    }
    Ok(text)
}

fn throw(site: Site, message: Zval) -> PhpResult {
    // SAFETY: The class owns the file name. A counted string gets a new owner,
    // since the exception releases it.
    let file = unsafe {
        let mut name = ManuallyDrop::new(MaybeUninit::<Zval>::zeroed().assume_init());
        name.value.str_ = site.file;
        name.u1.type_info = if (*site.file).gc.u.type_info & IS_STR_INTERNED == 0 {
            IS_STRING_EX
        } else {
            IS_STRING
        };
        name.shallow_clone()
    };
    let line = site.line.into_zval(false)?;
    let exception = ZendObject::new(site.class).into_raw();
    // SAFETY: The new exception owns its declared properties, and nothing has
    // read them yet. Zend then takes over the object.
    unsafe {
        for (offset, value) in site.fields.into_iter().zip([message, file, line]) {
            *exception.byte_add(offset).cast::<Zval>() = value;
        }
        zend_throw_exception_internal(exception);
    }
    Ok(())
}

fn read(
    method: i32,
    parameters: impl Fn() -> PhpResult<Zval>,
    scope: &ClassEntry,
    key: &Zval,
    fallback: &Zval,
) -> PhpResult<Option<Zval>> {
    let current = parameters()?;
    if key.is_null() {
        return Ok(Some(current));
    }
    let value = current.array().and_then(|table| lookup_string(table, key));
    if method == HAS {
        return Ok(Some(value.is_some().into_zval(false)?));
    }
    if method == GET {
        // get() reads the property again after array_key_exists().
        return Ok(Some(match value {
            None => copy(fallback),
            Some(_) => copy(&crate::subscriber::read(&parameters()?, copy(key), false)?),
        }));
    }
    match value {
        Some(value) if value.is_array() => Ok(Some(copy(value))),
        Some(value) if !value.is_null() => {
            let message = message(key, value)?;
            let Some(site) = SITE.get().or_else(|| site(scope)) else {
                return Ok(None);
            };
            SITE.set(Some(site));
            throw(site, message)?;
            Ok(None)
        }
        _ => Ok(Some(ZendEmptyArray.into_zval(false)?)),
    }
}

/// Returns false before any effect when PHP has to read the property.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_parameter_read(
    method: i32,
    bag: &Zval,
    scope: &ClassEntry,
    key: &Zval,
    fallback: &Zval,
    result: *mut Zval,
) -> bool {
    let Some(object) = bag.object() else {
        return false;
    };
    // SAFETY: Reads two flags of the executor.
    if unsafe { execution_observed() } {
        return false;
    }
    let source = match SOURCE.get() {
        Some(source) if ptr::eq(source.class, object.ce) => source,
        _ => match source(object.ce, scope) {
            Some(source) => source,
            None => return false,
        },
    };
    SOURCE.set(Some(source));
    let result_value = if source.getter.is_null() {
        // A lazy object and an uninitialized property keep the PHP code.
        // SAFETY: The offset comes from the class of this object.
        let value = unsafe { slot(object, source.offset) };
        if matches!(method, GET | HAS) || !value.is_array() {
            return false;
        }
        read(method, || Ok(copy(value)), scope, key, fallback)
    } else {
        let hook = || {
            let mut value = Zval::null();
            // SAFETY: Zend roots the bag while its getter runs.
            unsafe {
                zend_call_known_function(
                    source.getter,
                    ptr::from_ref(object).cast_mut(),
                    object.ce,
                    &mut value,
                    0,
                    ptr::null_mut(),
                    ptr::null_mut(),
                );
            }
            pending_exception()?;
            Ok(if value.is_reference() {
                copy(&value)
            } else {
                value
            })
        };
        read(method, hook, scope, key, fallback)
    };
    match result_value {
        // SAFETY: Zend supplies the return slot, which holds no value yet.
        Ok(Some(value)) => unsafe { result.write(value) },
        Ok(None) => {}
        Err(error) => {
            if pending_exception().is_ok() {
                error.throw();
            }
        }
    }
    true
}
