//! Getters that only return a property, such as `return $this->name;`.
use super::{ACCESSOR, find};
use crate::values::{declared_field, slot};
use ext_php_rs::ffi::{
    ZEND_ACC_ABSTRACT, ZEND_ACC_DEPRECATED, ZEND_ACC_GENERATOR, ZEND_ACC_PRIVATE, ZEND_ACC_PUBLIC,
    ZEND_ACC_STATIC, ZEND_USER_FUNCTION, zend_class_entry, zend_function, zend_hash_str_find,
    zend_op, zend_property_info, zend_type,
};
use ext_php_rs::types::{ZendObject, ZendStr, Zval};
use std::ffi::{c_int, c_void};

const INFO: &str = r"Symfony\Component\PropertyInfo\PropertyReadInfo";
const FETCH_OBJ_R: u8 = 82;
const RETURN: u8 = 62;
const VERIFY_RETURN_TYPE: u8 = 124;
/// The kinds of the operands of an instruction.
const CONST: u8 = 1;
const UNUSED: u8 = 0;
const RETURN_REFERENCE: u32 = 1 << 12;
const HAS_RETURN_TYPE: u32 = 1 << 13;
const VIRTUAL: u32 = 1 << 9;
/// The basic types of a declaration, and the mark of a single class name.
const BASIC_TYPES: u32 = (1 << 18) - 1;
const CLASS_NAME: u32 = 1 << 24;
const STATIC_TYPE: u32 = 1 << 15;

unsafe extern "C" {
    fn zend_std_read_property(
        object: *mut ZendObject,
        name: *mut ZendStr,
        kind: c_int,
        cache: *mut *mut c_void,
        result: *mut Zval,
    ) -> *mut Zval;
}

/// A property that the plan reads for each object of a class.
pub(super) struct Property {
    offset: usize,
    /// The types that are returned as they are.
    types: u32,
}

impl Property {
    /// The property behind the reading of a plan, for the class of this object.
    pub(super) fn find(object: &ZendObject, name: &Zval, reading: &Zval) -> Option<Self> {
        if let Some(reading) = reading.long() {
            return Some(Self {
                offset: usize::try_from(reading & 0xFFFF_FFFF).ok()?,
                types: u32::try_from(reading >> 32).ok()?,
            });
        }
        let blocked = ZEND_ACC_STATIC | VIRTUAL;
        // SAFETY: A live object keeps its class, which owns its descriptors.
        let property = unsafe {
            let read_property = object.handlers.as_ref()?.read_property?;
            if read_property as usize != zend_std_read_property as *const () as usize {
                return None;
            }
            find(&object.ce.as_ref()?.properties_info, name.zend_str()?)?
                .value
                .ptr
                .cast::<zend_property_info>()
                .as_ref()?
        };
        (reading.bool() == Some(true)
            && property.flags & (ZEND_ACC_PUBLIC | blocked) == ZEND_ACC_PUBLIC
            && property.hooks.is_null())
        .then_some(Self {
            offset: property.offset as usize,
            types: BASIC_TYPES,
        })
    }

    /// Borrow the property of an object of this class that is not lazy.
    #[inline]
    pub(super) fn read<'a>(&self, data: &'a Zval) -> Option<&'a Zval> {
        // SAFETY: The class of the object describes the slot. Every value has
        // its type, which is zero in an unset property.
        unsafe {
            let value = slot(data.dereference().object()?, self.offset);
            let kind = value.u1.v.type_;
            (kind != 0 && self.types >> kind & 1 == 1).then_some(value)
        }
    }
}

/// Borrow the property of a decision of `decide()`, if the getter would return it.
pub(crate) fn read(data: &Zval, reading: i64) -> Option<&Zval> {
    let object = data.dereference().object()?;
    let offset = usize::try_from(reading & 0xFFFF_FFFF).ok()?;
    // SAFETY: The plan belongs to this class, which describes the slot. An
    // undefined slot of a lazy object or of an unset property is refused.
    let value = unsafe { slot(object, offset) };
    // SAFETY: Every value has its type.
    let kind = unsafe { value.u1.v.type_ };
    (kind != 0 && reading >> 32 >> kind & 1 == 1).then_some(value)
}

/// Borrow the property behind the getter that the accessor has chosen.
pub(crate) fn follow<'a>(data: &'a Zval, info: &Zval) -> Option<&'a Zval> {
    read(data, examine(data, info)?)
}

/// The property behind this getter, in the form that `read()` accepts.
pub(crate) fn examine(data: &Zval, info: &Zval) -> Option<i64> {
    let object = data.dereference().object()?;
    // SAFETY: A live object keeps its class.
    let class = unsafe { object.ce.as_ref()? };
    let (offset, types) = resolve(object, class, info)?;
    Some(i64::from(offset) | i64::from(types) << 32)
}

