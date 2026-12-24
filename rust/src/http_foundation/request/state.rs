use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{copy, pending_exception};
use crate::values::CheckedCall;

// A reference is safe to read, but its storage and type constraints must
// stay with Zend on a miss. Never keep a borrowed value across a callback.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_cached(field: &Zval, list: bool) -> Option<&Zval> {
    let value = field.dereference();
    let ready = if list {
        value.is_array()
    } else {
        value.is_string()
    };
    ready.then_some(value)
}

// URI, base path and path info always return strings. Borrow the live
// string through any reference and let Zend retain it before the next call.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_cached_path(field: &Zval) -> Option<&ZendStr> {
    field.zend_str()
}

// A cached false is a decision. An uninitialized property still needs
// the request's virtual transport and header checks.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_cached_preference(field: &Zval) -> Option<&Zval> {
    let value = field.dereference();
    value.bool().map(|_| value)
}

// Request::$session is typed SessionInterface|Closure|null. Reading this slot
// never calls a factory. Only PHP's real Closure denotes a deferred session.
#[unsafe(no_mangle)]
pub(crate) extern "C" fn symfony_session_ready(field: &Zval) -> Option<&Zval> {
    SessionTarget::from_slot(field).value
}

#[unsafe(no_mangle)]
extern "C" fn symfony_session_present(field: &Zval, initialized_only: bool) -> bool {
    if initialized_only {
        return symfony_session_ready(field).is_some();
    }
    !field.dereference().is_null()
}

// The stack may need virtual dispatch even when the request appears empty.
// Only the stack supplies a receiver for deferred factories. A factory itself
// never crosses the public session boundary.
#[repr(u8)]
enum SessionKind {
    Missing,
    Ready,
    Deferred,
    Scoped,
}

#[repr(C)]
pub(crate) struct SessionTarget<'a> {
    value: Option<&'a Zval>,
    kind: SessionKind,
}

impl<'a> SessionTarget<'a> {
    pub(crate) fn from_slot(field: &'a Zval) -> Self {
        let value = field.dereference();
        if !value.is_object() {
            return Self::MISSING;
        }
        if crate::registry::is_closure(value) {
            return Self {
                value: None,
                kind: SessionKind::Deferred,
            };
        }
        Self {
            value: Some(value),
            kind: SessionKind::Ready,
        }
    }

    pub(crate) const MISSING: Self = Self {
        value: None,
        kind: SessionKind::Missing,
    };

    pub(crate) const SCOPED: Self = Self {
        value: None,
        kind: SessionKind::Scoped,
    };

    pub(crate) fn for_stack(self, request: &'a Zval) -> Self {
        match self.kind {
            SessionKind::Deferred => Self {
                value: Some(request.dereference()),
                ..self
            },
            _ => self,
        }
    }
}

// A ready or missing session needs no setter lookup. Keep factory
// execution in the native method when a subclass inherits the setter.
#[unsafe(no_mangle)]
extern "C" fn symfony_session_target<'a>(
    field: &'a Zval,
    child: Option<&Zval>,
) -> SessionTarget<'a> {
    let target = SessionTarget::from_slot(field);
    if let (SessionKind::Deferred, Some(request)) = (&target.kind, child) {
        // SAFETY: Zend supplies the active receiver with the verified
        // Request property. The lookup only compares method pointers.
        if !unsafe { symfony_zend_inherits_session_setter(request) } {
            return SessionTarget::SCOPED;
        }
    }
    target
}

unsafe extern "C" {
    fn symfony_zend_inherits_session_setter(child: &Zval) -> bool;
    fn symfony_zend_session_cookies(request: &Zval) -> *const ZendHashTable;
}

// An absent session must not even inspect a lazy cookie bag. A factory is
// present, but may run only once PHP has selected the receiver of has().
#[unsafe(no_mangle)]
extern "C" fn symfony_session_cookies(request: &Zval, field: &Zval) -> i32 {
    if !symfony_session_present(field, false) {
        return 0;
    }
    // SAFETY: The request roots the bag for this read. Zend checks its
    // layout and returns a borrowed map without invoking PHP.
    let Some(cookies) = (unsafe { symfony_zend_session_cookies(request).as_ref() }) else {
        return -1;
    };
    i32::from(!cookies.is_empty())
}

