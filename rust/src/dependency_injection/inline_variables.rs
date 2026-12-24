//! Decide which references need a temporary variable while the dumper
//! visits constructor and setup arguments. PHP owns all generated variables.

#[derive(Debug, PartialEq)]
pub(super) enum Action {
    Skip,
    Generate,
    Php,
}

pub(super) fn action(
    owner: &[u8],
    target: &[u8],
    uses: i64,
    reserved: bool,
    shared: impl FnOnce() -> Option<bool>,
    circular: impl FnOnce() -> Option<bool>,
) -> Action {
    use Action::*;
    if owner == target {
        return Php;
    }
    if reserved || target == b"service_container" {
        return Skip;
    }
    match shared() {
        None => return Php,
        Some(false) => return Skip,
        Some(true) => (),
    }
    match circular() {
        Some(false) if uses < 2 => Skip,
        Some(false) => Generate,
        _ => Php,
    }
}

pub(super) struct Leaves<T> {
    pub(super) items: Vec<T>,
    remaining: usize,
}

impl<T> Leaves<T> {
    pub(super) fn new() -> Self {
        Self {
            items: Vec::new(),
            remaining: 4096,
        }
    }

    pub(super) fn visit(&mut self, depth: u8) -> Option<()> {
        if depth > 32 {
            return None;
        }
        self.remaining = self.remaining.checked_sub(1)?;
        Some(())
    }

    // Once PHP can generate code, a callback may change the container.
    // Keep every subsequent object and recheck it at its actual use site.
    pub(super) fn push(&mut self, value: T, can_skip: impl FnOnce() -> bool) {
        if !self.items.is_empty() || !can_skip() {
            self.items.push(value);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::{Action::*, *};

    #[test]
    fn self_references_precede_the_reserved_variable_check() {
        let decide = |target: &[u8]| action(b"0", target, 2, true, || panic!(), || panic!());
        assert_eq!(decide(b"0"), Php);
        assert_eq!(decide(b"00"), Skip);
        assert_eq!(
            action(
                b"page",
                b"service_container",
                3,
                false,
                || panic!(),
                || panic!()
            ),
            Skip
        );
    }

    #[test]
    fn only_repeated_shared_targets_can_use_a_local() {
        let decide =
            |count, shared, cyclic| action(b"page", b"\xff", count, false, || shared, || cyclic);
        assert_eq!(decide(1, Some(true), Some(false)), Skip);
        assert_eq!(decide(2, Some(true), Some(false)), Generate);
        assert_eq!(decide(3, Some(true), Some(true)), Php);
        assert_eq!(decide(1, None, Some(false)), Php);
        assert_eq!(decide(3, Some(false), None), Skip);
    }

    #[test]
    fn a_live_action_blocks_speculative_skips() {
        let mut leaves = Leaves::new();
        leaves.push(1, || true);
        leaves.push(2, || false);
        leaves.push(3, || panic!());
        assert_eq!(leaves.items, [2, 3]);
    }

    #[test]
    fn bound_nested_and_flat_scans() {
        let mut leaves = Leaves::<u8>::new();
        assert!(leaves.visit(33).is_none());
        for _ in 0..4096 {
            assert_eq!(leaves.visit(32), Some(()));
        }
        assert!(leaves.visit(0).is_none());
    }
}
