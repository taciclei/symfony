//! The objects of `Uuid::fromString()` and `Ulid::fromString()`, and the text that a `Uuid` contains.

use ext_php_rs::convert::IntoZval;
use ext_php_rs::ffi::{
    IS_FALSE, IS_NULL, IS_OBJECT, IS_STRING, ZEND_ACC_LINKED, zend_hash_str_find,
};
use ext_php_rs::types::{ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals};
use std::cell::Cell;

use super::text::{self, Bytes, Kind, Text};
use super::{read, write};
use crate::frameless::frameless;
use crate::values::Layout;

/// The names of the classes. A version is its own index, and the versions 0
/// and 2 have no class.
const CLASSES: [&str; 14] = [
    r"Symfony\Component\Uid\Uuid",
    r"Symfony\Component\Uid\UuidV1",
    "",
    r"Symfony\Component\Uid\UuidV3",
    r"Symfony\Component\Uid\UuidV4",
    r"Symfony\Component\Uid\UuidV5",
    r"Symfony\Component\Uid\UuidV6",
    r"Symfony\Component\Uid\UuidV7",
    r"Symfony\Component\Uid\UuidV8",
    r"Symfony\Component\Uid\NilUuid",
    r"Symfony\Component\Uid\MaxUuid",
    r"Symfony\Component\Uid\Ulid",
    r"Symfony\Component\Uid\NilUlid",
    r"Symfony\Component\Uid\MaxUlid",
];

/// The length of the longest name.
const LONGEST: usize = 29;

const ABSTRACT: u32 = 1 << 6;

/// A class and the place of its only property.
#[derive(Clone, Copy)]
struct Class {
    entry: *const ClassEntry,
    offset: usize,
}

const UNKNOWN: Class = Class {
    entry: std::ptr::null(),
    offset: 0,
};

thread_local! {
    static KNOWN: [Cell<Class>; 14] = const { [const { Cell::new(UNKNOWN) }; 14] };
}

/// Forget the classes of the request that ends.
pub(crate) fn reset() {
    KNOWN.with(|known| known.iter().for_each(|class| class.set(UNKNOWN)));
}

fn string(bytes: &[u8]) -> Zval {
    let mut result = Zval::new();
    result.set_zend_string(ZendStr::new(bytes, false));
    result
}

/// Read the text of a value that has the length of the RFC 9562 format.
fn rfc(value: &Zval) -> Option<&Text> {
    value.zend_str()?.as_bytes().try_into().ok()
}

/// Share the string of PHP when it already has this text.
fn share(value: &Zval, text: &[u8]) -> Zval {
    if value
        .zend_str()
        .is_some_and(|value| value.as_bytes() == text)
    {
        value.shallow_clone()
    } else {
        string(text)
    }
}

/// Find a class that PHP has loaded, without calling the autoloader.
#[cold]
fn resolve(index: usize) -> Option<Class> {
    let name = CLASSES[index];
    let mut key = [0; LONGEST];
    let key = key.get_mut(..name.len())?;
    key.copy_from_slice(name.as_bytes());
    key.make_ascii_lowercase();
    let globals = ExecutorGlobals::get();
    // SAFETY: The table lives as long as the request, and the key is only read.
    let entry =
        unsafe { zend_hash_str_find(globals.class_table()?, key.as_ptr().cast(), key.len()) };
    // SAFETY: The class table contains pointers to classes only.
    let entry = unsafe { entry.as_ref()?.ptr::<ClassEntry>()? };
    // An alias has the name of another class.
    let [offset] = Layout::<1>::resolve(entry, name.as_bytes(), ["uid"])?.offsets();
    // SAFETY: The class table owns the class until the end of the request.
    let class = unsafe { &*entry };
    // SAFETY: The union has the function that creates objects, if any.
    let custom = unsafe { class.__bindgen_anon_2.create_object.is_some() };
    if class.ce_flags & ZEND_ACC_LINKED == 0
        || class.ce_flags & ABSTRACT != 0
        || class.default_properties_count != 1
        || custom
    {
        return None;
    }
    let class = Class { entry, offset };
    KNOWN.with(|known| known[index].set(class));
    Some(class)
}

