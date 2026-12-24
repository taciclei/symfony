//! Public services and direct public alias targets seed the preload walk.
//! A blocked service gets another no-preload tag on each pass. An invalid
//! service stops traversal too, but does not get a tag.

#[derive(Clone, Copy, PartialEq, Eq)]
enum State {
    Ignore,
    Private,
    Blocked,
    Reached,
}

pub(super) struct Plan {
    states: Vec<State>,
    pending: Vec<usize>,
}

impl Plan {
    pub fn new(slots: usize) -> Self {
        Self {
            states: vec![State::Ignore; slots],
            pending: Vec::new(),
        }
    }

    pub fn definition(
        &mut self,
        slot: usize,
        public: bool,
        blocked: bool,
        invalid: bool,
    ) -> Option<()> {
        let state = self.states.get_mut(slot)?;
        *state = if invalid {
            State::Ignore
        } else if blocked {
            State::Blocked
        } else if public {
            self.pending.push(slot);
            State::Reached
        } else {
            State::Private
        };
        Some(())
    }

    pub fn target(&mut self, slot: usize) -> Option<()> {
        let state = self.states.get_mut(slot)?;
        if *state == State::Private {
            *state = State::Reached;
            self.pending.push(slot);
        }
        Some(())
    }

    pub fn next(&mut self) -> Option<usize> {
        self.pending.pop()
    }

    /// Reuse the empty stack for the final writes in registration order.
    pub fn finish(mut self) -> Option<Vec<usize>> {
        if !self.pending.is_empty() {
            return None;
        }
        for (slot, state) in self.states.into_iter().enumerate() {
            if matches!(state, State::Private | State::Blocked) {
                self.pending.push(slot);
            }
        }
        Some(self.pending)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn public_services_and_alias_targets_share_one_stack() {
        let mut plan = Plan::new(5);
        for i in 0..5 {
            plan.definition(i, i == 2, false, false).unwrap();
        }
        plan.target(4).unwrap();
        plan.target(2).unwrap();
        assert_eq!(plan.next(), Some(4));
        plan.target(0).unwrap();
        plan.target(0).unwrap();
        assert_eq!(plan.next(), Some(0));
        plan.target(4).unwrap();
        assert_eq!(plan.next(), Some(2));
        assert_eq!(plan.finish(), Some(vec![1, 3]));
    }

    #[test]
    fn invalid_services_are_never_tagged() {
        let mut plan = Plan::new(8);
        for i in 0..8 {
            plan.definition(i, i & 1 != 0, i & 2 != 0, i & 4 != 0)
                .unwrap();
        }
        for i in 0..8 {
            plan.target(i).unwrap();
        }
        assert_eq!(plan.next(), Some(0));
        assert_eq!(plan.next(), Some(1));
        assert_eq!(plan.finish(), Some(vec![2, 3]));
    }

    #[test]
    fn holes_and_unreachable_definitions() {
        let mut plan = Plan::new(7);
        plan.definition(1, false, false, false).unwrap();
        plan.definition(4, true, true, false).unwrap();
        plan.definition(6, false, false, false).unwrap();
        assert_eq!(plan.finish(), Some(vec![1, 4, 6]));
    }

    #[test]
    fn long_cycle_visits_each_slot_once() {
        let mut plan = Plan::new(16_384);
        for i in 0..16_384 {
            plan.definition(i, i == 0, false, false).unwrap();
        }
        for i in 0..16_384 {
            assert_eq!(plan.next(), Some(i));
            plan.target((i + 1) % 16_384).unwrap();
        }
        assert_eq!(plan.finish(), Some(vec![]));
    }

    #[test]
    fn interrupted_or_invalid_plans() {
        let mut plan = Plan::new(1);
        assert_eq!(plan.definition(1, false, false, false), None);
        assert_eq!(plan.target(1), None);
        plan.definition(0, true, false, false).unwrap();
        assert_eq!(plan.finish(), None);
    }
}
