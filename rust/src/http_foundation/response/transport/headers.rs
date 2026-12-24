use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::super::headers::{builtin, cb};
use super::super::{bytes, call_closure, call_no_args};
use super::console;
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::Property;

struct Fields {
    name: Property,
    values: Property,
    previous: Property,
    new_values: Property,
    value: Property,
    cookie: Property,
}

impl Fields {
    fn new(slots: &ZendHashTable) -> PhpResult<Self> {
        Ok(Self {
            name: Property::at(slots, 0)?,
            values: Property::at(slots, 1)?,
            previous: Property::at(slots, 2)?,
            new_values: Property::at(slots, 3)?,
            value: Property::at(slots, 4)?,
            cookie: Property::at(slots, 5)?,
        })
    }
}

fn emit(calls: &ZendHashTable, replace: bool) -> PhpResult {
    if let Some(output) = calls.get("emit")
        && call_closure(output, [replace.into_zval(false)?])?.is_some()
    {
        return pending_exception();
    }
    cb(calls, "emit", vec![&replace])?;
    pending_exception()
}

fn emit_values(fields: &mut Fields, replace: bool, calls: &ZendHashTable) -> PhpResult {
    let values = copy(fields.new_values.value());
    if let Some(values) = values.array() {
        for (_, value) in values.iter() {
            fields.value.set(copy(value))?;
            emit(calls, replace)?;
        }
    } else {
        let mut generator = call_no_args(calls, "iterator")?;
        let cursor = crate::OwnedIterator(
            generator
                .traversable()
                .ok_or_else(|| PhpException::from("Missing response header iterator."))?,
        );
        if !cursor.0.rewind() {
            return Err(PhpException::from(
                "Unable to rewind the response header iterator.",
            ));
        }
        while cursor.0.valid() {
            let value = copy(
                cursor
                    .0
                    .get_current_data()
                    .ok_or_else(|| PhpException::from("Missing response header value."))?,
            );
            fields.value.set(value)?;
            emit(calls, replace)?;
            if !cursor.0.move_forward() {
                return Err(PhpException::from(
                    "Unable to advance the response header iterator.",
                ));
            }
        }
        pending_exception()?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_headers(
    status: &Zval,
    sapi: &str,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    if call_no_args(calls, "sent")?.coerce_to_bool() {
        if !console(sapi) {
            call_no_args(calls, "status")?;
        }
        return pending_exception();
    }
    let informational = status
        .dereference()
        .long()
        .is_some_and(|value| (100..200).contains(&value));
    if informational && !builtin("function_exists", vec![&"headers_send"])?.coerce_to_bool() {
        return Ok(());
    }
    let mut fields = Fields::new(slots)?;
    let headers = copy(&call_no_args(calls, "headers")?);
    for (name, values) in array(&headers)?.iter() {
        fields.values.set(copy(values))?;
        fields.name.set(key_value(name)?)?;
        call_no_args(calls, "previous")?;
        pending_exception()?;
        if fields
            .previous
            .value()
            .dereference()
            .is_identical(fields.values.value().dereference())
        {
            continue;
        }
        let replace = if fields.name.value().dereference().is_string() {
            bytes(fields.name.value())?.eq_ignore_ascii_case(b"Content-Type")
        } else {
            false
        };
        let removed = if fields.previous.value().dereference().is_null() {
            false
        } else {
            let difference = call_no_args(calls, "removed")?;
            let changed = difference.coerce_to_bool();
            drop(difference);
            pending_exception()?;
            changed
        };
        if removed {
            call_no_args(calls, "remove")?;
            pending_exception()?;
            fields.previous.set(Zval::null())?;
        }
        if fields.previous.value().dereference().is_null() {
            fields.new_values.set(copy(fields.values.value()))?;
        } else {
            call_no_args(calls, "difference")?;
            pending_exception()?;
        }
        emit_values(&mut fields, replace, calls)?;
        if informational {
            call_no_args(calls, "remember")?;
            pending_exception()?;
        }
    }
    drop(headers);
    pending_exception()?;
    let cookies = copy(&call_no_args(calls, "cookies")?);
    for (_, cookie) in array(&cookies)?.iter() {
        fields.cookie.set(copy(cookie))?;
        call_no_args(calls, "cookie")?;
        pending_exception()?;
    }
    drop(cookies);
    pending_exception()?;
    let last = if informational {
        "information"
    } else {
        "status"
    };
    call_no_args(calls, last)?;
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_http_response_headers))
}
