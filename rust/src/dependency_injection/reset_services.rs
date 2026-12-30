//! Reset the services of a compiled container between two requests.
//! PHP handles a service itself if a call needs its scope or its messages.

use ext_php_rs::ffi::{
    IS_FALSE, IS_LONG, IS_PTR, IS_TRUE, ZEND_ACC_DEPRECATED, ZEND_ACC_PUBLIC, ZEND_ACC_STATIC,
    ZEND_USER_FUNCTION, std_object_handlers, zend_call_known_function, zend_execute_data,
    zend_function, zend_hash_str_find, zend_is_true, zend_object, zend_throw_error,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ExecutorGlobals, ce};
use std::ffi::CStr;
use std::ptr::{self, NonNull};

use super::lookup::{registry_offsets, reset_methods_offset};
use super::reset_call::custom_proxy;
use super::reset_loop::{Services, Stopped, run};
use super::tagged_reset::{Call, tagged};
use crate::frameless::{Function, arguments, variable};
use crate::registry::symfony_zend_has_exception;
use crate::values::{Probe, packed, probe_key};

/// The calls that a plan holds without an allocation.
const FEW_CALLS: usize = 4;

/// PHP looks up the longer names that are not in lower case.
const LONGEST_NAME: usize = 64;

/// An attribute of PHP 8.5: the warning names the calling line.
const NO_DISCARD: u32 = 1 << 29;

struct Calls {
    functions: [*mut zend_function; FEW_CALLS],
    count: usize,
    others: Vec<*mut zend_function>,
    /// The names of the missing methods, for __call(). They follow the order
    /// of the calls, each with its position.
    missing: Vec<(usize, Zval)>,
    /// The proxies of PHP code say themselves whether they are initialized:
    /// isLazyObjectInitialized(true), then isProxyInitialized().
    probes: [Option<NonNull<zend_function>>; 2],
}

struct Container<'a> {
    resetter: &'a Zval,
    methods: usize,
    object: &'a Zval,
    services: usize,
    privates: usize,
    sources: &'a [Zval],
    current: *mut Zval,
    /// The variable of the caller that keeps the first exception.
    failure: *mut Zval,
    /// The last exception of the selected service. PHP keeps it in $e until
    /// the next one, or until the end of this service.
    last: Option<Zval>,
}

/// Whether PHP would call a method of this name without looking at the caller.
/// Zend reports the use of a deprecated method itself.
unsafe fn callable(function: *mut zend_function) -> bool {
    // SAFETY: The caller supplies a function of a linked class.
    let common = unsafe { (*function).common };
    common.fn_flags & (ZEND_ACC_PUBLIC | NO_DISCARD) == ZEND_ACC_PUBLIC
        && common.required_num_args == 0
}

/// The function behind an entry of a method table.
fn function(slot: &Zval) -> Option<*mut zend_function> {
    // SAFETY: The method table of a linked class only holds functions.
    unsafe {
        (u32::from(slot.u1.v.type_) == IS_PTR).then(|| slot.value.ptr.cast::<zend_function>())
    }
}

/// Find a method that PHP would call without looking at the caller.
/// The outer None leaves the call to PHP. A missing method is Some(None).
fn method(object: &ZendObject, name: &ZendStr) -> Option<Option<*mut zend_function>> {
    let bytes = name.as_bytes();
    // SAFETY: The object keeps its class and handlers. The table owns the
    // slots and the functions, and nothing calls PHP.
    let slot = unsafe {
        let table = &(*object.ce).function_table;
        match probe_key::<true>(table, name) {
            Probe::Found(slot) => Some(slot),
            // The keys of the table are in lower case.
            _ => {
                let mut lower = [0; LONGEST_NAME];
                let lower = lower.get_mut(..bytes.len())?;
                for (target, byte) in lower.iter_mut().zip(bytes) {
                    *target = byte.to_ascii_lowercase();
                }
                zend_hash_str_find(table, lower.as_ptr().cast(), lower.len()).as_ref()
            }
        }
    };
    let Some(slot) = slot else {
        return Some(None);
    };
    let function = function(slot)?;
    // SAFETY: The class of this live object owns the function.
    unsafe { callable(function) }.then_some(Some(function))
}

