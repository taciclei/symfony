use std::ptr::{self, NonNull};

use crate::registry::{copy, pending_exception};
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{zend_call_known_function, zend_fetch_function_str};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::types::Zval;
use ext_php_rs::zend::Function;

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
    fn symfony_zend_call_closure(
        reader: *const Zval,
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

// Share the stack-based call across matcher readers and request input decoding.
pub(super) fn call_closure<const N: usize>(
    reader: &Zval,
    mut args: [Zval; N],
) -> PhpResult<Option<Zval>> {
    let reader = copy(reader);
    let mut result = Zval::null();
    // SAFETY: The reader, argument copies and return slot are individually
    // rooted across this synchronous call. Zend checks the closure type and
    // resolves the receiver and scope for this invocation only.
    let called =
        unsafe { symfony_zend_call_closure(&reader, N as u32, args.as_mut_ptr(), &mut result) };
    pending_exception()?;
    Ok(called.then_some(result))
}
