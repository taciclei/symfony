use super::{calls, perform, test};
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
    Sqlite,
    Pgsql,
    Oci,
    Sqlsrv,
}

#[derive(Clone, Copy)]
enum Column {
    BinaryId,
    StringId,
    Text,
    Blob,
    Binary,
    UnsignedBigint,
    Bigint,
    Integer,
}

impl Column {
    fn callback(self) -> &'static str {
        match self {
            Self::BinaryId => "binary_id",
            Self::StringId => "string_id",
            Self::Text => "text",
            Self::Blob => "blob",
            Self::Binary => "binary",
            Self::UnsignedBigint => "unsigned_bigint",
            Self::Bigint => "bigint",
            Self::Integer => "integer",
        }
    }
}

impl Driver {
    fn columns(self) -> [Column; 4] {
        use Column::*;
        match self {
            Self::Mysql => [BinaryId, Blob, UnsignedBigint, UnsignedBigint],
            Self::Sqlite => [Text, Blob, Integer, Integer],
            Self::Pgsql => [StringId, Binary, Bigint, Bigint],
            Self::Oci => [StringId, Blob, Integer, Integer],
            Self::Sqlsrv => [StringId, Blob, UnsignedBigint, UnsignedBigint],
        }
    }

    fn sql_types(self) -> [&'static [u8]; 3] {
        match self {
            Self::Mysql => [b"VARBINARY(128)", b"BLOB", b"BIGINT UNSIGNED"],
            Self::Sqlite => [b"TEXT", b"BLOB", b"INTEGER"],
            Self::Pgsql => [b"VARCHAR(128)", b"BYTEA", b"BIGINT"],
            Self::Oci => [b"VARCHAR2(128)", b"BLOB", b"INTEGER"],
            Self::Sqlsrv => [b"VARCHAR(128)", b"VARBINARY(MAX)", b"BIGINT"],
        }
    }
}

fn driver(calls: &ZendHashTable) -> PhpResult<Option<Driver>> {
    let value = cb(calls, "driver", vec![])?;
    let result = match value.dereference().zend_str().map(|value| value.as_bytes()) {
        Some(b"mysql") => Some(Driver::Mysql),
        Some(b"sqlite") => Some(Driver::Sqlite),
        Some(b"pgsql") => Some(Driver::Pgsql),
        Some(b"oci") => Some(Driver::Oci),
        Some(b"sqlsrv") => Some(Driver::Sqlsrv),
        _ => None,
    };
    drop(value);
    pending_exception()?;
    Ok(result)
}

fn columns(calls: &ZendHashTable, driver: Driver) -> PhpResult {
    for (property, kind) in ["idCol", "dataCol", "lifetimeCol", "timeCol"]
        .into_iter()
        .zip(driver.columns())
    {
        cb(calls, kind.callback(), vec![&property.into_zval(false)?])?;
        pending_exception()?;
    }
    if matches!(driver, Driver::Mysql) {
        perform(calls, "options")?;
    }
    Ok(())
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_schema_configure(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    if test(calls, "exists")? || (test(calls, "callback")? && !test(calls, "same")?) {
        return cb(calls, "schema", vec![]);
    }
    if test(calls, "editable")? {
        return cb(calls, "modern", vec![]);
    }
    perform(calls, "legacy")?;
    cb(calls, "schema", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_schema_build(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    perform(calls, "initialize")?;
    let Some(driver) = driver(calls)? else {
        return cb(calls, "unsupported", vec![]);
    };
    columns(calls, driver)?;
    cb(calls, "finish", vec![])
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_schema_legacy(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let Some(driver) = driver(calls)? else {
        return perform(calls, "unsupported");
    };
    columns(calls, driver)?;
    perform(calls, "primary")?;
    perform(calls, "index")
}

fn field(output: &mut Vec<u8>, calls: &ZendHashTable, name: &str) -> PhpResult {
    let value = cb(calls, "field", vec![&name.into_zval(false)?])?;
    let bytes = value
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a session schema field string."))?;
    output.extend_from_slice(bytes.as_bytes());
    drop(value);
    pending_exception()
}

fn binary(bytes: Vec<u8>) -> Zval {
    let mut value = Zval::null();
    value.set_binary(bytes);
    value
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_schema_create(slots: &ZendHashTable) -> PhpResult {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let state = copy(Property::at(slots, 1)?.value());
    let mut sql = Property::at(array(&state)?, 0)?;
    perform(calls, "connection")?;
    let Some(driver) = driver(calls)? else {
        return perform(calls, "unsupported");
    };
    let [id, data, time] = driver.sql_types();
    let mut output = b"CREATE TABLE ".to_vec();
    field(&mut output, calls, "table")?;
    output.extend_from_slice(b" (");
    field(&mut output, calls, "idCol")?;
    output.push(b' ');
    output.extend_from_slice(id);
    output.extend_from_slice(b" NOT NULL PRIMARY KEY, ");
    field(&mut output, calls, "dataCol")?;
    output.push(b' ');
    output.extend_from_slice(data);
    output.extend_from_slice(b" NOT NULL, ");
    field(&mut output, calls, "lifetimeCol")?;
    output.push(b' ');
    output.extend_from_slice(time);
    output.extend_from_slice(b" NOT NULL, ");
    field(&mut output, calls, "timeCol")?;
    output.push(b' ');
    output.extend_from_slice(time);
    output.extend_from_slice(b" NOT NULL)");
    if matches!(driver, Driver::Mysql) {
        output.extend_from_slice(b" ENGINE = InnoDB");
    }
    sql.set(binary(output))?;
    perform(calls, "execute")
}

#[php_function]
#[php(sensitive(slots))]
pub fn symfony_rust_pdo_schema_index(slots: &ZendHashTable) -> PhpResult<Zval> {
    let owned = calls(slots)?;
    let calls = array(&owned)?;
    let mut output = b"CREATE INDEX ".to_vec();
    field(&mut output, calls, "lifetimeCol")?;
    output.extend_from_slice(b"_idx ON ");
    field(&mut output, calls, "table")?;
    output.extend_from_slice(b" (");
    field(&mut output, calls, "lifetimeCol")?;
    output.push(b')');
    Ok(binary(output))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_pdo_schema_configure))
        .function(wrap_function!(symfony_rust_pdo_schema_build))
        .function(wrap_function!(symfony_rust_pdo_schema_legacy))
        .function(wrap_function!(symfony_rust_pdo_schema_create))
        .function(wrap_function!(symfony_rust_pdo_schema_index))
}