#[php_function]
pub fn symfony_rust_request_session(request: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut session = copy(&cb(calls, "read", vec![])?);
    if !cb(calls, "instance", vec![&session])?.coerce_to_bool() && !session.is_null() {
        let result = copy(&session.try_call(vec![])?);
        session = result;
        pending_exception()?;
        request.call_method("setSession", vec![&session])?;
    }
    if session.is_null() {
        return cb(calls, "missing", vec![]);
    }
    Ok(session)
}

#[php_function]
pub fn symfony_rust_request_has_session(skip: bool, calls: &ZendHashTable) -> PhpResult<bool> {
    if cb(calls, "read", vec![])?.is_null() {
        return Ok(false);
    }
    Ok(!skip || cb(calls, "instance", vec![&cb(calls, "read", vec![])?])?.coerce_to_bool())
}

#[php_function]
pub fn symfony_rust_request_previous_session(request: &Zval, cookies: &Zval) -> PhpResult<bool> {
    if !request.call_method("hasSession", vec![])?.coerce_to_bool()
        || !cookies
            .try_call(vec![])?
            .call_method("count", vec![])?
            .coerce_to_bool()
    {
        return Ok(false);
    }
    let cookies = cookies.try_call(vec![])?;
    let session = request.call_method("getSession", vec![])?;
    let name = session.call_method("getName", vec![])?;
    drop(session);
    pending_exception()?;
    Ok(cookies.call_method("has", vec![&name])?.coerce_to_bool())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_apply_default_locale(current: &Zval) -> bool {
    current.is_null()
}

#[php_function]
pub fn symfony_rust_request_default_locale(calls: &ZendHashTable) -> PhpResult {
    cb(calls, "write", vec![])?;
    pending_exception()?;
    if symfony_apply_default_locale(&cb(calls, "read", vec![])?) {
        cb(calls, "apply", vec![])?;
    }
    pending_exception()
}

// Bind only the class_exists call site. The Locale class can appear
// at any time, including between two writes on the same Request.
#[php_function]
pub fn symfony_rust_locale_builtin() -> bool {
    super::super::BuiltinSite::Locale.standard(true)
}

#[repr(i32)]
enum LocaleUpdate {
    Scoped = -1,
    Store = 0,
    Apply = 1,
}

unsafe extern "C" {
    fn symfony_zend_locale_target() -> i32;
}

// An explicit write targets the current locale. A default write must
// preserve a live explicit locale without binding class_exists yet.
// References and uninitialized slots require PHP's scoped assignment.
#[unsafe(no_mangle)]
extern "C" fn symfony_locale_update(current: &Zval, fallback: Option<&Zval>) -> LocaleUpdate {
    if !current.is_null() && !current.is_string() {
        return LocaleUpdate::Scoped;
    }
    if let Some(fallback) = fallback {
        if !fallback.is_string() {
            return LocaleUpdate::Scoped;
        }
        if !symfony_apply_default_locale(current) {
            return LocaleUpdate::Store;
        }
    }
    if !symfony_rust_locale_builtin() {
        return LocaleUpdate::Scoped;
    }
    // SAFETY: Inspects the active class table without autoload or callbacks.
    match unsafe { symfony_zend_locale_target() } {
        0 => LocaleUpdate::Store,
        1 => LocaleUpdate::Apply,
        _ => LocaleUpdate::Scoped,
    }
}

#[php_function]
pub fn symfony_rust_request_php_locale(apply: &Zval) -> PhpResult {
    if builtin("class_exists", vec![&"Locale", &false])?.coerce_to_bool() {
        apply.try_call(vec![])?;
    }
    pending_exception()
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_session))
        .function(wrap_function!(symfony_rust_request_has_session))
        .function(wrap_function!(symfony_rust_request_previous_session))
        .function(wrap_function!(symfony_rust_request_default_locale))
        .function(wrap_function!(symfony_rust_locale_builtin))
        .function(wrap_function!(symfony_rust_request_php_locale))
}
