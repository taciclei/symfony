use super::headers::cb;
use crate::registry::{copy, pending_exception};
use crate::values::{CheckedCall, Property, pair};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::Function;

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|s| s.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a URL component."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn read(object: &Zval, name: &str) -> PhpResult<Zval> {
    // Assignment to a local snapshots even a getter returning by reference.
    Ok(copy(&object.call_method(name, vec![])?))
}

struct Operations<'a> {
    slots: &'a ZendHashTable,
    hooks: &'a ZendHashTable,
}

impl<'a> Operations<'a> {
    fn new(slots: &'a ZendHashTable) -> PhpResult<Self> {
        let hooks = slots
            .get_index(0)
            .and_then(Zval::array)
            .ok_or_else(|| PhpException::from("Missing URL operations."))?;
        Ok(Self { slots, hooks })
    }

    fn cached(&self, index: i64) -> bool {
        self.slots
            .get_index(index)
            .is_some_and(|value| value.dereference().bool() == Some(true))
    }

    // PHP resolves each unqualified function the first time that instruction runs.
    // Store only its decision, in a PHP static local reset on each request.
    fn builtin(&self, index: i64, name: &str) -> PhpResult<bool> {
        let mut mode = Property::at(self.slots, index)?;
        if mode.value().dereference().is_null() {
            let local = format!("symfony\\component\\httpfoundation\\{name}");
            let builtin = Function::try_from_function(&local).is_none()
                && Function::try_from_function(name)
                    .is_some_and(|f| matches!(f.function_type(), Ok(FunctionType::Internal)));
            mode.set(builtin.into_zval(false)?)?;
        }
        Ok(mode.value().dereference().coerce_to_bool())
    }
}

fn current(path: &[u8]) -> bool {
    matches!(path.first(), None | Some(b'#' | b'?'))
}

fn split(request: &Zval, ops: &Operations<'_>) -> PhpResult<(Zval, Zval)> {
    // Function selection precedes the call to getRequestUri().
    if !ops.builtin(1, "explode")? {
        return pair(&cb(ops.hooks, "split", vec![request])?);
    }
    let uri = read(request, "getRequestUri")?;
    let raw = bytes(&uri)?;
    let Some(offset) = raw.iter().position(|c| *c == b'?') else {
        return Ok((uri, Zval::null()));
    };
    Ok((
        binary(raw[..offset].to_vec()),
        binary(raw[offset + 1..].to_vec()),
    ))
}

fn request_path(request: &Zval, path: &Zval, ops: &Operations<'_>) -> PhpResult<Zval> {
    let (request_path, query) = split(request, ops)?;
    let mut info = read(request, "getPathInfo")?;
    let matches = if ops.builtin(2, "str_ends_with")? && request_path.is_string() {
        bytes(&request_path)?.ends_with(bytes(&info)?)
    } else {
        let (updated, matched) = pair(&cb(ops.hooks, "suffix", vec![&request_path, &info])?)?;
        info = updated;
        matched.coerce_to_bool()
    };
    // A front controller may be requested as "/index.php" without a trailing slash.
    if !matches {
        info = cb(ops.hooks, "slice", vec![&info])?;
    }

    let tail = if query.is_null() {
        copy(path)
    } else if ops.builtin(3, "str_starts_with")? && query.is_string() {
        if bytes(path)?.starts_with(b"?") {
            copy(path)
        } else {
            let mut tail = vec![b'?'];
            tail.extend_from_slice(bytes(&query)?);
            tail.extend_from_slice(bytes(path)?);
            binary(tail)
        }
    } else {
        let mut operands = Zval::new_array();
        let tuple = crate::listener_array(&mut operands)?;
        tuple.push(copy(request))?;
        tuple.push(info)?;
        tuple.push(query)?;
        return Ok(operands);
    };
    // A namespace override can return a Stringable. Preserve the getter,
    // conversion and exception order of the PHP concatenation in that case.
    if !info.is_string() || !tail.is_string() {
        return cb(ops.hooks, "join", vec![request, &info, &tail]);
    }
    let base = read(request, "getBaseUrl")?;
    let mut result = bytes(&base)?.to_vec();
    result.extend_from_slice(bytes(&info)?);
    result.extend_from_slice(bytes(&tail)?);
    Ok(binary(result))
}

