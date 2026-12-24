//! Decisions made before validating environment placeholders in service IDs.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Validation {
    Finished,
    PublicName,
    Php,
}

#[derive(Default)]
pub(super) struct Definition<'a> {
    pub(super) has_errors: bool,
    pub(super) synthetic: bool,
    pub(super) public: bool,
    pub(super) abstract_service: bool,
    pub(super) class: Option<&'a [u8]>,
}

impl Definition<'_> {
    /// Leave exceptions, anonymous factory IDs and autoloading to the PHP pass.
    pub(super) fn validate(
        &self,
        locator: impl FnOnce() -> bool,
        tags: impl FnOnce() -> bool,
    ) -> Validation {
        if self.has_errors {
            return Validation::Finished;
        }
        if self.synthetic && !self.public {
            return Validation::Php;
        }
        if !self.abstract_service
            && !self.synthetic
            && matches!(self.class, None | Some(b"" | b"0"))
            && !locator()
        {
            return Validation::Php;
        }
        if !tags() {
            return Validation::Php;
        }
        if self.public {
            Validation::PublicName
        } else {
            Validation::Finished
        }
    }
}

/// An array exposes its children in order. Any other value rejects traversal.
pub(super) trait TagValue {
    fn scalar_or_null(&self) -> bool;
    fn all_children(&self, visit: impl FnMut(&Self) -> bool) -> bool;
}

/// Tags contain lists of attribute maps. Every leaf in those maps must
/// be scalar or null. PHP reports invalid values with their complete paths.
pub(super) fn check_tags(value: &impl TagValue) -> bool {
    value.all_children(|list| {
        list.all_children(|attributes| attributes.all_children(|item| valid_attribute(item, 0)))
    })
}

fn valid_attribute(value: &impl TagValue, depth: u8) -> bool {
    value.scalar_or_null()
        || depth < 32 && value.all_children(|item| valid_attribute(item, depth + 1))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn error_definitions_skip_the_remaining_checks() {
        let service = Definition {
            has_errors: true,
            synthetic: true,
            ..Definition::default()
        };
        assert_eq!(
            service.validate(|| panic!(), || panic!()),
            Validation::Finished
        );
    }

    #[test]
    fn synthetic_services_must_be_public() {
        let mut service = Definition {
            synthetic: true,
            ..Definition::default()
        };
        assert_eq!(service.validate(|| panic!(), || panic!()), Validation::Php);
        service.public = true;
        assert_eq!(
            service.validate(|| panic!(), || true),
            Validation::PublicName
        );
    }

    #[test]
    fn class_truthiness_and_locator_exceptions() {
        for class in [None, Some(&b""[..]), Some(b"0")] {
            let service = Definition {
                class,
                ..Definition::default()
            };
            assert_eq!(service.validate(|| false, || panic!()), Validation::Php);
            assert_eq!(service.validate(|| true, || true), Validation::Finished);
        }
        let service = Definition {
            class: Some(b"00"),
            ..Definition::default()
        };
        assert_eq!(service.validate(|| panic!(), || true), Validation::Finished);
    }

    #[test]
    fn abstract_services_still_validate_tags() {
        let service = Definition {
            abstract_service: true,
            public: true,
            ..Definition::default()
        };
        assert_eq!(service.validate(|| panic!(), || false), Validation::Php);
        assert_eq!(
            service.validate(|| panic!(), || true),
            Validation::PublicName
        );
    }

    enum Node {
        Leaf,
        Invalid,
        List(Vec<Node>),
    }

    impl TagValue for Node {
        fn scalar_or_null(&self) -> bool {
            matches!(self, Self::Leaf)
        }
        fn all_children(&self, visit: impl FnMut(&Self) -> bool) -> bool {
            matches!(self,Self::List(items) if items.iter().all(visit))
        }
    }

    fn list(value: Node) -> Node {
        Node::List(vec![value])
    }

    #[test]
    fn tags_need_lists_of_attribute_maps() {
        assert!(check_tags(&Node::List(vec![])));
        assert!(!check_tags(&list(Node::Leaf)));
        assert!(!check_tags(&list(list(Node::Leaf))));
        assert!(check_tags(&list(list(list(Node::Leaf)))));
        assert!(!check_tags(&list(list(list(list(Node::Invalid))))));
    }

    #[test]
    fn long_paths_return_to_php() {
        let mut item = Node::Leaf;
        for _ in 0..35 {
            item = list(item);
        }
        assert!(check_tags(&item));
        assert!(!check_tags(&list(item)));
    }
}
