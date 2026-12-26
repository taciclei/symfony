//! Copies between objects, for the properties that no attribute configures.
mod setter;

use self::setter::Setters;
use crate::registry::copy;
use crate::serializer::{find, getter};
use crate::values::{declared_field, dense_buckets, lookup_string, packed, slot};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::ffi::{
    ZEND_ACC_PRIVATE, ZEND_ACC_PUBLIC, ZEND_ACC_STATIC, zend_class_entry, zend_hash_str_find,
    zend_property_info, zend_type,
};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;
use std::ffi::c_void;

const ACCESSOR: &str = r"Symfony\Component\PropertyAccess\PropertyAccessor";
const INFO: &str = r"Symfony\Component\PropertyInfo\PropertyReadInfo";
/// The fields of PropertyMetadataFactoryInterface, in their order.
const FIELDS: [&[u8]; 12] = [
    b"name",
    b"sourceDeclared",
    b"readability",
    b"mergeReadability",
    b"mappings",
    b"targetHasProperty",
    b"initializedKey",
    b"sameNameMapping",
    b"targetPropertyClass",
    b"targetWritable",
    b"targetAccessorWritable",
    b"targetSetter",
];
const READABILITY: usize = 2;
const MAPPINGS: usize = 4;
const TARGET_HAS_PROPERTY: usize = 5;
const INITIALIZED_KEY: usize = 6;
const SAME_NAME_MAPPING: usize = 7;
const TARGET_WRITABLE: usize = 9;
const TARGET_ACCESSOR_WRITABLE: usize = 10;
const TARGET_SETTER: usize = 11;
/// The fields of a mapping in the metadata, in their order.
const MAPPING_FIELDS: [&[u8]; 8] = [
    b"mapping",
    b"sourceProperty",
    b"targetProperty",
    b"sourceReadability",
    b"sourceDeclared",
    b"targetPropertyClass",
    b"targetWritable",
    b"targetSetter",
];
/// The cases of PropertyReadability.
const ALWAYS: i64 = 0;
const INITIALIZED: i64 = 2;
const DELEGATED: i64 = 4;

const READONLY: u32 = 1 << 7;
const VIRTUAL: u32 = 1 << 9;
const SET_VISIBILITY: u32 = 7 << 10;
/// Interfaces, traits, enumerations and abstract classes.
const NOT_INSTANTIABLE: u32 = 1 | 1 << 1 | 1 << 4 | 1 << 6 | 1 << 28;
/// The mark of a single class name.
const CLASS_NAME: u32 = 1 << 24;
/// The states of a property without a value.
const UNINITIALIZED: u32 = 1;
const REINITABLE: u32 = 1 << 1;
const LAZY: u32 = 1 << 2;

unsafe extern "C" {
    fn symfony_zend_public_slot(value: *const Zval, name: *const ZendStr) -> *const Zval;
    fn symfony_zend_is_lazy(value: *const Zval) -> bool;
    fn zend_std_write_property(
        object: *mut ZendObject,
        name: *mut ZendStr,
        value: *mut Zval,
        cache: *mut *mut c_void,
    ) -> *mut Zval;
}

/// The metadata of a property, if it has the expected fields.
struct Metadata<'a>(&'a [ext_php_rs::ffi::Bucket]);

impl<'a> Metadata<'a> {
    fn new(all: &'a ZendHashTable, name: &Zval) -> Option<Self> {
        Self::of(lookup_string(all, name)?)
    }

    fn of(metadata: &'a Zval) -> Option<Self> {
        Self::check(metadata, &FIELDS)
    }

    fn check(metadata: &'a Zval, names: &[&[u8]]) -> Option<Self> {
        let fields = dense_buckets(metadata.array()?)?;
        let known = fields.len() == names.len()
            && fields.iter().zip(names).all(|(field, name)| {
                // SAFETY: The array owns its keys.
                unsafe { field.key.as_ref() }.is_some_and(|key| key.as_bytes() == *name)
            });
        known.then_some(Self(fields))
    }

    fn get(&self, field: usize) -> &'a Zval {
        self.0[field].val.dereference()
    }
}

