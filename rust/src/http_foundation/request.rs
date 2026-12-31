use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::{cb, text};
use crate::registry::{copy, pending_exception};
use crate::values::CheckedCall;

mod assembly;
mod bags;
pub(super) use bags::reset_bag_layouts;
mod body;
mod entity_tags;
pub(super) use entity_tags::entity_tags;
mod format;
mod host;
mod language;
mod method;
pub(super) use method::cacheable_method;
mod negotiation;
mod network;
pub(super) mod path;
pub(super) mod prepare;
mod proxy;
mod publication;
mod render;
mod state;
pub(super) use state::SessionTarget;
mod uri;

unsafe extern "C" {
    fn symfony_zend_accept_append(list: &mut ZendHashTable, bytes: *const u8, len: usize);
    fn symfony_zend_http_headers(request: &Zval) -> *const Zval;
}

// Used only with fresh lists owned by the field parser.
fn append_header_item(list: &mut ZendHashTable, item: &[u8]) {
    // SAFETY: Zend copies the bytes or reuses an existing literal while
    // the input is borrowed. No pointer into the header is retained.
    unsafe { symfony_zend_accept_append(list, item.as_ptr(), item.len()) };
}

// Only for callback-free request readers. The outer Option
// requests a scoped read. The inner one distinguishes missing headers.
fn request_headers(request: &Zval) -> Option<&ZendHashTable> {
    // SAFETY: This borrows only a verified concrete HeaderBag on the same
    // live request. A lazy object or a custom reader requires the scoped path.
    unsafe { symfony_zend_http_headers(request).as_ref()? }.array()
}

fn request_header<'a>(request: &'a Zval, key: &'static str) -> Option<Option<&'a Zval>> {
    first_header(request_headers(request)?, key)
}

fn first_header<'a>(headers: &'a ZendHashTable, key: &'static str) -> Option<Option<&'a Zval>> {
    let Some(list) = headers.get(key) else {
        return Some(None);
    };
    let list = list.dereference().array()?;
    if list.is_empty() {
        return Some(None);
    }
    let value = list.get_index(0)?.dereference();
    (value.is_string() || value.is_null()).then_some(Some(value))
}

const BAGS: [&str; 6] = [
    "request",
    "query",
    "attributes",
    "cookies",
    "files",
    "server",
];

#[php_function]
pub fn symfony_rust_request_initialize(calls: &ZendHashTable) -> PhpResult {
    for name in BAGS.into_iter().chain(["headers"]) {
        cb(calls, name, vec![])?;
        pending_exception()?;
    }
    Ok(())
}

// Cloning and replacement copy query before request. Initialization
// publishes the body first and therefore uses BAGS instead.
const COPY_BAGS: [&str; 6] = [
    "query",
    "request",
    "attributes",
    "cookies",
    "files",
    "server",
];

#[php_function]
pub fn symfony_rust_request_duplicate_bags(
    values: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    // File validation can throw, so the scoped adapter builds files and
    // server in the original PHP frame after these four writes.
    let replace = calls.get("replace");
    let names = if replace.is_some() {
        &COPY_BAGS[..4]
    } else {
        &COPY_BAGS[..]
    };
    for &name in names {
        let value = values
            .get(name)
            .ok_or_else(|| PhpException::from("Missing request duplication argument."))?;
        if value.dereference().is_null() {
            continue;
        }
        if let Some(replace) = replace {
            if super::internal::call_closure(replace, [text(name)?, copy(value)])?.is_none() {
                replace.try_call(vec![&name, value])?;
            }
            pending_exception()?;
            continue;
        }
        // Older adapters provide individual writers, including headers.
        cb(calls, name, vec![value])?;
        pending_exception()?;
        if name == "server" {
            cb(calls, "headers", vec![])?;
            pending_exception()?;
        }
    }
    Ok(())
}

