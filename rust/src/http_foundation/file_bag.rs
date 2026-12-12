use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::{builtin, cb, owned_reference, put, text};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::CheckedCall;

const FILE_KEYS: [&str; 6] = ["error", "full_path", "name", "size", "tmp_name", "type"];

fn uploaded(value: &Zval) -> PhpResult<bool> {
    Ok(builtin(
        "is_a",
        vec![
            value,
            &"Symfony\\Component\\HttpFoundation\\File\\UploadedFile",
        ],
    )?
    .coerce_to_bool())
}

fn file_keys(file: &Zval, calls: &ZendHashTable) -> PhpResult<bool> {
    let keys = owned_reference(copy(&cb(calls, "keys", vec![file])?))?;
    builtin("sort", vec![&keys])?;
    let keys = array(&keys)?;
    Ok(keys.len() == FILE_KEYS.len()
        && keys
            .iter()
            .zip(FILE_KEYS)
            .all(|((_, value), key)| value.str() == Some(key)))
}

#[php_function]
pub fn symfony_rust_file_set(
    bag: &Zval,
    name: &Zval,
    value: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    let value = copy(value);
    if !value.is_array() && !uploaded(&value)? {
        cb(calls, "invalid", vec![])?;
        return Ok(());
    }
    let converted = bag.call_method("convertFileInformation", vec![&value])?;
    cb(calls, "assign", vec![name, &converted])?;
    Ok(())
}

#[php_function]
pub fn symfony_rust_file_convert(
    bag: &Zval,
    file: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if uploaded(file)? {
        return Ok(copy(file));
    }
    let file = copy(&bag.call_method("fixPhpFilesArray", vec![file])?);
    if file_keys(&file, calls)? {
        let error = crate::subscriber::read(&file, text("error")?, false)?;
        return if error.long() == Some(4) {
            Ok(Zval::null())
        } else {
            cb(calls, "create", vec![&file])
        };
    }
    let mut result = Zval::new_array();
    for (key, value) in array(&file)?.iter() {
        let value = copy(value);
        let converted = if uploaded(&value)? || value.is_array() {
            bag.call_method("convertFileInformation", vec![&value])?
        } else {
            value
        };
        put(&mut result, &key_value(key)?, &converted)?;
    }
    if builtin("array_is_list", vec![&result])?.coerce_to_bool() {
        return builtin("array_filter", vec![&result]);
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_file_fix(bag: &Zval, data: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if !file_keys(data, calls)? || !cb(calls, "isset_name", vec![])?.coerce_to_bool() {
        return Ok(copy(data));
    }
    if !copy(&cb(calls, "names", vec![])?).is_array() {
        return Ok(copy(data));
    }
    let names = copy(&cb(calls, "names", vec![])?);
    let mut files = Zval::new_array();
    let mut name = Zval::null();
    for (key, value) in array(&names)?.iter() {
        drop(std::mem::replace(&mut name, copy(value)));
        pending_exception()?;
        let key = key_value(key)?;
        let mut row = cb(calls, "row", vec![&key, &name])?;
        if cb(calls, "has_path", vec![&key])?.coerce_to_bool() {
            let path = cb(calls, "path", vec![&key])?;
            put(&mut row, &text("full_path")?, &path)?;
        }
        let fixed = bag.call_method("fixPhpFilesArray", vec![&row])?;
        put(&mut files, &key, &fixed)?;
    }
    drop(name);
    pending_exception()?;
    Ok(files)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_file_set))
        .function(wrap_function!(symfony_rust_file_convert))
        .function(wrap_function!(symfony_rust_file_fix))
}
