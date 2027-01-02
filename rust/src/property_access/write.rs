//! Paths as lists of segments, and the simplest writes of an accessor.

use super::{End, LAZY, lookup, resolved, text};
use crate::registry::{copy, pending_exception};
use crate::serializer::{find, find_bytes};
use crate::values::Layout;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::ffi::{
    ZEND_ACC_PUBLIC, ZEND_ACC_STATIC, zend_property_info, zend_std_write_property,
};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ce;
use std::cell::Cell;

const MUTATOR: &str = r"Symfony\Component\PropertyInfo\PropertyWriteInfo";
// Checked against the headers of the PHP used for this build.
const READONLY: u32 = 1 << 7;
const VIRTUAL: u32 = 1 << 9;
const SET_VISIBILITY: u32 = 7 << 10;
const LONGEST: usize = 512;

thread_local! {
    static MUTATOR_LAYOUT: Cell<Layout<3>> = const { Cell::new(Layout::EMPTY) };
}

pub(super) fn reset() {
    MUTATOR_LAYOUT.set(Layout::EMPTY);
}

fn list(values: impl ExactSizeIterator<Item = PhpResult<Zval>>) -> PhpResult<Zval> {
    let mut table = ZendHashTable::with_capacity(values.len() as u32);
    for value in values {
        table.push(value?)?;
    }
    let mut result = Zval::new();
    result.set_hashtable(table);
    Ok(result)
}

/// A name or a key, and how to read it.
struct Segment<'a> {
    name: &'a [u8],
    position: usize,
    index: bool,
    optional: bool,
}

impl Segment<'_> {
    /// An accessor can give another meaning to the star.
    fn is_key(&self) -> bool {
        self.index && !self.optional && !self.name.contains(&b'*')
    }
}

/// Escapes, line ends and mistakes are left to PHP.
fn split(path: &[u8]) -> Option<Vec<Segment<'_>>> {
    if path.iter().any(|byte| matches!(byte, b'\\' | b'\n')) {
        return None;
    }
    let mut segments = Vec::new();
    let mut position = 0;
    while position < path.len() {
        let index = path[position] == b'[';
        let start = position + usize::from(index || position != 0);
        if !index && position != 0 && path[position] != b'.' {
            return None;
        }
        let rest = &path[start..];
        let length = if index {
            rest.iter().position(|byte| *byte == b']')?
        } else {
            rest.iter()
                .position(|byte| matches!(byte, b'.' | b'['))
                .unwrap_or(rest.len())
        };
        if length == 0 {
            return None;
        }
        let name = &rest[..length];
        let optional = name.ends_with(b"?");
        segments.push(Segment {
            name: &name[..length - usize::from(optional)],
            position,
            index,
            optional,
        });
        position = start + length + usize::from(index);
    }
    (!segments.is_empty()).then_some(segments)
}

/// The four lists of a `PropertyPath`, or null when PHP must read the path.
#[php_function]
pub fn symfony_rust_path_parts(path: &Zval) -> PhpResult<Option<Zval>> {
    let Some(segments) = path.zend_str().and_then(|path| split(path.as_bytes())) else {
        return Ok(None);
    };
    let parts = [
        list(segments.iter().map(|part| Ok(super::string(part.name))))?,
        list(
            segments
                .iter()
                .map(|part| Ok((part.position as i64).into_zval(false)?)),
        )?,
        list(segments.iter().map(|part| Ok(part.index.into_zval(false)?)))?,
        list(
            segments
                .iter()
                .map(|part| Ok(part.optional.into_zval(false)?)),
        )?,
    ];
    list(parts.into_iter().map(Ok)).map(Some)
}

/// What PHP still has to do.
enum Step {
    Done,
    /// The name of a method to call, or the key of an array to write.
    Name(Zval),
    /// The object that has the method and its name, or two keys.
    Pair(Zval, Zval),
}

/// Write one property, or find the method or the key for PHP. PHP makes the
/// call, so that its errors have the expected trace. False means that nothing
/// has run.
#[php_function]
pub fn symfony_rust_write_value(
    accessor: &Zval,
    root: &Zval,
    path: &Zval,
    value: &Zval,
) -> PhpResult<Zval> {
    let step = write(accessor, root.dereference(), path, value.dereference());
    pending_exception()?;
    Ok(match step {
        Some(Step::Name(name)) => name,
        Some(Step::Pair(first, second)) => list([first, second].into_iter().map(Ok))?,
        step => step.is_some().into_zval(false)?,
    })
}

fn write(accessor: &Zval, root: &Zval, path: &Zval, value: &Zval) -> Option<Step> {
    let path = text(path)?.zend_str()?;
    if root.is_array() {
        return match split(path.as_bytes())?.as_slice() {
            [part] if part.is_key() => Some(Step::Name(super::string(part.name))),
            [first, last]
                if first.is_key()
                    && last.is_key()
                    && lookup(root.array()?, first.name)
                        .is_none_or(|inner| inner.dereference().is_array()) =>
            {
                Some(Step::Pair(
                    super::string(first.name),
                    super::string(last.name),
                ))
            }
            _ => None,
        };
    }
    let rules = resolved(accessor)?;
    let bytes = path.as_bytes();
    let Some(end) = bytes.iter().rposition(|byte| matches!(byte, b'.' | b'[')) else {
        return write_name(rules.mutators, root, path, value);
    };
    // The path can also be the name of a dynamic property.
    if bytes[end] == b'['
        || root.object()?.extra_flags & LAZY != 0
        || super::standard(super::class_of(root))
        || bytes.iter().any(|byte| matches!(byte, b'*' | b'?'))
    {
        return None;
    }
    let End::Value(parent) = rules.follow(root, &bytes[..end], 0, &mut false)? else {
        return None;
    };
    // PHP writes back the other values in their parents.
    let parent = copy(parent.dereference());
    let name = ZendStr::new(&bytes[end + 1..], false);
    match write_name(rules.mutators, &parent, &name, value)? {
        Step::Name(method) => Some(Step::Pair(parent, method)),
        step => Some(step),
    }
}