fn property<'a>(class: &'a zend_class_entry, name: &[u8]) -> Option<&'a zend_property_info> {
    // SAFETY: The class owns the descriptors of its properties.
    unsafe {
        zend_hash_str_find(&class.properties_info, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<zend_property_info>()
            .as_ref()
    }
}

/// Whether get_mangled_object_vars() would have this key.
fn has_value(object: &ZendObject, key: &[u8]) -> Option<bool> {
    // SAFETY: A live object keeps its class.
    let class = unsafe { object.ce.as_ref()? };
    let (owner, name) = match key.strip_prefix(b"\0") {
        Some(key) => {
            let end = key.iter().position(|byte| *byte == 0)?;
            (Some(&key[..end]), &key[end + 1..])
        }
        None => (None, key),
    };
    let info = property(class, name)?;
    // SAFETY: The class of a property keeps its name.
    let declaring = unsafe { info.ce.as_ref()?.name.as_ref()? };
    let private = info.flags & ZEND_ACC_PRIVATE != 0;
    if info.flags & (ZEND_ACC_STATIC | VIRTUAL) != 0
        || private != owner.is_some_and(|owner| owner != b"*")
        || private && owner != Some(declaring.as_bytes())
    {
        return None;
    }
    // SAFETY: The class of the object describes the slot.
    let value = unsafe { slot(object, info.offset as usize) };
    // SAFETY: Every value has its type.
    Some(unsafe { value.u1.v.type_ } != 0)
}

/// An object to read, with what the accessor knows about its class.
struct Source<'a> {
    value: &'a Zval,
    object: &'a ZendObject,
    accessor: Option<&'a ZendHashTable>,
}

impl<'a> Source<'a> {
    fn new(value: &'a Zval, accessor: &'a Zval) -> Option<Self> {
        let value = value.dereference();
        let object = value.object()?;
        // SAFETY: Live objects keep their class, and classes their name.
        let (class, owner) = unsafe {
            if symfony_zend_is_lazy(value) {
                return None;
            }
            let owner = accessor.dereference().object();
            (
                (*object.ce).name.as_ref()?,
                owner.and_then(|owner| (*owner.ce).name.as_ref()),
            )
        };
        let accessor = owner
            .filter(|owner| owner.as_bytes() == ACCESSOR.as_bytes())
            .and_then(|_| declared_field(accessor, ACCESSOR, "readPropertyCache")?.array())
            .and_then(|known| find(known, class)?.array());
        Some(Self {
            value,
            object,
            accessor,
        })
    }

    /// Borrow the value of a property without running PHP code.
    fn read(&self, name: &Zval, readability: &Zval) -> Option<&'a Zval> {
        let mut name = name.zend_str()?;
        match readability.long()? {
            ALWAYS | INITIALIZED => {}
            DELEGATED => {
                let info = find(self.accessor?, name)?;
                if declared_field(info, INFO, "type")?.str()? == "method" {
                    return getter::follow(self.value, info).map(Zval::dereference);
                }
                if declared_field(info, INFO, "type")?.str()? != "property"
                    || declared_field(info, INFO, "visibility")?.str()? != "public"
                {
                    return None;
                }
                name = declared_field(info, INFO, "name")?.zend_str()?;
            }
            _ => return None,
        }
        // SAFETY: The object owns the slot. No PHP code runs before the copy.
        unsafe { symfony_zend_public_slot(self.value, name).as_ref() }
    }

    /// Borrow the value of a property with one attribute that only renames it,
    /// if map() would copy it as it is.
    fn renamed(&self, mappings: &'a ZendHashTable) -> Option<Renamed<'a>> {
        let [mapping] = packed(mappings)? else {
            return None;
        };
        let fields = Metadata::check(mapping.dereference(), &MAPPING_FIELDS)?;
        let [
            mapping,
            source,
            target,
            readability,
            declared,
            _,
            writable,
            setter,
        ] = std::array::from_fn(|field| fields.get(field));
        let mapping = mapping.object()?;
        // SAFETY: A live object keeps its class, which describes its slots.
        let unset = |name| unsafe {
            property(mapping.ce.as_ref()?, name)
                .map(|info| slot(mapping, info.offset as usize).is_null())
        };
        if !declared.is_true() || !unset(b"if")? || !unset(b"transform")? {
            return None;
        }
        let value = self.read(source, readability)?;
        (!value.is_object()).then_some(Renamed {
            target,
            value,
            setter: (!writable.is_true()).then_some(setter),
        })
    }

    /// Borrow the value to copy, if map() would copy it as it is.
    fn implicit(&self, name: &Zval, metadata: &Metadata) -> Option<&'a Zval> {
        if !metadata.get(TARGET_HAS_PROPERTY).is_true()
            || !metadata.get(SAME_NAME_MAPPING).is_null()
        {
            return None;
        }
        let value = self.read(name, metadata.get(READABILITY))?;
        let key = metadata.get(INITIALIZED_KEY);
        (key.is_null() || has_value(self.object, key.zend_str()?.as_bytes())?).then_some(value)
    }
}