fn directory(request: &Zval, path: &Zval, ops: &Operations<'_>) -> PhpResult<Zval> {
    let mut prefix = read(request, "getPathInfo")?;
    let last = bytes(&prefix)?.len() as i64 - 1;
    let position = if ops.builtin(4, "strrpos")? {
        match bytes(&prefix)?.iter().rposition(|c| *c == b'/') {
            Some(pos) => (pos as i64).into_zval(false)?,
            None => false.into_zval(false)?,
        }
    } else {
        let (updated, position) = pair(&cb(ops.hooks, "position", vec![&prefix])?)?;
        prefix = updated;
        position
    };
    let mut result = if position.long() == Some(last) {
        if !prefix.is_string() {
            return cb(ops.hooks, "append", vec![&prefix, path]);
        }
        bytes(&prefix)?.to_vec()
    } else {
        let value = cb(ops.hooks, "slice", vec![&prefix, &position])?;
        bytes(&value)?.to_vec()
    };
    result.extend_from_slice(bytes(path)?);
    Ok(binary(result))
}

#[php_function]
#[php(sensitive(stack, path, operations, resolved))]
pub fn symfony_rust_url_request(
    stack: &Zval,
    path: &Zval,
    operations: Option<&ZendHashTable>,
    resolved: bool,
) -> PhpResult<Zval> {
    let request = if resolved {
        copy(stack)
    } else {
        read(stack, "getMainRequest")?
    };
    let Some(slots) = operations else {
        return if request.is_null() {
            Ok(copy(path))
        } else {
            request.call_method("getRelativeUriForPath", vec![path])
        };
    };
    if request.is_null() {
        return Ok(Zval::null());
    }
    let ops = Operations::new(slots)?;
    let resolved = if current(bytes(path)?) {
        request_path(&request, path, &ops)?
    } else {
        copy(path)
    };
    if resolved.is_array() {
        return Ok(resolved);
    }
    let path = bytes(&resolved)?;
    if !path.starts_with(b"/") {
        let target = directory(&request, &resolved, &ops)?;
        return request.call_method("getUriForPath", vec![&target]);
    }
    let host = read(&request, "getSchemeAndHttpHost")?;
    let mut result = bytes(&host)?.to_vec();
    result.extend_from_slice(path);
    Ok(binary(result))
}

// The pinned 8.3 context has plain typed getters. Borrow their values by
// name only for the duration of a callback-free read. Never save a pointer,
// use a layout offset, or materialize a lazy object here.
fn concrete_context(context: &Zval, path: &[u8], ops: &Operations<'_>) -> Option<Zval> {
    let object = context.dereference().object()?;
    if object.is_lazy()
        || object.get_class_entry().name()? != "Symfony\\Component\\Routing\\RequestContext"
    {
        return None;
    }
    let properties = object.get_properties().ok()?;
    macro_rules! field {
        ($name:literal) => {
            properties
                .get(concat!(
                    "\0Symfony\\Component\\Routing\\RequestContext\0",
                    $name
                ))?
                .dereference()
                .dereference()
        };
    }
    let host = field!("host").zend_str()?.as_bytes();
    if host.is_empty() {
        return Some(binary(path.to_vec()));
    }
    let scheme = field!("scheme").zend_str()?.as_bytes();
    let port = match scheme {
        b"http" => Some(field!("httpPort").long()?).filter(|p| *p != 80),
        b"https" => Some(field!("httpsPort").long()?).filter(|p| *p != 443),
        _ => None,
    };
    if !path.is_empty() && (!ops.cached(2) || (!path.starts_with(b"#") && !ops.cached(3))) {
        return None;
    }
    let reference = current(path);
    let query = if reference && !path.starts_with(b"?") {
        field!("queryString").zend_str()?.as_bytes()
    } else {
        &[]
    };
    let info = if reference {
        field!("pathInfo").zend_str()?.as_bytes()
    } else {
        &[]
    };
    let first = info.first().or_else(|| path.first())?;
    let relative = *first != b'/';
    if relative && !ops.cached(1) {
        return None;
    }
    let mut base = if relative || reference {
        field!("baseUrl").zend_str()?.as_bytes()
    } else {
        &[]
    };
    if relative {
        while let Some(shorter) = base.strip_suffix(b"/") {
            base = shorter;
        }
    }
    let mut result = Vec::with_capacity(
        scheme.len() + host.len() + base.len() + info.len() + query.len() + path.len() + 26,
    );
    result.extend_from_slice(scheme);
    result.extend_from_slice(b"://");
    result.extend_from_slice(host);
    if let Some(port) = port {
        result.push(b':');
        result.extend_from_slice(port.to_string().as_bytes());
    }
    result.extend_from_slice(base);
    if relative {
        result.push(b'/');
    }
    result.extend_from_slice(info);
    if !query.is_empty() && query != b"0" {
        result.push(b'?');
        result.extend_from_slice(query);
    }
    result.extend_from_slice(path);
    Some(binary(result))
}

