use std::cell::Cell;
use std::mem::offset_of;
use std::ptr;

use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{
    IS_OBJECT_EX, ext_php_rs_executor_globals, zend_call_known_function, zend_class_entry,
    zend_execute_data, zend_function,
};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

type Executor = unsafe extern "C" fn(*mut zend_execute_data);
type CloneObject = unsafe extern "C" fn(*mut ZendObject) -> *mut ZendObject;

#[repr(C)]
#[derive(Clone, Copy, Default)]
struct Binding {
    class: *mut zend_class_entry,
    setter: *mut zend_function,
    offset: u32,
}

unsafe extern "C" {
    #[link_name = "symfony_zend_route_map_observed"]
    fn execution_observed() -> bool;
    static zend_execute_ex: Executor;
    fn execute_ex(frame: *mut zend_execute_data);
    fn zend_objects_clone_obj(source: *mut ZendObject) -> *mut ZendObject;
    fn symfony_zend_bag_plan(receiver: &Zval, links: *mut Binding, count: usize) -> i32;
    fn symfony_zend_bag_remember(receiver: &Zval, links: *const Binding, count: usize);
    fn symfony_zend_bag_bind(
        receiver: &Zval,
        name: *const u8,
        length: usize,
        link: &mut Binding,
        cloning: bool,
    ) -> bool;
    fn symfony_zend_bag_publish(receiver: &Zval, link: &Binding, parameters: &Zval) -> bool;
}

// Resolve every constructor before the first publication. A cold autoloader,
// populated object or overridden hook must retain the scoped callbacks instead.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_bags(args: &[Zval; 7]) -> bool {
    let [receiver, inputs @ ..] = args;
    if !inputs.iter().all(|value| value.is_array()) {
        return false;
    }
    let mut bindings = [Binding::default(); super::BAGS.len()];
    // SAFETY: The bridge verifies this receiver and all six uninitialized
    // properties. It can copy at most bindings.len() entries into this array.
    match unsafe { symfony_zend_bag_plan(receiver, bindings.as_mut_ptr(), bindings.len()) } {
        1 => {}
        0 => {
            for (name, link) in super::BAGS.iter().zip(&mut bindings) {
                // SAFETY: Names are static literals. No PHP callback runs
                // while resolving these loaded classes and set hooks.
                if !unsafe {
                    symfony_zend_bag_bind(receiver, name.as_ptr(), name.len(), link, false)
                } {
                    return false;
                }
            }
            // SAFETY: The complete layout belongs to this exact class.
            // Zend copies the metadata and clears it on request shutdown.
            unsafe { symfony_zend_bag_remember(receiver, bindings.as_ptr(), bindings.len()) };
        }
        _ => return false,
    }
    for (link, value) in bindings.iter().zip(inputs) {
        // SAFETY: The PHP call frame owns all seven arguments until this
        // function returns. Zend retains class metadata for the request.
        if !unsafe { symfony_zend_bag_publish(receiver, link, value) } {
            // Leave the original exception pending. Never replay prior writes.
            return false;
        }
    }
    true
}

// The clone has already received all seven bags. A null replacement
// preserves that clone, while an empty array requests a new empty bag.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_replacements(args: &[Zval; 7]) -> bool {
    let [receiver, body, query, attributes, cookies, files, server] = args;
    let inputs = [query, body, attributes, cookies, files, server];
    if !inputs.iter().all(|v| v.is_null() || v.is_array()) {
        return false;
    }
    let Some(layout) = cached_layout(receiver) else {
        return false;
    };
    let links = &layout.links[..super::COPY_BAGS.len()];
    if !(0..links.len()).all(|index| layout.bag(receiver, index, false).is_some()) {
        return false;
    }
    for (link, input) in links.iter().zip(inputs) {
        if input.is_null() {
            continue;
        }
        // SAFETY: The by-value PHP frame owns all seven arguments. Keep
        // exceptions pending and never replay an earlier publication.
        if !unsafe { symfony_zend_bag_publish(receiver, link, input) } {
            break;
        }
    }
    true
}

// An explicit null is an attribute, even though the cached request format
// can still fall back to the source. Read the target first, just like has().
#[unsafe(no_mangle)]
extern "C" fn symfony_request_inherit_format(
    source: &ZendHashTable,
    target: &ZendHashTable,
) -> bool {
    target.get("_format").is_none() && source.get("_format").is_some()
}

// Keep the base class warm when an application alternates between Request
// and a subclass. Only metadata survives, never a request or a bag object.
#[derive(Clone, Copy)]
struct CloneLayout {
    owner: *mut zend_class_entry,
    links: [Binding; 7],
}

thread_local! {
    static BASE: Cell<Option<CloneLayout>> = const { Cell::new(None) };
    static CHILD: Cell<Option<CloneLayout>> = const { Cell::new(None) };
}

pub(in crate::http_foundation) fn reset_clone_layout() {
    BASE.set(None);
    CHILD.set(None);
}

fn normal_executor() -> bool {
    // SAFETY: Only inspect the active PHP thread's executor and observer state.
    unsafe { !execution_observed() && ptr::fn_addr_eq(zend_execute_ex, execute_ex as Executor) }
}

fn cached_layout(receiver: &Zval) -> Option<CloneLayout> {
    if !receiver.is_object() || !normal_executor() {
        return None;
    }
    let object = receiver.object()?;
    if object.is_lazy() {
        return None;
    }
    layout_for(object.ce)
}

#[inline]
fn layout_for(owner: *mut zend_class_entry) -> Option<CloneLayout> {
    BASE.get()
        .filter(|layout| layout.owner == owner)
        .or_else(|| CHILD.get().filter(|layout| layout.owner == owner))
}

