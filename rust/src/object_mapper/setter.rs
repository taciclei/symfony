//! Setters that only assign a property, such as `$this->name = $name;`.
use super::{ACCESSOR, accepts, property, store};
use crate::serializer::find_bytes;
use crate::values::declared_field;
use ext_php_rs::ffi::{
    ZEND_ACC_ABSTRACT, ZEND_ACC_DEPRECATED, ZEND_ACC_GENERATOR, ZEND_ACC_PRIVATE, ZEND_ACC_PUBLIC,
    ZEND_ACC_STATIC, ZEND_USER_FUNCTION, zend_class_entry, zend_function, zend_op,
    zend_property_info, zend_type,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};

const INFO: &str = r"Symfony\Component\PropertyInfo\PropertyWriteInfo";
const ASSIGN_OBJ: u8 = 24;
const RETURN: u8 = 62;
const RECV: u8 = 63;
const RECV_INIT: u8 = 64;
const VERIFY_RETURN_TYPE: u8 = 124;
const OP_DATA: u8 = 137;
const FETCH_THIS: u8 = 184;
/// The kinds of the operands of an instruction.
const CONST: u8 = 1;
const UNUSED: u8 = 0;
const RETURN_REFERENCE: u32 = 1 << 12;
const HAS_RETURN_TYPE: u32 = 1 << 13;
const VARIADIC: u32 = 1 << 14;
const NO_DISCARD: u32 = 1 << 29;
/// The return types that allow the end of a setter.
const VOID_TYPE: u32 = 1 << 14;
const STATIC_TYPE: u32 = 1 << 15;
const CLASS_NAME: u32 = 1 << 24;
/// An argument by reference or variadic.
const SPECIAL_ARGUMENT: u32 = 7 << 25;

/// What the accessor knows about the properties that it wrote.
pub(super) struct Setters<'a> {
    known: &'a ZendHashTable,
    /// The key of the class in the cache of the accessor.
    key: Vec<u8>,
    prefix: usize,
}

impl<'a> Setters<'a> {
    pub(super) fn new(accessor: &'a Zval, class: &ZendStr) -> Option<Self> {
        // SAFETY: Live objects keep their class, and classes their name.
        let owner = unsafe { (*accessor.dereference().object()?.ce).name.as_ref()? };
        if owner.as_bytes() != ACCESSOR.as_bytes() {
            return None;
        }
        let known = declared_field(accessor, ACCESSOR, "writePropertyCache")?.array()?;
        let mut key: Vec<u8> = class
            .as_bytes()
            .iter()
            .map(|byte| if *byte == b'\\' { b'.' } else { *byte })
            .collect();
        key.extend_from_slice(b"..");
        let prefix = key.len();
        Some(Self { known, key, prefix })
    }

    /// Do the assignment of the setter that the accessor would call.
    pub(super) fn assign(
        &mut self,
        object: &mut ZendObject,
        class: &zend_class_entry,
        name: &ZendStr,
        value: &Zval,
    ) -> Option<()> {
        // SAFETY: A live object keeps its class.
        let iterable = value.is_array()
            || value
                .object()
                .is_some_and(|value| unsafe { (*value.ce).get_iterator.is_some() });
        self.key.truncate(self.prefix);
        self.key.extend_from_slice(name.as_bytes());
        self.key
            .extend_from_slice(if iterable { b"..1" } else { b"..0" });
        let info = find_bytes(self.known, &self.key)?;
        if declared_field(info, INFO, "type")?.str()? != "method" {
            return None;
        }
        let method = declared_field(info, INFO, "name")?.str()?;
        let info = resolve(class, &method.to_ascii_lowercase(), value)?;
        store(object, class, info, value).then_some(())
    }
}

