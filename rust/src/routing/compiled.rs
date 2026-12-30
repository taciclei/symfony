use crate::values::packed;
use ext_php_rs::flags::FunctionType;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::Function;
use std::mem::MaybeUninit;

// The compiled table stores either a literal host or a PCRE pattern.
// Leave false-like values and custom table shapes to the PHP matcher.
fn literal_host(name: &[u8], host: Option<&[u8]>) -> Option<bool> {
    if name.starts_with(b"{") || name.is_empty() || name == b"0" {
        return None;
    }
    Some(name == host?)
}

// PHP converts some numeric strings to integer keys. Let Zend resolve
// those cases for method lookups and for writes to captured parameters.
pub(super) fn string_key(key: &[u8]) -> bool {
    !matches!(key.first(), Some(b'0'..=b'9' | b'-'))
}

// Empty and unset restrictions accept any request. Use the same
// presence check as isset(), including a stored false or zero.
pub(super) fn permits(methods: &Zval, request: &ZendStr) -> Option<bool> {
    if methods.is_null() {
        return Some(true);
    }
    let table = methods.array()?;
    if table.is_empty() {
        return Some(true);
    }
    if !string_key(request.as_bytes()) {
        return None;
    }
    let present = |v: &Zval| !v.dereference().is_null();
    if request.as_bytes() == b"HEAD" && table.get("GET").is_some_and(present) {
        return Some(true);
    }
    Some(table.get(request).is_some_and(present))
}

// The context already normalized the scheme. Match the exact key as
// dumped, preserving PHP's isset semantics for false and null values.
fn has_scheme(schemes: &Zval, scheme: Option<&ZendStr>) -> Option<bool> {
    if schemes.is_null() {
        return Some(true);
    }
    let table = schemes.array()?;
    if table.is_empty() {
        return Some(true);
    }
    let key = scheme?;
    if !string_key(key.as_bytes()) {
        return None;
    }
    Some(table.get(key).is_some_and(|v| !v.dereference().is_null()))
}

fn simple_candidate(result: &Zval, slash: &Zval, condition: &Zval) -> bool {
    condition.is_null()
        && slash.bool() == Some(false)
        && result.is_array()
        && result.array().is_some_and(|defaults| !defaults.is_empty())
}

// Report the first candidate which PHP still has to evaluate. An offset
// saves another scan of hosts that already failed the exact comparison.
fn resume_at(offset: usize) -> Option<Zval> {
    if offset == 0
        || !Function::try_from_function("array_slice")
            .is_some_and(|f| matches!(f.function_type(), Ok(FunctionType::Internal)))
    {
        return None;
    }
    let mut result = Zval::new();
    result.set_long(i32::try_from(offset).ok()?);
    Some(result)
}

unsafe extern "C" {
    fn symfony_zend_route_host_match(
        output: &mut Zval,
        pattern: &Zval,
        host: &Zval,
        defaults: &Zval,
    );
}

