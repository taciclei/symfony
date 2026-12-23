//! Walk a stable alias graph without allocating a visited set. The caller
//! decides which links require PHP (a deprecation or a custom callback).

pub(super) enum Link<T> {
    End,
    Target(T),
    Defer,
}

/// Brent's cycle detector remembers one checkpoint. Each step follows
/// exactly one edge. PHP reconstructs the caller-specific path on a cycle.
#[inline]
pub(super) fn resolve<T: Copy>(
    start: T,
    mut lookup: impl FnMut(T, bool) -> Link<T>,
    same: impl Fn(T, T) -> bool,
) -> Option<T> {
    let mut current = match lookup(start, true) {
        Link::End => return Some(start),
        Link::Target(id) => id,
        Link::Defer => return None,
    };
    let mut checkpoint = current;
    let mut window = 1usize;
    let mut remaining = window;
    loop {
        current = match lookup(current, false) {
            Link::End => return Some(current),
            Link::Target(id) => id,
            Link::Defer => return None,
        };
        if same(current, checkpoint) {
            return None;
        }
        remaining -= 1;
        if remaining == 0 {
            checkpoint = current;
            window = window.checked_mul(2)?;
            remaining = window;
        }
    }
}

/// During a walk an alias remembers its predecessor in the same table.
/// Rewinding the path records its terminal value in every visited slot.
/// A missing service can be represented by a resolved None.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Destination<T> {
    Next(usize),
    Resolved(T),
    Pending(Option<usize>),
}

/// Resolve all chains in linear time without recursion or a second path
/// buffer. A cycle or invalid index rejects the entire temporary table.
pub(super) fn resolve_all<T: Copy>(table: &mut [Destination<T>]) -> Option<()> {
    use Destination::*;
    for start in 0..table.len() {
        let mut current = start;
        let mut previous = None;
        let result = loop {
            match *table.get(current)? {
                Next(next) => {
                    table[current] = Pending(previous);
                    previous = Some(current);
                    current = next;
                }
                Resolved(target) => break target,
                Pending(_) => return None,
            }
        };
        while let Some(i) = previous {
            let Pending(from) = table[i] else { return None };
            table[i] = Resolved(result);
            previous = from;
        }
    }
    Some(())
}

#[cfg(test)]
mod batch_tests {
    use super::{Destination::*, resolve_all};

    #[test]
    fn direct_forward_and_shared_destinations_retain_order() {
        let mut table = [
            Next(3),
            Next(0),
            Resolved(None),
            Next(5),
            Next(2),
            Resolved(Some(9)),
        ];
        resolve_all(&mut table).unwrap();
        assert_eq!(
            table,
            [Some(9), Some(9), None, Some(9), None, Some(9)].map(Resolved)
        );
    }

    #[test]
    fn a_bad_link_invalidates_the_entire_plan() {
        let mut cycle = [Resolved(1), Next(2), Next(3), Next(2)];
        assert!(resolve_all(&mut cycle).is_none());
        assert!(resolve_all(&mut [Resolved(1), Next(1)]).is_none());
        assert!(resolve_all(&mut [Resolved(1), Next(2)]).is_none());
    }

    #[test]
    fn long_paths_need_no_call_stack() {
        let mut table: Vec<_> = (1..=65_536).map(Next).collect();
        table.push(Resolved(42));
        resolve_all(&mut table).unwrap();
        assert!(table.iter().all(|v| *v == Resolved(42)));
    }

    #[test]
    fn all_small_maps_match_independent_walks() {
        for n in 1..=5usize {
            for mut encoded in 0..(n + 2).pow(n as u32) {
                let mut table = Vec::with_capacity(n);
                for _ in 0..n {
                    let v = encoded % (n + 2);
                    encoded /= n + 2;
                    table.push(if v < n { Next(v) } else { Resolved(v - n) });
                }
                let expected: Option<Vec<_>> = (0..n)
                    .map(|mut current| {
                        for _ in 0..n {
                            match table[current] {
                                Next(next) => current = next,
                                d @ Resolved(_) => return Some(d),
                                Pending(_) => unreachable!(),
                            }
                        }
                        None
                    })
                    .collect();
                assert_eq!(resolve_all(&mut table).map(|()| table), expected);
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::{Link::*, resolve};

    #[test]
    fn direct_and_transitive_lookups() {
        for count in [0, 1, 2, 3, 7, 8, 9, 1024] {
            let mut visits = 0;
            let result = resolve(
                0,
                |id, first| {
                    assert_eq!(first, id == 0);
                    visits += 1;
                    if id == count { End } else { Target(id + 1) }
                },
                |a, b| a == b,
            );
            assert_eq!(result, Some(count));
            assert_eq!(visits, count + 1);
        }
    }

    #[test]
    fn binary_names_are_distinct() {
        let result = resolve(
            &b"01"[..],
            |id, _| match id {
                b"01" => Target(&b"1"[..]),
                b"1" => Target(&b"1\0\xff"[..]),
                _ => End,
            },
            |a, b| a == b,
        );
        assert_eq!(result, Some(&b"1\0\xff"[..]));
    }

    #[test]
    fn callbacks_defer_without_visiting_later_links() {
        for stop in 0..5 {
            let result = resolve(
                0,
                |id, _| {
                    assert!(id <= stop);
                    if id == stop { Defer } else { Target(id + 1) }
                },
                |a, b| a == b,
            );
            assert_eq!(result, None);
        }
    }

    #[test]
    fn detects_cycles_at_any_offset_in_linear_time() {
        for prefix in 0..32 {
            for period in 1..32 {
                let mut visits = 0;
                let result = resolve(
                    0,
                    |id, _| {
                        visits += 1;
                        assert!(visits <= 4 * (prefix + period) + 1);
                        Target(if id + 1 == prefix + period {
                            prefix
                        } else {
                            id + 1
                        })
                    },
                    |a, b| a == b,
                );
                assert_eq!(result, None);
            }
        }
    }
}
