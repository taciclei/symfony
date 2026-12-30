//! Native Container::get() and the earlier PHP service adapter. Only the
//! latter can defer a required make() call to its public PHP frame.
use std::ptr::{self, NonNull};

use ext_php_rs::ffi::{
    IS_OBJECT_EX, IS_PTR, ZEND_ACC_FAKE_CLOSURE, ZEND_ACC_PRIVATE, ZEND_ACC_STATIC,
    zend_class_entry, zend_execute_data, zend_function, zend_hash_str_find, zend_property_info,
    zend_throw_error,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

use super::{Bindings, CONTAINER, Operation, bindings, caller, scoped, store, table};
use crate::dependency_injection::{
    entry, is_container, optional,
    selection::{self, Selection},
};
use crate::values::protected_array_offset;

mod factory;

// Matching symfony_container_fields in zend_bridge.c. All offsets except
// maker are byte offsets in the object. maker indexes CE_STATIC_MEMBERS.
#[repr(C)]
#[derive(Clone, Copy)]
pub(super) struct Layout {
    owner: NonNull<zend_class_entry>,
    container: NonNull<zend_class_entry>,
    aliases: u32,
    services: u32,
    files: u32,
    methods: u32,
    factories: u32,
    maker: u32,
    loading: u32,
    privates: u32,
}

const NO_SLOT: u32 = u32::MAX;
const USER_CLASS: u8 = 2;
const REQUIRED: i64 = 1;

fn maker_offset(scope: &zend_class_entry) -> Option<u32> {
    let count = u32::try_from(scope.default_static_members_count).ok()?;
    // SAFETY: The linked class owns the static property descriptor.
    let info = unsafe {
        let key = c"make";
        let value =
            zend_hash_str_find(&scope.properties_info, key.as_ptr(), key.count_bytes()).as_ref()?;
        if u32::from(value.u1.v.type_) != IS_PTR {
            return None;
        }
        value.value.ptr.cast::<zend_property_info>().as_ref()?
    };
    (ptr::eq(info.ce, scope)
        && info.flags & ZEND_ACC_STATIC != 0
        && info.hooks.is_null()
        && info.offset < count)
        .then_some(info.offset)
}

#[cold]
unsafe fn bind(class: &zend_class_entry) -> Option<Layout> {
    if class.type_ as u8 != USER_CLASS {
        return None;
    }
    let mut scope = class;
    while scope.name() != Some(CONTAINER) {
        scope = scope.parent()?;
    }
    let offset = |name| u32::try_from(protected_array_offset(class, scope, name)?).ok();
    let layout = Layout {
        owner: NonNull::from(class),
        container: NonNull::from(scope),
        aliases: offset("aliases")?,
        services: offset("services")?,
        files: offset("fileMap")?,
        methods: offset("methodMap")?,
        factories: offset("factories")?,
        maker: maker_offset(scope)?,
        loading: offset("loading").unwrap_or(NO_SLOT),
        privates: offset("privates").unwrap_or(NO_SLOT),
    };
    // SAFETY: Only the executor owning this class can see the metadata.
    unsafe {
        store(Bindings {
            direct: Some(layout),
            ..bindings()
        })
    };
    Some(layout)
}

#[inline(always)]
unsafe fn layout(object: &ZendObject) -> Option<Layout> {
    // SAFETY: The metadata belongs to this executor and receiver class.
    unsafe {
        match bindings().direct {
            Some(layout) if layout.owner.as_ptr() == object.ce => Some(layout),
            _ => bind(object.get_class_entry()),
        }
    }
}

// A generated locator uses the same live container as get(). Never read
// either registry through a custom factory with a similar signature.
#[inline(always)]
pub(super) unsafe fn registries(
    owner: &Zval,
    scope: *const zend_class_entry,
) -> Option<(&ZendHashTable, &ZendHashTable)> {
    let object = owner.object()?;
    if object.is_lazy() {
        return None;
    }
    // SAFETY: Both offsets belong to the exact checked class. The caller
    // roots the closure receiver until the selected value has been copied.
    unsafe {
        let layout = layout(object)?;
        if !ptr::eq(layout.container.as_ptr(), scope) || layout.privates == NO_SLOT {
            return None;
        }
        Some((
            table(owner, layout.services as usize)?,
            table(owner, layout.privates as usize)?,
        ))
    }
}

/// The offsets of the public and private services in this container.
///
/// # Safety
///
/// The object must belong to the current executor.
pub(in crate::dependency_injection) unsafe fn registry_offsets(
    object: &ZendObject,
) -> Option<(usize, usize)> {
    if object.is_lazy() {
        return None;
    }
    // SAFETY: The caller supplies a live object of this executor.
    let layout = unsafe { layout(object)? };
    (layout.privates != NO_SLOT).then_some((layout.services as usize, layout.privates as usize))
}

// Builder and generated-service readers use the same property checks.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_container_layout(class: &zend_class_entry, out: *mut Layout) -> bool {
    // SAFETY: Zend supplies a linked class and a request-local output slot.
    unsafe {
        if let Some(layout) = bind(class) {
            out.write(layout);
            true
        } else {
            false
        }
    }
}

