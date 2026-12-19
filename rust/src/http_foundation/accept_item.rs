use super::headers::{builtin, cb};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected an accept item string."))
}

#[php_function]
pub fn symfony_rust_accept_item_init(
    attributes: &Zval,
    slots: &ZendHashTable,
    setter: &Zval,
) -> PhpResult {
    let mut name = Property::at(slots, 0)?;
    let mut value = Property::at(slots, 1)?;
    for (key, item) in array(attributes)?.iter() {
        value.set(copy(item))?;
        name.set(key_value(key)?)?;
        setter.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_accept_item_parse(calls: &ZendHashTable) -> PhpResult<Zval> {
    for operation in ["split", "shift", "combine"] {
        cb(calls, operation, vec![])?;
        pending_exception()?;
    }
    cb(calls, "create", vec![])
}

#[php_function]
pub fn symfony_rust_accept_item_render(calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut output = bytes(&cb(calls, "value", vec![])?)?.to_vec();
    let quality = cb(calls, "quality", vec![])?;
    if quality
        .dereference()
        .double()
        .ok_or_else(|| PhpException::from("Expected an accept item quality."))?
        < 1.0
    {
        output.extend_from_slice(b";q=");
        output.extend_from_slice(bytes(&builtin(
            "strval",
            vec![&cb(calls, "quality", vec![])?],
        )?)?);
    }
    if cb(calls, "attributes", vec![])?.coerce_to_bool() {
        output.extend_from_slice(b"; ");
        output.extend_from_slice(bytes(&cb(calls, "format", vec![])?)?);
    }
    let mut result = Zval::null();
    result.set_binary(output);
    Ok(result)
}

#[php_function]
pub fn symfony_rust_accept_item_attribute(name: &Zval, calls: &ZendHashTable) -> PhpResult {
    cb(
        calls,
        if bytes(name)? == b"q" {
            "quality"
        } else {
            "attribute"
        },
        vec![],
    )?;
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_accept_item_init))
        .function(wrap_function!(symfony_rust_accept_item_parse))
        .function(wrap_function!(symfony_rust_accept_item_render))
        .function(wrap_function!(symfony_rust_accept_item_attribute))
}
