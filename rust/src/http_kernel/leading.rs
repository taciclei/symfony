//! FrameworkBundle runs several resolvers before the request attributes.
//! Recognize the ones that decline scalar and untyped parameters, so that
//! ordinary route parameters do not need to visit them on each request.

use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::ExecutorGlobals;

use crate::OwnedIterator;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Resolver {
    Attribute,
    Request,
    /// Declines every parameter accepted by declined().
    Bystander,
}

fn standard(class: &str) -> Option<Resolver> {
    let class = class.strip_prefix(r"Symfony\")?;
    if class == r"Bridge\Doctrine\ArgumentResolver\EntityValueResolver" {
        // It looks for an entity class in the type, or in an attribute.
        return Some(Resolver::Bystander);
    }
    if let Some(name) = class.strip_prefix(r"Component\Security\Http\Controller\") {
        return matches!(name, "UserValueResolver" | "SecurityTokenValueResolver")
            .then_some(Resolver::Bystander);
    }
    match class.strip_prefix(r"Component\HttpKernel\Controller\ArgumentResolver\")? {
        "RequestAttributeValueResolver" => Some(Resolver::Attribute),
        "RequestValueResolver" => Some(Resolver::Request),
        "SessionValueResolver"
        | "UidValueResolver"
        | "BackedEnumValueResolver"
        | "DateTimeValueResolver" => Some(Resolver::Bystander),
        _ => None,
    }
}

/// Class names, unions and arrays can interest another resolver. The exact
/// request class is safe: an attribute shadows it everywhere, and only
/// RequestValueResolver supplies a missing one.
pub(super) fn declined(kind: Option<&[u8]>) -> bool {
    matches!(kind, None | Some(b"int" | b"string" | b"bool" | b"float"))
        || super::chain::request_type(kind)
}

fn leading(resolvers: &Zval) -> PhpResult<Option<ZendHashTableBox>> {
    let mut resolvers = resolvers.dereference().shallow_clone();
    // Other iterables can change between two passes. This class rereads the
    // same container services each time.
    if resolvers
        .object()
        .and_then(|o| o.get_class_name().ok())
        .as_deref()
        != Some(r"Symfony\Component\DependencyInjection\Argument\RewindableGenerator")
    {
        return Ok(None);
    }
    let Some(iterator) = resolvers.traversable() else {
        return fail_or(None);
    };
    let iterator = OwnedIterator(iterator);
    let mut request = None;
    if !iterator.0.rewind() {
        return fail_or(None);
    }
    while iterator.0.valid() {
        let Some(resolver) = iterator.0.get_current_data().map(Zval::shallow_clone) else {
            return fail_or(None);
        };
        let kind = resolver
            .object()
            .and_then(|o| o.get_class_name().ok())
            .and_then(|class| standard(&class));
        match kind {
            Some(Resolver::Attribute) => {
                let mut list = ZendHashTable::with_capacity(2);
                list.push(resolver)?;
                if let Some(request) = request {
                    list.push::<Zval>(request)?;
                }
                return Ok(Some(list));
            }
            Some(Resolver::Request) => request = Some(resolver),
            Some(Resolver::Bystander) => {}
            None => return Ok(None),
        }
        if !iterator.0.move_forward() {
            return fail_or(None);
        }
    }
    fail_or(None)
}

type ZendHashTableBox = ext_php_rs::boxed::ZBox<ZendHashTable>;

fn fail_or<T>(value: T) -> PhpResult<T> {
    if ExecutorGlobals::has_exception() {
        return Err("The argument resolver iterator threw an exception.".into());
    }
    Ok(value)
}

/// Return the request attribute resolver, then the request resolver if any.
/// An empty list keeps the whole chain in PHP. Null postpones the decision
/// until a request needs these resolvers.
#[php_function]
pub fn symfony_rust_leading_resolvers(resolvers: &Zval, parameters: &Zval) -> PhpResult<Zval> {
    if !parameters
        .array()
        .is_some_and(super::attributes::reaches_attributes)
    {
        return Ok(Zval::null());
    }
    let mut result = Zval::new_array();
    if let Some(list) = leading(resolvers)? {
        result.set_hashtable(list);
    }
    Ok(result)
}

pub(crate) fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = super::surrogate::register(module);
    module.function(wrap_function!(symfony_rust_leading_resolvers))
}

#[cfg(test)]
mod tests {
    use super::{Resolver, declined, standard};

    #[test]
    fn only_exact_symfony_classes_are_known() {
        let kernel = |name: &str| {
            standard(&format!(
                r"Symfony\Component\HttpKernel\Controller\ArgumentResolver\{name}"
            ))
        };
        assert_eq!(
            kernel("RequestAttributeValueResolver"),
            Some(Resolver::Attribute)
        );
        assert_eq!(kernel("RequestValueResolver"), Some(Resolver::Request));
        assert_eq!(kernel("UidValueResolver"), Some(Resolver::Bystander));
        for name in ["TraceableValueResolver", "ServiceValueResolver", ""] {
            assert_eq!(kernel(name), None);
        }
        assert_eq!(standard(r"App\UidValueResolver"), None);
        assert_eq!(
            standard(r"Symfony\Component\Security\Http\Controller\X"),
            None
        );
    }

    #[test]
    fn class_types_visit_every_resolver() {
        for kind in [
            &b"int"[..],
            b"string",
            b"bool",
            b"float",
            br"Symfony\Component\HttpFoundation\Request",
        ] {
            assert!(declined(Some(kind)));
        }
        assert!(declined(None));
        for kind in [&b"array"[..], b"mixed", b"int|string", b"App\\Entity", b""] {
            assert!(!declined(Some(kind)));
        }
    }
}
