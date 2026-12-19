use std::collections::HashSet;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, contains, copy, get, is_closure, key, key_value, pending_exception};
use crate::values::{CheckedCall, assign_key};

unsafe extern "C" {
    fn symfony_zend_bitwise(value: *mut Zval, mask: i64, result: *mut Zval, use_or: bool);
}

fn error_field<'a>(errors: &'a ZendHashTable, name: &str) -> PhpResult<&'a Zval> {
    errors
        .get(name)
        .ok_or_else(|| PhpException::from("Missing parameter error formatter."))
}

fn bitwise(value: &Zval, mask: i64, use_or: bool) -> PhpResult<Zval> {
    let mut value = copy(value);
    let mut result = Zval::null();
    // SAFETY: Both zvals are owned for the entire call. Zend preserves PHP coercions and operator errors.
    unsafe { symfony_zend_bitwise(&mut value, mask, &mut result, use_or) };
    pending_exception()?;
    Ok(result)
}

fn constant(name: &str) -> PhpResult<i64> {
    "constant"
        .into_zval(false)?
        .try_call(vec![&name])?
        .long()
        .ok_or_else(|| PhpException::from("Expected an integer filter constant."))
}

fn flags(options: &Zval) -> PhpResult<Zval> {
    crate::subscriber::read(options, "flags".into_zval(false)?, false)
}

fn has_flags(options: &Zval, mask: i64) -> PhpResult<bool> {
    Ok(bitwise(&flags(options)?, mask, false)?.coerce_to_bool())
}

fn update_flags(options: &mut Zval, mask: i64, use_or: bool) -> PhpResult {
    let value = bitwise(&flags(options)?, mask, use_or)?;
    assign_key(options, &"flags".into_zval(false)?, &value)
}

struct Frame {
    value: Zval,
    snapshot: Zval,
    keys: std::vec::IntoIter<Zval>,
    item: Option<Zval>,
    parent: Option<(Zval, Option<usize>)>,
}

impl Frame {
    fn new(value: Zval, parent: Option<(Zval, Option<usize>)>) -> PhpResult<Self> {
        let keys = array(&value)?
            .iter()
            .map(|(key, _)| key_value(key))
            .collect::<PhpResult<Vec<_>>>()?
            .into_iter();
        Ok(Self {
            snapshot: copy(&value),
            value,
            keys,
            item: None,
            parent,
        })
    }
}

fn filter_array(
    value: Zval,
    filter: i64,
    options: &Zval,
    invalid: &mut bool,
    input: bool,
    errors: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut frames = vec![Frame::new(value, None)?];
    let mut references = HashSet::new();
    let filter_var = "filter_var".into_zval(false)?;
    // Each frame owns the foreach snapshot and current item. No table borrow crosses a PHP callback.
    while let Some(frame) = frames.last_mut() {
        let Some(name) = frame.keys.next() else {
            let frame = frames.pop().expect("The current filter frame exists.");
            drop(frame.snapshot);
            drop(frame.item);
            pending_exception()?;
            let Some((name, reference)) = frame.parent else {
                return Ok(frame.value);
            };
            let parent = frames
                .last_mut()
                .expect("A nested filter frame has a parent.");
            assign_key(&mut parent.value, &name, &frame.value)?;
            if let Some(reference) = reference {
                references.remove(&reference);
            }
            continue;
        };
        frame.item = get(&frame.snapshot, &name)?;
        pending_exception()?;
        let item = frame
            .item
            .as_ref()
            .expect("The foreach snapshot contains its key.");
        if !item.is_array() {
            let handler = if site(input, true).standard(true) {
                &filter_var
            } else {
                error_field(errors, "scoped_filter")?
            };
            let result = handler.try_call(vec![item, &filter, options])?;
            assign_key(&mut frame.value, &name, &result)?;
            if !*invalid {
                *invalid = crate::subscriber::read(&frame.value, name, false)?.is_null();
            }
            continue;
        }
        // A reference's address is stable while its owning frames remain rooted. Only active ancestors are tracked.
        let reference = array(&frame.value)?
            .get(key(&name)?)
            .and_then(Zval::reference)
            .map(|value| std::ptr::from_ref(value) as usize);
        if let Some(reference) = reference
            && !references.insert(reference)
        {
            continue;
        }
        let child = Frame::new(copy(item), Some((name, reference)))?;
        frames.push(child);
    }
    unreachable!("The root filter frame returns its value.")
}

pub(super) fn site(input: bool, nested: bool) -> super::BuiltinSite {
    match (input, nested) {
        (true, false) => super::BuiltinSite::InputFilter,
        (false, false) => super::BuiltinSite::ParameterFilter,
        (true, true) => super::BuiltinSite::InputElement,
        (false, true) => super::BuiltinSite::ParameterElement,
    }
}

