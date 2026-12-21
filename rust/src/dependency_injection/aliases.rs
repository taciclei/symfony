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
