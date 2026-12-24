use super::super::headers::cb;
use super::{binary, bytes, perform, symfony_rust_file_mime, symfony_rust_file_move, test};
use crate::registry::pending_exception;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
pub fn symfony_rust_upload_init(
    name: &Zval,
    mime: &Zval,
    error: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    perform(calls, "name")?;
    let path = binary(
        bytes(name)?
            .iter()
            .map(|byte| if *byte == b'\\' { b'/' } else { *byte })
            .collect(),
    );
    cb(calls, "path", vec![&path])?;
    pending_exception()?;
    let default_mime = "application/octet-stream".into_zval(false)?;
    cb(
        calls,
        "mime",
        vec![if mime.coerce_to_bool() {
            mime
        } else {
            &default_mime
        }],
    )?;
    pending_exception()?;
    let ok = 0_i64.into_zval(false)?;
    cb(
        calls,
        "error",
        vec![if error.coerce_to_bool() { error } else { &ok }],
    )?;
    pending_exception()?;
    let code = cb(calls, "code", vec![])?;
    cb(
        calls,
        "construct",
        vec![&(code.dereference().long() == Some(0))],
    )?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_upload_valid(error: i64, test_mode: bool, probe: &Zval) -> PhpResult<bool> {
    if error != 0 {
        return Ok(false);
    }
    if test_mode {
        return Ok(true);
    }
    let valid = probe.try_call(vec![])?.coerce_to_bool();
    pending_exception()?;
    Ok(valid)
}

#[php_function]
pub fn symfony_rust_upload_move(calls: &ZendHashTable) -> PhpResult<Zval> {
    if test(calls, "valid")? {
        if test(calls, "test")? {
            return cb(calls, "parent", vec![]);
        }
        return symfony_rust_file_move(calls);
    }
    let code = cb(calls, "code", vec![])?;
    let code = code
        .dereference()
        .long()
        .ok_or_else(|| PhpException::from("Expected an upload error code."))?;
    cb(
        calls,
        match code {
            1 => "ini",
            2 => "form",
            3 => "partial",
            4 => "no_file",
            6 => "directory",
            7 => "write",
            8 => "extension",
            _ => "unknown",
        },
        vec![],
    )
}

#[php_function]
pub fn symfony_rust_upload_extension(calls: &ZendHashTable) -> PhpResult<Zval> {
    symfony_rust_file_mime(calls)
}

#[php_function]
pub fn symfony_rust_upload_error(error: i64, message: &Zval) -> PhpResult<Zval> {
    if error == 0 {
        return Ok("".into_zval(false)?);
    }
    Ok(message.try_call(vec![])?)
}

#[php_function]
pub fn symfony_rust_upload_message(error: i64, calls: &ZendHashTable) -> PhpResult<Zval> {
    let maximum = if error == 1 {
        cb(calls, "maximum", vec![])?
    } else {
        0_i64.into_zval(false)?
    };
    let message = match error {
        1 => "The file \"%s\" exceeds your upload_max_filesize ini directive (limit is %d KiB).",
        2 => "The file \"%s\" exceeds the upload limit defined in your form.",
        3 => "The file \"%s\" was only partially uploaded.",
        4 => "No file was uploaded.",
        6 => "File could not be uploaded: missing temporary directory.",
        7 => "The file \"%s\" could not be written on disk.",
        8 => "File upload was stopped by a PHP extension.",
        _ => "The file \"%s\" was not uploaded due to an unknown error.",
    };
    cb(calls, "format", vec![&message, &maximum])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_upload_init))
        .function(wrap_function!(symfony_rust_upload_valid))
        .function(wrap_function!(symfony_rust_upload_move))
        .function(wrap_function!(symfony_rust_upload_extension))
        .function(wrap_function!(symfony_rust_upload_error))
        .function(wrap_function!(symfony_rust_upload_message))
}