// Cloning starts with query before request and always copies headers.
// Resolve into a local array so a failed subclass bind cannot invalidate
// a previously verified layout.
#[cold]
fn bind_clone(receiver: &Zval) -> Option<CloneLayout> {
    let object = receiver.object()?;
    let class = object.get_class_entry();
    // SAFETY: The live receiver roots its class, clone method and scope.
    let scope = unsafe { class.clone.as_ref()?.common.scope.as_ref()? };
    if scope.name()? != r"Symfony\Component\HttpFoundation\Request"
        // SAFETY: Checks the class hierarchy without autoloading.
        || !unsafe { super::symfony_zend_is_request(receiver) }
    {
        return None;
    }
    let count = usize::try_from(class.default_properties_count).ok()?;
    let mut links = [Binding::default(); 7];
    for (name, link) in super::COPY_BAGS
        .into_iter()
        .chain(["headers"])
        .zip(&mut links)
    {
        // SAFETY: The name is static. Zend checks the declaring class,
        // setter, absence of a getter and the concrete bag constructor.
        if !unsafe { symfony_zend_bag_bind(receiver, name.as_ptr(), name.len(), link, true) } {
            return None;
        }
        let offset =
            (link.offset as usize).checked_sub(offset_of!(ZendObject, properties_table))?;
        if !offset.is_multiple_of(size_of::<Zval>()) || offset / size_of::<Zval>() >= count {
            return None;
        }
    }
    let layout = CloneLayout {
        owner: object.ce,
        links,
    };
    if ptr::eq(scope, class) {
        BASE.set(Some(layout));
    } else {
        CHILD.set(Some(layout));
    }
    Some(layout)
}

impl CloneLayout {
    #[inline]
    fn bag(&self, receiver: &Zval, index: usize, cloning: bool) -> Option<*mut ZendObject> {
        let link = self.links.get(index)?;
        if !receiver.is_object() || receiver.object()?.ce != self.owner {
            return None;
        }
        // SAFETY: Called with a verified clone layout for this exact class.
        // bind_clone checked the slot against its declared property count.
        // Read the object pointer only for a plain, initialized object slot.
        unsafe {
            let value = receiver
                .value
                .obj
                .byte_add(link.offset as usize)
                .cast::<Zval>()
                .as_ref()?;
            if !value.is_object() {
                return None;
            }
            let bag = value.object()?;
            if bag.ce != link.class || bag.is_lazy() {
                return None;
            }
            if cloning
                && (bag.gc.refcount < 2
                    || !ptr::fn_addr_eq(
                        bag.handlers.as_ref()?.clone_obj?,
                        zend_objects_clone_obj as CloneObject,
                    ))
            {
                return None;
            }
            Some(value.value.obj)
        }
    }
}

#[inline]
fn clone_layout(receiver: &Zval, caller: *mut zend_function) -> Option<CloneLayout> {
    if !receiver.is_object() || caller.is_null() || !normal_executor() {
        return None;
    }
    let object = receiver.object()?;
    if object.gc.refcount != 1 || object.get_class_entry().clone != caller || object.is_lazy() {
        return None;
    }
    let layout = layout_for(object.ce).or_else(|| bind_clone(receiver))?;
    (0..layout.links.len())
        .all(|index| layout.bag(receiver, index, true).is_some())
        .then_some(layout)
}

#[php_function]
pub fn symfony_rust_request_clone_bags() -> PhpResult<bool> {
    // SAFETY: The caller owns its This zval throughout the synchronous
    // call. Do not borrow the stack or any property across a setter.
    let globals = unsafe { ext_php_rs_executor_globals() };
    // SAFETY: The two live frames are inspected only before publication.
    let Some((receiver, caller)) = (unsafe {
        globals
            .as_ref()
            .and_then(|eg| eg.current_execute_data.as_ref())
            .and_then(|frame| frame.prev_execute_data.as_ref())
            .map(|frame| (&frame.This, frame.func))
    }) else {
        return Ok(false);
    };
    let Some(layout) = clone_layout(receiver, caller) else {
        return Ok(false);
    };
    for (index, link) in layout.links.iter().enumerate() {
        // Reacquire the live slot after each setter. Once writing starts,
        // never return false and replay a prefix in the PHP adapter.
        let source = layout
            .bag(receiver, index, true)
            .ok_or_else(|| PhpException::from("Request bags changed during cloning."))?;
        // SAFETY: The rooted, concrete bag has the standard clone handler
        // and no user clone or destructor. Zend returns an owned object.
        let cloned = unsafe { zend_objects_clone_obj(source) };
        if cloned.is_null() {
            return Err(PhpException::from("Unable to clone a request bag."));
        }
        // ZVAL_OBJ transfers the clone's single owned reference to this
        // fresh zval. Its Drop releases that reference even on exceptions.
        let mut argument = Zval::new();
        argument.value.obj = cloned;
        argument.u1.type_info = IS_OBJECT_EX;
        // SAFETY: The active PHP thread keeps its executor globals alive.
        if !unsafe { (*globals).exception }.is_null() {
            return Ok(true);
        }
        // SAFETY: The live clone owns this verified one-argument property
        // hook. Its argument remains rooted until the call returns.
        unsafe {
            zend_call_known_function(
                link.setter,
                receiver.value.obj,
                layout.owner,
                ptr::null_mut(),
                1,
                &raw mut argument,
                ptr::null_mut(),
            );
        }
        drop(argument);
        // SAFETY: Re-read the exception pointer after Zend has released
        // the temporary. Preserve the original exception and stop here.
        if !unsafe { (*globals).exception }.is_null() {
            return Ok(true);
        }
    }
    Ok(true)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_request_clone_bags))
}