/// Decide how to read an attribute, once the accessor has chosen its method.
/// The number has the offset of the property and the types that the getter
/// returns as they are. Null always leaves the attribute to the accessor.
pub(super) fn decide(accessor: &Zval, data: &Zval, attribute: &Zval) -> Option<Zval> {
    let object = data.dereference().object()?;
    // SAFETY: A live object keeps its class.
    let class = unsafe { object.ce.as_ref()? };
    let known = declared_field(accessor, ACCESSOR, "readPropertyCache")?.array()?;
    // SAFETY: The class keeps its name.
    let known = find(known, unsafe { class.name.as_ref()? })?.array()?;
    let info = find(known, attribute.zend_str()?)?;
    let mut result = Zval::null();
    if let Some((offset, types)) = resolve(object, class, info) {
        result.set_long(i64::from(offset) | i64::from(types) << 32);
    }
    Some(result)
}

fn resolve(object: &ZendObject, class: &zend_class_entry, info: &Zval) -> Option<(u32, u32)> {
    if declared_field(info, INFO, "type")?.str()? != "method" {
        return None;
    }
    let name = declared_field(info, INFO, "name")?
        .str()?
        .to_ascii_lowercase();
    // SAFETY: The class owns its methods, their instructions, literals and
    // types, and its properties. No PHP code runs here.
    unsafe {
        let read_property = object.handlers.as_ref()?.read_property?;
        if read_property as usize != zend_std_read_property as *const () as usize {
            return None;
        }
        let method = zend_hash_str_find(&class.function_table, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<zend_function>()
            .as_ref()?;
        let blocked = ZEND_ACC_STATIC
            | ZEND_ACC_ABSTRACT
            | ZEND_ACC_DEPRECATED
            | ZEND_ACC_GENERATOR
            | RETURN_REFERENCE;
        if u32::from(method.type_) != ZEND_USER_FUNCTION
            || method.common.fn_flags & blocked != 0
            || method.common.fn_flags & ZEND_ACC_PUBLIC == 0
            || method.op_array.last < 2
        {
            return None;
        }
        let (name, verified) =
            returned_property(method.op_array.opcodes, method.op_array.last as usize)?;
        let scope = method.common.scope.as_ref()?;
        let property = |class: &zend_class_entry| {
            zend_hash_str_find(
                &class.properties_info,
                name.as_bytes().as_ptr().cast(),
                name.as_bytes().len(),
            )
            .as_ref()?
            .value
            .ptr
            .cast::<zend_property_info>()
            .as_ref()
        };
        // A private property of the class of the getter hides the others.
        let property = property(scope)
            .filter(|property| property.flags & ZEND_ACC_PRIVATE != 0)
            .or_else(|| property(class))?;
        if property.flags & (ZEND_ACC_STATIC | VIRTUAL) != 0
            || !property.hooks.is_null()
            || property.flags & ZEND_ACC_PRIVATE != 0
                && !std::ptr::eq(property.ce, method.common.scope)
        {
            return None;
        }
        let types = if !verified || method.common.fn_flags & HAS_RETURN_TYPE == 0 {
            BASIC_TYPES
        } else {
            let returned = &(*method.op_array.arg_info.sub(1)).type_;
            if std::ptr::eq(property.ce, method.common.scope)
                && same_class(returned, &property.type_)
            {
                BASIC_TYPES
            } else {
                returned.type_mask & BASIC_TYPES
            }
        };
        Some((property.offset, types))
    }
}

/// The property that the first instructions return, and whether PHP still
/// checks its type.
///
/// # Safety
///
/// The instructions must belong to a live function.
unsafe fn returned_property<'a>(code: *const zend_op, count: usize) -> Option<(&'a ZendStr, bool)> {
    // SAFETY: The caller owns the instructions. PHP stores the literals at a
    // distance from the instruction on 64-bit systems.
    unsafe {
        let code = std::slice::from_raw_parts(code, count);
        let read = &code[0];
        if read.opcode != FETCH_OBJ_R || read.op1_type != UNUSED || read.op2_type != CONST {
            return None;
        }
        let same =
            |next: &zend_op| next.op1_type == read.result_type && next.op1.var == read.result.var;
        let verified = code[1].opcode == VERIFY_RETURN_TYPE && same(&code[1]);
        let end = code.get(1 + usize::from(verified))?;
        if end.opcode != RETURN || !same(end) {
            return None;
        }
        let distance = read.op2.constant.cast_signed() as isize;
        let name = std::ptr::from_ref(read)
            .byte_offset(distance)
            .cast::<Zval>()
            .as_ref()?;
        Some((name.zend_str()?, verified))
    }
}

/// Whether both declarations have the same single class and basic types.
fn same_class(left: &zend_type, right: &zend_type) -> bool {
    let is_class =
        |value: &zend_type| value.type_mask & CLASS_NAME != 0 && value.type_mask & STATIC_TYPE == 0;
    if !is_class(left) || !is_class(right) {
        return false;
    }
    // SAFETY: The mark announces the name of a class.
    unsafe {
        let name = |value: &zend_type| value.ptr.cast::<ZendStr>().as_ref();
        left.type_mask & BASIC_TYPES == right.type_mask & BASIC_TYPES
            && name(left).map(ZendStr::as_bytes) == name(right).map(ZendStr::as_bytes)
    }
}
