use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::super::headers::{builtin, cb};
use super::super::bytes;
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

fn emit_values(fields: &mut Fields, replace: bool, calls: &ZendHashTable) -> PhpResult {
    let values = copy(fields.new_values.value());
    if let Some(values) = values.array() {
        for (_, value) in values.iter() {
            fields.value.set(copy(value))?;
            cb(calls, "emit", vec![&replace])?;
            pending_exception()?;
        }
    } else {
        let mut generator = cb(calls, "iterator", vec![])?;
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
            cb(calls, "emit", vec![&replace])?;
            pending_exception()?;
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
    if cb(calls, "sent", vec![])?.coerce_to_bool() {
        if !console(sapi) {
            cb(calls, "status", vec![])?;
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
    let headers = copy(&cb(calls, "headers", vec![])?);
    for (name, values) in array(&headers)?.iter() {
        fields.values.set(copy(values))?;
        fields.name.set(key_value(name)?)?;
        cb(calls, "previous", vec![])?;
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
            let difference = cb(calls, "removed", vec![])?;
            let changed = difference.coerce_to_bool();
            drop(difference);
            pending_exception()?;
            changed
        };
        if removed {
            cb(calls, "remove", vec![])?;
            pending_exception()?;
            fields.previous.set(Zval::null())?;
        }
        if fields.previous.value().dereference().is_null() {
            fields.new_values.set(copy(fields.values.value()))?;
        } else {
            cb(calls, "difference", vec![])?;
            pending_exception()?;
        }
        emit_values(&mut fields, replace, calls)?;
        if informational {
            cb(calls, "remember", vec![])?;
            pending_exception()?;
        }
    }
    drop(headers);
    pending_exception()?;
    let cookies = copy(&cb(calls, "cookies", vec![])?);
    for (_, cookie) in array(&cookies)?.iter() {
        fields.cookie.set(copy(cookie))?;
        cb(calls, "cookie", vec![])?;
        pending_exception()?;
    }
    drop(cookies);
    pending_exception()?;
    cb(
        calls,
        if informational {
            "information"
        } else {
            "status"
        },
        vec![],
    )?;
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_http_response_headers))
}
