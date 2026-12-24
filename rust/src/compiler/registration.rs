use super::*;

fn tag(container: &Zval, id: &Zval, name: &str) -> PhpResult {
    container
        .call_method("getDefinition", vec![id])?
        .call_method("addTag", vec![&name])?;
    Ok(())
}

fn mark_event(
    container: &Zval,
    id: &Zval,
    event: &Zval,
    hot: &Zval,
    cold: &Zval,
    no_preload: &mut usize,
) -> PhpResult {
    if !read(hot, copy(event), true)?.is_null() {
        tag(container, id, "container.hot_path")?;
    } else if !read(cold, copy(event), true)?.is_null() {
        *no_preload += 1;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_register_listeners(
    container: &Zval,
    properties: &ZendHashTable,
    callbacks: &ZendHashTable,
) -> PhpResult {
    if !container
        .call_method("hasDefinition", vec![&"event_dispatcher"])?
        .coerce_to_bool()
        && !container
            .call_method("hasAlias", vec![&"event_dispatcher"])?
            .coerce_to_bool()
    {
        return Ok(());
    }
    let aliases = parameter(container, "event_dispatcher.event_aliases")?;
    let mut hot = copy(Property::at(properties, 0)?.value());
    let mut cold = copy(Property::at(properties, 1)?.value());
    for (name, target) in [
        ("event_dispatcher.hot_path_events", &mut hot),
        ("event_dispatcher.no_preload_events", &mut cold),
    ] {
        if container
            .call_method("hasParameter", vec![&name])?
            .coerce_to_bool()
        {
            let values = container.call_method("getParameter", vec![&name])?;
            *target = union(target, &builtin("array_flip", vec![&values])?)?;
        }
    }
    let global = container.call_method("findDefinition", vec![&"event_dispatcher"])?;
    let mut calls = Zval::new_array();
    let listeners = container.call_method(
        "findTaggedServiceIds",
        vec![&"kernel.event_listener", &true],
    )?;
    for (id, events) in array(&listeners)?.iter() {
        let id = key_value(id)?;
        let mut no_preload = 0;
        let mut resolved = Zval::new_array();
        for (_, event) in array(events)?.iter() {
            let mut event = copy(event);
            let name = named(&event, "event")?;
            let names = if name.is_null() {
                if container
                    .call_method("getDefinition", vec![&id])?
                    .call_method("hasTag", vec![&"kernel.event_subscriber"])?
                    .coerce_to_bool()
                {
                    continue;
                }
                if named(&event, "method")?.is_null() {
                    put(&mut event, &text("method")?, &text("__invoke")?)?;
                }
                callback(callbacks, "infer", vec![&id, &named(&event, "method")?])?
            } else {
                list(vec![name])?
            };
            for (_, name) in array(&names)?.iter() {
                let name = or(read(&aliases, copy(name), true)?, || Ok(copy(name)))?;
                put(&mut event, &text("event")?, &name)?;
                append(&mut resolved, copy(&event))?;
            }
        }
        for (_, event) in array(&resolved)?.iter() {
            let priority = or(named(event, "priority")?, || number(0))?;
            let name = named(event, "event")?;
            let mut method = named(event, "method")?;
            if method.is_null() {
                method = callback(callbacks, "method_name", vec![&name])?;
                let class = container
                    .call_method("getDefinition", vec![&id])?
                    .call_method("getClass", vec![])?;
                if !class.is_null() {
                    let reflection =
                        container.call_method("getReflectionClass", vec![&class, &false])?;
                    if reflection.coerce_to_bool()
                        && !reflection
                            .call_method("hasMethod", vec![&method])?
                            .coerce_to_bool()
                    {
                        if !reflection
                            .call_method("hasMethod", vec![&"__invoke"])?
                            .coerce_to_bool()
                        {
                            callback(callbacks, "missing_method", vec![&method, &id])?;
                        }
                        method = text("__invoke")?;
                    }
                }
            }
            let dispatcher = named(event, "dispatcher")?;
            let dispatcher = if dispatcher.is_null() {
                copy(&global)
            } else {
                container.call_method("findDefinition", vec![&dispatcher])?
            };
            let constraints = constraints(event)?;
            let lazy = callback(callbacks, "lazy", vec![&id])?;
            let args = list(vec![copy(&name), list(vec![lazy, method])?, priority])?;
            append(
                &mut calls,
                list(vec![
                    dispatcher,
                    copy(&id),
                    args,
                    constraints,
                    named(event, "priority")?,
                ])?,
            )?;
            mark_event(container, &id, &name, &hot, &cold, &mut no_preload)?;
        }
        if no_preload != 0 && array(events)?.len() == no_preload {
            tag(container, &id, "container.no_preload")?;
        }
    }
    let extractor = callback(callbacks, "extractor", vec![])?;
    let subscribers = container.call_method(
        "findTaggedServiceIds",
        vec![&"kernel.event_subscriber", &true],
    )?;
    for (id, tags) in array(&subscribers)?.iter() {
        let id = key_value(id)?;
        let definition = container.call_method("getDefinition", vec![&id])?;
        let class = definition.call_method("getClass", vec![])?;
        let reflection = container.call_method("getReflectionClass", vec![&class])?;
        if !reflection.coerce_to_bool() {
            callback(callbacks, "missing_class", vec![&class, &id])?;
        }
        if !reflection
            .call_method(
                "isSubclassOf",
                vec![&"Symfony\\Component\\EventDispatcher\\EventSubscriberInterface"],
            )?
            .coerce_to_bool()
        {
            callback(callbacks, "missing_interface", vec![&id])?;
        }
        let class = callback(callbacks, "class_name", vec![&reflection])?;
        let mut dispatchers = Zval::new_array();
        for (_, attributes) in array(tags)?.iter() {
            let dispatcher = named(attributes, "dispatcher")?;
            if dispatcher.is_null() || contains(&dispatchers, &array_key(&dispatcher)?)? {
                continue;
            }
            let definition = container.call_method("findDefinition", vec![&dispatcher])?;
            put(&mut dispatchers, &dispatcher, &definition)?;
        }
        if !dispatchers.coerce_to_bool() {
            dispatchers = list(vec![copy(&global)])?;
        }
        let mut no_preload = 0;
        callback(callbacks, "configure", vec![&aliases, &class])?;
        extractor.call_method("addSubscriber", vec![&extractor])?;
        let extracted = callback(callbacks, "listeners", vec![&extractor])?;
        for (_, listener) in array(&extracted)?.iter() {
            let name = at(listener, 0)?;
            let method = at(listener, 1)?;
            let priority = at(listener, 2)?;
            let constraints = at(listener, 3)?;
            let lazy = callback(callbacks, "lazy", vec![&id])?;
            let args = list(vec![
                copy(&name),
                list(vec![lazy, method])?,
                or(copy(&priority), || number(0))?,
            ])?;
            for (_, dispatcher) in array(&dispatchers)?.iter() {
                append(
                    &mut calls,
                    list(vec![
                        copy(dispatcher),
                        copy(&id),
                        copy(&args),
                        copy(&constraints),
                        copy(&priority),
                    ])?,
                )?;
            }
            mark_event(container, &id, &name, &hot, &cold, &mut no_preload)?;
        }
        // Re-read the public property after callbacks, as count() in the PHP pass does.
        let count = callback(callbacks, "listeners", vec![&extractor])?;
        if no_preload != 0 && array(&count)?.len() == no_preload {
            tag(container, &id, "container.no_preload")?;
        }
        callback(callbacks, "clear", vec![&extractor])?;
    }
    callback(callbacks, "emit", vec![&calls])?;
    Ok(())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_register_listeners))
}
