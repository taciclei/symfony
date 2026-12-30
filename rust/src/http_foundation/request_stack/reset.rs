//! `RequestStack::resetRequestFormats()`

use crate::native_trait::Method;
use crate::registry::pending_exception;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{
    IS_NULL, IS_VOID, ZEND_ACC_LINKED, ZEND_ACC_STATIC, zend_class_entry, zend_execute_data,
    zend_hash_str_find, zend_property_info,
};
use ext_php_rs::types::{ZendObject, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals};
use std::cell::Cell;
use std::ffi::c_char;
use std::ptr;

const REQUEST: &str = r"Symfony\Component\HttpFoundation\Request";
const LOWERCASE: &str = r"symfony\component\httpfoundation\request";
const FORMATS: &str = "formats";

thread_local! {
    /// The static property. Zend keeps it at one address until the end of the
    /// request, even when a reference replaces its value.
    static SLOT: Cell<*mut Zval> = const { Cell::new(ptr::null_mut()) };
}

/// Forget the property of the request that ends.
pub(in crate::http_foundation) fn forget() {
    SLOT.set(ptr::null_mut());
}

unsafe extern "C" {
    fn zend_read_static_property(
        scope: *mut zend_class_entry,
        name: *const c_char,
        length: usize,
        silent: bool,
    ) -> *mut Zval;
    fn zend_update_static_property(
        scope: *mut zend_class_entry,
        name: *const c_char,
        length: usize,
        value: *mut Zval,
    ) -> i32;
}

/// The class of the requests, if it declares the static property itself, and
/// whether this property always accepts null.
fn owner() -> Option<(*mut zend_class_entry, bool)> {
    let globals = ExecutorGlobals::get();
    let classes = globals.class_table()?;
    // SAFETY: The table only has classes, and the table of the properties of a
    // class only has their descriptors. No PHP code runs while they are read.
    unsafe {
        let class = zend_hash_str_find(classes, LOWERCASE.as_ptr().cast(), LOWERCASE.len())
            .as_ref()?
            .value
            .ptr
            .cast::<zend_class_entry>();
        let entry = class.as_ref()?;
        let property = zend_hash_str_find(
            &entry.properties_info,
            FORMATS.as_ptr().cast(),
            FORMATS.len(),
        )
        .as_ref()?
        .value
        .ptr
        .cast::<zend_property_info>()
        .as_ref()?;
        (entry.ce_flags & ZEND_ACC_LINKED != 0
            && ptr::eq(property.ce, class)
            && property.flags & ZEND_ACC_STATIC != 0)
            .then_some((class, accepts_null(property.type_.type_mask)))
    }
}

/// A property without a type has an empty mask.
fn accepts_null(mask: u32) -> bool {
    mask == 0 || mask & (1 << IS_NULL) != 0
}

/// Load the class and report its errors as PHP does.
#[cold]
fn reflect() -> PhpResult {
    let Some(class) = ClassEntry::try_find("ReflectionProperty") else {
        return pending_exception();
    };
    let mut property = Zval::new();
    property.set_object(&mut ZendObject::new(class));
    property.try_call_method("__construct", vec![&REQUEST, &FORMATS])?;
    property.try_call_method("setValue", vec![&Zval::null(), &Zval::null()])?;
    Ok(())
}

unsafe extern "C" fn reset(_call: *mut zend_execute_data, _result: *mut Zval) {
    // SAFETY: This request resolved the slot, and nothing borrows it here.
    if let Some(slot) = unsafe { SLOT.get().as_mut() }
        && !slot.is_reference()
    {
        // A destructor can fill the property again, so it must run last.
        drop(std::mem::replace(slot, Zval::null()));
        return;
    }
    // The property belongs to Request even when the stack holds a subclass.
    if let Some((class, nullable)) = owner() {
        // SAFETY: ReflectionProperty::setValue() makes the same update. Zend
        // checks the type of a reference, and a destructor sees the new value.
        unsafe {
            if nullable {
                SLOT.set(zend_read_static_property(
                    class,
                    FORMATS.as_ptr().cast(),
                    FORMATS.len(),
                    true,
                ));
            }
            zend_update_static_property(
                class,
                FORMATS.as_ptr().cast(),
                FORMATS.len(),
                &mut Zval::null(),
            )
        };
    } else if let Err(error) = reflect() {
        error.throw();
    }
}

pub(crate) fn register() {
    crate::native_trait::register(
        r"Symfony\Component\HttpFoundation\Internal\RequestStackReset",
        [Method {
            name: c"resetRequestFormats",
            returns: 1 << IS_VOID,
            handler: reset,
            comment: None,
        }],
    );
}

#[cfg(test)]
mod tests {
    use super::accepts_null;
    use ext_php_rs::ffi::{IS_ARRAY, IS_NULL};

    #[test]
    fn only_a_nullable_or_untyped_property_is_written_directly() {
        assert!(accepts_null(0));
        assert!(accepts_null(1 << IS_ARRAY | 1 << IS_NULL));
        assert!(!accepts_null(1 << IS_ARRAY));
    }
}