/// Write a property of this object.
fn write_name(mutators: &ZendHashTable, root: &Zval, path: &ZendStr, value: &Zval) -> Option<Step> {
    let object = root.object()?;
    if object.extra_flags & LAZY != 0 || is_date(value) {
        return None;
    }
    let mutator = mutator(mutators, object, path.as_bytes(), value)?;
    let [kind, name, visibility] = MUTATOR_LAYOUT.with(|layout| {
        Layout::read(
            layout,
            mutator,
            MUTATOR.as_bytes(),
            ["type", "name", "visibility"],
        )
    })?;
    match kind.zend_str()?.as_bytes() {
        b"method" => Some(Step::Name(copy(name))),
        b"property" if visibility.zend_str()?.as_bytes() == b"public" => {
            let name = name.zend_str()?;
            accepts(object, name, value)?;
            assign(object, name, value)
        }
        // A property that only this object has.
        b"none" if std::ptr::eq(object.ce.cast_const(), ce::stdclass()) => {
            // SAFETY: The object owns its table.
            find(unsafe { object.properties.as_ref()? }, path)?;
            assign(object, path, value)
        }
        _ => None,
    }
}

/// What the accessor found earlier for this class and this name.
fn mutator<'a>(
    mutators: &'a ZendHashTable,
    object: &ZendObject,
    name: &[u8],
    value: &Zval,
) -> Option<&'a Zval> {
    // SAFETY: A live object keeps its class, and the class its name.
    let class = unsafe { object.ce.as_ref()?.name.as_ref()? }.as_bytes();
    let length = class.len() + name.len() + 5;
    if length > LONGEST {
        return None;
    }
    let iterable = value.is_array()
        || value
            .object()
            .is_some_and(|value| value.instance_of(ce::traversable()));
    let mut key = [0; LONGEST];
    for (target, byte) in key.iter_mut().zip(class) {
        *target = if *byte == b'\\' { b'.' } else { *byte };
    }
    let (_, rest) = key.split_at_mut(class.len());
    rest[..2].copy_from_slice(b"..");
    rest[2..name.len() + 2].copy_from_slice(name);
    rest[name.len() + 2..name.len() + 5].copy_from_slice(if iterable { b"..1" } else { b"..0" });
    find_bytes(mutators, &key[..length])
}

/// PHP converts a date after any type error, even one from the destructor of
/// the previous value.
fn is_date(value: &Zval) -> bool {
    value.object().is_some_and(|value| {
        // SAFETY: A live object keeps its class, and the class its name.
        unsafe { value.ce.as_ref().and_then(|class| class.name.as_ref()) }
            .is_some_and(|name| matches!(name.as_bytes(), b"DateTime" | b"DateTimeImmutable"))
    })
}

/// Whether a declared property takes this value as it is, without any code.
fn accepts(object: &ZendObject, name: &ZendStr, value: &Zval) -> Option<()> {
    // SAFETY: A live object keeps its class, which owns these descriptors and
    // describes the slots of the object.
    unsafe {
        let class = object.ce.as_ref()?;
        let info = find_info(class, name)?;
        let blocked = ZEND_ACC_STATIC | READONLY | VIRTUAL | SET_VISIBILITY;
        if info.flags & ZEND_ACC_PUBLIC == 0
            || info.flags & blocked != 0
            || !info.hooks.is_null()
            || object.properties_slot(info.offset).u1.v.type_ == 0
        {
            return None;
        }
        let untyped = info.type_.type_mask == 0 && info.type_.ptr.is_null();
        let kind = u32::from(value.u1.v.type_);
        (untyped || kind != 8 && info.type_.type_mask & (1 << kind) != 0).then_some(())
    }
}

fn find_info<'a>(
    class: &'a ext_php_rs::zend::ClassEntry,
    name: &ZendStr,
) -> Option<&'a zend_property_info> {
    // SAFETY: This table of a class only has the descriptors of its properties.
    find(&class.properties_info, name)
        .and_then(|info| unsafe { info.value.ptr.cast::<zend_property_info>().as_ref() })
}

trait Slots {
    /// # Safety
    /// The offset comes from the class of the object.
    unsafe fn properties_slot(&self, offset: u32) -> &Zval;
}

impl Slots for ZendObject {
    unsafe fn properties_slot(&self, offset: u32) -> &Zval {
        // SAFETY: See above.
        unsafe {
            &*std::ptr::from_ref(self)
                .byte_add(offset as usize)
                .cast::<Zval>()
        }
    }
}

fn assign(object: &ZendObject, name: &ZendStr, value: &Zval) -> Option<Step> {
    let mut value = copy(value);
    // SAFETY: The caller keeps the object. Zend copies the value, and only the
    // destructor of the previous one can run code.
    unsafe {
        let write = object.handlers.as_ref()?.write_property?;
        if write as usize != zend_std_write_property as *const () as usize {
            return None;
        }
        write(
            std::ptr::from_ref(object).cast_mut(),
            std::ptr::from_ref(name).cast_mut(),
            &mut value,
            std::ptr::null_mut(),
        );
    }
    Some(Step::Done)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_path_parts))
        .function(wrap_function!(symfony_rust_write_value))
}
