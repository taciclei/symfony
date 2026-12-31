//! Read live service maps for get(), has(), initialized() and make().
//! Only class metadata is cached. PHP invokes factories in the original frame.
use std::cell::Cell;
use std::ffi::CStr;
use std::mem::MaybeUninit;
use std::ptr::{self, NonNull};

use ext_php_rs::ffi::{
    IS_ARRAY, IS_FALSE, IS_NULL, IS_OBJECT, IS_OBJECT_EX, IS_STRING, MAY_BE_BOOL,
    MODULE_PERSISTENT, USING_ZTS, ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_CLOSURE,
    ZEND_USER_FUNCTION, ext_php_rs_executor_globals, zend_class_entry, zend_execute_data,
    zend_executor_globals, zend_frameless_function_info, zend_function, zend_function_entry,
    zend_internal_arg_info, zend_type, zend_wrong_parameters_count_error,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

use super::selection::{self, Selection};
use crate::values::{Probe, probe_key};

mod arguments;
mod callback;
mod checks;
mod direct;
mod factories;
mod loading;
pub(crate) use loading::retained_key;
mod maker;
mod reference;
mod scoped;
pub(super) use direct::registry_offsets;
pub(super) use reference::read as locator_reference;

const CONTAINER: &str = r"Symfony\Component\DependencyInjection\Container";

#[derive(Clone, Copy)]
struct Layout {
    owner: NonNull<zend_class_entry>,
    method: *mut zend_function,
    services: usize,
    aliases: usize,
    factories: usize,
}

// Match Zend's executor globals. A non-threaded interpreter runs one
// request at a time. ZTS builds must keep each executor's offsets separate.
// The cache only holds copied metadata. No reference to the cache escapes.
#[derive(Clone, Copy)]
struct Bindings {
    runtime: Option<factories::Layout>,
    cycle_ready: bool,
    container_cycle_ready: bool,
    names_ready: u32,
    locator: Option<arguments::Layout>,
    locator_types_ready: bool,
    reference: Option<reference::Layout>,
    typed_reference: Option<reference::Layout>,
    get: Option<Layout>,
    direct: Option<direct::Layout>,
    checks: Option<checks::Layout>,
    maker: Option<maker::Layout>,
    resetter: Option<(NonNull<zend_class_entry>, usize)>,
    has: *mut zend_function,
    initialized: *mut zend_function,
}

const EMPTY: Bindings = Bindings {
    runtime: None,
    cycle_ready: false,
    container_cycle_ready: false,
    names_ready: 0,
    locator: None,
    locator_types_ready: false,
    reference: None,
    typed_reference: None,
    get: None,
    direct: None,
    checks: None,
    maker: None,
    resetter: None,
    has: ptr::null_mut(),
    initialized: ptr::null_mut(),
};

static mut NTS: Bindings = EMPTY;

thread_local! {
    static ZTS: Cell<Bindings> = const { Cell::new(EMPTY) };
}

// Only the active PHP executor may access its own request metadata.
#[inline(always)]
unsafe fn bindings() -> Bindings {
    if USING_ZTS == 0 {
        // SAFETY: Only the single NTS executor enters this branch.
        unsafe { NTS }
    } else {
        ZTS.get()
    }
}

unsafe fn store(bindings: Bindings) {
    if USING_ZTS == 0 {
        // SAFETY: Only the single NTS executor enters this branch.
        unsafe { NTS = bindings };
    } else {
        ZTS.set(bindings);
    }
}

pub(crate) unsafe fn reset() {
    // SAFETY: Both callers are request hooks on the current executor.
    unsafe { store(EMPTY) };
}

/// The offset of the reset methods in a ServicesResetter.
///
/// # Safety
///
/// The object must belong to the current executor.
pub(super) unsafe fn reset_methods_offset(object: &ZendObject) -> Option<usize> {
    const RESETTER: &str = r"Symfony\Component\DependencyInjection\ServicesResetter";
    // SAFETY: The metadata belongs to this executor.
    if let Some((owner, offset)) = unsafe { bindings().resetter }
        && owner.as_ptr() == object.ce
    {
        return Some(offset);
    }
    let class = object.get_class_entry();
    let mut scope = class;
    while scope.name() != Some(RESETTER) {
        scope = scope.parent()?;
    }
    let offset = crate::values::private_array_offset(class, scope, "resetMethods")?;
    let resetter = Some((NonNull::new(object.ce)?, offset));
    // SAFETY: Only the executor owning this class can see the metadata.
    unsafe {
        store(Bindings {
            resetter,
            ..bindings()
        });
    }
    Some(offset)
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Operation {
    Get,
    Has,
    Initialized,
}

fn operation(name: &[u8], parameters: u32) -> Option<Operation> {
    match (name, parameters) {
        (b"get", 2) => Some(Operation::Get),
        (b"has", 1) => Some(Operation::Has),
        (b"initialized", 1) => Some(Operation::Initialized),
        _ => None,
    }
}

fn stable_method(flags: u32) -> bool {
    flags & (ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE) == 0
}

// Only original PHP methods live for the entire request. A first-class
// callable can disappear as soon as the caller returns.
struct Caller<'a> {
    operation: Operation,
    scope: &'a zend_class_entry,
    stable: bool,
}

#[cold]
fn caller<'a>(frame: &'a zend_execute_data, object: &ZendObject) -> Option<Caller<'a>> {
    // SAFETY: The live frame owns the function, declaring scope and name.
    let (method, scope, name) = unsafe {
        let method = &frame.func.as_ref()?.common;
        (
            method,
            method.scope.as_ref()?,
            method.function_name.as_ref()?,
        )
    };
    if u32::from(method.type_) != ZEND_USER_FUNCTION
        || scope.name()? != CONTAINER
        || !object.instance_of(scope)
    {
        return None;
    }
    Some(Caller {
        operation: operation(name.as_bytes(), method.num_args)?,
        scope,
        stable: stable_method(method.fn_flags),
    })
}

