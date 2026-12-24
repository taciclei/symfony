use super::super::{assembly, prepare};
use crate::http_foundation::filter;
use crate::values::builtin_function;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::mem::MaybeUninit;

macro_rules! standard {
    ($name:literal) => {
        builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
    };
}

#[unsafe(no_mangle)]
extern "C" fn symfony_query_builtins() -> bool {
    standard!("urldecode")
        && standard!("rawurlencode")
        && standard!("explode")
        && standard!("strpos")
        && standard!("substr")
        && standard!("ltrim")
        && standard!("implode")
        && standard!("str_replace")
        && standard!("bin2hex")
        && standard!("hex2bin")
        && standard!("parse_str")
        && standard!("ksort")
        && standard!("http_build_query")
}

#[unsafe(no_mangle)]
extern "C" fn symfony_query_read(
    raw: &Zval,
    limit: usize,
    nullable: bool,
    result: &mut MaybeUninit<Zval>,
) -> bool {
    let Some(raw) = bytes(raw) else { return false };
    let Some(value) = super::query::normalize(raw, limit) else {
        return false;
    };
    result.write(if nullable && value.is_empty() {
        Zval::null()
    } else {
        super::binary(value)
    });
    true
}

#[unsafe(no_mangle)]
extern "C" fn symfony_path_builtins() -> bool {
    standard!("basename")
        && standard!("dirname")
        && standard!("rtrim")
        && standard!("strpos")
        && standard!("substr")
        && standard!("preg_match")
        && standard!("preg_match_all")
        && standard!("rawurldecode")
        && standard!("str_starts_with")
        && standard!("explode")
        && standard!("str_repeat")
        && standard!("implode")
}

fn bytes(value: &Zval) -> Option<&[u8]> {
    value.zend_str().map(|s| s.as_bytes())
}

fn simple_uri(server: &ZendHashTable) -> Option<Zval> {
    let value = server.get("REQUEST_URI")?;
    if value.is_reference() {
        return None;
    }
    let uri = bytes(value)?;
    if !uri.starts_with(b"/") || !filter::site(false, false).standard(true) {
        return None;
    }
    Some(match uri.iter().position(|&b| b == b'#') {
        Some(end) => prepare::string(&uri[..end]),
        None => value.shallow_clone(),
    })
}

// Restrict bytewise basename and dirname to ordinary, unencoded Unix paths.
// Leave locale-sensitive names, Windows paths and rewrites to the full reader.
fn split_script(raw: &[u8]) -> Option<(&[u8], &[u8])> {
    if cfg!(windows)
        || !raw.starts_with(b"/")
        || raw.ends_with(b"/")
        || !raw
            .iter()
            .all(|c| c.is_ascii_alphanumeric() || b"/._-".contains(c))
    {
        return None;
    }
    let slash = raw.iter().rposition(|&c| c == b'/')?;
    let directory = &raw[..slash];
    if directory.ends_with(b"/") {
        return None;
    }
    Some((directory, &raw[slash + 1..]))
}

fn field<'a>(server: &'a ZendHashTable, key: &'static str) -> Option<&'a [u8]> {
    match server.get(key) {
        None => Some(b""),
        Some(value) => bytes(value),
    }
}

fn base_url(server: &ZendHashTable, cached: &Zval) -> Option<Zval> {
    if !prepare::ordinary_pcre() {
        return None;
    }
    let filename = field(server, "SCRIPT_FILENAME")?;
    let script = field(server, "SCRIPT_NAME")?;
    let directory = if filename.is_empty() && script.is_empty() {
        &b""[..]
    } else {
        let (directory, name) = split_script(script)?;
        if split_script(filename)?.1 != name {
            return None;
        }
        directory
    };
    if cached.is_null() {
        // Ask PHP to publish the URI through the original setter, then
        // re-read the server. No borrowed slot survives that call.
        let uri = server.get("REQUEST_URI")?;
        if uri.is_reference()
            || !bytes(uri)?.starts_with(b"/")
            || !filter::site(false, false).standard(true)
        {
            return None;
        }
        let mut retry = Zval::null();
        retry.set_bool(true);
        return Some(retry);
    }
    let uri = bytes(cached)?;
    let rest = uri.strip_prefix(b"/")?;
    if script.is_empty()
        || matches!(
            rest.iter().find(|&&b| !matches!(b, b'\t' | b'\n' | b'\r')),
            Some(b'/' | b'\\')
        )
    {
        return Some(prepare::string(b""));
    }
    // Encoded prefixes may expand each byte to three bytes. The general
    // reader preserves the exact case of those escapes.
    if uri.iter().take(script.len()).any(|&b| b == b'%')
        || !filter::site(false, false).standard(true)
    {
        return None;
    }
    if uri.starts_with(script) && matches!(uri.get(script.len()), None | Some(b'/' | b'?')) {
        return Some(prepare::string(script));
    }
    if uri.starts_with(directory) && uri.get(directory.len()) == Some(&b'/') {
        return Some(prepare::string(directory));
    }
    None
}

fn base_path(server: &ZendHashTable, base: &[u8]) -> Option<Zval> {
    if base.is_empty() || base == b"0" {
        return Some(prepare::string(b""));
    }
    let (directory, name) = split_script(base)?;
    let (_, filename) = split_script(bytes(server.get("SCRIPT_FILENAME")?)?)?;
    Some(prepare::string(if name == filename {
        directory
    } else {
        base
    }))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_path_relative(path: &Zval, target: &Zval, result: &mut MaybeUninit<Zval>) {
    let relative = || Some(assembly::relative(bytes(path)?, bytes(target)?));
    result.write(relative().unwrap_or_else(Zval::null));
}

#[unsafe(no_mangle)]
extern "C" fn symfony_path_read(
    server: &ZendHashTable,
    operation: &Zval,
    value: &Zval,
    cached: &Zval,
    result: &mut MaybeUninit<Zval>,
) {
    let read = || match operation.str()? {
        "directory" => base_path(server, bytes(value)?),
        "uri" | "base" if server.get("IIS_WasUrlRewritten").is_some() => None,
        "uri" => simple_uri(server),
        "base" => base_url(server, cached),
        _ => None,
    };
    result.write(read().unwrap_or_else(Zval::null));
}
