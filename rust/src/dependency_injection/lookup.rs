//! Resolve preloaded Container::get() calls without running user code.
//! Only class metadata is cached. PHP invokes factories in the original frame.
use std::cell::Cell;
use std::mem::offset_of;
use std::ptr;

use ext_php_rs::ffi::{
    IS_ARRAY, IS_FALSE, IS_OBJECT, IS_OBJECT_EX, IS_PTR, IS_STRING, MAY_BE_ANY, MODULE_PERSISTENT,
    USING_ZTS, ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_CLOSURE, ZEND_ACC_PROTECTED, ZEND_ACC_STATIC,
    ZEND_USER_FUNCTION, ext_php_rs_executor_globals, zend_class_entry, zend_execute_data,
    zend_executor_globals, zend_frameless_function_info, zend_function, zend_function_entry,
    zend_hash_str_find, zend_internal_arg_info, zend_property_info, zend_type,
    zend_wrong_parameters_count_error,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

use super::selection::{self, Selection};

#[derive(Clone, Copy)]
struct Layout {
    owner: *mut zend_class_entry,
    method: *mut zend_function,
    services: usize,
    aliases: usize,
    factories: usize,
}

thread_local! {
    static LAYOUT: Cell<Option<Layout>> = const { Cell::new(None) };
}

pub(crate) fn reset() {
    LAYOUT.set(None);
}

#[cold]
fn bind(frame: &zend_execute_data, object: &ZendObject) -> Option<Layout> {
    // SAFETY: This live PHP frame owns its user function, scope and name.
    let (method, scope) = unsafe {
        let method = &frame.func.as_ref()?.common;
        if method.type_ as u32 != ZEND_USER_FUNCTION
            || method.num_args != 2
            || method.function_name.as_ref()?.as_bytes() != b"get"
        {
            return None;
        }
        (method, method.scope.as_ref()?)
    };
    if scope.name()? != r"Symfony\Component\DependencyInjection\Container"
        || !object.instance_of(scope)
    {
        return None;
    }
    let class = object.get_class_entry();
    let count = usize::try_from(class.default_properties_count).ok()?;
    let offset = |name: &str| {
        // SAFETY: Read only this class's immutable property descriptors.
        // Check the slot and the original declaration before caching its offset.
        unsafe {
            let value =
                zend_hash_str_find(&class.properties_info, name.as_ptr().cast(), name.len())
                    .as_ref()?;
            if u32::from(value.u1.v.type_) != IS_PTR {
                return None;
            }
            let prop = value.value.ptr.cast::<zend_property_info>().as_ref()?;
            let bytes = prop.offset as usize;
            let start = bytes.checked_sub(offset_of!(ZendObject, properties_table))?;
            if prop.ce != method.scope
                || prop.type_.type_mask & MAY_BE_ANY != 1 << IS_ARRAY
                || !prop.hooks.is_null()
                || prop.flags & (ZEND_ACC_PROTECTED | ZEND_ACC_STATIC) != ZEND_ACC_PROTECTED
                || !start.is_multiple_of(size_of::<Zval>())
                || start / size_of::<Zval>() >= count
                || class.properties_info_table.is_null()
                || !ptr::eq(
                    *class.properties_info_table.add(start / size_of::<Zval>()),
                    prop,
                )
            {
                return None;
            }
            Some(bytes)
        }
    };
    let layout = Layout {
        owner: object.ce,
        method: frame.func,
        services: offset("services")?,
        aliases: offset("aliases")?,
        factories: offset("factories")?,
    };
    if method.fn_flags & (ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE) == 0 {
        LAYOUT.set(Some(layout));
    }
    Some(layout)
}

// The helper returns an owned service, a resolved identifier to invoke,
// or false when the PHP adapter must perform the original scoped reads.
#[inline(always)]
unsafe fn resolve(caller: *const zend_execute_data) -> Option<Zval> {
    // SAFETY: The caller, if present, remains on the Zend stack while the
    // helper borrows its arguments. Nothing here can invoke user code.
    let frame = unsafe { caller.as_ref()? };
    let owner = &frame.This;
    if !owner.is_object() {
        return None;
    }
    let object = owner.object()?;
    if object.is_lazy() {
        return None;
    }
    let layout = match LAYOUT.get() {
        Some(layout) if layout.owner == object.ce && layout.method == frame.func => layout,
        _ => bind(frame, object)?,
    };
    // SAFETY: bind verified Container::get() with two declared parameters.
    // PHP has received the typed id in slot one after ZEND_CALL_FRAME_SLOT.
    let id = unsafe {
        let start = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());
        &*caller.cast::<Zval>().add(start)
    };
    if !id.is_string() {
        return None;
    }
    let table = |offset| {
        // SAFETY: The class and method identities match the checked offsets.
        // No callback can run before we copy the selected object or key.
        unsafe {
            let slot = &*owner.value.obj.byte_add(offset).cast::<Zval>();
            if u32::from(slot.u1.v.type_) != IS_ARRAY {
                return None;
            }
            slot.value.arr.as_ref()
        }
    };
    let services = table(layout.services)?;
    if let Some(value) = super::entry(services, id) {
        return value.is_object().then(|| value.shallow_clone());
    }
    let aliases = table(layout.aliases)?;
    let value = match selection::after_miss(
        id,
        |key| super::entry(services, key),
        |key| super::entry(aliases, key),
        Zval::is_string,
        super::is_container,
        |_| None,
    ) {
        Selection::Shared(value) if value.is_object() => value,
        Selection::Container => owner,
        Selection::Make(target) => {
            // The adapter can read a plain factory map directly. An unset
            // or referenced map requires the original separated PHP reads.
            table(layout.factories)?;
            target
        }
        _ => return None,
    };
    let mut result = value.shallow_clone();
    if result.is_object() {
        // This also strips any call-frame flags from the container itself.
        result.u1.type_info = IS_OBJECT_EX;
    }
    Some(result)
}

