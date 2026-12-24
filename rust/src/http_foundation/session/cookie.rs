use super::super::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::Function;

fn perform(calls: &ZendHashTable, name: &str) -> PhpResult {
    cb(calls, name, vec![])?;
    pending_exception()
}

fn native(mode: &mut Property, function: &str) -> PhpResult<bool> {
    if mode.value().dereference().is_null() {
        let local = format!("symfony\\component\\httpfoundation\\session\\{function}");
        let builtin = Function::try_from_function(&local).is_none()
            && Function::try_from_function(function)
                .is_some_and(|value| matches!(value.function_type(), Ok(FunctionType::Internal)));
        mode.set(builtin.into_zval(false)?)?;
    }
    Ok(mode.value().dereference().coerce_to_bool())
}

enum CookieMatch {
    Header,
    Name,
    Identifier,
}

fn matches(
    mode: &mut Property,
    header: &Zval,
    prefix: &Zval,
    kind: CookieMatch,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    let (function, call, global, offset) = match kind {
        CookieMatch::Header => ("stripos", "prefix", "prefix_global", 0),
        CookieMatch::Name => ("strpos", "name", "name_global", 11),
        CookieMatch::Identifier => ("strpos", "id", "id_global", 11),
    };
    let builtin = native(mode, function)?;
    if builtin && let Some(header) = header.dereference().zend_str() {
        let bytes = header.as_bytes();
        if matches!(kind, CookieMatch::Header) {
            return Ok(bytes
                .get(..11)
                .is_some_and(|value| value.eq_ignore_ascii_case(b"Set-Cookie:")));
        }
        if let Some(tail) = bytes.get(11..) {
            let prefix = prefix
                .dereference()
                .zend_str()
                .ok_or_else(|| PhpException::from("Expected a session cookie prefix."))?;
            return Ok(tail.starts_with(prefix.as_bytes()));
        }
    }
    let result = cb(calls, if builtin { global } else { call }, vec![])?;
    let matched = result.dereference().long() == Some(offset);
    drop(result);
    pending_exception()?;
    Ok(matched)
}

fn each(
    headers: &Property,
    calls: &ZendHashTable,
    mut visit: impl FnMut(Zval) -> PhpResult,
) -> PhpResult {
    let source = copy(headers.value());
    if let Some(values) = source.array() {
        for (_, value) in values.iter() {
            visit(copy(value))?;
        }
    } else {
        let mut generator = cb(calls, "iterate", vec![])?;
        let cursor = crate::OwnedIterator(
            generator
                .traversable()
                .ok_or_else(|| PhpException::from("Missing session header iterator."))?,
        );
        if !cursor.0.rewind() {
            return Err(PhpException::from(
                "Unable to rewind the session header iterator.",
            ));
        }
        while cursor.0.valid() {
            visit(copy(cursor.0.get_current_data().ok_or_else(|| {
                PhpException::from("Missing session header.")
            })?))?;
            if !cursor.0.move_forward() {
                return Err(PhpException::from(
                    "Unable to advance the session header iterator.",
                ));
            }
        }
    }
    drop(source);
    pending_exception()
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_session_cookie(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = copy(
        slots
            .get_index(6)
            .ok_or_else(|| PhpException::from("Expected session cookie callbacks."))?,
    );
    let calls = array(&owned)?;
    let mut selected = Property::at(slots, 0)?;
    let prefix = Property::at(slots, 1)?;
    let with_id = Property::at(slots, 2)?;
    let mut others = Property::at(slots, 3)?;
    let mut headers = Property::at(slots, 4)?;
    let mut header = Property::at(slots, 5)?;
    let mut prefix_native = Property::at(slots, 7)?;
    let mut name_native = Property::at(slots, 8)?;
    let mut id_native = Property::at(slots, 9)?;
    perform(calls, "prefixes")?;
    headers.set(copy(&cb(calls, "headers", vec![])?))?;
    each(&headers, calls, |value| {
        header.set(value)?;
        if !matches(
            &mut prefix_native,
            header.value(),
            prefix.value(),
            CookieMatch::Header,
            calls,
        )? {
            return Ok(());
        }
        if matches(
            &mut name_native,
            header.value(),
            prefix.value(),
            CookieMatch::Name,
            calls,
        )? {
            selected.set(copy(header.value()))?;
            if matches(
                &mut id_native,
                header.value(),
                with_id.value(),
                CookieMatch::Identifier,
                calls,
            )? {
                return Ok(());
            }
        }
        crate::listener_array(others.value_mut())?.push(copy(header.value()))?;
        Ok(())
    })?;
    headers.set(Zval::null())?;
    if selected.value().dereference().is_null() {
        return Ok(Zval::null());
    }
    perform(calls, "remove")?;
    let preserved = copy(others.value());
    for (_, value) in array(&preserved)?.iter() {
        header.set(copy(value))?;
        perform(calls, "header")?;
    }
    Ok(copy(selected.value()))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_session_cookie))
}