fn original_maker(flags: u32, name: &[u8]) -> bool {
    const FLAGS: u32 = ZEND_ACC_FAKE_CLOSURE | ZEND_ACC_PRIVATE | ZEND_ACC_STATIC;
    flags & FLAGS == FLAGS && name == b"make"
}

// A custom loading property or a nonempty guard still needs the PHP call.
// Numeric insertions can affect the next append even after removal.
#[inline(always)]
unsafe fn unavailable(
    layout: Layout,
    owner: &Zval,
    id: &Zval,
    handler: &zend_function,
    mode: i64,
) -> Option<bool> {
    // SAFETY: The checked receiver owns these exact slots. The caller
    // still roots the static maker and its live function header.
    let (files, methods) = unsafe {
        let method = &handler.common;
        if layout.loading == NO_SLOT
            || method.scope != layout.container.as_ptr()
            || !original_maker(method.fn_flags, method.function_name.as_ref()?.as_bytes())
            || table(owner, layout.loading as usize)?.nNumOfElements != 0
            || crate::dependency_injection::runtime_locators::numeric_key(id.zend_str()?).is_some()
        {
            return None;
        }
        (
            table(owner, layout.files as usize)?,
            table(owner, layout.methods as usize)?,
        )
    };
    Some(optional::unavailable(
        mode,
        || entry(files, id).is_some(),
        || entry(methods, id).is_some(),
    ))
}

unsafe extern "C" {
    fn symfony_zend_service_maker(scope: *mut zend_class_entry, offset: u32) -> *const Zval;
}

// A factory can reset the container, suspend a fiber or unregister itself.
// End all map borrows before crossing back into Zend. Invoke consumes its
// raw slots immediately, while the caller and its receiver still root them.
enum Action {
    Return(Zval),
    Deferred(Zval),
    Invoke(*const Zval, *const Zval),
}

// Two borrowed slots keep the common service lookup independent of the
// closure call. Only a pending factory or maker carries a resolved target.
struct Slots<'a> {
    target: Option<&'a Zval>,
    value: Option<&'a Zval>,
}

#[inline(never)]
fn select<'a>(
    owner: &'a Zval,
    id: &'a Zval,
    services: &'a ZendHashTable,
    aliases: &'a ZendHashTable,
    factories: &'a ZendHashTable,
) -> Slots<'a> {
    let selected = selection::select(
        id,
        |key| entry(services, key),
        |key| entry(aliases, key),
        Zval::is_string,
        is_container,
        |key| entry(factories, key),
    );
    match selected {
        Selection::Shared(value) => Slots {
            target: None,
            value: Some(value),
        },
        Selection::Container => Slots {
            target: None,
            value: Some(owner),
        },
        Selection::Factory(target, factory) => Slots {
            target: Some(target),
            value: Some(factory),
        },
        Selection::Make(target) => Slots {
            target: Some(target),
            value: None,
        },
        Selection::Scoped => Slots {
            target: None,
            value: None,
        },
    }
}

#[inline(always)]
unsafe fn resolve<const DEFER: bool>(owner: &Zval, id: &Zval, mode: i64) -> Option<Action> {
    if !owner.is_object() {
        return None;
    }
    let object = owner.object()?;
    if object.is_lazy() {
        return None;
    }
    // SAFETY: The live owner determines both the executor and the exact
    // class. Always read current map values, even after a cache hit.
    let layout = unsafe { layout(object)? };
    // SAFETY: All three offsets are mandatory for this exact receiver.
    let read = |offset: u32| unsafe { table(owner, offset as usize) };
    let services = read(layout.services)?;
    let aliases = read(layout.aliases)?;
    let factories = read(layout.factories)?;
    let slots = select(owner, id, services, aliases, factories);
    Some(match (slots.target, slots.value) {
        (None, Some(value)) => {
            let mut result = value.shallow_clone();
            if ptr::eq(owner, value) {
                result.u1.type_info = IS_OBJECT_EX;
            }
            Action::Return(result)
        }
        (Some(target), None) if DEFER && mode == REQUIRED => {
            Action::Deferred(target.shallow_clone())
        }
        (Some(target), factory) => {
            Action::Invoke(target, factory.map_or(ptr::null(), ptr::from_ref))
        }
        (None, None) => return None,
    })
}

