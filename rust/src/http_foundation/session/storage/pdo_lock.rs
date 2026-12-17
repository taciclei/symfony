use super::{calls, perform};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[derive(Clone, Copy)]
enum Driver {
    Mysql,
    Pgsql,
    Oci,
    Sqlsrv,
    Sqlite,
    Unsupported,
}

fn driver(calls: &ZendHashTable) -> PhpResult<Driver> {
    let value = cb(calls, "driver", vec![])?;
    let result = match value.dereference().zend_str().map(|value| value.as_bytes()) {
        Some(b"mysql") => Driver::Mysql,
        Some(b"pgsql") => Driver::Pgsql,
        Some(b"oci") => Driver::Oci,
        Some(b"sqlsrv") => Driver::Sqlsrv,
        Some(b"sqlite") => Driver::Sqlite,
        _ => Driver::Unsupported,
    };
    drop(value);
    pending_exception()?;
    Ok(result)
}

fn binary(bytes: &[u8]) -> Zval {
    let mut value = Zval::null();
    value.set_binary(bytes.to_vec());
    value
}

fn field(output: &mut Vec<u8>, calls: &ZendHashTable, name: &str) -> PhpResult {
    let value = cb(calls, "field", vec![&name.into_zval(false)?])?;
    let bytes = value
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a session column string."))?;
    output.extend_from_slice(bytes.as_bytes());
    drop(value);
    pending_exception()
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_lock_select(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let mode = cb(calls, "mode", vec![])?;
    let transactional = mode.dereference().long() == Some(2);
    drop(mode);
    pending_exception()?;
    let locking = if transactional {
        perform(calls, "begin")?;
        Some(driver(calls)?)
    } else {
        None
    };
    if matches!(locking, Some(Driver::Unsupported)) {
        return cb(calls, "unsupported", vec![]);
    }
    let mut sql = b"SELECT ".to_vec();
    field(&mut sql, calls, "dataCol")?;
    sql.extend_from_slice(b", ");
    field(&mut sql, calls, "lifetimeCol")?;
    sql.extend_from_slice(b" FROM ");
    field(&mut sql, calls, "table")?;
    if matches!(locking, Some(Driver::Sqlsrv)) {
        sql.extend_from_slice(b" WITH (UPDLOCK, ROWLOCK)");
    }
    sql.extend_from_slice(b" WHERE ");
    field(&mut sql, calls, "idCol")?;
    sql.extend_from_slice(b" = :id");
    if matches!(locking, Some(Driver::Mysql | Driver::Pgsql | Driver::Oci)) {
        sql.extend_from_slice(b" FOR UPDATE");
    }
    Ok(binary(&sql))
}

#[php_function]
#[php(sensitive(string, short))]
pub fn symfony_rust_pdo_lock_integer(string: &Zval, short: &Zval) -> PhpResult<Zval> {
    let bytes = string
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a session identifier string."))?;
    if bytes.len() < size_of::<isize>() {
        return Ok(short.try_call(vec![])?);
    }
    let mut value = [0; size_of::<isize>()];
    value.copy_from_slice(&bytes.as_bytes()[..size_of::<isize>()]);
    Ok((isize::from_le_bytes(value) as i64).into_zval(false)?)
}

struct Key {
    parameter: &'static str,
    variable: &'static str,
    kind: i64,
}

fn bind(calls: &ZendHashTable, callback: &str, keys: &[Key]) -> PhpResult {
    for key in keys {
        cb(
            calls,
            callback,
            vec![
                &key.parameter.into_zval(false)?,
                &key.variable.into_zval(false)?,
                &key.kind.into_zval(false)?,
            ],
        )?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_lock_advisory(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let (acquire, release, keys) = match driver(calls)? {
        Driver::Mysql => {
            let modes = copy(Property::at(slots, 2)?.value());
            if super::factory::builtin(array(&modes)?, 0, "substr")? {
                let state = copy(Property::at(slots, 1)?.value());
                let state = array(&state)?;
                let id = Property::at(state, 0)?;
                let bytes =
                    id.value().dereference().zend_str().ok_or_else(|| {
                        PhpException::from("Expected a session identifier string.")
                    })?;
                let mut key = Property::at(state, 1)?;
                key.set(binary(&bytes.as_bytes()[..bytes.len().min(64)]))?;
            } else {
                perform(calls, "mysql_key")?;
            }
            (
                "SELECT GET_LOCK(:key, 50)",
                "DO RELEASE_LOCK(:key)",
                vec![Key {
                    parameter: ":key",
                    variable: "lockId",
                    kind: 2,
                }],
            )
        }
        Driver::Pgsql if size_of::<isize>() == 4 => {
            perform(calls, "pg_key1")?;
            perform(calls, "pg_key2")?;
            (
                "SELECT pg_advisory_lock(:key1, :key2)",
                "SELECT pg_advisory_unlock(:key1, :key2)",
                vec![
                    Key {
                        parameter: ":key1",
                        variable: "sessionInt1",
                        kind: 1,
                    },
                    Key {
                        parameter: ":key2",
                        variable: "sessionInt2",
                        kind: 1,
                    },
                ],
            )
        }
        Driver::Pgsql => {
            perform(calls, "pg_key")?;
            (
                "SELECT pg_advisory_lock(:key)",
                "SELECT pg_advisory_unlock(:key)",
                vec![Key {
                    parameter: ":key",
                    variable: "sessionBigInt",
                    kind: 1,
                }],
            )
        }
        Driver::Sqlite => return cb(calls, "sqlite", vec![]),
        _ => return cb(calls, "unsupported", vec![]),
    };
    cb(calls, "acquire", vec![&acquire.into_zval(false)?])?;
    pending_exception()?;
    bind(calls, "bind", &keys)?;
    perform(calls, "execute")?;
    cb(calls, "release", vec![&release.into_zval(false)?])?;
    pending_exception()?;
    bind(calls, "release_bind", &keys)?;
    cb(calls, "result", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_pdo_lock_select))
        .function(wrap_function!(symfony_rust_pdo_lock_integer))
        .function(wrap_function!(symfony_rust_pdo_lock_advisory))
}