fn authority(context: &Zval, host: &Zval) -> PhpResult<Vec<u8>> {
    let scheme = read(context, "getScheme")?;
    let mut result = bytes(&scheme)?.to_vec();
    result.extend_from_slice(b"://");
    result.extend_from_slice(bytes(host)?);
    let (method, default) = match bytes(&scheme)? {
        b"http" => ("getHttpPort", 80),
        b"https" => ("getHttpsPort", 443),
        _ => return Ok(result),
    };
    if read(context, method)?.long() != Some(default) {
        // The second read can return a different port or throw.
        let port = read(context, method)?
            .long()
            .ok_or_else(|| PhpException::from("Expected an integer port."))?;
        result.push(b':');
        result.extend_from_slice(port.to_string().as_bytes());
    }
    Ok(result)
}

fn context_path(context: &Zval, path: &Zval, ops: &Operations<'_>) -> PhpResult<(Vec<u8>, bool)> {
    let original = bytes(path)?;
    let (path, reference) =
        if original.is_empty() || ops.cached(2) && (original.starts_with(b"#") || ops.cached(3)) {
            (copy(path), current(original))
        } else {
            // Warm both PHP call sites as they execute. OPcache can share the
            // lookup for '#' and '?' even if only the first call ran so far.
            if ops.builtin(2, "str_starts_with")? && !original.starts_with(b"#") {
                ops.builtin(3, "str_starts_with")?;
            }
            let (updated, reference) = pair(&cb(ops.hooks, "reference", vec![path])?)?;
            (updated, reference.coerce_to_bool())
        };
    let path = bytes(&path)?;
    let mut result = Vec::new();
    if current(path) {
        let query = if path.starts_with(b"?") {
            Zval::null()
        } else {
            read(context, "getQueryString")?
        };
        result.extend_from_slice(bytes(&read(context, "getPathInfo")?)?);
        // A context uses PHP truthiness. A request preserves a literal "?0".
        if query.coerce_to_bool() {
            result.push(b'?');
            result.extend_from_slice(bytes(&query)?);
        }
    }
    result.extend_from_slice(path);
    if result.is_empty() {
        // Let Zend emit the original uninitialized string offset warning.
        cb(ops.hooks, "offset", vec![&""])?;
        pending_exception()?;
    }
    Ok((result, reference))
}

#[php_function]
#[php(sensitive(context, path, operations))]
pub fn symfony_rust_url_context(
    context: &Zval,
    path: &Zval,
    operations: &ZendHashTable,
) -> PhpResult<Zval> {
    let ops = Operations::new(operations)?;
    if let Some(result) = concrete_context(context, bytes(path)?, &ops) {
        return Ok(result);
    }
    let host = read(context, "getHost")?;
    if bytes(&host)?.is_empty() {
        return Ok(copy(path));
    }
    let mut result = authority(context, &host)?;
    let (path, reference) = context_path(context, path, &ops)?;
    if !path.starts_with(b"/") {
        if ops.builtin(1, "rtrim")? {
            let base = read(context, "getBaseUrl")?;
            let base = bytes(&base)?;
            let end = base.iter().rposition(|c| *c != b'/').map_or(0, |i| i + 1);
            result.extend_from_slice(&base[..end]);
            result.push(b'/');
        } else {
            result.extend_from_slice(bytes(&cb(ops.hooks, "trim", vec![context])?)?);
        }
    } else if reference {
        result.extend_from_slice(bytes(&read(context, "getBaseUrl")?)?);
    }
    result.extend_from_slice(&path);
    Ok(binary(result))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_url_request))
        .function(wrap_function!(symfony_rust_url_context))
}
