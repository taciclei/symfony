use super::*;

fn initialize(bag: &Zval, calls: &ZendHashTable) -> PhpResult {
    if !cb(calls, "has_cache", vec![])?.coerce_to_bool() {
        bag.call_method("set", vec![&"Cache-Control", &""])?;
    }
    if !cb(calls, "has_date", vec![])?.coerce_to_bool() {
        cb(calls, "date", vec![])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_response_init(bag: &Zval, calls: &ZendHashTable) -> PhpResult {
    initialize(bag, calls)
}

#[php_function]
pub fn symfony_rust_response_replace(
    bag: &Zval,
    headers: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    for name in ["names", "cookies", "computed"] {
        cb(calls, name, vec![])?;
    }
    cb(calls, "parent", vec![headers])?;
    initialize(bag, calls)
}

#[php_function]
pub fn symfony_rust_response_preserve(bag: &Zval, name: &Zval) -> PhpResult<Zval> {
    let headers = bag.call_method("all", vec![])?;
    let mut result = Zval::new_array();
    for (key, value) in array(&headers)?.iter() {
        let key = name.try_call(vec![&key_value(key)?])?;
        put(&mut result, &key, &copy(value))?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_response_without_cookies(bag: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    let headers = owned_reference(copy(&bag.call_method("allPreserveCase", vec![])?))?;
    if cb(calls, "isset", vec![])?.coerce_to_bool() {
        let name = cb(calls, "name", vec![])?;
        cb(calls, "remove", vec![&headers, &name])?;
    }
    Ok(copy(&headers))
}

#[php_function]
pub fn symfony_rust_response_all(
    bag: &Zval,
    name: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let headers = cb(calls, "parent", vec![])?;
    if !name.is_null() {
        let name = normalize(name)?;
        if bytes(&name)? != b"set-cookie" {
            return Ok(get(&headers, &name)?
                .filter(|value| !value.is_null())
                .unwrap_or_else(Zval::new_array));
        }
        let cookies = bag.call_method("getCookies", vec![])?;
        let mut result = Zval::new_array();
        for (key, cookie) in array(&cookies)?.iter() {
            put(
                &mut result,
                &key_value(key)?,
                &builtin("strval", vec![&copy(cookie)])?,
            )?;
        }
        return Ok(result);
    }
    let headers = owned_reference(copy(&headers))?;
    let cookies = bag.call_method("getCookies", vec![])?;
    for (_, cookie) in array(&cookies)?.iter() {
        let value = builtin("strval", vec![&copy(cookie)])?;
        cb(calls, "append", vec![&headers, &value])?;
    }
    Ok(copy(&headers))
}

#[php_function]
pub fn symfony_rust_response_set(
    bag: &Zval,
    name: &Zval,
    values: &Zval,
    replace: bool,
    calls: &ZendHashTable,
) -> PhpResult {
    let unique = normalize(name)?;
    if bytes(&unique)? == b"set-cookie" {
        if replace {
            cb(calls, "clear_cookies", vec![])?;
        }
        let values = copy(values);
        let values = if values.is_array() {
            values
        } else if values.is_null() {
            Zval::new_array()
        } else {
            list(vec![values])?
        };
        for (_, value) in array(&values)?.iter() {
            let cookie = builtin(
                "Symfony\\Component\\HttpFoundation\\Cookie::fromString",
                vec![&copy(value)],
            )?;
            bag.call_method("setCookie", vec![&cookie])?;
        }
        cb(calls, "name", vec![&unique, name])?;
        return Ok(());
    }
    cb(calls, "name", vec![&unique, name])?;
    cb(calls, "parent", vec![name, values, &replace])?;
    if matches!(
        bytes(&unique)?,
        b"cache-control" | b"etag" | b"last-modified" | b"expires"
    ) {
        let computed = cb(calls, "compute", vec![])?;
        if !bytes(&computed)?.is_empty() {
            let directives = if bytes(&unique)? == b"cache-control"
                && list(vec![copy(&computed)])?
                    .is_identical(cb(calls, "stored", vec![])?.dereference())
            {
                cb(calls, "cache", vec![])?
            } else {
                cb(calls, "parse", vec![&computed])?
            };
            cb(calls, "computed", vec![&directives])?;
            cb(calls, "header", vec![&computed])?;
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_response_remove(name: &Zval, calls: &ZendHashTable) -> PhpResult {
    let unique = normalize(name)?;
    cb(calls, "name", vec![&unique])?;
    if bytes(&unique)? == b"set-cookie" {
        cb(calls, "cookies", vec![])?;
        return Ok(());
    }
    cb(calls, "parent", vec![name])?;
    if bytes(&unique)? == b"cache-control" {
        cb(calls, "computed", vec![])?;
    }
    if bytes(&unique)? == b"date" {
        cb(calls, "date", vec![])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_response_cookie_remove(
    name: &Zval,
    path: &Zval,
    domain: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    let path = if path.is_null() {
        text("/")?
    } else {
        copy(path)
    };
    let domain = if domain.is_null() {
        text("")?
    } else {
        copy(domain)
    };
    cb(calls, "remove", vec![&domain, &path, name])?;
    if cb(calls, "empty_path", vec![&domain, &path])?.coerce_to_bool() {
        cb(calls, "path", vec![&domain, &path])?;
        if cb(calls, "empty_domain", vec![&domain])?.coerce_to_bool() {
            cb(calls, "domain", vec![&domain])?;
        }
    }
    if !cb(calls, "cookies", vec![])?.coerce_to_bool() {
        cb(calls, "name", vec![])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_response_cookies(
    format: &Zval,
    read: &Zval,
    invalid: &Zval,
    iterate: &Zval,
) -> PhpResult<Zval> {
    match bytes(format)? {
        b"array" => return Ok(read.try_call(vec![])?),
        b"flat" => {}
        _ => return Ok(invalid.try_call(vec![])?),
    }
    let cookies = read.try_call(vec![])?;
    let mut result = Zval::new_array();
    for (_, path) in array(&cookies)?.iter() {
        each(&copy(path), iterate, |_, cookies| {
            each(&cookies, iterate, |_, cookie| {
                crate::listener_array(&mut result)?.push(cookie)?;
                Ok(())
            })
        })?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_response_cache_compute(calls: &ZendHashTable) -> PhpResult<Zval> {
    if !cb(calls, "cache", vec![])?.coerce_to_bool() {
        if cb(calls, "header", vec![&"last-modified"])?.coerce_to_bool()
            || cb(calls, "header", vec![&"expires"])?.coerce_to_bool()
        {
            return text("private, must-revalidate");
        }
        return text("no-cache, private");
    }
    let header = cb(calls, "format", vec![])?;
    if cb(calls, "directive", vec![&"public"])?.coerce_to_bool()
        || cb(calls, "directive", vec![&"private"])?.coerce_to_bool()
    {
        return Ok(header);
    }
    if !cb(calls, "directive", vec![&"s-maxage"])?.coerce_to_bool() {
        let mut value = bytes(&header)?.to_vec();
        value.extend_from_slice(b", private");
        return Ok(binary(value));
    }
    Ok(header)
}

#[php_function]
pub fn symfony_rust_response_cache_string(calls: &ZendHashTable) -> PhpResult<Zval> {
    let directives = cb(calls, "cache", vec![])?;
    if directives
        .dereference()
        .is_identical(cb(calls, "token", vec![&0_i64])?.dereference())
    {
        return cb(calls, "token", vec![&1_i64]);
    }
    drop(directives);
    pending_exception()?;
    cb(calls, "sort", vec![])?;
    let directives = cb(calls, "cache", vec![])?;
    let lower = b"!#$%&'*-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz";
    let mut header = Vec::new();
    for (name, value) in array(&directives)?.iter() {
        let name = builtin("strval", vec![&key_value(name)?])?;
        let name = bytes(&name)?;
        let value = copy(value);
        let valid_value = value.is_true()
            || (value.is_string()
                && !bytes(&value)?.is_empty()
                && bytes(&value)?
                    .iter()
                    .all(|byte| lower.contains(byte) || byte.is_ascii_uppercase()));
        if name.is_empty() || !name.iter().all(|byte| lower.contains(byte)) || !valid_value {
            return cb(calls, "parent", vec![]);
        }
        header.extend_from_slice(b", ");
        header.extend_from_slice(name);
        if !value.is_true() {
            header.push(b'=');
            header.extend_from_slice(bytes(&value)?);
        }
    }
    let header = binary(header.get(2..).unwrap_or_default().to_vec());
    let cache = cb(calls, "cache", vec![])?;
    cb(calls, "save", vec![&list(vec![cache, copy(&header)])?])?;
    Ok(header)
}

#[php_function]
pub fn symfony_rust_response_cache_parse(header: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    let token = cb(calls, "token", vec![])?;
    let directives = at(&token, 0)?;
    let token_header = at(&token, 1)?;
    if header
        .dereference()
        .is_identical(token_header.dereference())
    {
        return Ok(directives);
    }
    let mut private = bytes(&builtin("strval", vec![&token_header])?)?.to_vec();
    private.extend_from_slice(b", private");
    if bytes(header)? == private {
        let directives = owned_reference(copy(&directives))?;
        cb(calls, "private", vec![&directives])?;
        return Ok(copy(&directives));
    }
    let defaults = calls
        .get("defaults")
        .ok_or_else(|| PhpException::from("Missing default cache directives."))?;
    if let Some(value) = get(defaults, header)?.filter(|value| !value.is_null()) {
        return Ok(value);
    }
    cb(calls, "parent", vec![header])
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_response_init))
        .function(wrap_function!(symfony_rust_response_replace))
        .function(wrap_function!(symfony_rust_response_preserve))
        .function(wrap_function!(symfony_rust_response_without_cookies))
        .function(wrap_function!(symfony_rust_response_all))
        .function(wrap_function!(symfony_rust_response_set))
        .function(wrap_function!(symfony_rust_response_remove))
        .function(wrap_function!(symfony_rust_response_cookie_remove))
        .function(wrap_function!(symfony_rust_response_cookies))
        .function(wrap_function!(symfony_rust_response_cache_compute))
        .function(wrap_function!(symfony_rust_response_cache_string))
        .function(wrap_function!(symfony_rust_response_cache_parse))
}
