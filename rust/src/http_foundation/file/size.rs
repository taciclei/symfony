use super::super::headers::cb;
use super::{binary, bytes};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

enum Size {
    Integer(i64),
    Float(f64),
}

impl Size {
    fn scale(self) -> Self {
        match self {
            Self::Integer(value) => value
                .checked_mul(1024)
                .map_or_else(|| Self::Float(value as f64 * 1024.0), Self::Integer),
            Self::Float(value) => Self::Float(value * 1024.0),
        }
    }

    fn value(self) -> PhpResult<Zval> {
        Ok(match self {
            Self::Integer(value) => value.into_zval(false)?,
            Self::Float(value) => value.into_zval(false)?,
        })
    }
}

#[php_function]
pub fn symfony_rust_upload_size(size: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut size = bytes(size)?.to_vec();
    if size.is_empty() {
        return Ok(0_i64.into_zval(false)?);
    }
    size.make_ascii_lowercase();
    let start = size
        .iter()
        .position(|byte| *byte != b'+')
        .unwrap_or(size.len());
    let number = &size[start..];
    let number = cb(
        calls,
        if number.starts_with(b"0x") {
            "hex"
        } else if number.starts_with(b"0") {
            "octal"
        } else {
            "decimal"
        },
        vec![&binary(number.to_vec())],
    )?;
    let mut maximum = Size::Integer(
        number
            .dereference()
            .long()
            .ok_or_else(|| PhpException::from("Expected an upload size integer."))?,
    );
    let powers = match size.last() {
        Some(b't') => 4,
        Some(b'g') => 3,
        Some(b'm') => 2,
        Some(b'k') => 1,
        _ => 0,
    };
    for _ in 0..powers {
        maximum = maximum.scale();
    }
    maximum.value()
}

#[php_function]
pub fn symfony_rust_upload_max_size(unlimited: i64, calls: &ZendHashTable) -> PhpResult<Zval> {
    let post = cb(calls, "post", vec![])?;
    let upload = cb(calls, "upload", vec![])?;
    let unlimited = unlimited.into_zval(false)?;
    cb(
        calls,
        "min",
        vec![
            if post.coerce_to_bool() {
                &post
            } else {
                &unlimited
            },
            if upload.coerce_to_bool() {
                &upload
            } else {
                &unlimited
            },
        ],
    )
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_upload_size))
        .function(wrap_function!(symfony_rust_upload_max_size))
}
