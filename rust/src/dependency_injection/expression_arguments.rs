//! Expression factories receive one locator, even with no arguments.
//! A normal parameter bag only visits the integer key and the wrapper.
//! Placeholders inside it are data for the later expression evaluation.
use super::symfony_zend_analysis_argument;
use crate::values::packed;
use ext_php_rs::types::{ZendHashTable, ZendObject};
use std::ptr;

const BAG: &str = r"Symfony\Component\DependencyInjection\ParameterBag\ParameterBag";
const ENV: &str = r"Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag";
const FROZEN: &str = r"Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag";
const LOCATOR: &str = r"Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument";

fn ordinary_bag(class: &str, parent: Option<&str>) -> bool {
    matches!((class, parent), (BAG, None) | (ENV | FROZEN, Some(BAG)))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_argument_bag(bag: &ZendObject) -> bool {
    let class = bag.get_class_entry();
    class
        .name()
        .is_some_and(|name| ordinary_bag(name, class.parent().and_then(|ce| ce.name())))
}

fn values(arguments: &ZendHashTable) -> Option<&ZendHashTable> {
    let [locator] = packed(arguments)? else {
        return None;
    };
    if locator.is_reference() || locator.object()?.get_class_entry().name()? != LOCATOR {
        return None;
    }

    let mut iterator = false;
    // SAFETY: The single argument roots the wrapper. The adapter rejects
    // lazy objects, hooks and uninitialized or aliased value arrays.
    unsafe { symfony_zend_analysis_argument(locator, &mut iterator).as_ref()? }.array()
}

#[unsafe(no_mangle)]
extern "C" fn symfony_expression_arguments(arguments: &ZendHashTable) -> *const ZendHashTable {
    values(arguments).map_or(ptr::null(), ptr::from_ref)
}

// Unlike a typed reference these objects do not supply a type. Keep them
// opaque until the expression asks the builder to resolve a particular key.
pub(super) fn deferred(name: &str) -> bool {
    matches!(
        name,
        r"Symfony\Component\DependencyInjection\Definition"
            | r"Symfony\Component\DependencyInjection\Parameter"
            | r"Symfony\Component\ExpressionLanguage\Expression"
            | r"Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument"
            | LOCATOR
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_standard_bags_leave_the_wrapper_alone() {
        assert!(ordinary_bag(BAG, None));
        assert!(ordinary_bag(ENV, Some(BAG)));
        assert!(ordinary_bag(FROZEN, Some(BAG)));
        assert!(!ordinary_bag("App\\Bag", Some(BAG)));
        assert!(!ordinary_bag(ENV, Some("App\\Bag")));
        assert!(!ordinary_bag(FROZEN, None));
    }

    #[test]
    fn deferred_objects_do_not_include_typed_references() {
        assert!(deferred(LOCATOR));
        assert!(deferred(r"Symfony\Component\DependencyInjection\Parameter"));
        assert!(!deferred(
            r"Symfony\Component\DependencyInjection\TypedReference"
        ));
        assert!(!deferred("App\\CustomReference"));
    }
}