// Keep all format calls virtual. A fixed array avoids allocating a vector
// for every method on the scoped path. Retain the original method name
// for an adapter supplying a magic receiver instead of a public method.
fn format_call<const N: usize>(
    receiver: &Zval,
    name: &'static str,
    mut args: [Zval; N],
) -> PhpResult<Zval> {
    let method = match name {
        "getRequestFormat" => "getrequestformat",
        "setRequestFormat" => "setrequestformat",
        other => other,
    };
    if let Some(value) = super::internal::call_public(receiver, method, &mut args)? {
        return Ok(value);
    }
    receiver.call_method(
        name,
        args.iter()
            .map(|v| v as &dyn ext_php_rs::convert::IntoZvalDyn)
            .collect(),
    )
}

#[php_function]
pub fn symfony_rust_request_duplicate_format(
    source: &Zval,
    duplicate: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    // The scoped adapter clears these references in finally. Keep our own
    // copies across PHP callbacks, even if a hook reenters duplicate().
    let source = copy(calls.get("original").unwrap_or(source));
    let duplicate = copy(calls.get("copy").unwrap_or(duplicate));
    let read_attributes = |name: &str| {
        let reader = calls
            .get(name)
            .ok_or_else(|| PhpException::from("Missing header callback."))?;
        invoke_reader(reader)
    };
    let key = text("_format")?;
    let attributes = read_attributes("duplicate")?;
    let missing = !format_call(&attributes, "has", [copy(&key)])?.coerce_to_bool();
    drop(attributes);
    pending_exception()?;
    if missing && format_call(&read_attributes("source")?, "has", [copy(&key)])?.coerce_to_bool() {
        let target = read_attributes("duplicate")?;
        let value = format_call(&read_attributes("source")?, "get", [copy(&key)])?;
        format_call(&target, "set", [key, value])?;
    }
    if !format_call(&duplicate, "getRequestFormat", [Zval::null()])?.coerce_to_bool() {
        let format = format_call(&source, "getRequestFormat", [Zval::null()])?;
        format_call(&duplicate, "setRequestFormat", [format])?;
    }
    Ok(())
}

unsafe extern "C" {
    fn symfony_zend_is_request(value: &Zval) -> bool;
}

fn invoke_reader(reader: &Zval) -> PhpResult<Zval> {
    match super::internal::call_closure(reader, [])? {
        Some(value) => Ok(value),
        None => Ok(reader.try_call(vec![])?),
    }
}

#[php_function]
pub fn symfony_rust_request_factory(
    read: &Zval,
    invoke: &Zval,
    construct: &Zval,
    invalid: &Zval,
) -> PhpResult<Zval> {
    // A null constructor means the PHP caller already selected the
    // factory. Older adapters delegate that decision to the extension.
    if !construct.is_null() && !invoke_reader(read)?.coerce_to_bool() {
        return Ok(construct.try_call(vec![])?);
    }
    let factory = invoke_reader(read)?;
    let request = match super::internal::call_closure(invoke, [copy(&factory)])? {
        Some(result) => copy(&result),
        None => copy(&invoke.try_call(vec![&factory])?),
    };
    // A self-removing callable can throw on release, before validation.
    drop(factory);
    pending_exception()?;
    // SAFETY: The owned result roots its class chain during inspection.
    if !unsafe { symfony_zend_is_request(&request) } {
        return Ok(invalid.try_call(vec![])?);
    }
    Ok(request)
}

pub(super) fn register_direct(kind: u32) -> i32 {
    match method::register_direct(kind) {
        0 => assembly::register_direct(kind),
        failure => failure,
    }
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = bags::register(module);
    let module = prepare::register(uri::register(module));
    let module = body::register(module);
    let module = method::register(module);
    let module = publication::register(module);
    let module = proxy::register(module);
    let module = network::register(module);
    let module = host::register(module);
    let module = path::register(module);
    let module = assembly::register(module);
    let module = entity_tags::register(module);
    let module = negotiation::register(module);
    let module = language::register(module);
    let module = state::register(module);
    let module = render::register(module);
    format::register(module)
        .constant(("SYMFONY_RUST_SCOPED_DUPLICATE", true, Default::default()))
        .function(wrap_function!(symfony_rust_request_initialize))
        .function(wrap_function!(symfony_rust_request_duplicate_bags))
        .function(wrap_function!(symfony_rust_request_duplicate_format))
        .function(wrap_function!(symfony_rust_request_factory))
}