/// The methods that tell whether a proxy written in PHP is initialized.
/// None leaves this proxy to PHP.
#[cold]
fn probes(object: &ZendObject) -> Option<[Option<NonNull<zend_function>>; 2]> {
    let find = |interface: &str, method: &CStr| {
        // SAFETY: The class of a live object is linked, so that this list
        // holds every interface. It owns its functions.
        unsafe {
            let class = &*object.ce;
            let interfaces = class.__bindgen_anon_3.interfaces;
            if !(0..class.num_interfaces as usize)
                .any(|i| (**interfaces.add(i)).name() == Some(interface))
            {
                return Some(None);
            }
            let table = &class.function_table;
            let slot = zend_hash_str_find(table, method.as_ptr(), method.count_bytes());
            let function = function(slot.as_ref()?)?;
            callable(function).then(|| NonNull::new(function))
        }
    };
    Some([
        find(
            r"Symfony\Component\VarExporter\LazyObjectInterface",
            c"islazyobjectinitialized",
        )?,
        find(
            r"ProxyManager\Proxy\LazyLoadingInterface",
            c"isproxyinitialized",
        )?,
    ])
}

/// Call a method that the plan accepted. An exception stays in the engine.
///
/// # Safety
///
/// The class of the object must own the function. The caller keeps the object.
unsafe fn invoke(
    object: *mut zend_object,
    function: *mut zend_function,
    arguments: &mut [Zval],
) -> Zval {
    let mut result = Zval::null();
    // SAFETY: The caller supplies the function and its object. The arguments
    // are owned and stay in place.
    unsafe {
        let class = (*object).ce;
        let object = if (*function).common.fn_flags & ZEND_ACC_STATIC == 0 {
            object
        } else {
            ptr::null_mut()
        };
        zend_call_known_function(
            function,
            object,
            class,
            &raw mut result,
            arguments.len() as u32,
            arguments.as_mut_ptr(),
            ptr::null_mut(),
        );
    }
    result
}

/// The __call() of a class, which receives the calls of missing methods.
fn caller(object: &ZendObject) -> Option<*mut zend_function> {
    // SAFETY: A live object keeps its class, which owns the function.
    unsafe {
        let function = (*object.ce).__call;
        (u32::from(function.as_ref()?.common.type_) == ZEND_USER_FUNCTION
            && (*function).common.fn_flags & (ZEND_ACC_DEPRECATED | NO_DISCARD) == 0)
            .then_some(function)
    }
}

fn row(source: &Zval) -> Option<(bool, &Zval, &Zval)> {
    let [public, id, key] = packed(source.array()?)? else {
        return None;
    };
    (id.is_string() && key.is_string() && (public.is_true() || public.is_false())).then_some((
        public.is_true(),
        id,
        key,
    ))
}

/// Read an array property. An earlier call can replace its value.
///
/// # Safety
///
/// The offset must belong to the class of this object.
unsafe fn map(object: &Zval, offset: usize) -> Option<&ZendHashTable> {
    // SAFETY: The caller checked the declared slot of this live object.
    unsafe { &*object.value.obj.byte_add(offset).cast::<Zval>() }
        .dereference()
        .array()
}