unsafe extern "C" fn frameless(result: *mut Zval) {
    // SAFETY: PHP exposes executor_globals directly on non-threaded
    // builds. On ZTS the thread-local accessor selects the current VM.
    // The compile-time branch avoids importing the NTS symbol on ZTS.
    unsafe {
        let globals = if USING_ZTS == 0 {
            &raw mut executor_globals
        } else {
            ext_php_rs_executor_globals()
        };
        lookup((*globals).current_execute_data, result)
    }
}

unsafe extern "C" fn regular(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: The internal call owns the argument count and previous frame.
    unsafe {
        if (*call).This.u2.num_args != 0 {
            zend_wrong_parameters_count_error(0, 0);
            return;
        }
        lookup((*call).prev_execute_data, result);
    }
}

#[inline(always)]
unsafe fn lookup(caller: *const zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend supplies an uninitialized return slot and a live or
    // absent caller. Only an owned value is moved into the result.
    unsafe {
        let value = resolve(caller).unwrap_or_else(|| {
            let mut fallback = Zval::new();
            fallback.set_bool(false);
            fallback
        });
        result.write(value);
    }
}

// PHP 8.5 exposes a separate entry for zero-argument frameless calls.
// The immutable descriptors must outlive all opcache and worker requests.
struct Prototype {
    info: zend_internal_arg_info,
    direct: [zend_frameless_function_info; 2],
}

// SAFETY: Only null pointers and a process-lifetime function address are
// shared. No PHP objects, classes or request-local values are stored here.
unsafe impl Sync for Prototype {}

static PROTOTYPE: Prototype = Prototype {
    info: zend_internal_arg_info {
        name: ptr::null(),
        type_: zend_type {
            ptr: ptr::null_mut(),
            type_mask: (1 << IS_OBJECT) | (1 << IS_STRING) | (1 << IS_FALSE),
        },
        default_value: ptr::null(),
    },
    direct: [
        zend_frameless_function_info {
            handler: frameless as *mut _,
            num_args: 0,
        },
        zend_frameless_function_info {
            handler: ptr::null_mut(),
            num_args: 0,
        },
    ],
};

unsafe extern "C" {
    static mut executor_globals: zend_executor_globals;
    fn zend_register_functions(
        scope: *mut zend_class_entry,
        entries: *const zend_function_entry,
        table: *mut ZendHashTable,
        kind: i32,
    ) -> i32;
}

pub(crate) fn register() -> i32 {
    let entry = zend_function_entry {
        fname: c"symfony_rust_container_lookup".as_ptr(),
        handler: Some(regular),
        arg_info: &raw const PROTOTYPE.info,
        num_args: 0,
        flags: 0,
        frameless_function_infos: PROTOTYPE.direct.as_ptr(),
        doc_comment: ptr::null(),
    };
    let entries = [
        entry,
        zend_function_entry {
            fname: ptr::null(),
            handler: None,
            arg_info: ptr::null(),
            num_args: 0,
            flags: 0,
            frameless_function_infos: ptr::null(),
            doc_comment: ptr::null(),
        },
    ];
    // SAFETY: MINIT registers one global function and a null terminator.
    // Zend copies the entries. The signature and handlers remain static.
    unsafe {
        zend_register_functions(
            ptr::null_mut(),
            entries.as_ptr(),
            ptr::null_mut(),
            MODULE_PERSISTENT as i32,
        )
    }
}
