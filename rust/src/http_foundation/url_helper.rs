use super::headers::cb;
use crate::registry::{copy, pending_exception};
use crate::values::{Property, pair};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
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

// Concatenate binary URL components without allocating an intermediate
// Vec for ordinary URLs. Larger inputs use an exactly sized buffer.
fn join<const N: usize>(parts: [&[u8]; N]) -> Zval {
    let len = parts.iter().map(|s| s.len()).sum::<usize>();
    let mut buffer = [0; 256];
    if len > buffer.len() {
        return binary(parts.concat());
    }
    let mut offset = 0;
    for part in parts {
        let end = offset + part.len();
        buffer[offset..end].copy_from_slice(part);
        offset = end;
    }
    let mut result = Zval::null();
    result.set_zend_string(ZendStr::new(&buffer[..len], false));
    result
}

unsafe extern "C" {
    fn symfony_zend_call_public(
        receiver: *const Zval,
        name: *const std::ffi::c_char,
        length: usize,
        count: u32,
        arguments: *mut Zval,
        result: *mut Zval,
    ) -> bool;
    fn symfony_zend_private_field(
        receiver: *const Zval,
        name: *const std::ffi::c_char,
        length: usize,
    ) -> *const Zval;
}

fn invoke<const N: usize>(
    receiver: &Zval,
    name: &'static str,
    mut args: [Zval; N],
) -> PhpResult<Zval> {
    let mut result = Zval::null();
    // SAFETY: The receiver remains rooted during dispatch. The fixed, lowercase
    // names below select public instance methods taking zero or one argument.
    // The owned argument copies and return slot are disjoint and live until
    // Zend returns, including during exceptions and nested URL resolution.
    let called = unsafe {
        symfony_zend_call_public(
            receiver.dereference(),
            name.as_ptr().cast(),
            name.len(),
            N as u32,
            if N == 0 {
                std::ptr::null_mut()
            } else {
                args.as_mut_ptr()
            },
            &mut result,
        )
    };
    pending_exception()?;
    if !called {
        return Err(PhpException::from("Missing public URL method."));
    }
    Ok(result)
}

fn read(object: &Zval, name: &'static str) -> PhpResult<Zval> {
    // Assignment to a local snapshots even a getter returning by reference.
    let value = invoke(object, name, [])?;
    Ok(if value.is_reference() {
        copy(&value)
    } else {
        value
    })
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
        if let Some(selected) = self
            .slots
            .get_index(index)
            .and_then(|v| v.dereference().bool())
        {
            return Ok(selected);
        }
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

// The common case borrows both slices from one rooted URI. A namespace
// override may return arbitrary PHP values, including objects with destructors.
enum Part<'a> {
    Bytes(&'a [u8]),
    Value(Zval),
}

impl Part<'_> {
    fn bytes(&self) -> Option<&[u8]> {
        match self {
            Self::Bytes(raw) => Some(raw),
            Self::Value(value) => value.zend_str().map(ZendStr::as_bytes),
        }
    }

    fn value(&self) -> Zval {
        match self {
            Self::Bytes(raw) => {
                let mut value = Zval::null();
                value.set_zend_string(ZendStr::new(raw, false));
                value
            }
            Self::Value(value) => copy(value),
        }
    }
}

fn split_uri(uri: &[u8]) -> (&[u8], Option<&[u8]>) {
    match uri.iter().position(|c| *c == b'?') {
        Some(i) => (&uri[..i], Some(&uri[i + 1..])),
        None => (uri, None),
    }
}

// PHP locals have captured both getter results, including references. Use this only after
// the split, suffix and query hooks have bound to the builtin functions.
#[unsafe(no_mangle)]
extern "C" fn symfony_url_suffix(
    result: &mut std::mem::MaybeUninit<Zval>,
    uri: &Zval,
    info: &Zval,
    path: &Zval,
) {
    result.write(url_suffix(uri, info, path).unwrap_or_else(throw_url_error));
}