#[cold]
unsafe fn bind(frame: &zend_execute_data, object: &ZendObject) -> Option<Layout> {
    let Caller {
        operation: Operation::Get,
        scope,
        stable,
    } = caller(frame, object)?
    else {
        return None;
    };
    let class = object.get_class_entry();
    let offset = |name| crate::values::protected_array_offset(class, scope, name);
    let layout = Layout {
        owner: NonNull::new(object.ce)?,
        method: frame.func,
        services: offset("services")?,
        aliases: offset("aliases")?,
        factories: offset("factories")?,
    };
    if stable {
        // SAFETY: This is the active executor that supplied the frame.
        unsafe {
            store(Bindings {
                get: Some(layout),
                ..bindings()
            })
        };
    }
    Some(layout)
}

#[inline(always)]
unsafe fn table(owner: &Zval, offset: usize) -> Option<&ZendHashTable> {
    // SAFETY: The class and method identities match the checked offsets.
    // No callback can run before we copy the selected object or key.
    unsafe {
        let slot = &*owner.value.obj.byte_add(offset).cast::<Zval>();
        if u32::from(slot.u1.v.type_) != IS_ARRAY {
            return None;
        }
        slot.value.arr.as_ref()
    }
}

#[inline(always)]
unsafe fn bound(caller: *const zend_execute_data, layout: Layout, result: &mut MaybeUninit<Zval>) {
    // SAFETY: bind verified Container::get() with two declared parameters.
    // Use the original stack pointer to reach argument one after the frame.
    let (owner, id) = unsafe {
        let start = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());
        (&(*caller).This, &*caller.cast::<Zval>().add(start))
    };
    if !id.is_string() {
        return reject(result);
    }
    let Some(key) = id.zend_str() else {
        return reject(result);
    };
    // SAFETY: The caller checked the layout for this exact receiver.
    let Some(services) = (unsafe { table(owner, layout.services) }) else {
        return reject(result);
    };
    let first = probe_key::<true>(services, key);
    if let Probe::Found(value) = first
        // SAFETY: The live mixed bucket has an initialized type tag.
        && unsafe { value.u1.type_info } == IS_OBJECT_EX
    {
        result.write(value.shallow_clone());
    } else {
        // SAFETY: Both offsets are from the same checked layout. No
        // callback can run before we finish consuming the first probe.
        unsafe {
            complete(
                owner,
                id,
                services,
                layout.aliases,
                layout.factories,
                first,
                result,
            )
        };
    }
}

// Keep the direct object return independent of the remaining map reads.
#[inline(never)]
unsafe fn complete(
    owner: &Zval,
    id: &Zval,
    services: &ZendHashTable,
    aliases: usize,
    factories: usize,
    first: Probe<'_>,
    result: &mut MaybeUninit<Zval>,
) {
    let resolve = || {
        if let Some(value) = first.finish(services, id).map(Zval::dereference)
            && !value.is_null()
        {
            return value.is_object().then(|| value.shallow_clone());
        }
        // SAFETY: The caller holds the checked receiver through selection.
        let aliases = unsafe { table(owner, aliases)? };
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
                // SAFETY: The factory offset belongs to the same checked layout.
                unsafe { table(owner, factories)? };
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
    };
    match resolve() {
        Some(value) => {
            result.write(value);
        }
        None => reject(result),
    }
}

#[cold]
fn reject(result: &mut MaybeUninit<Zval>) {
    let mut value = Zval::new();
    value.set_bool(false);
    result.write(value);
}

#[cold]
unsafe fn first_lookup(
    caller: *const zend_execute_data,
    object: &ZendObject,
    result: &mut MaybeUninit<Zval>,
) {
    // SAFETY: The current executor owns the frame and receiver. Read
    // arguments only when the scope, method and properties all match.
    unsafe {
        if let Some(layout) = bind(&*caller, object) {
            bound(caller, layout, result);
        } else {
            reject(result);
        }
    }
}

