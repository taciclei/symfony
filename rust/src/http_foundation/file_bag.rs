use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::{builtin, cb, owned_reference, put, text};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::CheckedCall;

const FILE_KEYS: [&str; 6] = ["error", "full_path", "name", "size", "tmp_name", "type"];

unsafe extern "C" {
    fn symfony_zend_file_site(constructor: bool) -> bool;
}

fn file_site(constructor: bool) -> bool {
    // SAFETY: The bridge only inspects the current PHP caller.
    unsafe { symfony_zend_file_site(constructor) }
}

fn exact_keys(row: &ZendHashTable) -> bool {
    row.len() == 5 + usize::from(row.get("full_path").is_some())
        && FILE_KEYS
            .iter()
            .all(|key| *key == "full_path" || row.get(*key).is_some())
}

fn missing_upload(value: &Zval) -> bool {
    let Some(row) = value.array() else {
        return false;
    };
    row.get("error").and_then(Zval::long) == Some(4)
        && row.get("size").is_some_and(Zval::is_long)
        && ["name", "tmp_name", "type"]
            .iter()
            .all(|key| row.get(*key).is_some_and(Zval::is_string))
        && row.get("full_path").is_none_or(Zval::is_string)
        && row.len() == 5 + usize::from(row.get("full_path").is_some())
}

// A mixed batch must run the normal hooks from the beginning. Only bind
// both array_keys sites after proving that each row would reach them.
#[php_function]
pub fn symfony_rust_empty_uploads(files: &ZendHashTable) -> PhpResult<Zval> {
    if files.is_empty()
        || !file_site(true)
        || !files.iter().all(|(_, value)| missing_upload(value))
        || !super::BuiltinSite::FileKeys.standard(true)
    {
        return Ok(Zval::null());
    }
    let mut result = Zval::new_array();
    for (key, _) in files.iter() {
        put(&mut result, &key_value(key)?, &Zval::null())?;
    }
    Ok(result)
}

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
    if super::BuiltinSite::FileKeys.bound() && file_site(false) {
        return Ok(exact_keys(array(file)?));
    }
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
        .function(wrap_function!(symfony_rust_empty_uploads))
        .function(wrap_function!(symfony_rust_file_set))
        .function(wrap_function!(symfony_rust_file_convert))
        .function(wrap_function!(symfony_rust_file_fix))
}