enum Construction {
    Invoke(factory::Call),
    Unavailable,
}

// Keep the callback frame off the stack for direct and aliased hits.
// A missing factory selects the container's current static maker.
#[inline(never)]
unsafe fn dispatch(
    call: *mut zend_execute_data,
    result: *mut Zval,
    mode: i64,
    target: *const Zval,
    factory: *const Zval,
) {
    // SAFETY: Selection still roots both slots. No callback or conversion
    // can have run since it checked the receiver and class metadata.
    let prepare = || unsafe {
        let target = &*target;
        if let Some(factory) = factory.as_ref() {
            return factory::Call::bind(target, factory).map(Construction::Invoke);
        }
        let owner = &(*call).This;
        let layout = bindings().direct?;
        if layout.owner.as_ptr() != (*owner.value.obj).ce {
            return None;
        }
        let maker = symfony_zend_service_maker(layout.container.as_ptr(), layout.maker).as_ref()?;
        let invoke = factory::Call::bind(target, maker)?;
        if mode != REQUIRED
            && unavailable(layout, owner, target, invoke.handler(), mode) == Some(true)
        {
            return Some(Construction::Unavailable);
        }
        Some(Construction::Invoke(invoke))
    };
    // SAFETY: All map borrows end before invoking the selected closure.
    // Only Zend can unwrap a reference or verify a PHP return error.
    unsafe {
        match prepare() {
            Some(Construction::Invoke(invoke)) => {
                invoke.invoke(&raw const (*call).This, mode, result);
                scoped::check_result(call, result);
            }
            Some(Construction::Unavailable) => result.write(Zval::new()),
            None => scoped::service(call, result, mode),
        }
    }
}

const FIRST: usize = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());

#[inline(always)]
unsafe fn read<const DEFER: bool>(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: The public handler normalized the supplied arguments. A
    // checked user function has also run RECV_INIT for the default mode.
    let (mode, action) = unsafe {
        let id = call.cast::<Zval>().add(FIRST);
        let mode = if DEFER || (*call).This.u2.num_args >= 2 {
            (*id.add(1)).value.lval
        } else {
            REQUIRED
        };
        (mode, resolve::<DEFER>(&(*call).This, &*id, mode))
    };
    // SAFETY: No map borrow crosses a callback. Zend consumes the selected
    // slots before executing user code and owns return errors and exceptions.
    unsafe {
        match action {
            Some(Action::Return(value)) => {
                let valid = value.is_object() || value.is_null();
                result.write(value);
                if !valid {
                    scoped::check_result(call, result);
                }
            }
            Some(Action::Deferred(id)) => result.write(id),
            Some(Action::Invoke(target, factory)) => dispatch(call, result, mode, target, factory),
            None => scoped::service(call, result, mode),
        }
    }
}

#[unsafe(export_name = "zim_ContainerAvailability_get")]
unsafe extern "C" fn get(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Look only at supplied argument slots. Zend handles missing
    // arguments, references and weak or strict conversions in call order.
    unsafe {
        let count = (*call).This.u2.num_args;
        let id = call.cast::<Zval>().add(FIRST);
        if (count == 0 || !(*id).is_string() || (count >= 2 && !(*id.add(1)).is_long()))
            && !scoped::arguments(call, Operation::Get)
        {
            return;
        }
        read::<false>(call, result);
    }
}

// Keep the older zero-argument adapter callable by existing PHP installs.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_container_service(result: *mut Zval, call: *mut zend_execute_data) {
    // SAFETY: Only a validated PHP get() frame has two initialized slots.
    unsafe {
        if let Some(frame) = call.as_ref()
            && frame.This.is_object()
            && let Some(object) = frame.This.object()
            && caller(frame, object).is_some_and(|c| c.operation == Operation::Get)
        {
            let id = call.cast::<Zval>().add(FIRST);
            if (*id).is_string() && (*id.add(1)).is_long() {
                return read::<true>(call, result);
            }
        }
        zend_throw_error(
            ptr::null_mut(),
            c"Expected a Symfony container service lookup.".as_ptr(),
        );
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_original_private_static_callable_can_skip_construction() {
        let all = ZEND_ACC_FAKE_CLOSURE | ZEND_ACC_PRIVATE | ZEND_ACC_STATIC;
        assert!(original_maker(all, b"make"));
        for bit in [ZEND_ACC_FAKE_CLOSURE, ZEND_ACC_PRIVATE, ZEND_ACC_STATIC] {
            assert!(!original_maker(all & !bit, b"make"));
        }
        assert!(!original_maker(all, b"make\0"));
        assert!(!original_maker(all, b"create"));
    }
}