#[inline(always)]
unsafe fn current_frame() -> *const zend_execute_data {
    // SAFETY: PHP exposes executor_globals directly on non-threaded
    // builds. On ZTS the thread-local accessor selects the current VM.
    // The compile-time branch avoids importing the NTS symbol on ZTS.
    unsafe {
        let globals = if USING_ZTS == 0 {
            &raw mut executor_globals
        } else {
            ext_php_rs_executor_globals()
        };
        (*globals).current_execute_data
    }
}

unsafe extern "C" fn frameless(result: *mut Zval) {
    // SAFETY: The active caller owns the arguments and return slot.
    unsafe { lookup(current_frame(), result) }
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
    // absent caller. No PHP code runs while we borrow the frame or maps.
    let (frame, result) = unsafe { (caller.as_ref(), &mut *result.cast::<MaybeUninit<Zval>>()) };
    if let Some(frame) = frame
        && frame.This.is_object()
        && let Some(object) = frame.This.object()
        && !object.is_lazy()
    {
        // SAFETY: The handler runs on the active executor.
        if let Some(layout) = unsafe { bindings().get }
            && layout.method == frame.func
            && layout.owner.as_ptr() == object.ce
        {
            // SAFETY: The cached layout matches this class and method.
            return unsafe { bound(caller, layout, result) };
        } else {
            // SAFETY: Both references belong to this executor's live frame.
            return unsafe { first_lookup(caller, object, result) };
        }
    }
    reject(result);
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

impl Prototype {
    const fn new(mask: u32, handler: unsafe extern "C" fn(*mut Zval)) -> Self {
        Self {
            info: zend_internal_arg_info {
                name: ptr::null(),
                type_: zend_type {
                    ptr: ptr::null_mut(),
                    type_mask: mask,
                },
                default_value: ptr::null(),
            },
            direct: [
                zend_frameless_function_info {
                    handler: handler as *mut _,
                    num_args: 0,
                },
                zend_frameless_function_info {
                    handler: ptr::null_mut(),
                    num_args: 0,
                },
            ],
        }
    }

    fn entry(
        &'static self,
        name: &'static CStr,
        handler: unsafe extern "C" fn(*mut zend_execute_data, *mut Zval),
    ) -> zend_function_entry {
        zend_function_entry {
            fname: name.as_ptr(),
            handler: Some(handler),
            arg_info: &raw const self.info,
            num_args: 0,
            flags: 0,
            frameless_function_infos: self.direct.as_ptr(),
            doc_comment: ptr::null(),
        }
    }
}

static LOOKUP: Prototype = Prototype::new(
    (1 << IS_OBJECT) | (1 << IS_STRING) | (1 << IS_FALSE),
    frameless,
);
static CREATION: Prototype = Prototype::new(
    (1 << IS_ARRAY) | (1 << IS_STRING) | MAY_BE_BOOL | (1 << IS_NULL),
    maker::frameless::<false>,
);
static ROLLBACK: Prototype = Prototype::new(MAY_BE_BOOL | (1 << IS_NULL), maker::frameless::<true>);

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
    let entries = [
        LOOKUP.entry(c"symfony_rust_container_lookup", regular),
        CREATION.entry(c"symfony_rust_container_creation", maker::regular::<false>),
        ROLLBACK.entry(c"symfony_rust_container_rollback", maker::regular::<true>),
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
    // SAFETY: MINIT registers the global functions and a null terminator.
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

#[cfg(test)]
mod tests {
    use super::{Operation::*, operation, stable_method};
    use ext_php_rs::ffi::{ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_CLOSURE, ZEND_ACC_PUBLIC};

    #[test]
    fn recognize_only_the_public_adapters_and_their_declared_parameters() {
        assert_eq!(operation(b"get", 2), Some(Get));
        assert_eq!(operation(b"has", 1), Some(Has));
        assert_eq!(operation(b"initialized", 1), Some(Initialized));
        for name in [
            b"hasParameters".as_slice(),
            b"has\0",
            b"get",
            b"Initialized",
            b"",
        ] {
            assert_eq!(operation(name, 1), None);
        }
        assert_eq!(operation(b"initialized", 0), None);
        assert_eq!(operation(b"has", 2), None);
    }

    #[test]
    fn temporary_callables_cannot_become_cached_method_pointers() {
        assert!(stable_method(ZEND_ACC_PUBLIC));
        assert!(!stable_method(ZEND_ACC_PUBLIC | ZEND_ACC_CLOSURE));
        assert!(!stable_method(
            ZEND_ACC_PUBLIC | ZEND_ACC_CALL_VIA_TRAMPOLINE
        ));
    }
}
