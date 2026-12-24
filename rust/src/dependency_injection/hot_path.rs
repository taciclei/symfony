//! Propagate hot service tags without recursing through service cycles.
//! An excluded service can receive a tag but cannot propagate it.

const EXCLUDED: u8 = 1;
const DEPRECATED: u8 = 2;
const HOT: u8 = 4;

#[derive(Debug, PartialEq, Eq)]
pub(super) struct Changes {
    pub last: Option<usize>,
    pub additions: Vec<usize>,
    pub removals: Vec<usize>,
}

pub(super) struct Plan {
    state: Vec<u8>,
    pending: Vec<usize>,
    changes: Changes,
}

impl Plan {
    pub fn new(slots: usize) -> Self {
        Self {
            state: vec![0; slots],
            pending: Vec::new(),
            changes: Changes {
                last: None,
                additions: Vec::new(),
                removals: Vec::new(),
            },
        }
    }

    pub fn root(&mut self, index: usize, flags: i32) -> Option<()> {
        let flags = u8::try_from(flags).ok()?;
        if flags > (EXCLUDED | DEPRECATED | HOT) {
            return None;
        }
        *self.state.get_mut(index)? = flags;
        if flags & EXCLUDED == 0 {
            self.changes.last = Some(index);
            if flags & HOT != 0 {
                if flags & DEPRECATED != 0 {
                    self.changes.removals.push(index);
                } else {
                    self.pending.push(index);
                }
            }
        }
        Some(())
    }

    pub fn next(&mut self) -> Option<usize> {
        self.pending.pop()
    }

    pub fn reference(&mut self, index: usize) -> Option<()> {
        let state = self.state.get_mut(index)?;
        if *state & (DEPRECATED | HOT) == 0 {
            *state |= HOT;
            self.changes.additions.push(index);
            if *state & EXCLUDED == 0 {
                self.pending.push(index);
            }
        }
        Some(())
    }

    pub fn finish(self) -> Option<Changes> {
        self.pending.is_empty().then_some(self.changes)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn cycle_and_repeated_edges() {
        let mut plan = Plan::new(4);
        plan.root(0, 0).unwrap();
        plan.root(2, HOT.into()).unwrap();
        assert_eq!(plan.next(), Some(2));
        plan.reference(0).unwrap();
        plan.reference(0).unwrap();
        assert_eq!(plan.next(), Some(0));
        plan.reference(2).unwrap();
        assert_eq!(
            plan.finish(),
            Some(Changes {
                last: Some(2),
                additions: vec![0],
                removals: vec![]
            })
        );
    }

    #[test]
    fn excluded_targets_stop_traversal() {
        let mut plan = Plan::new(4);
        plan.root(0, HOT.into()).unwrap();
        plan.root(1, DEPRECATED.into()).unwrap();
        plan.root(2, EXCLUDED.into()).unwrap();
        plan.root(3, (EXCLUDED | HOT).into()).unwrap();
        assert_eq!(plan.next(), Some(0));
        for i in 1..=3 {
            plan.reference(i).unwrap();
        }
        assert_eq!(
            plan.finish(),
            Some(Changes {
                last: Some(1),
                additions: vec![2],
                removals: vec![]
            })
        );
    }

    #[test]
    fn unchanged_roots_preserve_the_previous_id() {
        let mut plan = Plan::new(2);
        plan.root(1, (HOT | DEPRECATED | EXCLUDED).into()).unwrap();
        assert_eq!(
            plan.finish(),
            Some(Changes {
                last: None,
                additions: vec![],
                removals: vec![]
            })
        );
    }

    #[test]
    fn unsupported_or_incomplete_graphs() {
        let mut plan = Plan::new(2);
        assert_eq!(plan.root(0, -1), None);
        assert_eq!(plan.root(0, 8), None);
        plan.root(0, (HOT | DEPRECATED).into()).unwrap();
        assert_eq!(plan.changes.removals, [0]);
        assert_eq!(plan.reference(2), None);
        plan.root(1, HOT.into()).unwrap();
        assert_eq!(plan.finish(), None);
    }
}
