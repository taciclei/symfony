//! Walk a snapshot of root keys, stopping at the first possible callback.
//! The next step reads the remaining definitions again after PHP returns.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Root {
    Skip,
    Unchanged,
    Visit,
    Custom,
}

#[derive(Debug, PartialEq, Eq)]
pub(super) enum Step {
    Done(Option<usize>),
    Visit {
        slot: usize,
        next: usize,
        // A custom hasTag() can observe the previous service ID.
        previous: Option<Option<usize>>,
    },
}

pub(super) fn walk(used: usize, start: usize, mut read: impl FnMut(usize) -> Root) -> Option<Step> {
    if start > used {
        return None;
    }
    let mut last = None;
    for slot in start..used {
        let previous = match read(slot) {
            Root::Skip => continue,
            Root::Unchanged => {
                last = Some(slot);
                continue;
            }
            Root::Visit => None,
            Root::Custom if start == 0 => return None,
            Root::Custom => Some(last),
        };
        return Some(Step::Visit {
            slot,
            next: if slot + 1 == used { 0 } else { slot + 1 },
            previous,
        });
    }
    Some(Step::Done(last))
}

#[cfg(test)]
mod tests {
    use super::*;
    use Root::*;

    #[test]
    fn preserves_the_last_visible_root_across_holes() {
        let roots = [Skip, Unchanged, Unchanged, Skip];
        assert_eq!(walk(4, 0, |i| roots[i]), Some(Step::Done(Some(2))));
        assert_eq!(walk(4, 3, |i| roots[i]), Some(Step::Done(None)));
        assert_eq!(walk(0, 0, |_| unreachable!()), Some(Step::Done(None)));
        assert_eq!(walk(3, 4, |_| unreachable!()), None);
    }

    #[test]
    fn reads_only_through_the_next_visit() {
        let mut roots = [Unchanged, Visit, Unchanged];
        assert_eq!(
            walk(3, 0, |i| roots[..2][i]),
            Some(Step::Visit {
                slot: 1,
                next: 2,
                previous: None
            })
        );
        roots[2] = Visit;
        assert_eq!(
            walk(3, 2, |i| roots[i]),
            Some(Step::Visit {
                slot: 2,
                next: 0,
                previous: None
            })
        );
    }

    #[test]
    fn custom_readers_observe_the_last_root_without_replaying_work() {
        let roots = [Skip, Unchanged, Skip, Custom, Custom];
        assert_eq!(walk(5, 0, |i| roots[i]), None);
        assert_eq!(
            walk(5, 1, |i| roots[i]),
            Some(Step::Visit {
                slot: 3,
                next: 4,
                previous: Some(Some(1))
            })
        );
        assert_eq!(
            walk(5, 4, |i| roots[i]),
            Some(Step::Visit {
                slot: 4,
                next: 0,
                previous: Some(None)
            })
        );
    }

    #[test]
    fn long_walk_stays_iterative() {
        let mut start = 0;
        let mut seen = 0;
        loop {
            let Some(Step::Visit { next, .. }) = walk(16384, start, |_| {
                seen += 1;
                Visit
            }) else {
                panic!()
            };
            if next == 0 {
                break;
            }
            start = next;
        }
        assert_eq!(seen, 16384);
    }
}
