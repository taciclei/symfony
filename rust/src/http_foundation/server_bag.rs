use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::{builtin, cb, put, text};
use crate::registry::{array, copy, get, key_value, pending_exception};

fn present(values: &Zval, key: &str) -> PhpResult<Option<Zval>> {
    Ok(get(values, &text(key)?)?.filter(|value| !value.is_null()))
}

fn prefix(value: &Zval, prefix: &str) -> PhpResult<bool> {
    Ok(builtin("stripos", vec![value, &prefix])?.long() == Some(0))
}

#[php_function]
pub fn symfony_rust_server_headers(calls: &ZendHashTable) -> PhpResult<Zval> {
    let parameters = copy(&cb(calls, "all", vec![])?);
    let mut headers = Zval::new_array();
    let mut value = Zval::null();
    for (key, entry) in array(&parameters)?.iter() {
        drop(std::mem::replace(&mut value, copy(entry)));
        pending_exception()?;
        let key = key_value(key)?;
        if builtin("str_starts_with", vec![&key, &"HTTP_"])?.coerce_to_bool() {
            let name = builtin("substr", vec![&key, &5_i64])?;
            put(&mut headers, &name, &value)?;
        } else if ["CONTENT_TYPE", "CONTENT_LENGTH", "CONTENT_MD5"]
            .iter()
            .any(|name| key.str() == Some(name))
            && !value.is_identical(&text("")?)
        {
            put(&mut headers, &key, &value)?;
        }
    }
    drop(parameters);
    pending_exception()?;
    // Keep the authorization value alive through credential encoding, as a PHP local.
    let mut authorization = Zval::null();
    if cb(calls, "isset", vec![&"PHP_AUTH_USER"])?.coerce_to_bool() {
        put(
            &mut headers,
            &text("PHP_AUTH_USER")?,
            &cb(calls, "read", vec![&"PHP_AUTH_USER"])?,
        )?;
        put(
            &mut headers,
            &text("PHP_AUTH_PW")?,
            &cb(calls, "password", vec![])?,
        )?;
    } else {
        let selected = if cb(calls, "isset", vec![&"HTTP_AUTHORIZATION"])?.coerce_to_bool() {
            cb(calls, "read", vec![&"HTTP_AUTHORIZATION"])?
        } else if cb(calls, "isset", vec![&"REDIRECT_HTTP_AUTHORIZATION"])?.coerce_to_bool() {
            cb(calls, "read", vec![&"REDIRECT_HTTP_AUTHORIZATION"])?
        } else {
            Zval::null()
        };
        authorization = copy(&selected);
        if !authorization.is_null() {
            if prefix(&authorization, "basic ")? {
                let encoded = builtin("substr", vec![&authorization, &6_i64])?;
                let decoded = builtin("base64_decode", vec![&encoded])?;
                let parts = builtin("explode", vec![&":", &decoded, &2_i64])?;
                if array(&parts)?.len() == 2 {
                    for (index, name) in ["PHP_AUTH_USER", "PHP_AUTH_PW"].iter().enumerate() {
                        let item = crate::subscriber::read(
                            &parts,
                            (index as i64).into_zval(false)?,
                            false,
                        )?;
                        put(&mut headers, &text(name)?, &item)?;
                    }
                }
            } else if cb(calls, "empty_digest", vec![])?.coerce_to_bool()
                && prefix(&authorization, "digest ")?
            {
                put(&mut headers, &text("PHP_AUTH_DIGEST")?, &authorization)?;
                cb(calls, "digest", vec![&authorization])?;
            } else if prefix(&authorization, "bearer ")? {
                put(&mut headers, &text("AUTHORIZATION")?, &authorization)?;
            }
        }
    }
    if present(&headers, "AUTHORIZATION")?.is_none() {
        if let Some(user) = present(&headers, "PHP_AUTH_USER")? {
            let password = present(&headers, "PHP_AUTH_PW")?.unwrap_or(text("")?);
            let credentials = cb(calls, "credentials", vec![&user, &password])?;
            let encoded = builtin("base64_encode", vec![&credentials])?;
            let header = builtin("sprintf", vec![&"Basic %s", &encoded])?;
            put(&mut headers, &text("AUTHORIZATION")?, &header)?;
        } else if let Some(digest) = present(&headers, "PHP_AUTH_DIGEST")? {
            put(&mut headers, &text("AUTHORIZATION")?, &digest)?;
        }
    }
    drop(value);
    drop(authorization);
    pending_exception()?;
    Ok(headers)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_server_headers))
}