struct Renamed<'a> {
    target: &'a Zval,
    value: &'a Zval,
    setter: Option<&'a Zval>,
}

fn read_properties(
    source: &Zval,
    names: &Zval,
    start: i64,
    metadata: &Zval,
    accessor: &Zval,
) -> Option<Zval> {
    let source = Source::new(source, accessor)?;
    let names = packed(names.dereference().array()?)?;
    let all = metadata.dereference().array()?;
    let start = usize::try_from(start).ok()?;
    let mut next = start;
    let mut object = Zval::null();
    let mut values =
        ZendHashTable::with_capacity(u32::try_from(names.len() - start.min(names.len())).ok()?);
    let mut setters = ZendHashTable::new();
    let mut renamed = ZendHashTable::new();
    for name in names.get(start..)? {
        let Some(metadata) = Metadata::new(all, name) else {
            break;
        };
        let mappings = metadata.get(MAPPINGS).array()?;
        if !mappings.is_empty() {
            let Some(property) = source.renamed(mappings) else {
                break;
            };
            next += 1;
            insert(&mut renamed, property.target, copy(property.value))?;
            if let Some(setter) = property.setter {
                insert(&mut setters, property.target, copy(setter))?;
            }
            continue;
        }
        let Some(value) = source.implicit(name, &metadata) else {
            break;
        };
        next += 1;
        if value.is_object() {
            object = copy(value);
            break;
        }
        insert(&mut values, name, copy(value))?;
        if !metadata.get(TARGET_WRITABLE).is_true() {
            insert(&mut setters, name, copy(metadata.get(TARGET_SETTER)))?;
        }
    }
    if next == start {
        return None;
    }
    let mut result = ZendHashTable::with_capacity(5);
    result.push(i64::try_from(next).ok()?).ok()?;
    result.push(values).ok()?;
    result.push(setters).ok()?;
    result.push(object).ok()?;
    result.push(renamed).ok()?;
    let mut value = Zval::new();
    value.set_hashtable(result);
    Some(value)
}

/// Read the properties of an object from a position in their names, up to the
/// first one that PHP must handle. Return the next position, the values, the
/// setters of those that PHP cannot assign, the last value when it is an
/// object, which PHP may have to map, and the values of renamed properties.
#[php_function]
pub fn symfony_rust_object_mapper_read(
    source: &Zval,
    names: &Zval,
    start: i64,
    metadata: &Zval,
    accessor: &Zval,
) -> Zval {
    read_properties(source, names, start, metadata, accessor).unwrap_or_else(Zval::null)
}

fn arguments(
    source: &Zval,
    parameters: &Zval,
    metadata: &Zval,
    accessor: &Zval,
) -> Option<ZBox<ZendHashTable>> {
    let source = Source::new(source, accessor)?;
    let parameters = dense_buckets(parameters.dereference().array()?)?;
    let all = metadata.dereference().array()?;
    let mut values = ZendHashTable::with_capacity(u32::try_from(parameters.len()).ok()?);
    for parameter in parameters {
        // SAFETY: The array owns its keys, which the name only borrows.
        let name = unsafe { parameter.key.as_ref() }?;
        let mut key = Zval::new();
        key.set_zend_string(name.to_owned());
        let value = Metadata::new(all, &key)
            .and_then(|metadata| source.read(&key, metadata.get(READABILITY)));
        let Some(value) = value else {
            break;
        };
        insert(&mut values, &key, copy(value))?;
    }
    Some(values)
}