#[cold]
fn throw_url_error(error: PhpException) -> Zval {
    error.throw();
    Zval::null()
}

fn url_suffix(uri: &Zval, info: &Zval, path: &Zval) -> PhpResult<Zval> {
    let (prefix, query) = split_uri(bytes(uri)?);
    let info = bytes(info)?;
    let path = bytes(path)?;
    let query = query.filter(|_| !path.starts_with(b"?"));
    let separator: &[u8] = if query.is_some() { b"?" } else { b"" };
    let query = query.unwrap_or_default();
    if prefix.ends_with(info) {
        return Ok(join([info, separator, query, path]));
    }
    // Only the front controller needs a PHP substr() callback. Return its
    // pending tail separately to preserve Stringable conversion order.
    let mut pending = Zval::new_array();
    crate::listener_array(&mut pending)?.push(join([separator, query, path]))?;
    Ok(pending)
}

fn request_path(request: &Zval, path: &Zval, ops: &Operations<'_>) -> PhpResult<Zval> {
    // Function selection precedes the call to getRequestUri().
    let uri;
    let (request_path, query) = if ops.builtin(1, "explode")? {
        uri = read(request, "getrequesturi")?;
        let (prefix, query) = split_uri(bytes(&uri)?);
        (Part::Bytes(prefix), query.map(Part::Bytes))
    } else {
        let (prefix, query) = pair(&cb(ops.hooks, "split", vec![request])?)?;
        (
            Part::Value(prefix),
            (!query.is_null()).then_some(Part::Value(query)),
        )
    };
    let mut info = read(request, "getpathinfo")?;
    let matches = if ops.builtin(2, "str_ends_with")?
        && let Some(prefix) = request_path.bytes()
    {
        prefix.ends_with(bytes(&info)?)
    } else {
        let (updated, matched) = pair(&cb(
            ops.hooks,
            "suffix",
            vec![&request_path.value(), &info],
        )?)?;
        info = updated;
        matched.coerce_to_bool()
    };
    // A front controller may be requested as "/index.php" without a trailing slash.
    if !matches {
        info = cb(ops.hooks, "slice", vec![&info])?;
    }

    let target = bytes(path)?;
    let (separator, query): (&[u8], &[u8]) = if let Some(query) = &query {
        if ops.builtin(3, "str_starts_with")?
            && let Some(raw) = query.bytes()
        {
            if target.starts_with(b"?") {
                (b"", b"")
            } else {
                (b"?", raw)
            }
        } else {
            let mut operands = Zval::new_array();
            let tuple = crate::listener_array(&mut operands)?;
            tuple.push(copy(request))?;
            tuple.push(info)?;
            tuple.push(query.value())?;
            return Ok(operands);
        }
    } else {
        (b"", b"")
    };
    // An override may return a Stringable. Preserve PHP conversion order.
    if !info.is_string() {
        let tail = join([separator, query, target]);
        return cb(ops.hooks, "join", vec![request, &info, &tail]);
    }
    let base = read(request, "getbaseurl")?;
    Ok(join([
        bytes(&base)?,
        bytes(&info)?,
        separator,
        query,
        target,
    ]))
}

