use super::factory::builtin;
use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn group(slots: &ZendHashTable, index: i64) -> PhpResult<Zval> {
    Ok(copy(Property::at(slots, index)?.value()))
}

fn bytes(value: &Zval) -> Option<&[u8]> {
    value.dereference().zend_str().map(|value| value.as_bytes())
}

fn binary(value: &[u8]) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value.to_vec());
    result
}

fn field<'a>(value: &'a Property, key: &str) -> Option<&'a Zval> {
    value.value().dereference().array()?.get(key)
}

fn present(value: &Property, key: &str, calls: &ZendHashTable) -> PhpResult<bool> {
    if value.value().dereference().array().is_some() {
        return Ok(field(value, key).is_some_and(|value| !value.dereference().is_null()));
    }
    test(calls, &format!("has_{key}"))
}

fn nonempty(value: &Property, key: &str, calls: &ZendHashTable) -> PhpResult<bool> {
    if value.value().dereference().array().is_some() {
        return Ok(field(value, key)
            .is_some_and(|value| !value.dereference().is_null() && bytes(value) != Some(b"")));
    }
    test(calls, &format!("nonempty_{key}"))
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_connection_construct(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let source = Property::at(state, 0)?;
    let options = Property::at(state, 1)?;
    if test(calls, "pdo")? {
        let expected = cb(calls, "expected_mode", vec![])?;
        let actual = cb(calls, "mode", vec![])?;
        let valid = expected.dereference().is_identical(actual.dereference());
        drop(expected);
        drop(actual);
        pending_exception()?;
        if !valid {
            return perform(calls, "mode_error");
        }
        perform(calls, "publish_pdo")?;
        perform(calls, "publish_driver")?;
    } else {
        let url = if bytes(source.value()).is_some() {
            let native = builtin(modes, 0, "str_contains")?;
            if native {
                bytes(source.value())
                    .is_some_and(|source| source.windows(3).any(|part| part == b"://"))
            } else {
                test(calls, "contains")?
            }
        } else {
            false
        };
        perform(calls, if url { "url" } else { "dsn" })?;
    }
    for (property, key) in [
        ("table", "db_table"),
        ("idCol", "db_id_col"),
        ("dataCol", "db_data_col"),
        ("lifetimeCol", "db_lifetime_col"),
        ("timeCol", "db_time_col"),
        ("username", "db_username"),
        ("password", "db_password"),
        ("connectionOptions", "db_connection_options"),
        ("lockMode", "lock_mode"),
        ("ttl", "ttl"),
    ] {
        let has_value = array(options.value().dereference())?
            .get(key)
            .is_some_and(|value| !value.dereference().is_null());
        if has_value {
            cb(
                calls,
                "option",
                vec![&property.into_zval(false)?, &key.into_zval(false)?],
            )?;
        } else if property == "ttl" {
            perform(calls, "ttl_default")?;
        } else {
            cb(calls, "default", vec![&property.into_zval(false)?])?;
        }
        pending_exception()?;
    }
    Ok(())
}

fn starts(
    driver: &Property,
    calls: &ZendHashTable,
    modes: &ZendHashTable,
    index: i64,
    prefix: &[u8],
    name: &str,
) -> PhpResult<bool> {
    let native = builtin(modes, index, "str_starts_with")?;
    if native && let Some(driver) = bytes(driver.value()) {
        return Ok(driver.starts_with(prefix));
    }
    test(
        calls,
        &format!("{name}{}", if native { "_global" } else { "" }),
    )
}

fn slice(
    value: &mut Property,
    params: &Property,
    calls: &ZendHashTable,
    modes: &ZendHashTable,
    index: i64,
    name: &str,
) -> PhpResult {
    let native = builtin(modes, index, "substr")?;
    if native && let Some(path) = field(params, "path").and_then(bytes) {
        return value.set(binary(path.get(1..).unwrap_or_default()));
    }
    perform(
        calls,
        &format!("{name}_slice{}", if native { "_global" } else { "" }),
    )
}

fn append(
    dsn: &mut Property,
    value: Option<&Zval>,
    prefix: &[u8],
    suffix: &[u8],
    calls: &ZendHashTable,
    name: &str,
) -> PhpResult {
    if let (Some(dsn_bytes), Some(value)) = (bytes(dsn.value()), value.and_then(bytes)) {
        let mut result =
            Vec::with_capacity(dsn_bytes.len() + prefix.len() + value.len() + suffix.len());
        result.extend_from_slice(dsn_bytes);
        result.extend_from_slice(prefix);
        result.extend_from_slice(value);
        result.extend_from_slice(suffix);
        return dsn.set(binary(&result));
    }
    perform(calls, &format!("append_{name}"))
}

enum Driver {
    Mysql,
    Pgsql,
    Sqlite,
    Sqlsrv,
    Unsupported,
}
impl Driver {
    fn from(value: &[u8]) -> Self {
        match value {
            b"mysql" => Self::Mysql,
            b"pgsql" => Self::Pgsql,
            b"sqlite" => Self::Sqlite,
            b"sqlsrv" => Self::Sqlsrv,
            _ => Self::Unsupported,
        }
    }
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_connection_dsn(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = group(slots, 1)?;
    let state = array(&state)?;
    let modes = group(slots, 2)?;
    let modes = array(&modes)?;
    let source = Property::at(state, 0)?;
    let params = Property::at(state, 2)?;
    let mut driver = Property::at(state, 4)?;
    let mut dsn = Property::at(state, 5)?;
    let query = Property::at(state, 6)?;
    let mut database = Property::at(state, 7)?;
    perform(calls, "rewrite")?;
    perform(calls, "parse")?;
    if params.value().dereference().bool() == Some(false) {
        return Ok(copy(source.value()));
    }
    perform(calls, "decode")?;
    if present(&params, "user", calls)? {
        perform(calls, "username")?;
    }
    if present(&params, "pass", calls)? {
        perform(calls, "password")?;
    }
    if !present(&params, "scheme", calls)? {
        return cb(calls, "scheme_error", vec![]);
    }
    perform(calls, "aliases")?;
    if let Some(scheme) = field(&params, "scheme").and_then(bytes) {
        let alias = match scheme {
            b"mssql" => b"sqlsrv".as_slice(),
            b"mysql2" => b"mysql".as_slice(),
            b"postgres" | b"postgresql" => b"pgsql".as_slice(),
            b"sqlite3" => b"sqlite".as_slice(),
            _ => scheme,
        };
        driver.set(binary(alias))?;
    } else {
        perform(calls, "alias")?;
    }
    if starts(&driver, calls, modes, 0, b"pdo_", "underscore")?
        || starts(&driver, calls, modes, 1, b"pdo-", "dash")?
    {
        let native = builtin(modes, 2, "substr")?;
        if native && let Some(value) = bytes(driver.value()) {
            driver.set(binary(value.get(4..).unwrap_or_default()))?;
        } else {
            perform(
                calls,
                if native {
                    "driver_slice_global"
                } else {
                    "driver_slice"
                },
            )?;
        }
    }
    dsn.set(Zval::null())?;
    let kind = if let Some(value) = bytes(driver.value()) {
        Driver::from(value)
    } else {
        let kind = cb(calls, "driver_case", vec![])?;
        let result = Driver::from(bytes(&kind).unwrap_or_default());
        drop(kind);
        pending_exception()?;
        result
    };
    match kind {
        Driver::Mysql | Driver::Pgsql => {
            if matches!(kind, Driver::Mysql) {
                dsn.set(binary(b"mysql:"))?;
                if nonempty(&params, "query", calls)? {
                    perform(calls, "query")?;
                    if nonempty(&query, "charset", calls)? {
                        append(
                            &mut dsn,
                            field(&query, "charset"),
                            b"charset=",
                            b";",
                            calls,
                            "charset",
                        )?;
                    }
                    if nonempty(&query, "unix_socket", calls)? {
                        append(
                            &mut dsn,
                            field(&query, "unix_socket"),
                            b"unix_socket=",
                            b";",
                            calls,
                            "socket",
                        )?;
                        if present(&params, "path", calls)? {
                            slice(&mut database, &params, calls, modes, 3, "socket")?;
                            append(
                                &mut dsn,
                                Some(database.value()),
                                b"dbname=",
                                b";",
                                calls,
                                "database",
                            )?;
                        }
                        return Ok(copy(dsn.value()));
                    }
                }
            }
            if dsn.value().dereference().is_null() {
                dsn.set(binary(b"pgsql:"))?;
            }
            if nonempty(&params, "host", calls)? {
                append(
                    &mut dsn,
                    field(&params, "host"),
                    b"host=",
                    b";",
                    calls,
                    "host",
                )?;
            }
            if nonempty(&params, "port", calls)? {
                append(
                    &mut dsn,
                    field(&params, "port"),
                    b"port=",
                    b";",
                    calls,
                    "port",
                )?;
            }
            if present(&params, "path", calls)? {
                slice(&mut database, &params, calls, modes, 4, "network")?;
                append(
                    &mut dsn,
                    Some(database.value()),
                    b"dbname=",
                    b";",
                    calls,
                    "database",
                )?;
            }
        }
        Driver::Sqlite => {
            let native = builtin(modes, 5, "substr")?;
            if native && let Some(path) = field(&params, "path").and_then(bytes) {
                let mut result = b"sqlite:".to_vec();
                result.extend_from_slice(path.get(1..).unwrap_or_default());
                return Ok(binary(&result));
            }
            return cb(
                calls,
                if native { "sqlite_global" } else { "sqlite" },
                vec![],
            );
        }
        Driver::Sqlsrv => {
            dsn.set(binary(b"sqlsrv:server="))?;
            if present(&params, "host", calls)? {
                append(
                    &mut dsn,
                    field(&params, "host"),
                    b"",
                    b"",
                    calls,
                    "sqlsrv_host",
                )?;
            }
            if nonempty(&params, "port", calls)? {
                append(
                    &mut dsn,
                    field(&params, "port"),
                    b",",
                    b"",
                    calls,
                    "sqlsrv_port",
                )?;
            }
            if present(&params, "path", calls)? {
                slice(&mut database, &params, calls, modes, 6, "sqlsrv")?;
                append(
                    &mut dsn,
                    Some(database.value()),
                    b";Database=",
                    b"",
                    calls,
                    "sqlsrv_database",
                )?;
            }
        }
        Driver::Unsupported => return cb(calls, "unsupported", vec![]),
    }
    Ok(copy(dsn.value()))
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_connection_open(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "reset")?;
    if !test(calls, "connected")? {
        perform(calls, "connect")?;
    }
    cb(calls, "parent", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_connection_connection(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if !test(calls, "connected")? {
        perform(calls, "connect")?;
    }
    cb(calls, "value", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_pdo_connection_construct))
        .function(wrap_function!(symfony_rust_pdo_connection_dsn))
        .function(wrap_function!(symfony_rust_pdo_connection_open))
        .function(wrap_function!(symfony_rust_pdo_connection_connection))
}