/// Read the arguments of a constructor, up to the first one that PHP must
/// handle.
#[php_function]
pub fn symfony_rust_object_mapper_arguments(
    source: &Zval,
    parameters: &Zval,
    metadata: &Zval,
    accessor: &Zval,
) -> ZBox<ZendHashTable> {
    arguments(source, parameters, metadata, accessor).unwrap_or_default()
}

/// Whether the value is a date of PHP, and not of a child class.
fn is_date(value: &Zval) -> bool {
    // SAFETY: Live objects keep their class, and classes their name.
    value
        .object()
        .and_then(|object| unsafe { (*object.ce).name.as_ref() })
        .is_some_and(|class| matches!(class.as_bytes(), b"DateTimeImmutable" | b"DateTime"))
}

/// Whether PHP would accept the value for a type without converting it.
fn accepts(expected: &zend_type, value: &Zval) -> bool {
    // The upper bits of an argument are not types.
    let types = expected.type_mask & ((1 << 25) - 1);
    if types == 0 && expected.ptr.is_null() {
        return true;
    }
    // SAFETY: Every value has its type.
    let kind = unsafe { value.u1.v.type_ };
    if kind < 9 && types >> kind & 1 == 1 {
        return true;
    }
    // SAFETY: The mark announces the name of a class, and classes have a name.
    types & CLASS_NAME != 0
        && value.object().is_some_and(|object| unsafe {
            let expected = expected.ptr.cast::<ZendStr>().as_ref();
            let class = (*object.ce).name.as_ref();
            expected.map(ZendStr::as_bytes) == class.map(ZendStr::as_bytes)
                || expected.is_some_and(|name| name.as_bytes() == b"DateTimeInterface")
                    && is_date(value)
        })
}

/// Store a value in a property if nothing can run PHP code or fail. The caller
/// checks its visibility.
fn store(
    object: &mut ZendObject,
    class: &zend_class_entry,
    info: &zend_property_info,
    value: &Zval,
) -> bool {
    let blocked = ZEND_ACC_STATIC | READONLY | VIRTUAL | SET_VISIBILITY;
    if info.flags & blocked != 0 || !info.hooks.is_null() || !accepts(&info.type_, value) {
        return false;
    }
    // SAFETY: The class describes the slot of its object. The former value is
    // no object, reference or shared array that could run a destructor.
    unsafe {
        let target = std::ptr::from_ref(slot(object, info.offset as usize)).cast_mut();
        let state = (*target).u2.extra;
        let kind = u32::from((*target).u1.v.type_);
        if kind == 0 && (state & LAZY != 0 || state & UNINITIALIZED == 0 && !class.__set.is_null())
            || !(kind <= 6 || kind == 7 && (*target).array().is_some_and(ZendHashTable::is_empty))
        {
            return false;
        }
        let former = std::ptr::read(target);
        let value = std::mem::ManuallyDrop::new(copy(value));
        (*target).value = value.value;
        (*target).u1 = value.u1;
        (*target).u2.extra = state & !(UNINITIALIZED | REINITABLE);
        drop(former);
    }
    true
}

/// Assign the first properties with a function, and return how many.
fn write_properties(
    target: &mut Zval,
    values: &Zval,
    mut assign: impl FnMut(&mut ZendObject, &zend_class_entry, &ZendStr, &Zval) -> Option<()>,
) -> Option<i64> {
    // SAFETY: The value is a live object.
    if unsafe { symfony_zend_is_lazy(target) } {
        return None;
    }
    let values = dense_buckets(values.dereference().array()?)?;
    let object = target.object_mut()?;
    // SAFETY: A live object keeps its class and handlers.
    let class = unsafe { object.ce.as_ref()? };
    // SAFETY: The same.
    let write = unsafe { object.handlers.as_ref()?.write_property? };
    if write as usize != zend_std_write_property as *const () as usize {
        return None;
    }
    let count = values
        .iter()
        .take_while(|entry| {
            // SAFETY: The array owns its keys.
            unsafe { entry.key.as_ref() }
                .and_then(|name| assign(object, class, name, entry.val.dereference()))
                .is_some()
        })
        .count();
    i64::try_from(count).ok()
}

