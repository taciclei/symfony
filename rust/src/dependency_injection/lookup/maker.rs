//! Container::make() may run through a short-lived first-class callable.
//! Bind only the receiver class and property offsets. Recheck the live
//! frame, the guard and both service maps after every user callback.
use std::ptr::NonNull;

use ext_php_rs::ffi::{
    ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_PRIVATE, ZEND_ACC_STATIC, ZEND_USER_FUNCTION,
    zend_class_entry, zend_execute_data, zend_string, zend_wrong_parameters_count_error,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

use super::{Bindings, CONTAINER, bindings, current_frame, store, table};
use crate::dependency_injection::{
    creation::{self, Source},
    entry, optional,
    recovery::{self, Removal},
    slot,
};
use crate::values::protected_array_offset;

#[derive(Clone, Copy)]
pub(super) struct Layout {
    owner: NonNull<zend_class_entry>,
    scope: NonNull<zend_class_entry>,
    loading: usize,
    files: usize,
    methods: usize,
    services: usize,
    privates: Option<usize>,
}

#[cold]
unsafe fn bind(object: &ZendObject, scope: &zend_class_entry) -> Option<Layout> {
    if scope.name()? != CONTAINER || !object.instance_of(scope) {
        return None;
    }
    let class = object.get_class_entry();
    let offset = |name| protected_array_offset(class, scope, name);
    let layout = Layout {
        owner: NonNull::new(object.ce)?,
        scope: NonNull::from(scope),
        loading: offset("loading")?,
        files: offset("fileMap")?,
        methods: offset("methodMap")?,
        services: offset("services")?,
        privates: offset("privates"),
    };
    // SAFETY: Class metadata lives until the current request is reset.
    unsafe {
        store(Bindings {
            maker: Some(layout),
            ..bindings()
        })
    };
    Some(layout)
}

fn maker(name: &[u8], flags: u32, declared: u32) -> bool {
    const REQUIRED: u32 = ZEND_ACC_PRIVATE | ZEND_ACC_STATIC;
    declared == 3
        && flags & (REQUIRED | ZEND_ACC_CALL_VIA_TRAMPOLINE) == REQUIRED
        && name == b"make"
}

struct Call<'a> {
    layout: Layout,
    owner: &'a Zval,
    id: &'a Zval,
    behavior: i64,
}

impl<'a> Call<'a> {
    // The supplied frame and its three arguments must be live for 'a.
    #[inline(always)]
    unsafe fn inspect(frame: *const zend_execute_data) -> Option<Self> {
        // SAFETY: Read the function header before accessing any arguments.
        // Both the declared and the supplied counts cover the three slots.
        let (method, args) = unsafe {
            let call = frame.as_ref()?;
            let method = &call.func.as_ref()?.common;
            if call.This.u2.num_args < 3
                || u32::from(method.type_) != ZEND_USER_FUNCTION
                || !maker(
                    method.function_name.as_ref()?.as_bytes(),
                    method.fn_flags,
                    method.num_args,
                )
            {
                return None;
            }
            let start = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());
            (
                method,
                &*frame.cast::<Zval>().add(start).cast::<[Zval; 3]>(),
            )
        };
        let [owner, id, behavior] = args;
        if !owner.is_object() || !id.is_string() || !behavior.is_long() {
            return None;
        }
        let object = owner.object()?;
        if object.is_lazy() {
            return None;
        }
        // SAFETY: Only the active executor can access these offsets. Do
        // not cache a function pointer from a temporary closure.
        let layout = unsafe {
            match bindings().maker {
                Some(layout)
                    if layout.owner.as_ptr() == object.ce
                        && layout.scope.as_ptr() == method.scope =>
                {
                    layout
                }
                _ => bind(object, method.scope.as_ref()?)?,
            }
        };
        Some(Self {
            layout,
            owner,
            id,
            behavior: behavior.long()?,
        })
    }

    fn read(&self, offset: usize) -> Option<&ZendHashTable> {
        // SAFETY: Call is private and all offsets come from its checked layout.
        unsafe { table(self.owner, offset) }
    }

    fn rollback(self) -> Option<bool> {
        let services = self.read(self.layout.services)?;
        let privates = self.read(self.layout.privates?)?;
        match recovery::removal(slot(services, self.id).is_some(), || {
            slot(privates, self.id).is_some()
        }) {
            // A destructor may replace the private map during the public
            // unset. PHP must then perform both unsets in its original frame.
            Removal::Public => None,
            Removal::Private => Some(true),
            Removal::Done => Some(false),
        }
    }

    fn begin(self) -> Option<Step> {
        let loading = self.read(self.layout.loading)?;
        let files = self.read(self.layout.files)?;
        let methods = self.read(self.layout.methods)?;
        let guard = slot(loading, self.id);
        let source = creation::source(
            guard.is_some(),
            self.behavior == optional::IGNORE_ON_UNINITIALIZED_REFERENCE,
            || entry(files, self.id).is_some(),
            || entry(methods, self.id),
        );
        // SAFETY: inspect checked the two argument tags and bind checked
        // the loading property. The live frame roots both until commit.
        let (map, id) = unsafe {
            (
                self.owner
                    .value
                    .obj
                    .byte_add(self.layout.loading)
                    .cast::<Zval>(),
                self.id.value.str_,
            )
        };
        let mut result = Zval::new();
        match source {
            Source::Occupied => {
                // A reference to null needs PHP's write-through semantics.
                if guard?.dereference().is_null() {
                    return None;
                }
                return Some(Step::Cycle(loading, id));
            }
            Source::Unavailable => result.set_bool(false),
            Source::File => result.set_bool(true),
            Source::Method(value) if value.is_string() => result = value.shallow_clone(),
            Source::Method(_) => return None,
        }
        Some(Step::Mark(map, id, result))
    }
}

