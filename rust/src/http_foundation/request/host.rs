use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{array, copy, pending_exception};
use crate::subscriber::read;

#[php_function]
pub fn symfony_rust_request_host_valid(host: &Zval, calls: &ZendHashTable) -> PhpResult<bool> {
    let first = read(host, 0_i64.into_zval(false)?, false)?;
    let raw = host
        .dereference()
        .zend_str()
        .ok_or_else(|| PhpException::from("Expected a host string."))?
        .as_bytes();
    if first.str() == Some("[") {
        if !raw.ends_with(b"]") {
            return Ok(false);
        }
        let mut inner = Zval::null();
        inner.set_binary(raw[1..raw.len() - 1].to_vec());
        return Ok(cb(calls, "ipv6", vec![&inner])?.coerce_to_bool());
    }
    let suffix = raw.strip_suffix(b".").unwrap_or(raw);
    let start = suffix.iter().rposition(|byte| !byte.is_ascii_digit());
    if start.is_some_and(|index| suffix[index] == b'.' && index + 1 < suffix.len()) {
        return Ok(!cb(calls, "ipv4", vec![host])?.is_null());
    }
    let mut index = 0;
    while index < raw.len() {
        let begin = index;
        while index < raw.len()
            && (raw[index].is_ascii_alphanumeric() || b"-_".contains(&raw[index]))
        {
            index += 1;
        }
        if index == begin {
            return Ok(false);
        }
        if raw.get(index) == Some(&b'.') {
            index += 1;
        }
    }
    Ok(true)
}

#[php_function]
pub fn symfony_rust_request_hosts(patterns: &Zval, calls: &ZendHashTable) -> PhpResult {
    cb(calls, "format", vec![])?;
    pending_exception()?;
    cb(calls, "reset", vec![])?;
    let patterns = copy(patterns);
    let mut regexps = Zval::new_array();
    for (_, pattern) in array(&patterns)?.iter() {
        cb(calls, "row", vec![pattern])?;
        pending_exception()?;
        let matches = cb(calls, "match", vec![])?;
        if matches.coerce_to_bool() {
            let literal = builtin(
                "strtolower",
                vec![&builtin(
                    "preg_replace",
                    vec![
                        &r"{\\(.)}s",
                        &"$1",
                        &read(&matches, 1_i64.into_zval(false)?, false)?,
                    ],
                )?],
            )?;
            cb(calls, "literal", vec![&literal])?;
        } else {
            crate::listener_array(&mut regexps)?.push(copy(&cb(calls, "current", vec![])?))?;
        }
    }
    cb(calls, "publish", vec![&regexps])?;
    pending_exception()
}

fn compile(patterns: &Zval, check: &Zval) -> PhpResult<Zval> {
    if !patterns.coerce_to_bool() {
        return Ok(Zval::new_array());
    }
    let joined = builtin("implode", vec![&")|(?:", patterns])?;
    let regexp = builtin("sprintf", vec![&"{(?|(?:%s))}i", &joined])?;
    let count = array(patterns)?.len();
    if count == 1
        || !check
            .try_call(vec![&regexp])?
            .is_identical(&false.into_zval(false)?)
    {
        let mut result = Zval::new_array();
        crate::listener_array(&mut result)?.push(regexp)?;
        return Ok(result);
    }
    let half = (count / 2) as i64;
    let left = compile(
        &builtin("array_slice", vec![patterns, &0_i64, &half])?,
        check,
    )?;
    let right = compile(&builtin("array_slice", vec![patterns, &half])?, check)?;
    builtin("array_merge", vec![&left, &right])
}

#[php_function]
pub fn symfony_rust_request_compile_hosts(patterns: &Zval, check: &Zval) -> PhpResult<Zval> {
    compile(&copy(patterns), check)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_request_host_valid))
        .function(wrap_function!(symfony_rust_request_hosts))
        .function(wrap_function!(symfony_rust_request_compile_hosts))
}