fn assign(
    object: &mut ZendObject,
    class: &zend_class_entry,
    name: &ZendStr,
    value: &Zval,
) -> Option<()> {
    let info = property(class, name.as_bytes())?;
    (info.flags & ZEND_ACC_PUBLIC != 0 && store(object, class, info, value)).then_some(())
}

/// Assign the first properties, and return how many. PHP converts, checks or
/// refuses the next one.
#[php_function]
pub fn symfony_rust_object_mapper_write(target: &Zval, values: &Zval) -> i64 {
    write_properties(&mut copy(target), values, assign).unwrap_or(0)
}

fn set_properties(
    target: &Zval,
    values: &Zval,
    delegated: &Zval,
    metadata: &Zval,
    accessor: &Zval,
) -> Option<i64> {
    // SAFETY: Live objects keep their class, and classes their name.
    let class = unsafe { (*target.dereference().object()?.ce).name.as_ref()? };
    let mut setters = Setters::new(accessor, class)?;
    let delegated = delegated.dereference().array()?;
    let all = metadata.dereference().array()?;
    write_properties(&mut copy(target), values, |object, class, name, value| {
        if find(delegated, name).is_none() {
            return assign(object, class, name, value);
        }
        let metadata = Metadata::of(find(all, name)?)?;
        if !metadata.get(TARGET_ACCESSOR_WRITABLE).is_true() {
            return None;
        }
        setters.assign(object, class, name, value)
    })
}

/// Do the same when PropertyAccessor writes some of the properties, for the
/// setters that only assign a property.
#[php_function]
pub fn symfony_rust_object_mapper_set(
    target: &Zval,
    values: &Zval,
    delegated: &Zval,
    metadata: &Zval,
    accessor: &Zval,
) -> i64 {
    set_properties(target, values, delegated, metadata, accessor).unwrap_or(0)
}

fn copy_object(
    source: &Zval,
    target: &str,
    names: &Zval,
    metadata: &Zval,
    accessor: &Zval,
    dates: &Zval,
) -> Option<Zval> {
    let source = Source::new(source, accessor)?;
    let names = packed(names.dereference().array()?)?;
    let all = metadata.dereference().array()?;
    let dates = dates.dereference().array()?;
    // No PHP code runs while these values are borrowed.
    let mut values: Vec<(&ZendStr, &Zval)> = Vec::with_capacity(names.len());
    let mut renamed: Vec<(&ZendStr, &Zval)> = Vec::new();
    for name in names {
        let metadata = Metadata::new(all, name)?;
        let mappings = metadata.get(MAPPINGS).array()?;
        if mappings.is_empty() {
            let value = source.implicit(name, &metadata)?;
            if value.is_object() && (!is_date(value) || lookup_string(dates, name).is_none())
                || !metadata.get(TARGET_WRITABLE).is_true()
            {
                return None;
            }
            values.push((name.dereference().zend_str()?, value));
        } else {
            let property = source.renamed(mappings)?;
            if property.setter.is_some() {
                return None;
            }
            renamed.push((property.target.zend_str()?, property.value));
        }
    }
    let entry = ClassEntry::try_find(target)?;
    // SAFETY: The union has the function that creates objects, if any.
    let custom = unsafe { entry.__bindgen_anon_2.create_object.is_some() };
    if entry.ce_flags & NOT_INSTANTIABLE != 0 || custom || !entry.destructor.is_null() {
        return None;
    }
    let mut result = ZendObject::new(entry).into_zval(false).ok()?;
    let object = result.object_mut()?;
    for (name, value) in &renamed {
        assign(object, entry, name, value)?;
    }
    for (name, value) in values {
        if !renamed
            .iter()
            .any(|(other, _)| other.as_bytes() == name.as_bytes())
        {
            assign(object, entry, name, value)?;
        }
    }
    Some(result)
}

