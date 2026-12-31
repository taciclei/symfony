use std::mem::ManuallyDrop;
use std::ptr::{self, NonNull};

use crate::registry::pending_exception;
pub(super) use crate::values::call_closure;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{
    zend_call_known_function, zend_execute_data, zend_fetch_function_str, zend_hash_str_find,
};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::types::Zval;
use ext_php_rs::zend::Function;

type Executor = unsafe extern "C" fn(*mut zend_execute_data);

unsafe extern "C" {
    #[link_name = "symfony_zend_route_map_observed"]
    fn execution_observed() -> bool;
    static zend_execute_ex: Executor;
    fn execute_ex(frame: *mut zend_execute_data);
}

pub(super) fn normal_executor() -> bool {
    // SAFETY: Only inspect the active PHP thread's executor and observer state.
    unsafe { !execution_observed() && ptr::fn_addr_eq(zend_execute_ex, execute_ex as Executor) }
}

/// Call a public method by its name in lower case, like a call in PHP code.
pub(super) fn dispatch<const N: usize>(
    receiver: &Zval,
    method: &str,
    arguments: [&Zval; N],
) -> PhpResult<Zval> {
    let mut result = Zval::null();
    // SAFETY: The caller roots the object and the arguments. Zend copies the
    // arguments, so these ones keep no reference of their own.
    unsafe {
        let mut arguments = ManuallyDrop::new(arguments.map(|argument| ptr::read(argument)));
        let object = receiver.object().ok_or_else(unknown)?;
        let function = zend_hash_str_find(
            &raw const (*object.ce).function_table,
            method.as_ptr().cast(),
            method.len(),
        )
        .as_ref()
        .ok_or_else(unknown)?;
        zend_call_known_function(
            function.value.func,
            ptr::from_ref(object).cast_mut(),
            object.ce,
            &raw mut result,
            N as u32,
            arguments.as_mut_ptr(),
            ptr::null_mut(),
        );
    }
    pending_exception()?;
    Ok(result)
}

#[cold]
fn unknown() -> PhpException {
    PhpException::from("Expected an object with this method.")
}

// Resolve PHP's internal functions only for the current operation.
// Keep argument zvals on the stack and leave errors and limits to Zend.
pub(super) struct Builtin<const N: usize>(NonNull<Function>);

impl<const N: usize> Builtin<N> {
    fn lookup(name: &'static str) -> Option<Self> {
        // SAFETY: name is a lowercase ASCII literal with the supplied byte length.
        // Zend owns the returned function. Only internal functions are retained,
        // on the stack for this synchronous invocation within the current request.
        unsafe {
            let handler = NonNull::new(zend_fetch_function_str(name.as_ptr().cast(), name.len()))?;
            matches!(handler.as_ref().function_type(), Ok(FunctionType::Internal))
                .then_some(Self(handler))
        }
    }

    pub(super) fn call(&self, mut args: [Zval; N]) -> PhpResult<Zval> {
        let mut result = Zval::null();
        // SAFETY: The constructors below select global internal functions with
        // N positional, by-value parameters. The owned zvals and output slot
        // remain live and disjoint for the duration of the Zend call.
        unsafe {
            zend_call_known_function(
                self.0.as_ptr(),
                ptr::null_mut(),
                ptr::null_mut(),
                &raw mut result,
                N as u32,
                args.as_mut_ptr(),
                ptr::null_mut(),
            );
        }
        pending_exception()?;
        Ok(result)
    }
}

unsafe extern "C" {
    fn symfony_zend_call_public(
        receiver: *const Zval,
        name: *const std::ffi::c_char,
        length: usize,
        count: u32,
        arguments: *mut Zval,
        result: *mut Zval,
    ) -> bool;
    pub(super) fn symfony_zend_match_cached(
        pattern: *const Zval,
        subject: *const Zval,
        result: *mut Zval,
    ) -> bool;
}

pub(super) fn call_public<const N: usize>(
    receiver: &Zval,
    name: &'static str,
    args: &mut [Zval; N],
) -> PhpResult<Option<Zval>> {
    let mut result = Zval::null();
    // SAFETY: The receiver remains rooted during dispatch. The fixed, lowercase
    // names select public instance methods with by-value parameters.
    // The owned argument copies and return slot are disjoint and live until
    // Zend returns, including during exceptions and nested URL resolution.
    let called = unsafe {
        symfony_zend_call_public(
            receiver.dereference(),
            name.as_ptr().cast(),
            name.len(),
            N as u32,
            if N == 0 {
                std::ptr::null_mut()
            } else {
                args.as_mut_ptr()
            },
            &mut result,
        )
    };
    pending_exception()?;
    Ok(called.then_some(result))
}

impl Builtin<2> {
    pub(super) fn matches(&self, pattern: Zval, value: Zval) -> PhpResult<bool> {
        if !value.is_string() || !pattern.is_string() {
            return Ok(false);
        }
        let mut result = Zval::null();
        // SAFETY: Both strings and the distinct return slot stay rooted.
        // Zend pins its compiled pattern only for the duration of this call.
        let hit = unsafe { symfony_zend_match_cached(&pattern, &value, &mut result) };
        let matched = if hit {
            pending_exception()?;
            result
        } else {
            self.call([pattern, value])?
        };
        Ok(matched.coerce_to_bool())
    }

    pub(super) fn array_replace() -> Option<Self> {
        Self::lookup("array_replace")
    }

    pub(super) fn matcher() -> Option<Self> {
        Self::lookup("preg_match")
    }
}

impl Builtin<3> {
    pub(super) fn http_build_query() -> Option<Self> {
        Self::lookup("http_build_query")
    }

    pub(super) fn replacer() -> Option<Self> {
        Self::lookup("preg_replace")
    }
}
