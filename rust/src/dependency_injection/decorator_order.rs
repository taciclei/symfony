//! Stable priority order followed by the tag-transfer dependencies of
//! decorators that themselves wrap other decorators.

use super::ordering::{Group, order};
use std::collections::{BTreeSet, HashMap};

#[derive(Clone, Copy)]
pub(super) struct Decorator<'a, T> {
    pub id: &'a [u8],
    pub inner: &'a [u8],
    pub present: bool,
    pub value: T,
}

type Row<'a, T> = Group<Decorator<'a, T>>;

/// Ordinary decorators require only a stable priority sort. The caller
/// identifies nested targets while looking up each service in the builder.
pub(super) fn resolve<T: Copy>(rows: &mut [Row<'_, T>], nested: bool) -> Option<()> {
    order(rows);
    if !nested {
        return Some(());
    }

    let mut targets = HashMap::with_capacity(rows.len());
    let mut remaining = HashMap::new();
    for row in rows.iter() {
        let item = row.entries;
        targets.insert(item.id, (item.inner, item.present));
        *remaining.entry(item.inner).or_insert(0usize) += 1;
    }

    let mut waiting = HashMap::<&[u8], Vec<usize>>::new();
    let mut ready = BTreeSet::new();
    let mut emitted = vec![false; rows.len()];
    let mut result = Vec::with_capacity(rows.len());
    for (index, row) in rows.iter().enumerate() {
        if let Some(&(target, present)) = targets.get(row.entries.inner)
            && remaining[target] != 0
        {
            // An absent definition can still be an alias or a live service.
            // PHP must ask the container at the original point in the scan.
            if !present {
                return None;
            }
            waiting.entry(target).or_default().push(index);
            continue;
        }

        // PHP scans delayed entries in insertion order before admitting
        // the next input. A newly ready entry behind the cursor waits for
        // the next scan. Each index enters the ready set at most once.
        let mut current = Some((0usize, index));
        while let Some((scan, next)) = current {
            let entry = rows[next];
            result.push(entry);
            emitted[next] = true;
            let inner = entry.entries.inner;
            let count = remaining.get_mut(inner)?;
            *count -= 1;
            if *count == 0
                && let Some(indices) = waiting.remove(inner)
            {
                ready.extend(
                    indices
                        .into_iter()
                        .map(|i| (scan + usize::from(i < next), i)),
                );
            }
            current = ready.pop_first();
        }
    }

    // Keep unresolved cycles in priority order for the PHP mutation phase.
    result.extend(
        rows.iter()
            .enumerate()
            .filter_map(|(i, row)| (!emitted[i]).then_some(*row)),
    );
    rows.copy_from_slice(&result);
    Some(())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn run(input: &[(&str, &str, i64)], nested: bool) -> Option<Vec<usize>> {
        let mut rows: Vec<_> = input
            .iter()
            .enumerate()
            .map(|(value, &(id, inner, priority))| Group {
                priority,
                entries: Decorator {
                    id: id.as_bytes(),
                    inner: inner.as_bytes(),
                    present: inner != "missing",
                    value,
                },
            })
            .collect();
        resolve(&mut rows, nested)?;
        Some(rows.iter().map(|row| row.entries.value).collect())
    }

    #[test]
    fn highest_signed_priority_first_and_ties_are_stable() {
        let input = [
            ("z", "x", 0),
            ("a", "x", 0),
            ("b", "x", i64::MIN),
            ("c", "x", i64::MAX),
        ];
        assert_eq!(run(&input, false).unwrap(), [3, 0, 1, 2]);
    }

    #[test]
    fn waits_for_every_decorator_of_the_underlying_service() {
        let input = [
            ("wrap", "first", 3),
            ("first", "x", 1),
            ("last", "x", 0),
            ("other", "y", -1),
        ];
        assert_eq!(run(&input, true).unwrap(), [1, 2, 0, 3]);
    }

    #[test]
    fn resumes_scans_instead_of_restarting_after_each_release() {
        let input = [
            ("a", "b", 0),
            ("b", "c", 0),
            ("d", "b", 0),
            ("e", "c", 0),
            ("c", "x", 0),
        ];
        assert_eq!(run(&input, true).unwrap(), [4, 1, 3, 0, 2]);
    }

    #[test]
    fn cycles_follow_resolved_entries() {
        let input = [("a", "b", 2), ("b", "a", 1), ("z", "x", 0)];
        assert_eq!(run(&input, true).unwrap(), [2, 0, 1]);
    }

    #[test]
    fn missing_targets_only_need_php_when_delay_depends_on_them() {
        assert_eq!(run(&[("a", "missing", 1)], false).unwrap(), [0]);
        assert!(run(&[("a", "b", 2), ("b", "missing", 1)], true).is_none());
    }
}