/// Create an object of a class that PHP has loaded.
fn create(index: usize, value: &Zval, text: &[u8]) -> Option<Zval> {
    let mut class = KNOWN.with(|known| known[index].get());
    if class.entry.is_null() {
        class = resolve(index)?;
    }
    // SAFETY: The class belongs to this request.
    let object = ZendObject::new(unsafe { &*class.entry });
    // SAFETY: The offset comes from this class. The slot of the new object is
    // not initialized, so there is nothing to release.
    unsafe {
        std::ptr::from_ref(&*object)
            .cast_mut()
            .byte_add(class.offset)
            .cast::<Zval>()
            .write(share(value, text));
    }
    object.into_zval(false).ok()
}

fn uuid(value: &Zval) -> Option<Zval> {
    let source = value.zend_str()?.as_bytes();
    let text = match source.len() {
        16 => text::encode(source.try_into().ok()?),
        36 => text::normalize(source.try_into().ok()?)?,
        _ => text::encode(read_any(source)?.to_be_bytes()),
    };
    let index = match text::kind(&text) {
        Kind::Other => 0,
        Kind::Version(version) => usize::from(version),
        Kind::Nil => 9,
        Kind::Max => 10,
    };
    create(index, value, &text)
}

fn ulid(value: &Zval) -> Option<Zval> {
    let identifier = read_any(value.zend_str()?.as_bytes())?;
    let index = match identifier {
        0 => 12,
        u128::MAX => 13,
        _ => 11,
    };
    create(index, value, write(identifier, 26, &mut [0; 36])?)
}

/// Read an identifier. The base 32 has no case for PHP.
fn read_any(source: &[u8]) -> Option<u128> {
    match <[u8; 26]>::try_from(source) {
        Ok(text) => read(&text.map(|byte| byte.to_ascii_uppercase())),
        Err(_) => read(source),
    }
}

fn uuid_or_null(value: &Zval) -> Zval {
    uuid(value).unwrap_or_else(Zval::null)
}

fn ulid_or_null(value: &Zval) -> Zval {
    ulid(value).unwrap_or_else(Zval::null)
}

fn normalize(value: &Zval) -> Zval {
    match rfc(value).and_then(text::normalize) {
        Some(text) => share(value, &text),
        None => {
            let mut result = Zval::new();
            result.set_bool(false);
            result
        }
    }
}

fn string_or_null(bytes: Option<Bytes>) -> Zval {
    bytes.map_or_else(Zval::null, |bytes| string(&bytes))
}

fn uuid_to_binary(value: &Zval) -> Zval {
    string_or_null(rfc(value).and_then(text::decode))
}

fn ulid_to_binary(value: &Zval) -> Zval {
    let text = value.zend_str().map(ZendStr::as_bytes);
    let text = text.filter(|text| text.len() == 26);
    string_or_null(text.and_then(read).map(u128::to_be_bytes))
}

frameless!(
    CREATE_UUID,
    c"symfony_rust_uuid_create",
    1 << IS_OBJECT | 1 << IS_NULL,
    uuid_or_null,
    uuid: c"uuid"
);
frameless!(
    CREATE_ULID,
    c"symfony_rust_ulid_create",
    1 << IS_OBJECT | 1 << IS_NULL,
    ulid_or_null,
    ulid: c"ulid"
);
frameless!(
    NORMALIZE,
    c"symfony_rust_uuid_normalize",
    1 << IS_STRING | 1 << IS_FALSE,
    normalize,
    uuid: c"uuid"
);
frameless!(
    UUID_TO_BINARY,
    c"symfony_rust_uuid_to_binary",
    1 << IS_STRING | 1 << IS_NULL,
    uuid_to_binary,
    uuid: c"uuid"
);
frameless!(
    ULID_TO_BINARY,
    c"symfony_rust_ulid_to_binary",
    1 << IS_STRING | 1 << IS_NULL,
    ulid_to_binary,
    ulid: c"ulid"
);

pub(crate) fn register() -> i32 {
    for function in [
        &CREATE_UUID,
        &CREATE_ULID,
        &NORMALIZE,
        &UUID_TO_BINARY,
        &ULID_TO_BINARY,
    ] {
        let result = function.register();
        if result != 0 {
            return result;
        }
    }
    0
}

#[cfg(test)]
mod tests {
    use super::{CLASSES, LONGEST};

    #[test]
    fn measures_the_longest_name() {
        assert_eq!(Some(LONGEST), CLASSES.iter().map(|name| name.len()).max());
    }
}