impl Services for Container<'_> {
    type Calls = Calls;

    fn select(&mut self, position: usize) -> Result<bool, Stopped> {
        let Some((public, id, _)) = self.sources.get(position).and_then(row) else {
            // SAFETY: Only the static text is read. The caller returns to PHP.
            unsafe { zend_throw_error(ptr::null_mut(), c"The reset source is invalid.".as_ptr()) };
            return Err(Stopped);
        };
        let offset = if public { self.services } else { self.privates };
        // SAFETY: Both offsets belong to the class of this container.
        let services = unsafe { map(self.object, offset) };
        let Some(service) = services.and_then(|services| super::entry(services, id)) else {
            return Ok(false);
        };
        // SAFETY: Only this loop writes the variable of its caller. The new
        // value is in place before a destructor of the previous one runs.
        unsafe {
            drop(ptr::replace(self.current, service.shallow_clone()));
            if symfony_zend_has_exception() {
                return Err(Stopped);
            }
        }
        Ok(true)
    }

    fn plan(&self, position: usize) -> Option<Calls> {
        // SAFETY: The variable of the caller keeps the selected service.
        let object = unsafe { &*self.current }.object()?;
        let (_, _, key) = row(self.sources.get(position)?)?;
        // A nested reset() can end with a shutdown, which drops the methods.
        // SAFETY: The offset belongs to the class of this resetter.
        let methods = super::entry(unsafe { map(self.resetter, self.methods)? }, key)?;
        // SAFETY: A live object keeps its class and handlers.
        let custom = unsafe {
            let read = (*object.handlers).get_method? as usize;
            if read != std_object_handlers.get_method? as usize {
                return None;
            }
            custom_proxy(&*object.ce)
        };
        let mut calls = Calls {
            functions: [ptr::null_mut(); FEW_CALLS],
            count: 0,
            others: Vec::new(),
            missing: Vec::new(),
            probes: [None; 2],
        };
        if custom {
            calls.probes = probes(object)?;
        } else if uninitialized(object) {
            return Some(calls);
        }
        for entry in packed(methods.array()?)? {
            let [name, optional, mode] = packed(entry.array()?)? else {
                return None;
            };
            let mode = if mode.is_null() {
                None
            } else {
                Some(mode.zend_str()?.as_bytes())
            };
            match tagged((), mode, false) {
                Call::Skip => continue,
                Call::Name(()) => {}
                _ => return None,
            }
            let text = name.zend_str().filter(|name| !name.is_empty())?;
            let function = match method(object, text)? {
                Some(function) => function,
                None if optional.is_true() => continue,
                None => {
                    calls.missing.push((calls.count, name.shallow_clone()));
                    caller(object)?
                }
            };
            match calls.functions.get_mut(calls.count) {
                Some(slot) => *slot = function,
                None => calls.others.push(function),
            }
            calls.count += 1;
        }
        Some(calls)
    }

    fn call(&mut self, calls: Calls) -> Result<(), Stopped> {
        // SAFETY: The variable of the caller keeps the object of this plan.
        let service = unsafe { &*self.current };
        // SAFETY: The plan checked that it is an object.
        let object = unsafe { service.value.obj };
        // A stack trace taken by a method holds a reference to the variable,
        // which can replace the object before the next call.
        let _kept = (calls.count > 1 || calls.probes != [None; 2]).then(|| service.shallow_clone());
        if calls.probes != [None; 2] && !self.initialized(&calls.probes)? {
            return Ok(());
        }
        if calls.missing.is_empty() && calls.others.is_empty() {
            for &function in calls.functions.iter().take(calls.count) {
                // SAFETY: The plan found the method in the class of the object.
                unsafe { invoke(object, function, &mut []) };
                self.check()?;
            }
            return self.finish();
        }
        let mut missing = calls.missing.into_iter().peekable();
        let functions = calls.functions.into_iter().take(calls.count);
        for (index, function) in functions.chain(calls.others).enumerate() {
            // SAFETY: The plan found the function in the class of the object.
            // __call() receives the name of the method and an empty list.
            unsafe {
                if let Some((_, name)) = missing.next_if(|(position, _)| *position == index) {
                    invoke(object, function, &mut [name, Zval::new_array()]);
                } else {
                    invoke(object, function, &mut []);
                }
            }
            self.check()?;
        }
        self.finish()
    }
}

fn uninitialized(object: &ZendObject) -> bool {
    object.is_lazy() && !object.is_lazy_initialized()
}

