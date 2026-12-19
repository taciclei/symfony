use super::{calls, perform, test};
use crate::http_foundation::headers::cb;
use crate::registry::{array, copy, pending_exception};
use crate::values::Property;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[derive(Clone, Copy, PartialEq)]
enum Driver {
    Mysql,
    Sqlsrv,
    Sqlite,
    Pgsql,
    Oci,
    Other,
}

fn driver(calls: &ZendHashTable) -> PhpResult<Driver> {
    let value = cb(calls, "driver", vec![])?;
    let result = match value.dereference().zend_str().map(|value| value.as_bytes()) {
        Some(b"mysql") => Driver::Mysql,
        Some(b"sqlsrv") => Driver::Sqlsrv,
        Some(b"sqlite") => Driver::Sqlite,
        Some(b"pgsql") => Driver::Pgsql,
        Some(b"oci") => Driver::Oci,
        _ => Driver::Other,
    };
    drop(value);
    pending_exception()?;
    Ok(result)
}

enum Part {
    Text(&'static str),
    Field(&'static str),
}

fn append(sql: &mut Vec<u8>, calls: &ZendHashTable, parts: &[Part]) -> PhpResult {
    for part in parts {
        match part {
            Part::Text(value) => sql.extend_from_slice(value.as_bytes()),
            Part::Field(name) => {
                let value = cb(calls, "field", vec![&name.into_zval(false)?])?;
                let bytes = value
                    .dereference()
                    .zend_str()
                    .ok_or_else(|| PhpException::from("Expected a session column string."))?;
                sql.extend_from_slice(bytes.as_bytes());
                drop(value);
                pending_exception()?;
            }
        }
    }
    Ok(())
}

fn insert(sql: &mut Vec<u8>, calls: &ZendHashTable, replace: bool, oracle: bool) -> PhpResult {
    use Part::{Field as F, Text as T};
    append(
        sql,
        calls,
        &[
            T(if replace {
                "INSERT OR REPLACE INTO "
            } else {
                "INSERT INTO "
            }),
            F("table"),
            T(" ("),
            F("idCol"),
            T(", "),
            F("dataCol"),
            T(", "),
            F("lifetimeCol"),
            T(", "),
            F("timeCol"),
            T(if oracle {
                ") VALUES (:id, EMPTY_BLOB(), :expiry, :time)"
            } else {
                ") VALUES (:id, :data, :expiry, :time)"
            }),
        ],
    )
}

fn stream(calls: &ZendHashTable) -> PhpResult {
    for operation in ["stream_open", "stream_write", "stream_rewind"] {
        perform(calls, operation)?;
    }
    Ok(())
}

fn prepare(calls: &ZendHashTable, slots: &ZendHashTable, sql: Vec<u8>) -> PhpResult {
    let state = copy(Property::at(slots, 1)?.value());
    let mut target = Property::at(array(&state)?, 0)?;
    let mut value = Zval::null();
    value.set_binary(sql);
    target.set(value)?;
    perform(calls, "prepare")
}

fn named(calls: &ZendHashTable) -> PhpResult {
    for (operation, parameter) in [
        ("id", ":id"),
        ("data", ":data"),
        ("expiry", ":expiry"),
        ("time", ":time"),
    ] {
        cb(calls, operation, vec![&parameter.into_zval(false)?])?;
        pending_exception()?;
    }
    Ok(())
}

fn positional(calls: &ZendHashTable) -> PhpResult {
    for (operation, parameter) in [
        ("id", 1_i64),
        ("id", 2),
        ("stream", 3),
        ("expiry", 4),
        ("time", 5),
        ("stream", 6),
        ("expiry", 7),
        ("time", 8),
    ] {
        cb(calls, operation, vec![&parameter.into_zval(false)?])?;
        pending_exception()?;
    }
    Ok(())
}

enum Statement {
    Insert,
    Update,
}

fn single(slots: &ZendHashTable, operation: Statement) -> PhpResult<Zval> {
    use Part::{Field as F, Text as T};
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let driver = driver(calls)?;
    if matches!(driver, Driver::Oci | Driver::Sqlsrv) {
        stream(calls)?;
    } else {
        perform(calls, "raw")?;
    }
    let oracle = driver == Driver::Oci;
    let mut sql = Vec::new();
    match operation {
        Statement::Insert => insert(&mut sql, calls, false, oracle)?,
        Statement::Update => append(
            &mut sql,
            calls,
            &[
                T("UPDATE "),
                F("table"),
                T(" SET "),
                F("dataCol"),
                T(if oracle {
                    " = EMPTY_BLOB(), "
                } else {
                    " = :data, "
                }),
                F("lifetimeCol"),
                T(" = :expiry, "),
                F("timeCol"),
                T(" = :time WHERE "),
                F("idCol"),
                T(" = :id"),
            ],
        )?,
    }
    if oracle {
        append(
            &mut sql,
            calls,
            &[T(" RETURNING "), F("dataCol"), T(" into :data")],
        )?;
    }
    prepare(calls, slots, sql)?;
    named(calls)?;
    cb(calls, "result", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_statement_insert(slots: &ZendHashTable) -> PhpResult<Zval> {
    single(slots, Statement::Insert)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_statement_update(slots: &ZendHashTable) -> PhpResult<Zval> {
    single(slots, Statement::Update)
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_statement_merge(slots: &ZendHashTable) -> PhpResult<Zval> {
    use Part::{Field as F, Text as T};
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let selected = if driver(calls)? == Driver::Mysql {
        Driver::Mysql
    } else if driver(calls)? == Driver::Sqlsrv && test(calls, "sqlsrv_version")? {
        Driver::Sqlsrv
    } else if driver(calls)? == Driver::Sqlite {
        Driver::Sqlite
    } else if driver(calls)? == Driver::Pgsql && test(calls, "pgsql_version")? {
        Driver::Pgsql
    } else {
        return Ok(Zval::null());
    };
    let mut sql = Vec::new();
    if selected == Driver::Sqlsrv {
        append(
            &mut sql,
            calls,
            &[
                T("MERGE INTO "),
                F("table"),
                T(" WITH (HOLDLOCK) USING (SELECT 1 AS dummy) AS src ON ("),
                F("idCol"),
                T(" = ?) WHEN NOT MATCHED THEN INSERT ("),
                F("idCol"),
                T(", "),
                F("dataCol"),
                T(", "),
                F("lifetimeCol"),
                T(", "),
                F("timeCol"),
                T(") VALUES (?, ?, ?, ?) WHEN MATCHED THEN UPDATE SET "),
                F("dataCol"),
                T(" = ?, "),
                F("lifetimeCol"),
                T(" = ?, "),
                F("timeCol"),
                T(" = ?;"),
            ],
        )?;
    } else {
        insert(&mut sql, calls, selected == Driver::Sqlite, false)?;
        match selected {
            Driver::Mysql => append(
                &mut sql,
                calls,
                &[
                    T(" ON DUPLICATE KEY UPDATE "),
                    F("dataCol"),
                    T(" = VALUES("),
                    F("dataCol"),
                    T("), "),
                    F("lifetimeCol"),
                    T(" = VALUES("),
                    F("lifetimeCol"),
                    T("), "),
                    F("timeCol"),
                    T(" = VALUES("),
                    F("timeCol"),
                    T(")"),
                ],
            )?,
            Driver::Pgsql => append(
                &mut sql,
                calls,
                &[
                    T(" ON CONFLICT ("),
                    F("idCol"),
                    T(") DO UPDATE SET ("),
                    F("dataCol"),
                    T(", "),
                    F("lifetimeCol"),
                    T(", "),
                    F("timeCol"),
                    T(") = (EXCLUDED."),
                    F("dataCol"),
                    T(", EXCLUDED."),
                    F("lifetimeCol"),
                    T(", EXCLUDED."),
                    F("timeCol"),
                    T(")"),
                ],
            )?,
            _ => {}
        }
    }
    prepare(calls, slots, sql)?;
    if driver(calls)? == Driver::Sqlsrv {
        stream(calls)?;
        positional(calls)?;
    } else {
        named(calls)?;
    }
    cb(calls, "result", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_pdo_statement_insert))
        .function(wrap_function!(symfony_rust_pdo_statement_update))
        .function(wrap_function!(symfony_rust_pdo_statement_merge))
}
