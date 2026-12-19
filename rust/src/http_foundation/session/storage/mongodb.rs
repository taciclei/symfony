use super::factory::builtin;
use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mongodb_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let options = Property::at(array(&state)?, 0)?;
    for name in ["database", "collection"] {
        if !array(options.value().dereference())?
            .get(name)
            .is_some_and(|value| !value.dereference().is_null())
        {
            return perform(calls, "invalid");
        }
    }
    if test(calls, "client")? {
        perform(calls, "resolve")?;
    }
    perform(calls, "manager")?;
    perform(calls, "namespace")?;
    let modes = copy(Property::at(slots, 2)?.value());
    if builtin(array(&modes)?, 0, "array_merge")? {
        let mut merged = ZendHashTable::new();
        for (name, value) in [
            ("id_field", "_id"),
            ("data_field", "data"),
            ("time_field", "time"),
            ("expiry_field", "expires_at"),
        ] {
            merged.insert(name, value)?;
        }
        cb(calls, "options", vec![&merged.into_zval(false)?])?;
    } else {
        perform(calls, "merge")?;
    }
    perform(calls, "ttl")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mongodb_clock(seconds: i64, slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let modes = copy(Property::at(slots, 1)?.value());
    if !builtin(array(&modes)?, 0, "time")? {
        return cb(calls, "expression", vec![]);
    }
    let clock = cb(calls, "clock", vec![])?;
    let clock = clock
        .dereference()
        .long()
        .ok_or_else(|| PhpException::from("Expected an integer session clock."))?;
    if let (Ok(clock), Ok(seconds)) = (isize::try_from(clock), isize::try_from(seconds))
        && let Some(sum) = clock.checked_add(seconds)
    {
        if let Some(milliseconds) = sum.checked_mul(1000) {
            return Ok((milliseconds as i64).into_zval(false)?);
        }
        return Ok((sum as f64 * 1000.0).into_zval(false)?);
    }
    Ok(((clock as f64 + seconds as f64) * 1000.0).into_zval(false)?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mongodb_ttl(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let value = cb(
        calls,
        if test(calls, "closure")? {
            "invoke"
        } else {
            "current"
        },
        vec![],
    )?;
    if value.dereference().is_null() {
        cb(calls, "ini", vec![])
    } else {
        Ok(value)
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mongodb_timestamp(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let data = Property::at(array(&state)?, 0)?;
    let mut empty = data
        .value()
        .dereference()
        .zend_str()
        .is_some_and(|value| value.is_empty());
    if !empty && test(calls, "codec")? {
        let encoded = cb(calls, "encoded", vec![])?;
        empty = encoded
            .dereference()
            .is_identical(data.value().dereference());
        drop(encoded);
        pending_exception()?;
    }
    cb(calls, if empty { "destroy" } else { "update" }, vec![])
}

#[derive(Clone, Copy)]
enum Document {
    Id,
    Expired,
    Readable,
    WriteFields,
    TimestampFields,
    Projection,
    QueryOptions,
    Upsert,
    TimestampOptions,
    DeleteOptions,
    Update,
    All,
}

enum Operation {
    Destroy,
    Collect,
    Write,
    Clear,
    Timestamp,
}

fn append_document(result: &mut ZendHashTable, value: Zval) -> PhpResult {
    for (key, value) in array(&value)?.iter() {
        result.insert(key, value.shallow_clone())?;
    }
    drop(value);
    pending_exception()
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mongodb_document(operation: i64, slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let document = match operation {
        0 => Document::Id,
        1 => Document::Expired,
        2 => Document::Readable,
        3 => Document::WriteFields,
        4 => Document::TimestampFields,
        5 => Document::Projection,
        6 => Document::QueryOptions,
        7 => Document::Upsert,
        8 => Document::TimestampOptions,
        9 => Document::DeleteOptions,
        10 => Document::Update,
        11 => Document::All,
        _ => return Err(PhpException::from("Unknown MongoDB session document.")),
    };
    let mut result = ZendHashTable::new();
    match document {
        Document::Id => append_document(&mut result, cb(calls, "id", vec![])?)?,
        Document::Expired | Document::Readable => {
            if matches!(document, Document::Readable) {
                append_document(&mut result, cb(calls, "id", vec![])?)?;
            }
            let operator = if matches!(document, Document::Expired) {
                "$lt"
            } else {
                "$gte"
            }
            .into_zval(false)?;
            append_document(&mut result, cb(calls, "bound", vec![&operator])?)?;
        }
        Document::WriteFields | Document::TimestampFields => {
            for field in ["time", "expiry"] {
                append_document(&mut result, cb(calls, field, vec![])?)?;
            }
            if matches!(document, Document::WriteFields) {
                append_document(&mut result, cb(calls, "data", vec![])?)?;
            }
        }
        Document::Projection => {
            result.insert("_id", false)?;
            append_document(&mut result, cb(calls, "projection", vec![])?)?;
        }
        Document::QueryOptions => {
            result.insert("projection", symfony_rust_mongodb_document(5, slots)?)?;
            result.insert("limit", 1_i64)?;
        }
        Document::Upsert => result.insert("upsert", true)?,
        Document::TimestampOptions => result.insert("multi", false)?,
        Document::DeleteOptions => result.insert("limit", 1_i64)?,
        Document::Update => result.insert("$set", cb(calls, "fields", vec![])?)?,
        Document::All => {}
    }
    Ok(result.into_zval(false)?)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mongodb_execute(operation: i64, slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let (operation, operations): (Operation, &[&str]) = match operation {
        0 => (Operation::Destroy, &["prepare", "delete", "execute"]),
        1 => (Operation::Collect, &["prepare", "delete", "execute"]),
        2 => (
            Operation::Write,
            &["ttl", "expiry", "fields", "prepare", "update", "execute"],
        ),
        3 => (Operation::Clear, &["prepare", "delete", "execute"]),
        4 => (
            Operation::Timestamp,
            &["ttl", "expiry", "prepare", "update", "execute"],
        ),
        _ => return Err(PhpException::from("Unknown MongoDB session operation.")),
    };
    for operation in operations {
        perform(calls, operation)?;
    }
    if matches!(operation, Operation::Collect) {
        let count = cb(calls, "count", vec![])?;
        return if count.dereference().is_null() {
            Ok(false.into_zval(false)?)
        } else {
            Ok(count)
        };
    }
    if matches!(operation, Operation::Clear) {
        Ok(Zval::null())
    } else {
        Ok(true.into_zval(false)?)
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_mongodb_read(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let state = array(&state)?;
    let source = Property::at(state, 0)?;
    let mut document = Property::at(state, 1)?;
    perform(calls, "query")?;
    let mut source = copy(source.value());
    let cursor = crate::OwnedIterator(
        source
            .traversable()
            .ok_or_else(|| PhpException::from("Missing MongoDB session cursor."))?,
    );
    if !cursor.0.rewind() {
        return Err(PhpException::from(
            "Unable to rewind the MongoDB session cursor.",
        ));
    }
    let valid = cursor.0.valid();
    pending_exception()?;
    if valid {
        document.set(copy(cursor.0.get_current_data().ok_or_else(|| {
            PhpException::from("Missing MongoDB session document.")
        })?))?;
        cb(calls, "data", vec![])
    } else {
        Ok("".into_zval(false)?)
    }
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_mongodb_construct))
        .function(wrap_function!(symfony_rust_mongodb_clock))
        .function(wrap_function!(symfony_rust_mongodb_ttl))
        .function(wrap_function!(symfony_rust_mongodb_timestamp))
        .function(wrap_function!(symfony_rust_mongodb_document))
        .function(wrap_function!(symfony_rust_mongodb_execute))
        .function(wrap_function!(symfony_rust_mongodb_read))
}
