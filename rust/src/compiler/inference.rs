use super::*;

fn is_type(value: &Zval, class: &str) -> PhpResult<bool> {
    Ok(builtin("is_a", vec![value, &class])?.coerce_to_bool())
}

fn infer(container: &Zval, id: &Zval, method: &Zval) -> PhpResult<Option<Zval>> {
    let class = container
        .call_method("getDefinition", vec![id])?
        .call_method("getClass", vec![])?;
    if class.is_null() {
        return Ok(None);
    }
    let reflection = container.call_method("getReflectionClass", vec![&class, &false])?;
    if !reflection.coerce_to_bool()
        || !reflection
            .call_method("hasMethod", vec![method])?
            .coerce_to_bool()
    {
        return Ok(None);
    }
    let method = reflection.call_method("getMethod", vec![method])?;
    if method
        .call_method("getNumberOfParameters", vec![])?
        .long()
        .unwrap_or(0)
        < 1
    {
        return Ok(None);
    }
    let parameters = method.call_method("getParameters", vec![])?;
    let declaration = at(&parameters, 0)?.call_method("getType", vec![])?;
    let named = is_type(&declaration, "ReflectionNamedType")?;
    let union = is_type(&declaration, "ReflectionUnionType")?;
    if !named && !union {
        return Ok(None);
    }
    let types = if union {
        declaration.call_method("getTypes", vec![])?
    } else {
        list(vec![declaration])?
    };
    let mut names = Zval::new_array();
    for (_, declaration) in array(&types)?.iter() {
        if !is_type(declaration, "ReflectionNamedType")?
            || declaration
                .call_method("isBuiltin", vec![])?
                .coerce_to_bool()
        {
            continue;
        }
        let name = declaration.call_method("getName", vec![])?;
        if name.str() != Some("Symfony\\Contracts\\EventDispatcher\\Event") {
            append(&mut names, name)?;
        }
    }
    Ok((!array(&names)?.is_empty()).then_some(names))
}

#[php_function]
pub fn symfony_rust_infer_events(
    container: &Zval,
    id: &Zval,
    method: &Zval,
    invalid: &Zval,
) -> PhpResult<Zval> {
    match infer(container, id, method)? {
        Some(names) => Ok(names),
        None => Ok(invalid.try_call(vec![])?),
    }
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_infer_events))
}
