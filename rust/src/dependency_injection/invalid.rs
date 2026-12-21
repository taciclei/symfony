//! Decisions made by ResolveInvalidReferencesPass while visiting an array.
//! The root is 0 for constructor arguments, 1 for properties and 2 for calls.

pub(super) fn skip(
    synthetic: bool,
    abstract_service: bool,
    excluded: bool,
    pristine: bool,
) -> bool {
    synthetic || abstract_service || excluded || pristine
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Action {
    Keep,
    Null,
    Ignore,
    RuntimeError,
}

pub(super) fn reference(
    available: bool,
    nullable_inner: bool,
    behavior: i64,
    typed: bool,
) -> Action {
    if available {
        return Action::Keep;
    }
    if nullable_inner {
        return Action::Null;
    }
    match behavior {
        0 if typed => Action::RuntimeError,
        2 => Action::Null,
        3 => Action::Ignore,
        _ => Action::Keep,
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Ignore {
    Remove,
    Propagate,
    Null,
}

pub(super) fn ignored(root: u8, depth: u8) -> Ignore {
    if depth > root || (root != 0 && depth == 0) {
        Ignore::Remove
    } else if root != 0 {
        Ignore::Propagate
    } else {
        Ignore::Null
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_active_nonempty_definitions_require_processing() {
        assert!(!skip(false, false, false, false));
        assert!(skip(true, false, false, false));
        assert!(skip(false, true, false, false));
        assert!(skip(false, false, true, false));
        assert!(skip(false, false, false, true));
    }

    #[test]
    fn availability_takes_precedence_over_decoration() {
        for behavior in [0, 1, 2, 3, 4, -1] {
            assert_eq!(reference(true, true, behavior, true), Action::Keep);
            assert_eq!(reference(false, true, behavior, true), Action::Null);
        }
    }

    #[test]
    fn only_typed_runtime_errors_need_an_error_definition_check() {
        assert_eq!(reference(false, false, 0, true), Action::RuntimeError);
        assert_eq!(reference(false, false, 0, false), Action::Keep);
        assert_eq!(reference(false, false, 1, true), Action::Keep);
        assert_eq!(reference(false, false, 2, false), Action::Null);
        assert_eq!(reference(false, false, 3, false), Action::Ignore);
        assert_eq!(reference(false, false, 4, false), Action::Keep);
    }

    #[test]
    fn constructor_keeps_its_position_but_a_collection_removes_the_entry() {
        assert_eq!(ignored(0, 0), Ignore::Null);
        assert_eq!(ignored(0, 1), Ignore::Remove);
    }

    #[test]
    fn property_and_call_ignore_the_whole_assignment() {
        for root in [1, 2] {
            assert_eq!(ignored(root, 0), Ignore::Remove);
            for depth in 1..=root {
                assert_eq!(ignored(root, depth), Ignore::Propagate);
            }
            assert_eq!(ignored(root, root + 1), Ignore::Remove);
        }
    }
}