/// The property that a method assigns, if it does nothing else with the value.
fn resolve<'a>(
    class: &'a zend_class_entry,
    name: &str,
    value: &Zval,
) -> Option<&'a zend_property_info> {
    // SAFETY: The class owns its methods, their instructions, literals and
    // types, and its properties. No PHP code runs here.
    unsafe {
        let method = find_method(class, name)?;
        let blocked = ZEND_ACC_STATIC
            | ZEND_ACC_ABSTRACT
            | ZEND_ACC_DEPRECATED
            | ZEND_ACC_GENERATOR
            | RETURN_REFERENCE
            | VARIADIC
            | NO_DISCARD;
        if u32::from(method.type_) != ZEND_USER_FUNCTION
            || method.common.fn_flags & blocked != 0
            || method.common.fn_flags & ZEND_ACC_PUBLIC == 0
            || method.common.num_args != 1
            || method.op_array.last < 4
        {
            return None;
        }
        let argument = &(*method.op_array.arg_info).type_;
        if argument.type_mask & SPECIAL_ARGUMENT != 0 || !accepts(argument, value) {
            return None;
        }
        let scope = method.common.scope.as_ref()?;
        let returned = (method.common.fn_flags & HAS_RETURN_TYPE != 0)
            .then(|| &(*method.op_array.arg_info.sub(1)).type_);
        let name = assigned_property(
            std::slice::from_raw_parts(method.op_array.opcodes, method.op_array.last as usize),
            returned,
            scope,
        )?;
        // A private property of the class of the setter hides the others.
        let info = property(scope, name.as_bytes())
            .filter(|info| info.flags & ZEND_ACC_PRIVATE != 0)
            .or_else(|| property(class, name.as_bytes()))?;
        (info.flags & ZEND_ACC_PRIVATE == 0 || std::ptr::eq(info.ce, scope)).then_some(info)
    }
}

/// # Safety
///
/// The class must be live.
unsafe fn find_method<'a>(class: &'a zend_class_entry, name: &str) -> Option<&'a zend_function> {
    // SAFETY: The table of a class has its functions.
    unsafe {
        ext_php_rs::ffi::zend_hash_str_find(&class.function_table, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<zend_function>()
            .as_ref()
    }
}

/// # Safety
///
/// The instructions must belong to a live method with one argument.
unsafe fn assigned_property<'a>(
    code: &[zend_op],
    returned: Option<&zend_type>,
    scope: &zend_class_entry,
) -> Option<&'a ZendStr> {
    // SAFETY: The operands match the kinds that are checked first. PHP stores
    // the literals at a distance from the instruction on 64-bit systems.
    unsafe {
        let literal = |line: &zend_op, constant: u32| {
            std::ptr::from_ref(line)
                .byte_offset(constant.cast_signed() as isize)
                .cast::<Zval>()
                .as_ref()
        };
        let [receive, assign, data, end, ..] = code else {
            return None;
        };
        if !matches!(receive.opcode, RECV | RECV_INIT)
            || assign.opcode != ASSIGN_OBJ
            || assign.op1_type != UNUSED
            || assign.op2_type != CONST
            || assign.result_type != UNUSED
            || data.opcode != OP_DATA
            || data.op1_type != receive.result_type
            || data.op1.var != receive.result.var
        {
            return None;
        }
        let valid = if end.opcode == FETCH_THIS {
            let same =
                |next: &zend_op| next.op1_type == end.result_type && next.op1.var == end.result.var;
            let verified = code
                .get(4)
                .is_some_and(|next| next.opcode == VERIFY_RETURN_TYPE && same(next));
            let last = code.get(4 + usize::from(verified))?;
            last.opcode == RETURN
                && same(last)
                && returned.is_none_or(|kind| returns_this(kind, scope))
        } else {
            end.opcode == RETURN
                && end.op1_type == CONST
                && literal(end, end.op1.constant)?.is_null()
                && returned.is_none_or(|kind| kind.type_mask & VOID_TYPE != 0)
        };
        if !valid {
            return None;
        }
        literal(assign, assign.op2.constant)?.zend_str()
    }
}

/// Whether the return type is static, self or the class of the method.
unsafe fn returns_this(kind: &zend_type, scope: &zend_class_entry) -> bool {
    if kind.type_mask & STATIC_TYPE != 0 {
        return true;
    }
    // SAFETY: The mark announces the name of a class.
    kind.type_mask & CLASS_NAME != 0
        && unsafe { kind.ptr.cast::<ZendStr>().as_ref() }.is_some_and(|name| {
            let name = name.as_bytes();
            // SAFETY: Classes keep their name.
            name.eq_ignore_ascii_case(b"self")
                || unsafe { scope.name.as_ref() }
                    .is_some_and(|scope| scope.as_bytes().eq_ignore_ascii_case(name))
        })
}