enum Bag {
    Parameters,
    Input,
}

fn apply_filter(
    bag: &Zval,
    name: &Zval,
    default: &Zval,
    filter: i64,
    options: &Zval,
    errors: &ZendHashTable,
    kind: Bag,
) -> PhpResult<Zval> {
    let mut value = match kind {
        Bag::Parameters => copy(&bag.call_method("get", vec![name, default])?),
        Bag::Input => {
            if bag.call_method("has", vec![name])?.coerce_to_bool() {
                let parameters = bag.call_method("all", vec![])?;
                crate::subscriber::read(&parameters, copy(name), false)?
            } else {
                copy(default)
            }
        }
    };
    let mut options = if options.is_array() {
        copy(options)
    } else {
        let mut normalized = Zval::new_array();
        crate::listener_array(&mut normalized)?.insert("flags", copy(options))?;
        normalized
    };
    let require_array = constant("FILTER_REQUIRE_ARRAY")?;
    let force_array = constant("FILTER_FORCE_ARRAY")?;
    let require_scalar = constant("FILTER_REQUIRE_SCALAR")?;
    let null_on_failure = constant("FILTER_NULL_ON_FAILURE")?;
    let flags_key = "flags".into_zval(false)?;
    match kind {
        Bag::Parameters => {
            if value.is_array() && !contains(&options, &flags_key)? {
                assign_key(&mut options, &flags_key, &require_array.into_zval(false)?)?;
            }
            if value.is_object()
                && !"is_a"
                    .into_zval(false)?
                    .try_call(vec![&value, &"Stringable"])?
                    .coerce_to_bool()
            {
                return Ok(error_field(errors, "object")?.try_call(vec![])?);
            }
        }
        Bag::Input => {
            if value.is_array() {
                let flags = get(&options, &flags_key)?
                    .filter(|value| !value.is_null())
                    .unwrap_or(0_i64.into_zval(false)?);
                if !bitwise(&flags, require_array | force_array, false)?.coerce_to_bool() {
                    return Ok(error_field(errors, "array")?.try_call(vec![])?);
                }
            }
        }
    }
    if constant("FILTER_CALLBACK")? & filter != 0 {
        let callback = get(&options, &"options".into_zval(false)?)?.unwrap_or_else(Zval::null);
        if !is_closure(&callback) {
            return Ok(error_field(errors, "callback")?
                .try_call(vec![&callback, error_field(errors, "method")?])?);
        }
    }
    if !contains(&options, &flags_key)? {
        assign_key(&mut options, &flags_key, &0_i64.into_zval(false)?)?;
    }
    let allows_null = has_flags(&options, null_on_failure)?;
    update_flags(&mut options, null_on_failure, true)?;
    let mut invalid = false;
    let force = !value.is_array()
        && has_flags(&options, force_array)?
        && !has_flags(&options, require_array)?;
    if !allows_null
        && value.is_array()
        && !array(&value)?.is_empty()
        && !has_flags(&options, require_scalar)?
        && has_flags(&options, require_array | force_array)?
    {
        update_flags(&mut options, !(require_array | force_array), false)?;
        value = filter_array(
            value,
            filter,
            &options,
            &mut invalid,
            matches!(kind, Bag::Input),
            errors,
        )?;
    } else {
        if force {
            update_flags(&mut options, !force_array, false)?;
        }
        let handler = if site(matches!(kind, Bag::Input), false).standard(true) {
            "filter_var".into_zval(false)?
        } else {
            copy(error_field(errors, "scoped_filter")?)
        };
        value = handler.try_call(vec![&value, &filter, &options])?;
        invalid = value.is_null();
        if force {
            let mut wrapped = Zval::new_array();
            crate::listener_array(&mut wrapped)?.push(value)?;
            value = wrapped;
        }
    }
    if invalid && !allows_null {
        return Ok(error_field(errors, "result")?.try_call(vec![])?);
    }
    Ok(value)
}

#[php_function]
pub fn symfony_rust_parameter_filter(
    bag: &Zval,
    name: &Zval,
    default: &Zval,
    filter: i64,
    options: &Zval,
    errors: &ZendHashTable,
) -> PhpResult<Zval> {
    apply_filter(bag, name, default, filter, options, errors, Bag::Parameters)
}

#[php_function]
pub fn symfony_rust_input_filter(
    bag: &Zval,
    name: &Zval,
    default: &Zval,
    filter: i64,
    options: &Zval,
    errors: &ZendHashTable,
) -> PhpResult<Zval> {
    apply_filter(bag, name, default, filter, options, errors, Bag::Input)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_parameter_filter))
        .function(wrap_function!(symfony_rust_input_filter))
}
