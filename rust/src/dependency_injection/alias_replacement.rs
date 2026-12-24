//! Stable priority and resumable reference selection for
//! ReplaceAliasByActualDefinitionPass. Service mutations and compiler
//! logging stay with the caller, which can change later references.

/// Return an empty order if no movement is required. Allocate only when
/// the first deprecated alias precedes an ordinary one.
pub(super) fn order(
    slots: usize,
    mut deprecated: impl FnMut(usize) -> Option<Option<bool>>,
) -> Option<Vec<usize>> {
    let mut first = None;
    let mut split = None;
    for i in 0..slots {
        match deprecated(i)? {
            None => continue,
            Some(true) => {
                first.get_or_insert(i);
            }
            Some(false) if first.is_some() => {
                split = first;
                break;
            }
            Some(false) => {}
        }
    }
    let Some(start) = split else {
        return Some(Vec::new());
    };
    let mut result = Vec::with_capacity(slots);
    let mut late = Vec::new();
    for i in 0..slots {
        match deprecated(i)? {
            None => continue,
            Some(true) if i >= start => late.push(i),
            Some(_) => result.push(i),
        }
    }
    result.extend(late);
    Some(result)
}

pub(super) enum Step<T> {
    Done,
    Replace {
        index: usize,
        next: usize,
        change: T,
    },
}

/// Consult the live reference at each position, stopping before the next
/// user callback. Earlier occurrences have already been logged.
pub(super) fn next<T>(
    len: usize,
    start: usize,
    mut read: impl FnMut(usize) -> Option<Option<T>>,
) -> Option<Step<T>> {
    if start > len {
        return None;
    }
    for index in start..len {
        if let Some(change) = read(index)? {
            let next = if index + 1 == len { 0 } else { index + 1 };
            return Some(Step::Replace {
                index,
                next,
                change,
            });
        }
    }
    Some(Step::Done)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn all_small_partitions_match_stable_sort() {
        for mut flags in 0..3usize.pow(8) {
            let input: [Option<bool>; 8] = std::array::from_fn(|_| {
                let v = match flags % 3 {
                    0 => None,
                    1 => Some(false),
                    _ => Some(true),
                };
                flags /= 3;
                v
            });
            let source: Vec<_> = (0..8).filter(|&i| input[i].is_some()).collect();
            let mut expected = source.clone();
            expected.sort_by_key(|&i| input[i]);
            let actual = order(8, |i| Some(input[i])).unwrap();
            if source == expected {
                assert!(actual.is_empty());
            } else {
                assert_eq!(actual, expected);
            }
        }
    }
    #[test]
    fn late_custom_alias_cancels_partition() {
        assert!(order(3, |i| [Some(Some(true)), Some(Some(false)), None][i]).is_none());
    }
    #[test]
    fn logging_can_change_the_next_target() {
        let mut ids = [None, Some(5), Some(7), None];
        let mut visits = Vec::new();
        let Some(Step::Replace {
            index,
            next: cursor,
            change,
        }) = next(4, 0, |i| {
            visits.push(i);
            Some(ids[i])
        })
        else {
            panic!()
        };
        assert_eq!((index, cursor, change), (1, 2, 5));
        assert_eq!(visits, [0, 1]);
        ids[2] = None;
        ids[3] = Some(9);
        let Some(Step::Replace {
            index,
            next,
            change,
        }) = next(4, cursor, |i| Some(ids[i]))
        else {
            panic!()
        };
        assert_eq!((index, next, change), (3, 0, 9));
    }
    #[test]
    fn custom_items_and_invalid_offsets_require_the_caller() {
        assert!(next::<()>(2, 1, |_| None).is_none());
        assert!(next::<()>(2, 3, |_| panic!()).is_none());
        assert!(matches!(next::<()>(2, 2, |_| panic!()), Some(Step::Done)));
    }
}
