//! Breadth-first service retention. Slots are positions in the definition
//! table, so duplicate references share one flag even for numeric PHP keys.
//! Public aliases seed the queue before the pass scans public definitions.

const QUEUED: u8 = 1;
const VISITED: u8 = 2;

pub(super) struct Reachable {
    seen: Vec<u8>,
    queue: Vec<usize>,
    cursor: usize,
    count: usize,
}

impl Reachable {
    pub fn new(slots: usize) -> Self {
        Self {
            seen: vec![0; slots],
            queue: Vec::new(),
            cursor: 0,
            count: 0,
        }
    }

    pub fn reference(&mut self, target: Option<usize>) -> Option<()> {
        if let Some(index) = target {
            let flag = self.seen.get_mut(index)?;
            if *flag == 0 {
                *flag = QUEUED;
                self.queue.push(index);
            }
        }
        Some(())
    }

    /// Public services run immediately in registration order, even when
    /// an alias or an earlier service already queued the same target.
    pub fn public(&mut self, index: usize) -> Option<()> {
        let flag = self.seen.get_mut(index)?;
        if *flag != VISITED {
            *flag = VISITED;
            self.count += 1;
        }
        Some(())
    }

    pub fn next(&mut self) -> Option<usize> {
        while let Some(&index) = self.queue.get(self.cursor) {
            self.cursor += 1;
            if self.seen[index] == QUEUED {
                self.seen[index] = VISITED;
                self.count += 1;
                return Some(index);
            }
        }
        None
    }

    pub fn finish(self) -> Option<(Vec<u8>, usize)> {
        (self.cursor == self.queue.len()).then_some((self.seen, self.count))
    }
}

/// A weak reference alone cannot make a private service reachable.
pub(super) fn retains(behavior: i64) -> bool {
    behavior != 4 // IGNORE_ON_UNINITIALIZED_REFERENCE
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn public_roots_precede_aliases_then_dependencies() {
        let mut live = Reachable::new(7);
        live.reference(Some(3)).unwrap();
        live.reference(Some(5)).unwrap();
        live.public(1).unwrap();
        live.reference(Some(2)).unwrap();
        live.public(5).unwrap();
        live.reference(Some(2)).unwrap();
        assert_eq!(live.next(), Some(3));
        live.reference(Some(4)).unwrap();
        assert_eq!(live.next(), Some(2));
        live.reference(Some(3)).unwrap();
        assert_eq!(live.next(), Some(4));
        assert_eq!(live.next(), None);
        let (flags, count) = live.finish().unwrap();
        assert_eq!(flags, [0, 2, 2, 2, 2, 2, 0]);
        assert_eq!(count, 5);
    }

    #[test]
    fn missing_and_weak_targets_do_not_enqueue() {
        let mut live = Reachable::new(3);
        live.reference(None).unwrap();
        for mode in 0..=5 {
            assert_eq!(retains(mode), mode != 4);
        }
        assert_eq!(live.next(), None);
        assert_eq!(live.finish(), Some((vec![0; 3], 0)));
    }

    #[test]
    fn reject_incomplete_and_out_of_range_plans() {
        let mut live = Reachable::new(1);
        assert!(live.public(1).is_none());
        assert!(live.reference(Some(usize::MAX)).is_none());
        live.reference(Some(0)).unwrap();
        assert_eq!(live.finish(), None);
    }

    #[test]
    fn long_cycle_needs_one_queue_entry_per_target() {
        let mut live = Reachable::new(65_536);
        live.reference(Some(0)).unwrap();
        while let Some(i) = live.next() {
            for _ in 0..8 {
                live.reference(Some((i + 1) % 65_536)).unwrap();
            }
        }
        assert_eq!(live.queue.len(), 65_536);
        assert_eq!(live.finish().unwrap().1, 65_536);
    }

    #[test]
    fn all_small_graphs_agree_with_transitive_closure() {
        for graph in 0..512 {
            for mask in 0..8 {
                let mut live = Reachable::new(3);
                let mut expected = mask;
                for i in 0..3 {
                    if mask & (1 << i) != 0 {
                        live.reference(Some(i)).unwrap();
                    }
                }
                while let Some(i) = live.next() {
                    for j in 0..3 {
                        if graph & (1 << (3 * i + j)) != 0 {
                            live.reference(Some(j)).unwrap();
                        }
                    }
                }
                for _ in 0..3 {
                    for i in 0..3 {
                        if expected & (1 << i) != 0 {
                            expected |= (graph >> (3 * i)) & 7;
                        }
                    }
                }
                let (flags, count) = live.finish().unwrap();
                let mut actual = 0usize;
                for (i, &flag) in flags.iter().enumerate() {
                    if flag != 0 {
                        actual |= 1 << i;
                    }
                }
                assert_eq!(expected, actual);
                assert_eq!(count, actual.count_ones() as usize);
            }
        }
    }
}
