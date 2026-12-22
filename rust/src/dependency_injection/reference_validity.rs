//! Read-only selection for CheckReferenceValidityPass. Any branch needing PHP
//! callbacks or diagnostics must leave the original tree intact.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Kind {
    Scalar,
    Array,
    Missing,
    Concrete,
    Abstract,
    Unsupported,
}

pub(super) trait Value: Sized {
    type Definitions: ?Sized;
    fn kind(&self, definitions: &Self::Definitions) -> Kind;
    fn every_child(&self, visit: impl FnMut(&Self) -> bool) -> bool;
}

/// Only root definitions skip validation based on these flags. A nested
/// definition can still contain a reference to an abstract service.
pub(super) fn skip(root: bool, synthetic: bool, abstract_service: bool) -> bool {
    root && (synthetic || abstract_service)
}

/// A missing definition is handled by a different pass. Aliases are not
/// followed here. The original PHP pass reports the first abstract target.
pub(super) fn checked<T: Value>(value: &T, definitions: &T::Definitions) -> bool {
    fn walk<T: Value>(value: &T, definitions: &T::Definitions, depth: u8) -> bool {
        match value.kind(definitions) {
            Kind::Scalar | Kind::Missing | Kind::Concrete => true,
            Kind::Abstract | Kind::Unsupported => false,
            Kind::Array => {
                depth < 32 && value.every_child(|child| walk(child, definitions, depth + 1))
            }
        }
    }
    walk(value, definitions, 0)
}

#[cfg(test)]
mod tests {
    use super::*;

    enum Node {
        Leaf(Kind),
        List(Vec<Self>),
        Ref(usize),
        Never,
    }
    impl Value for Node {
        type Definitions = [Kind];
        fn kind(&self, definitions: &[Kind]) -> Kind {
            match self {
                Self::Leaf(kind) => *kind,
                Self::List(_) => Kind::Array,
                Self::Ref(index) => definitions.get(*index).copied().unwrap_or(Kind::Missing),
                Self::Never => panic!("continued after an unresolved branch"),
            }
        }
        fn every_child(&self, visit: impl FnMut(&Self) -> bool) -> bool {
            matches!(self, Self::List(children) if children.iter().all(visit))
        }
    }

    #[test]
    fn only_root_flags_stop_the_walk() {
        for (synthetic, abstract_service) in [(true, false), (true, true), (false, true)] {
            assert!(skip(true, synthetic, abstract_service));
            assert!(!skip(false, synthetic, abstract_service));
        }
        assert!(!skip(true, false, false));
    }

    #[test]
    fn missing_definitions_are_allowed() {
        let tree = Node::List(vec![Node::Leaf(Kind::Scalar), Node::Ref(1), Node::Ref(0)]);
        assert!(checked(&tree, &[Kind::Concrete]));
    }

    #[test]
    fn lookup_uses_live_targets() {
        let tree = Node::List(vec![Node::List(vec![Node::Ref(0)])]);
        assert!(checked(&tree, &[Kind::Concrete]));
        assert!(!checked(&tree, &[Kind::Abstract]));
        assert!(checked(&tree, &[]));
    }

    #[test]
    fn stops_on_the_first_php_branch() {
        for kind in [Kind::Abstract, Kind::Unsupported] {
            let tree = Node::List(vec![Node::Leaf(kind), Node::Never]);
            assert!(!checked(&tree, &[]));
        }
    }

    #[test]
    fn deep_paths_are_not_accepted_without_review() {
        let mut tree = Node::Leaf(Kind::Scalar);
        for _ in 0..32 {
            tree = Node::List(vec![tree]);
        }
        assert!(checked(&tree, &[]));
        assert!(!checked(&Node::List(vec![tree]), &[]));
    }
}