/// Create an object without a constructor and copy all its properties, or
/// return null before any effect when PHP must handle one of them. The last
/// argument has the names of the properties whose dates have no mapping.
#[php_function]
pub fn symfony_rust_object_mapper_copy(
    source: &Zval,
    target: &str,
    names: &Zval,
    metadata: &Zval,
    accessor: &Zval,
    dates: &Zval,
) -> Zval {
    copy_object(source, target, names, metadata, accessor, dates).unwrap_or_else(Zval::null)
}

fn plain_arguments(
    source: &Zval,
    parameters: &Zval,
    names: &Zval,
    metadata: &Zval,
    accessor: &Zval,
    dates: &Zval,
) -> Option<ZBox<ZendHashTable>> {
    let source = Source::new(source, accessor)?;
    let parameters = dense_buckets(parameters.dereference().array()?)?;
    let names = packed(names.dereference().array()?)?;
    let all = metadata.dereference().array()?;
    let dates = dates.dereference().array()?;
    // No PHP code runs while these values are borrowed. Renamed properties win.
    let mut values: Vec<Option<(bool, &Zval)>> = vec![None; parameters.len()];
    for (index, name) in names.iter().enumerate() {
        let metadata = Metadata::new(all, name)?;
        let mappings = metadata.get(MAPPINGS).array()?;
        let (target, value, renamed) = if mappings.is_empty() {
            let value = source.implicit(name, &metadata)?;
            if value.is_object() && (!is_date(value) || lookup_string(dates, name).is_none()) {
                return None;
            }
            (name, value, false)
        } else {
            let property = source.renamed(mappings)?;
            (property.target, property.value, true)
        };
        let target = target.dereference().zend_str()?;
        // SAFETY: The array owns its keys.
        let matches = |parameter: &ext_php_rs::ffi::Bucket| unsafe {
            parameter
                .key
                .as_ref()
                .is_some_and(|key| std::ptr::eq(key, target) || key.as_bytes() == target.as_bytes())
        };
        // Both are usually in the same order. Leave other properties to PHP.
        let position = if parameters.get(index).is_some_and(matches) {
            index
        } else {
            parameters.iter().position(matches)?
        };
        if renamed || !matches!(values[position], Some((true, _))) {
            values[position] = Some((renamed, value));
        }
    }
    let mut arguments = ZendHashTable::with_capacity(u32::try_from(values.len()).ok()?);
    for value in values {
        arguments.push(copy(value?.1)).ok()?;
    }
    Some(arguments)
}

/// Read all the arguments of a constructor that receives all the properties, in
/// its order, or return null when PHP must handle one of them.
#[php_function]
pub fn symfony_rust_object_mapper_construct(
    source: &Zval,
    parameters: &Zval,
    names: &Zval,
    metadata: &Zval,
    accessor: &Zval,
    dates: &Zval,
) -> Option<ZBox<ZendHashTable>> {
    plain_arguments(source, parameters, names, metadata, accessor, dates)
}

fn insert(table: &mut ZBox<ZendHashTable>, name: &Zval, value: Zval) -> Option<()> {
    let mut value = std::mem::ManuallyDrop::new(value);
    // SAFETY: The new table takes the value, and shares the name.
    unsafe {
        ext_php_rs::ffi::zend_hash_update(
            &mut **table,
            std::ptr::from_ref(name.zend_str()?).cast_mut(),
            &mut *value,
        );
    }
    Some(())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_object_mapper_read))
        .function(wrap_function!(symfony_rust_object_mapper_arguments))
        .function(wrap_function!(symfony_rust_object_mapper_write))
        .function(wrap_function!(symfony_rust_object_mapper_set))
        .function(wrap_function!(symfony_rust_object_mapper_copy))
        .function(wrap_function!(symfony_rust_object_mapper_construct))
}
