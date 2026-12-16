use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::Function;

fn group(slots: &ZendHashTable, index: i64) -> PhpResult<Zval> {
    Ok(copy(Property::at(slots, index)?.value()))
}

pub(super) fn builtin(modes: &ZendHashTable, index: i64, function: &str) -> PhpResult<bool> {
    let mut mode = Property::at(modes, index)?;
    if mode.value().dereference().is_null() {
        let local =
            format!("symfony\\component\\httpfoundation\\session\\storage\\handler\\{function}");
        let native = Function::try_from_function(&local).is_none()
            && Function::try_from_function(function)
                .is_some_and(|value| matches!(value.function_type(), Ok(FunctionType::Internal)));
        mode.set(native.into_zval(false)?)?;
    }
    Ok(mode.value().dereference().coerce_to_bool())
}

fn bytes(value: &Zval) -> Option<&[u8]> {
    value.dereference().zend_str().map(|value| value.as_bytes())
}

fn binary(value: &[u8]) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value.to_vec());
    result
}

fn tail(path: &Property, modes: &ZendHashTable, calls: &ZendHashTable) -> PhpResult<Zval> {
    let outer = builtin(modes, 1, "ltrim")?;
    let inner = builtin(modes, 2, "strrchr")?;
    if outer
        && inner
        && let Some(path) = bytes(path.value())
    {
        return Ok(binary(
            path.iter()
                .rposition(|byte| *byte == b';')
                .map_or(b"", |index| &path[index + 1..]),
        ));
    }
    cb(
        calls,
        match (outer, inner) {
            (true, true) => "tail_global",
            (true, false) => "tail_outer_global",
            (false, true) => "tail_inner_global",
            (false, false) => "tail",
        },
        vec![],
    )
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_native_file_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let path = Property::at(state, 0)?;
    let mut directory = Property::at(state, 1)?;
    let mut count = Property::at(state, 2)?;
    perform(calls, "initialize")?;
    let native = builtin(modes, 0, "substr_count")?;
    if native && let Some(path) = bytes(path.value()) {
        let count_value = i64::try_from(path.iter().filter(|byte| **byte == b';').count())
            .map_err(|_| {
                PhpException::from("Session path separator count exceeds PHP integer size.")
            })?;
        count.set(count_value.into_zval(false)?)?;
    } else {
        perform(calls, if native { "count_global" } else { "count" })?;
    }
    if count.value().dereference().coerce_to_bool() {
        let invalid = match count.value().dereference().long() {
            Some(count) => count > 2,
            None => test(calls, "too_many")?,
        };
        if invalid {
            return perform(calls, "invalid");
        }
        directory.set(tail(&path, modes, calls)?)?;
    }
    if directory.value().dereference().coerce_to_bool()
        && !test(calls, "directory")?
        && !test(calls, "mkdir")?
        && !test(calls, "directory")?
    {
        return perform(calls, "directory_error");
    }
    let configured = cb(calls, "path_ini", vec![])?;
    let changed = !path.value().dereference().is_identical(&configured);
    drop(configured);
    pending_exception()?;
    if changed {
        perform(calls, "path_write")?;
    }
    let handler = cb(calls, "handler_ini", vec![])?;
    let changed = bytes(&handler) != Some(b"files");
    drop(handler);
    pending_exception()?;
    if changed {
        perform(calls, "handler_write")?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_native_file_clear(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let mut path = Property::at(state, 0)?;
    let files = Property::at(state, 1)?;
    let mut file = Property::at(state, 2)?;
    perform(calls, "initialize")?;
    let native = builtin(modes, 0, "str_contains")?;
    let has_separator = if native && let Some(path) = bytes(path.value()) {
        path.contains(&b';')
    } else {
        test(
            calls,
            if native {
                "contains_global"
            } else {
                "contains"
            },
        )?
    };
    if has_separator {
        let directory = tail(&path, modes, calls)?;
        path.set(directory)?;
    }
    perform(calls, "files")?;
    let mut source = copy(files.value());
    let cursor = crate::OwnedIterator(
        source
            .traversable()
            .ok_or_else(|| PhpException::from("Missing session file iterator."))?,
    );
    if !cursor.0.rewind() {
        return Err(PhpException::from(
            "Unable to rewind the session file iterator.",
        ));
    }
    while cursor.0.valid() {
        file.set(copy(
            cursor
                .0
                .get_current_data()
                .ok_or_else(|| PhpException::from("Missing session file."))?,
        ))?;
        let native = builtin(modes, 3, "str_starts_with")?;
        let remove = if native {
            let name = cb(calls, "filename", vec![])?;
            let remove = bytes(&name).is_some_and(|name| name.starts_with(b"sess_"));
            drop(name);
            pending_exception()?;
            remove
        } else {
            test(calls, "prefix")?
        };
        if remove {
            perform(calls, "unlink")?;
        }
        if !cursor.0.move_forward() {
            return Err(PhpException::from(
                "Unable to advance the session file iterator.",
            ));
        }
    }
    drop(cursor);
    drop(source);
    pending_exception()
}

const PREFIXES: [&[u8]; 17] = [
    b"file://",
    b"redis:",
    b"rediss:",
    b"valkey:",
    b"valkeys:",
    b"memcached:",
    b"memcached:",
    b"pdo_oci://",
    b"mssql://",
    b"mysql://",
    b"mysql2://",
    b"pgsql://",
    b"postgres://",
    b"postgresql://",
    b"sqlsrv://",
    b"sqlite://",
    b"sqlite3://",
];

fn prefix(
    connection: &Property,
    index: usize,
    modes: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    let native = builtin(
        modes,
        i64::try_from(index).map_err(|_| PhpException::from("Invalid DSN prefix index."))?,
        "str_starts_with",
    )?;
    if native && let Some(connection) = bytes(connection.value()) {
        return Ok(connection.starts_with(PREFIXES[index]));
    }
    test(
        calls,
        &format!("prefix_{index}{}", if native { "_global" } else { "" }),
    )
}

fn merge(query: &Property, options: &mut Property, calls: &ZendHashTable) -> PhpResult {
    let left = query.value().dereference();
    if !left.coerce_to_bool() {
        return pending_exception();
    }
    let Some(left) = left.array() else {
        return perform(calls, "merge");
    };
    let right = array(options.value().dereference())?;
    let merged = if right.is_empty() {
        copy(query.value())
    } else {
        let mut result = left.to_owned();
        for (key, value) in right.iter() {
            if result.get(key.clone()).is_none() {
                result.insert(key, value.shallow_clone())?;
            }
        }
        result.into_zval(false)?
    };
    options.set(merged)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_handler_factory_create(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let connection = Property::at(state, 0)?;
    let mut options = Property::at(state, 1)?;
    let mut query = Property::at(state, 2)?;
    let mut path = Property::at(state, 3)?;
    if connection.value().dereference().is_string() {
        perform(calls, "url")?;
    } else {
        query.set(false.into_zval(false)?)?;
    }
    if query.value().dereference().coerce_to_bool() {
        perform(calls, "query")?;
        if test(calls, "ttl_closure")? {
            perform(calls, "ttl")?;
        }
    }
    merge(&query, &mut options, calls)?;
    for kind in ["redis", "relay", "redis_array", "redis_cluster", "predis"] {
        if test(calls, kind)? {
            return cb(calls, "redis_object", vec![]);
        }
    }
    if test(calls, "memcached")? {
        return cb(calls, "memcached_object", vec![]);
    }
    if test(calls, "pdo")? {
        return cb(calls, "pdo_object", vec![]);
    }
    if !connection.value().dereference().is_string() {
        return cb(calls, "object_error", vec![]);
    }
    if prefix(&connection, 0, modes, calls)? {
        let native = builtin(modes, 17, "substr")?;
        if native && let Some(connection) = bytes(connection.value()) {
            path.set(binary(connection.get(7..).unwrap_or_default()))?;
        } else {
            perform(calls, if native { "slice_global" } else { "slice" })?;
        }
        return cb(
            calls,
            if bytes(path.value()) == Some(b"") {
                "file_default"
            } else {
                "file_path"
            },
            vec![],
        );
    }
    for index in 1..=5 {
        if prefix(&connection, index, modes, calls)? {
            if !test(calls, "cache_available")? {
                return cb(calls, "cache_error", vec![]);
            }
            perform(
                calls,
                if prefix(&connection, 6, modes, calls)? {
                    "memcached_class"
                } else {
                    "redis_class"
                },
            )?;
            perform(calls, "strip_prefix")?;
            perform(calls, "cache_connection")?;
            return cb(calls, "cache_construct", vec![]);
        }
    }
    if prefix(&connection, 7, modes, calls)? {
        if !test(calls, "dbal_available")? {
            return cb(calls, "dbal_error", vec![]);
        }
        perform(calls, "oci")?;
        return cb(calls, "pdo_construct", vec![]);
    }
    for index in 8..PREFIXES.len() {
        if prefix(&connection, index, modes, calls)? {
            return cb(calls, "pdo_construct", vec![]);
        }
    }
    cb(calls, "unsupported", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_handler_factory_filter(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let modes = group(slots, 1)?;
    let modes = array(&modes)?;
    if !builtin(modes, 18, "array_intersect_key")? {
        return cb(calls, "filter", vec![]);
    }
    let options = cb(calls, "options", vec![])?;
    let Some(values) = options.dereference().array() else {
        drop(options);
        pending_exception()?;
        return cb(calls, "filter_global", vec![]);
    };
    let mut result = ZendHashTable::new();
    for (key, value) in values.iter() {
        let name = crate::registry::key_value(key.clone())?;
        if matches!(bytes(&name), Some(b"prefix" | b"ttl")) {
            result.insert(key, value.shallow_clone())?;
        }
    }
    drop(options);
    pending_exception()?;
    Ok(result.into_zval(false)?)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_native_file_construct))
        .function(wrap_function!(symfony_rust_native_file_clear))
        .function(wrap_function!(symfony_rust_handler_factory_create))
        .function(wrap_function!(symfony_rust_handler_factory_filter))
}