// No borrowed map or bucket crosses the Zend write. The owned result is
// already detached from methodMap if separating loading changes its storage.
enum Step {
    Cycle(*const ZendHashTable, *mut zend_string),
    Mark(*mut Zval, *mut zend_string, Zval),
}

unsafe extern "C" {
    fn symfony_zend_container_cycle(
        result: *mut Zval,
        loading: *const ZendHashTable,
        id: *mut zend_string,
    );
    fn symfony_zend_container_mark_loading(loading: *mut Zval, id: *mut zend_string);
}

#[inline(always)]
unsafe fn run<const ROLLBACK: bool>(frame: *const zend_execute_data, result: *mut Zval) {
    // SAFETY: Both adapters supply the live calling frame or null.
    let call = unsafe { Call::inspect(frame) };
    let mut value = Zval::new();
    if ROLLBACK {
        if let Some(private) = call.and_then(Call::rollback) {
            value.set_bool(private);
        }
    } else {
        match call.and_then(Call::begin) {
            Some(Step::Cycle(loading, id)) => {
                // SAFETY: No callback has run. Zend may leave null for the
                // first exception autoload or namespace function resolution.
                unsafe { symfony_zend_container_cycle(&mut value, loading, id) };
            }
            Some(Step::Mark(loading, id, source)) => {
                // SAFETY: The slot is absent, including null references.
                // No map borrow survives the separation and insertion.
                unsafe { symfony_zend_container_mark_loading(loading, id) };
                value = source;
            }
            None => {}
        }
    }
    // SAFETY: Zend passes an uninitialized return slot to either adapter.
    unsafe { result.write(value) };
}

pub(super) unsafe extern "C" fn regular<const ROLLBACK: bool>(
    call: *mut zend_execute_data,
    result: *mut Zval,
) {
    // SAFETY: The internal function has no parameters and inspects only
    // its caller, never the internal function's own argument slots.
    unsafe {
        if (*call).This.u2.num_args != 0 {
            zend_wrong_parameters_count_error(0, 0);
            return;
        }
        run::<ROLLBACK>((*call).prev_execute_data, result);
    }
}

pub(super) unsafe extern "C" fn frameless<const ROLLBACK: bool>(result: *mut Zval) {
    // SAFETY: Zend verified arity and left the caller as the active frame.
    unsafe { run::<ROLLBACK>(current_frame(), result) };
}

#[cfg(test)]
mod tests {
    use super::*;
    use ext_php_rs::ffi::ZEND_ACC_CLOSURE;

    #[test]
    fn accept_the_private_static_method_and_first_class_callable() {
        let flags = ZEND_ACC_PRIVATE | ZEND_ACC_STATIC;
        assert!(maker(b"make", flags, 3));
        assert!(maker(b"make", flags | ZEND_ACC_CLOSURE, 3));
        assert!(!maker(b"make", flags | ZEND_ACC_CALL_VIA_TRAMPOLINE, 3));
        assert!(!maker(b"make", ZEND_ACC_PRIVATE, 3));
        assert!(!maker(b"make", ZEND_ACC_STATIC, 3));
        assert!(!maker(b"make", flags, 2));
        assert!(!maker(b"make", flags, 4));
        assert!(!maker(b"make\0", flags, 3));
    }
}