impl Container<'_> {
    /// Ask a proxy written in PHP. Its exceptions end the loop.
    #[cold]
    fn initialized(&self, probes: &[Option<NonNull<zend_function>>; 2]) -> Result<bool, Stopped> {
        // SAFETY: The variable of the caller keeps the object of this plan,
        // whose class owns the functions.
        unsafe {
            let object = (*self.current).value.obj;
            for (probe, partial) in probes.iter().zip([true, false]) {
                let Some(probe) = probe else {
                    continue;
                };
                let mut argument = Zval::new();
                argument.set_bool(true);
                let arguments = &mut [argument][..usize::from(partial)];
                let answer = invoke(object, probe.as_ptr(), arguments);
                if symfony_zend_has_exception() {
                    return Err(Stopped);
                }
                if !zend_is_true(&raw const answer) {
                    return Ok(false);
                }
            }
            Ok(!uninitialized(&*object))
        }
    }

    /// Keep the exception of the last call for the end of the loop.
    #[inline]
    fn check(&mut self) -> Result<(), Stopped> {
        // SAFETY: Read the flag of the current executor.
        if unsafe { symfony_zend_has_exception() } {
            self.catch()
        } else {
            Ok(())
        }
    }

    /// Forget the exceptions of the selected service, except the first of all.
    #[inline]
    fn finish(&mut self) -> Result<(), Stopped> {
        if self.last.is_none() {
            return Ok(());
        }
        self.release(None)
    }

    /// Replace the last exception. The destructor of the previous one, or of
    /// an object that it holds, can throw.
    #[cold]
    fn release(&mut self, next: Option<Zval>) -> Result<(), Stopped> {
        drop(std::mem::replace(&mut self.last, next));
        // SAFETY: Read the flag of the current executor.
        if unsafe { symfony_zend_has_exception() } {
            Err(Stopped)
        } else {
            Ok(())
        }
    }

    /// Keep the first exception. The one of exit() goes through.
    #[cold]
    fn catch(&mut self) -> Result<(), Stopped> {
        // SAFETY: The executor keeps the pending exception and its class.
        let catchable = unsafe {
            ExecutorGlobals::get()
                .exception
                .as_ref()
                .is_some_and(|e| (*e.ce).instance_of(ce::throwable()))
        };
        if !catchable {
            return Err(Stopped);
        }
        let Some(mut exception) = ExecutorGlobals::take_exception() else {
            return Ok(());
        };
        let mut caught = Zval::new();
        caught.set_object(&mut exception);
        self.release(Some(caught))?;
        // SAFETY: The frame keeps this reference to the variable.
        unsafe {
            if (*self.failure).is_null()
                && let Some(caught) = &self.last
            {
                self.failure.write(caught.shallow_clone());
            }
        }
        Ok(())
    }
}

/// # Safety
///
/// Current and failure must be the variables of the caller that hold the last
/// service and the first exception.
unsafe fn reset(
    [resetter, container, sources, position]: [&Zval; 4],
    current: *mut Zval,
    failure: *mut Zval,
) -> Zval {
    let mut result = Zval::new();
    result.set_bool(false);
    let (Some(object), Some(sources), Some(position)) = (
        container.object(),
        sources.array().and_then(packed),
        position.long().and_then(|i| usize::try_from(i).ok()),
    ) else {
        return result;
    };
    // PHP can still run the iterator before the first call.
    if position == 0 && sources.first().and_then(row).is_none() {
        return result;
    }
    // SAFETY: The frame keeps the container during the whole call.
    let Some((services, privates)) = (unsafe { registry_offsets(object) }) else {
        return result;
    };
    // SAFETY: The frame keeps the resetter during the whole call.
    let Some(methods) = resetter
        .object()
        .and_then(|resetter| unsafe { reset_methods_offset(resetter) })
    else {
        return result;
    };
    let mut container = Container {
        resetter,
        methods,
        object: container,
        services,
        privates,
        sources,
        current,
        failure,
        last: None,
    };
    match run(&mut container, position..sources.len()) {
        // Zend releases the result of a call that throws. The variable itself
        // can live longer, in the arguments of the exception.
        // SAFETY: Only this loop writes the variable of its caller.
        Err(Stopped) => return unsafe { ptr::replace(current, Zval::null()) },
        Ok(None) => result.set_bool(true),
        Ok(Some(position)) => result.set_long(position as i64),
    }
    result
}

unsafe extern "C" fn regular(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend supplies the frame and an empty result. The frame owns the
    // arguments, even if a method replaces the properties they come from. The
    // signature makes the last two references.
    unsafe {
        if let Some([resetter, container, sources, position, _, _]) = arguments(call) {
            result.write(reset(
                [resetter, container, sources, position],
                variable(call, 5),
                variable(call, 6),
            ));
        }
    }
}

// An exception needs the frame of this function: there is no direct handler.
static RESET_SERVICES: Function<7> = Function::new(
    c"symfony_rust_reset_services",
    1 << IS_FALSE | 1 << IS_LONG | 1 << IS_TRUE,
    [
        c"",
        c"resetter",
        c"container",
        c"sources",
        c"position",
        c"service",
        c"throwable",
    ],
    regular,
    ptr::null_mut(),
)
.by_reference(5)
.by_reference(6);

pub(crate) fn register() -> i32 {
    RESET_SERVICES.register()
}
