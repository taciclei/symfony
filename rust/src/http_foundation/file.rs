mod size;
mod uploaded;

use super::headers::cb;
use crate::registry::pending_exception;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a file path string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn perform(calls: &ZendHashTable, operation: &str) -> PhpResult {
    cb(calls, operation, vec![])?;
    pending_exception()
}

fn test(calls: &ZendHashTable, operation: &str) -> PhpResult<bool> {
    let result = cb(calls, operation, vec![])?.coerce_to_bool();
    pending_exception()?;
    Ok(result)
}

#[php_function]
pub fn symfony_rust_file_init(check_path: bool, calls: &ZendHashTable) -> PhpResult {
    if check_path && !test(calls, "exists")? {
        perform(calls, "missing")?;
    }
    perform(calls, "construct")
}

#[php_function]
pub fn symfony_rust_file_name(name: &Zval) -> PhpResult<Zval> {
    let name = bytes(name)?;
    let start = name
        .iter()
        .rposition(|byte| matches!(byte, b'/' | b'\\'))
        .map_or(0, |position| position + 1);
    Ok(binary(name[start..].to_vec()))
}

#[php_function]
pub fn symfony_rust_file_content(calls: &ZendHashTable) -> PhpResult<Zval> {
    let content = cb(calls, "read", vec![])?;
    if content.dereference().bool() == Some(false) {
        perform(calls, "failed")?;
    }
    Ok(content)
}

#[php_function]
pub fn symfony_rust_file_target(
    directory: &Zval,
    name: &Zval,
    separator: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if !test(calls, "directory")? && !test(calls, "create")? && !test(calls, "directory")? {
        if test(calls, "file")? {
            perform(calls, "collision")?;
        }
        perform(calls, "failed")?;
    } else if !test(calls, "writable")? {
        perform(calls, "denied")?;
    }
    let directory = bytes(directory)?;
    let end = directory
        .iter()
        .rposition(|byte| !matches!(byte, b'/' | b'\\'))
        .map_or(0, |position| position + 1);
    let mut target = directory[..end].to_vec();
    target.extend_from_slice(bytes(separator)?);
    target.extend_from_slice(bytes(&cb(
        calls,
        if name.dereference().is_null() {
            "basename"
        } else {
            "name"
        },
        vec![],
    )?)?);
    cb(calls, "construct", vec![&binary(target)])
}

#[php_function]
pub fn symfony_rust_file_move(calls: &ZendHashTable) -> PhpResult<Zval> {
    perform(calls, "target")?;
    if !test(calls, "transfer")? {
        perform(calls, "failed")?;
    }
    perform(calls, "permissions")?;
    cb(calls, "result", vec![])
}

#[php_function]
pub fn symfony_rust_file_mime(calls: &ZendHashTable) -> PhpResult<Zval> {
    if !test(calls, "available")? {
        perform(calls, "missing")?;
    }
    cb(calls, "resolve", vec![])
}

#[php_function]
pub fn symfony_rust_file_extension(calls: &ZendHashTable) -> PhpResult<Zval> {
    if !test(calls, "available")? {
        perform(calls, "missing")?;
    }
    if cb(calls, "mime", vec![])?.dereference().is_null() {
        return Ok(Zval::null());
    }
    cb(calls, "resolve", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = module
        .function(wrap_function!(symfony_rust_file_init))
        .function(wrap_function!(symfony_rust_file_name))
        .function(wrap_function!(symfony_rust_file_content))
        .function(wrap_function!(symfony_rust_file_target))
        .function(wrap_function!(symfony_rust_file_move))
        .function(wrap_function!(symfony_rust_file_mime))
        .function(wrap_function!(symfony_rust_file_extension));
    uploaded::register(size::register(module))
}
