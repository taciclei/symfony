//! Factory class resolution for definitions that can finish without PHP callbacks.

#[derive(Debug, PartialEq, Eq)]
pub(super) enum Resolution<'a, T> {
    Keep,
    Bind { class: &'a T, method: &'a T },
    Visit,
}

/// A missing factory and an array with a null receiver are different cases.
/// A nested definition must see the updated receiver before it runs, so the
/// caller falls back to the original write-then-visit sequence for that tree.
pub(super) fn resolve<'a, T>(
    factory: Option<(Option<&'a T>, &'a T)>,
    class: Option<&'a T>,
    unchanged_children: impl FnOnce() -> bool,
) -> Resolution<'a, T> {
    let action = match factory {
        Some((None, method)) => match class {
            Some(class) => Resolution::Bind { class, method },
            None => return Resolution::Visit,
        },
        _ => Resolution::Keep,
    };
    if unchanged_children() {
        action
    } else {
        Resolution::Visit
    }
}

pub(super) trait Value: Sized {
    fn leaf(&self) -> bool;
    fn every_child(&self, visit: impl FnMut(&Self) -> bool) -> bool;
}

/// Unsupported values include callbacks and aliases into the live PHP graph.
/// Limit native stack use and leave deeper traversal to the original pass.
pub(super) fn unchanged<T: Value>(value: &T) -> bool {
    unchanged_if(value, Value::leaf)
}

pub(super) fn unchanged_if<T: Value>(value: &T, leaf: impl Fn(&T) -> bool + Copy) -> bool {
    fn visit<T: Value>(value: &T, depth: u8, leaf: impl Fn(&T) -> bool + Copy) -> bool {
        leaf(value) || depth < 32 && value.every_child(|child| visit(child, depth + 1, leaf))
    }
    visit(value, 0, leaf)
}

#[cfg(test)]
mod tests {
    use super::{Resolution::*, *};

    #[test]
    fn explicit_receiver_and_absent_factory_are_unchanged() {
        assert_eq!(resolve::<u8>(None, None, || true), Keep);
        assert_eq!(resolve(Some((Some(&0), &1)), None, || true), Keep);
    }

    #[test]
    fn implicit_receiver_borrows_the_declared_class_and_method() {
        let method = String::from("create");
        for class in [String::new(), "0".into(), "Widget".into()] {
            let Bind {
                class: target,
                method: name,
            } = resolve(Some((None, &method)), Some(&class), || true)
            else {
                panic!("expected a binding");
            };
            assert!(std::ptr::eq(target, &class));
            assert!(std::ptr::eq(name, &method));
        }
    }

    #[test]
    fn missing_class_precedes_argument_traversal() {
        assert_eq!(resolve(Some((None, &1)), None, || panic!()), Visit);
    }

    #[test]
    fn leave_the_whole_operation_to_php_for_callbacks() {
        assert_eq!(resolve(Some((None, &1)), Some(&2), || false), Visit);
        assert_eq!(resolve::<u8>(None, None, || false), Visit);
    }

    enum Node {
        Scalar,
        Group(Vec<Self>),
        Callback,
        Never,
    }

    impl Value for Node {
        fn leaf(&self) -> bool {
            match self {
                Self::Never => panic!("visited after a callback"),
                Self::Scalar => true,
                _ => false,
            }
        }
        fn every_child(&self, visit: impl FnMut(&Self) -> bool) -> bool {
            matches!(self, Self::Group(group) if group.iter().all(visit))
        }
    }

    #[test]
    fn nested_callbacks_stop_the_scan() {
        use Node::*;
        assert!(unchanged(&Group(vec![Group(vec![]), Scalar])));
        assert!(!unchanged(&Group(vec![
            Group(vec![Scalar, Callback]),
            Never
        ])));
    }

    #[test]
    fn bound_native_recursion() {
        let mut value = Node::Scalar;
        for _ in 0..32 {
            value = Node::Group(vec![value]);
        }
        assert!(unchanged(&value));
        assert!(!unchanged(&Node::Group(vec![value])));
    }
}
