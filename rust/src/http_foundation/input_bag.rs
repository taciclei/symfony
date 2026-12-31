use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{IS_ARRAY, IS_FALSE, IS_TRUE};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::internal::{call_closure, call_public};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::CheckedCall;

// Defer Stringable conversion, the bag sentinel and both diagnostics to
// the ordinary reader. An invalid default must win even on a hit.
#[unsafe(no_mangle)]
extern "C" fn symfony_input_scalar<'a>(
    parameters: &'a ZendHashTable,
    name: &Zval,
    default: &'a Zval,
) -> Option<&'a Zval> {
    let default = default.dereference();
    if !default.is_null() && !default.is_scalar() {
        return None;
    }
    let value = super::parameter_bag::find_parameter(parameters, name).unwrap_or(default);
    (value.is_null() || value.is_scalar()).then_some(value)
}

// Only plain writes can skip PHP's Stringable check and diagnostics.
// PHP still owns array separation, typed references and destructors.
fn plain(value: &Zval) -> Zval {
    // SAFETY: Every value has a type, and the plain ones come first.
    let kind = unsafe { value.u1.type_info } & 0xff;
    let mut result = Zval::new();
    result.u1.type_info = if kind <= IS_ARRAY { IS_TRUE } else { IS_FALSE };
    result
}

crate::frameless::frameless!(
    PLAIN,
    c"symfony_rust_input_plain",
    1 << IS_TRUE | 1 << IS_FALSE,
    plain,
    value: c"value"
);

pub(super) fn register_direct(kind: u32) -> i32 {
    PLAIN.register_for(kind)
}

fn scalar_input(value: &Zval) -> PhpResult<bool> {
    Ok(value.is_null()
        || value.is_scalar()
        || "is_a"
            .into_zval(false)?
            .try_call(vec![value, &"Stringable"])?
            .coerce_to_bool())
}

#[php_function]
pub fn symfony_rust_input_get(
    bag: &Zval,
    default: &Zval,
    read: &Zval,
    invalid_default: &Zval,
    invalid_value: &Zval,
    method: &Zval,
) -> PhpResult<Zval> {
    let default = copy(default);
    if !scalar_input(&default)? {
        return Ok(invalid_default.try_call(vec![method])?);
    }
    let value = copy(&read.try_call(vec![])?);
    if value.is_identical(bag.dereference()) {
        return Ok(default);
    }
    if !scalar_input(&value)? {
        return Ok(invalid_value.try_call(vec![])?);
    }
    Ok(value)
}

#[php_function]
pub fn symfony_rust_input_set(
    value: &Zval,
    assign: &Zval,
    invalid: &Zval,
    method: &Zval,
) -> PhpResult {
    let value = copy(value);
    if !value.is_array() && !scalar_input(&value)? {
        invalid.try_call(vec![method])?;
        return Ok(());
    }
    assign.try_call(vec![])?;
    pending_exception()
}

// Only the two concrete bags guarantee public by-value add and set methods.
// Leave subclass dispatch and arbitrary adapter receivers to the general call.
fn standard_writer(bag: &Zval) -> bool {
    bag.dereference().object().is_some_and(|object| {
        !object.is_lazy()
            && matches!(
                object.get_class_entry().name(),
                Some(
                    r"Symfony\Component\HttpFoundation\InputBag"
                        | r"Symfony\Component\HttpFoundation\FileBag"
                )
            )
    })
}

#[php_function]
pub fn symfony_rust_input_add(bag: &Zval, inputs: &Zval) -> PhpResult {
    let inputs = copy(inputs);
    let direct = standard_writer(bag);
    let mut args = [Zval::null(), Zval::null()];
    for (name, value) in array(&inputs)?.iter() {
        // PHP releases the previous foreach value only after reading the next one.
        drop(std::mem::replace(&mut args[1], copy(value)));
        pending_exception()?;
        args[0] = key_value(name)?;
        if !direct || call_public(bag, "set", &mut args)?.is_none() {
            bag.call_method("set", vec![&args[0], &args[1]])?;
        }
    }
    drop(args);
    pending_exception()
}

#[php_function]
pub fn symfony_rust_input_replace(bag: &Zval, inputs: &Zval, clear: &Zval) -> PhpResult {
    if call_closure(clear, [])?.is_none() {
        clear.try_call(vec![])?;
        pending_exception()?;
    }
    if !standard_writer(bag) || call_public(bag, "add", &mut [copy(inputs)])?.is_none() {
        bag.call_method("add", vec![inputs])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_input_string(bag: &Zval, name: &Zval, default: &Zval) -> PhpResult<Zval> {
    let value = bag.call_method("get", vec![name, default])?;
    Ok("strval".into_zval(false)?.try_call(vec![&value])?)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_input_get))
        .function(wrap_function!(symfony_rust_input_set))
        .function(wrap_function!(symfony_rust_input_add))
        .function(wrap_function!(symfony_rust_input_replace))
        .function(wrap_function!(symfony_rust_input_string))
}