fn directory(request: &Zval, path: &Zval, ops: &Operations<'_>) -> PhpResult<Zval> {
    directory_path(read(request, "getpathinfo")?, path, ops)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_url_directory(
    result: &mut std::mem::MaybeUninit<Zval>,
    prefix: &Zval,
    path: &Zval,
    operations: &ZendHashTable,
) {
    let target =
        Operations::new(operations).and_then(|ops| directory_path(copy(prefix), path, &ops));
    result.write(target.unwrap_or_else(throw_url_error));
}

fn directory_path(mut prefix: Zval, path: &Zval, ops: &Operations<'_>) -> PhpResult<Zval> {
    let last = bytes(&prefix)?.len() as i64 - 1;
    let position = if ops.builtin(4, "strrpos")? {
        let raw = bytes(&prefix)?;
        let pos = raw.iter().rposition(|c| *c == b'/');
        if pos.is_some_and(|p| p + 1 == raw.len()) {
            return Ok(join([raw, bytes(path)?]));
        }
        if ops.cached(5) {
            // PHP converts a missing slash (false) to a zero-length slice.
            let directory = pos.map_or(&b"/"[..], |i| &raw[..=i]);
            return Ok(join([directory, bytes(path)?]));
        }
        // Run the first slice in PHP. OPcache can share the resolution
        // of substr() with the call that strips a front-controller slash.
        if ops.slots.get_index(5).is_some() {
            ops.builtin(5, "substr")?;
        }
        match pos {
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
        read(stack, "getmainrequest")?
    };
    let Some(slots) = operations else {
        return if request.is_null() {
            Ok(copy(path))
        } else {
            invoke(&request, "getrelativeuriforpath", [copy(path)])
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
        return invoke(&request, "geturiforpath", [target]);
    }
    let host = read(&request, "getschemeandhttphost")?;
    Ok(join([bytes(&host)?, path]))
}

// The pinned 8.3 context has plain typed getters. Borrow their values by
// name only for the duration of a callback-free read. Never save a pointer,
// assume a layout offset, or materialize a lazy object here.
fn concrete_context(context: &Zval, path: &[u8], ops: &Operations<'_>) -> Option<Zval> {
    let object = context.dereference().object()?;
    if object.is_lazy()
        || object.get_class_entry().name()? != "Symfony\\Component\\Routing\\RequestContext"
    {
        return None;
    }
    let receiver = context.dereference();
    macro_rules! field {
        ($name:literal) => {{
            // SAFETY: The exact, non-lazy context is rooted by the caller.
            // Zend resolves only ordinary declared fields on this class.
            // Their values are borrowed only until this callback-free read ends.
            let field = unsafe {
                symfony_zend_private_field(receiver, $name.as_ptr().cast(), $name.len()).as_ref()
            };
            field?.dereference()
        }};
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
    let port = port.map(|number| number.to_string());
    let separator: &[u8] = if port.is_some() { b":" } else { b"" };
    let slash: &[u8] = if relative { b"/" } else { b"" };
    let (question, query): (&[u8], &[u8]) = if query.is_empty() || query == b"0" {
        (b"", b"")
    } else {
        (b"?", query)
    };
    Some(join([
        scheme,
        b"://",
        host,
        separator,
        port.as_deref().unwrap_or_default().as_bytes(),
        base,
        slash,
        info,
        question,
        query,
        path,
    ]))
}

fn authority(context: &Zval, host: &Zval) -> PhpResult<Vec<u8>> {
    let scheme = read(context, "getscheme")?;
    let mut result = bytes(&scheme)?.to_vec();
    result.extend_from_slice(b"://");
    result.extend_from_slice(bytes(host)?);
    let (method, default) = match bytes(&scheme)? {
        b"http" => ("gethttpport", 80),
        b"https" => ("gethttpsport", 443),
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
            read(context, "getquerystring")?
        };
        result.extend_from_slice(bytes(&read(context, "getpathinfo")?)?);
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
    let host = read(context, "gethost")?;
    if bytes(&host)?.is_empty() {
        return Ok(copy(path));
    }
    let mut result = authority(context, &host)?;
    let (path, reference) = context_path(context, path, &ops)?;
    if !path.starts_with(b"/") {
        if ops.builtin(1, "rtrim")? {
            let base = read(context, "getbaseurl")?;
            let base = bytes(&base)?;
            let end = base.iter().rposition(|c| *c != b'/').map_or(0, |i| i + 1);
            result.extend_from_slice(&base[..end]);
            result.push(b'/');
        } else {
            result.extend_from_slice(bytes(&cb(ops.hooks, "trim", vec![context])?)?);
        }
    } else if reference {
        result.extend_from_slice(bytes(&read(context, "getbaseurl")?)?);
    }
    result.extend_from_slice(&path);
    Ok(binary(result))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_url_request))
        .function(wrap_function!(symfony_rust_url_context))
}