fn static_selection(
    rows: &ZendHashTable,
    host: &Zval,
    request: &ZendStr,
    scheme: Option<&ZendStr>,
    captures: bool,
) -> Option<Zval> {
    let rows = packed(rows)?;
    let host_name = host.zend_str().map(|s| s.as_bytes());
    // PHP needs every rejected scheme and method for redirects and Allow.
    let mut resume = None;
    for (offset, row) in rows.iter().enumerate() {
        let [result, required, methods, schemes, slash, _, condition] = packed(row.array()?)?
        else {
            return None;
        };
        if !required.is_null() {
            let name = required.zend_str()?.as_bytes();
            match literal_host(name, host_name) {
                Some(true) => {}
                Some(false) => continue,
                None if captures
                    && name.starts_with(b"{")
                    && host_name.is_some()
                    && simple_candidate(result, slash, condition)
                    && has_scheme(schemes, scheme)?
                    && permits(methods, request)?
                    && result.array()?.get("_route").is_some_and(Zval::is_string) =>
                {
                    let mut merged = Zval::null();
                    // SAFETY: PHP owns the normalized strings and defaults throughout
                    // the call. A cache miss or an unsupported merge returns null.
                    unsafe { symfony_zend_route_host_match(&mut merged, required, host, result) };
                    if merged.is_array() {
                        return Some(merged);
                    }
                    if merged.bool() == Some(false) {
                        continue;
                    }
                    return resume_at(resume.unwrap_or(offset));
                }
                None => return resume_at(resume.unwrap_or(offset)),
            }
        }
        if !simple_candidate(result, slash, condition) {
            return resume_at(resume.unwrap_or(offset));
        }
        if !has_scheme(schemes, scheme)? || !permits(methods, request)? {
            resume.get_or_insert(offset);
            continue;
        }
        return Some(result.shallow_clone());
    }
    resume_at(resume.unwrap_or(rows.len()))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_static_selection(
    output: &mut MaybeUninit<Zval>,
    rows: &ZendHashTable,
    host: &Zval,
    request: &ZendStr,
    scheme: Option<&ZendStr>,
    captures: bool,
) {
    output
        .write(static_selection(rows, host, request, scheme, captures).unwrap_or_else(Zval::null));
}

unsafe extern "C" {
    pub(super) fn symfony_zend_route_named_capture(
        output: &mut MaybeUninit<Zval>,
        defaults: &Zval,
        name: &ZendStr,
        value: &Zval,
    ) -> bool;
}

// Select the first eligible candidate and consume numbered matches in dump order.
// Captures for the host and the path can use the same name.
fn dynamic_selection(
    output: &mut MaybeUninit<Zval>,
    rows: &ZendHashTable,
    matches: &ZendHashTable,
    request: &ZendStr,
    scheme: Option<&ZendStr>,
) -> Option<()> {
    for row in packed(rows)? {
        let [result, vars, methods, schemes, slash, _, condition] = packed(row.array()?)? else {
            return None;
        };
        if !simple_candidate(result, slash, condition) {
            return None;
        }
        if has_scheme(schemes, scheme)? && permits(methods, request)? {
            return project(output, result, packed(vars.array()?)?, matches);
        }
    }
    None
}

fn project(
    output: &mut MaybeUninit<Zval>,
    result: &Zval,
    names: &[Zval],
    matches: &ZendHashTable,
) -> Option<()> {
    let mut wrote = false;
    for (index, var) in names.iter().enumerate() {
        let Some(value) = matches.get_index(1 + index as i64) else {
            continue;
        };
        if value.is_null() {
            continue;
        }
        let name = var.zend_str()?;
        if name.as_bytes() == b"_route" {
            continue;
        }
        if !value.is_string() || !string_key(name.as_bytes()) {
            return None;
        }
        // SAFETY: Both tables stay rooted throughout the call. Zend only
        // changes its private copy and rejects writes through references.
        if !unsafe { symfony_zend_route_named_capture(output, result, name, value) } {
            return None;
        }
        wrote = true;
    }
    if !wrote {
        output.write(result.shallow_clone());
    }
    Some(())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_dynamic_selection(
    output: &mut MaybeUninit<Zval>,
    rows: &ZendHashTable,
    matches: &ZendHashTable,
    request: &ZendStr,
    scheme: Option<&ZendStr>,
) -> bool {
    dynamic_selection(output, rows, matches, request, scheme).is_some()
}

#[cfg(test)]
mod tests {
    use super::{literal_host, string_key};

    #[test]
    fn ambiguous_keys_defer_to_zend() {
        for key in [b"0".as_slice(), b"-12", b"42", b"9alpha"] {
            assert!(!string_key(key));
        }
        for key in [
            b"".as_slice(),
            b"HEAD",
            b"GET",
            b"PROPFIND",
            b"X-1",
            b"+42",
            b"_id",
        ] {
            assert!(string_key(key));
        }
    }

    #[test]
    fn literal_hosts_compare_the_already_normalized_bytes() {
        let host = Some(b"www.example.org".as_slice());
        assert_eq!(literal_host(b"www.example.org", host), Some(true));
        assert_eq!(literal_host(b"WWW.example.org", host), Some(false));
        assert_eq!(literal_host(b"www.example.org\0", host), Some(false));
        assert_eq!(literal_host(b"x\xff", Some(b"x\xff")), Some(true));
        assert_eq!(literal_host(b"x\xfe", Some(b"x\xff")), Some(false));
    }

    #[test]
    fn unresolved_hosts_defer_to_php() {
        for name in [b"".as_slice(), b"0", b"{^example$}i"] {
            assert_eq!(literal_host(name, Some(b"example")), None);
        }
        assert_eq!(literal_host(b"example", None), None);
    }
}
