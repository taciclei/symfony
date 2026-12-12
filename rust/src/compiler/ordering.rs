use super::*;
fn concatenate(left: &Zval, separator: &str, right: &Zval) -> PhpResult<Zval> {
    builtin("sprintf", vec![&"%s%s%s", left, &separator, right])
}

fn target_parts(target: &Zval) -> PhpResult<(Zval, Option<i64>)> {
    let position = builtin("strrpos", vec![target, &"::"])?;
    if let Some(position) = position.long() {
        Ok((
            builtin("substr", vec![target, &0_i64, &position])?,
            Some(position),
        ))
    } else {
        Ok((copy(target), None))
    }
}

#[php_function]
pub fn symfony_rust_emit_listener_calls(calls: &Zval, sort: &Zval) -> PhpResult {
    let mut calls = copy(calls);
    let mut groups = Zval::new_array();
    for (index, call) in array(&calls)?.iter() {
        let definition = at(call, 0)?;
        let event = at(&at(call, 2)?, 0)?;
        let id = builtin("spl_object_id", vec![&definition])?;
        let key = concatenate(&id, "\0", &event)?;
        push_key(&mut groups, &key, key_value(index)?)?;
    }
    for (_, group) in array(&groups)?.iter() {
        let sorted = sort.try_call(vec![&calls, group])?;
        for (index, call) in array(&sorted)?.iter() {
            let target = read(group, key_value(index)?, false)?;
            put(&mut calls, &target, call)?;
        }
    }
    for (_, call) in array(&calls)?.iter() {
        at(call, 0)?.call_method("addMethodCall", vec![&"addListener", &at(call, 2)?])?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_check_listener_targets(
    constraints: &Zval,
    aliases: &Zval,
    event: &Zval,
    invalid: &Zval,
) -> PhpResult {
    for (key, constraint) in array(constraints)?.iter() {
        let key = key_value(key)?;
        for (direction, targets) in array(constraint)?.iter() {
            let direction = key_value(direction)?;
            for (_, target) in array(targets)?.iter() {
                if !read(aliases, copy(target), true)?.is_null() {
                    continue;
                }
                let (service, position) = target_parts(target)?;
                if let Some(position) = position
                    && !read(aliases, copy(&service), true)?.is_null()
                {
                    let method = builtin("substr", vec![target, &(position + 2)])?;
                    invalid.try_call(vec![&direction, &key, &service, event, &method])?;
                }
            }
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_order_listener_calls(
    container: &Zval,
    calls: &Zval,
    group: &Zval,
    callbacks: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut constrained = false;
    for (_, index) in array(group)?.iter() {
        if at(&read(calls, copy(index), false)?, 3)?.coerce_to_bool() {
            constrained = true;
            break;
        }
    }
    if !constrained {
        return Ok(Zval::new_array());
    }
    let event = at(&at(&read(calls, at(group, 0)?, false)?, 2)?, 0)?;
    let mut seed_owner = list(vec![copy(group)])?;
    let seed = entry_reference(&mut seed_owner, &number(0)?)?;
    let compare = callbacks
        .get("compare")
        .ok_or_else(|| PhpException::from("Missing compiler comparator."))?;
    builtin("usort", vec![&seed, compare])?;
    let mut keys = Zval::new_array();
    let mut indexes = Zval::new_array();
    let mut priorities = Zval::new_array();
    let mut aliases = Zval::new_array();
    let mut keys_by_id = Zval::new_array();
    let mut constraints = Zval::new_array();
    for (_, index) in array(&seed)?.iter() {
        let call = read(calls, copy(index), false)?;
        let id = at(&call, 1)?;
        let method = at(&at(&at(&call, 2)?, 1)?, 1)?;
        let call_constraints = at(&call, 3)?;
        let declared = at(&call, 4)?;
        let mut key = copy(&id);
        let mut repeat = 0;
        while contains(&indexes, &array_key(&key)?)? {
            key = concatenate(&id, "::", &method)?;
            if repeat != 0 {
                key = concatenate(&key, "#", &number(repeat)?)?;
            }
            repeat += 1;
        }
        push_key(&mut keys_by_id, &id, copy(&key))?;
        push_key(
            &mut keys_by_id,
            &concatenate(&id, "::", &method)?,
            copy(&key),
        )?;
        put(&mut indexes, &key, index)?;
        append(&mut keys, copy(&key))?;
        put(&mut priorities, &key, &declared)?;
        if call_constraints.coerce_to_bool() {
            put(&mut constraints, &key, &call_constraints)?;
        }
        let bag = container.call_method("getParameterBag", vec![])?;
        let class = container
            .call_method("getDefinition", vec![&id])?
            .call_method("getClass", vec![])?;
        let class = bag.call_method("resolveValue", vec![&class])?;
        if class.coerce_to_bool() {
            push_key(&mut aliases, &class, copy(&key))?;
            push_key(&mut aliases, &concatenate(&class, "::", &method)?, key)?;
        }
    }
    aliases = union(&keys_by_id, &aliases)?;
    for (key, constraint) in array(&constraints)?.iter() {
        let key = key_value(key)?;
        for (direction, targets) in array(constraint)?.iter() {
            let direction = key_value(direction)?;
            for (_, target) in array(targets)?.iter() {
                let (service, position) = target_parts(target)?;
                if !container
                    .call_method("hasAlias", vec![&service])?
                    .coerce_to_bool()
                {
                    continue;
                }
                let alias = container.call_method("getAlias", vec![&service])?;
                if alias.call_method("isDeprecated", vec![])?.coerce_to_bool() {
                    let index = read(&indexes, copy(&key), false)?;
                    let listener_id = at(&read(calls, index, false)?, 1)?;
                    if !container
                        .call_method("getDefinition", vec![&listener_id])?
                        .call_method("isDeprecated", vec![])?
                        .coerce_to_bool()
                    {
                        let deprecation = alias.call_method("getDeprecation", vec![&service])?;
                        callback(
                            callbacks,
                            "deprecation",
                            vec![&deprecation, &direction, &listener_id],
                        )?;
                    }
                }
                let mut id = copy(&service);
                let mut seen = Zval::new_array();
                while container
                    .call_method("hasAlias", vec![&id])?
                    .coerce_to_bool()
                    && !contains(&seen, &array_key(&id)?)?
                {
                    put(&mut seen, &id, &true.into_zval(false)?)?;
                    id = string(&container.call_method("getAlias", vec![&id])?)?;
                }
                if id.is_identical(&service) || !contains(&keys_by_id, &array_key(&id)?)? {
                    continue;
                }
                put(
                    &mut aliases,
                    &service,
                    &read(&keys_by_id, copy(&id), false)?,
                )?;
                if let Some(position) = position {
                    let suffix = builtin("substr", vec![target, &position])?;
                    let method_id = concatenate(&id, "", &suffix)?;
                    if contains(&keys_by_id, &array_key(&method_id)?)? {
                        put(&mut aliases, target, &read(&keys_by_id, method_id, false)?)?;
                    }
                }
            }
        }
    }
    callback(callbacks, "check", vec![&constraints, &aliases, &event])?;
    let resolved = callback(
        callbacks,
        "resolve",
        vec![&priorities, &constraints, &aliases, &event],
    )?;
    let mut sorted = Zval::new_array();
    let mut untouched = true;
    for (n, (key, priority)) in array(&resolved)?.iter().enumerate() {
        let key = key_value(key)?;
        let index = read(&indexes, copy(&key), false)?;
        let call = read(calls, index, false)?;
        let args = at(&call, 2)?;
        untouched = untouched
            && key.is_identical(&at(&keys, n as i64)?)
            && priority.dereference().is_identical(&at(&args, 2)?);
        append(
            &mut sorted,
            list(vec![
                at(&call, 0)?,
                at(&call, 1)?,
                list(vec![at(&args, 0)?, at(&args, 1)?, copy(priority)])?,
                at(&call, 3)?,
                at(&call, 4)?,
            ])?,
        )?;
    }
    Ok(if untouched { Zval::new_array() } else { sorted })
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_emit_listener_calls))
        .function(wrap_function!(symfony_rust_check_listener_targets))
        .function(wrap_function!(symfony_rust_order_listener_calls))
}
