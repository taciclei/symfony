//! The service priority, the occurrence within its own tag list and the
//! original registration order are three separate ordering rules.

use std::cmp::Reverse;

#[derive(Clone, Copy, Default, Debug)]
#[repr(C)]
pub(super) struct Rank {
    pub priority: i64,
    pub occurrence: i64,
    pub source: u32,
    pub reference: Reference,
}

/// The name of a typed reference is meaningful only when the service ID
/// equals the class and the tag provides a different lookup key.
#[derive(Clone, Copy, Default, Debug, PartialEq, Eq)]
#[repr(u8)]
pub(super) enum Reference {
    #[default]
    Plain,
    Typed,
    Named,
}

pub(super) fn reference(id: &[u8], class: Option<&[u8]>, same_key: bool) -> Reference {
    match class {
        None | Some(b"" | b"0") => Reference::Plain,
        Some(ty) if ty == id && !same_key => Reference::Named,
        Some(_) => Reference::Typed,
    }
}

impl Rank {
    fn key(&self) -> (Reverse<i64>, i64, u32) {
        (Reverse(self.priority), self.occurrence, self.source)
    }
}

/// Including the unique source key makes equal priorities and occurrences
/// stable without a second allocation for a stable sorting buffer.
pub(super) fn reorder(rows: &mut [Rank]) -> bool {
    if rows.is_sorted_by_key(Rank::key) {
        return false;
    }
    rows.sort_unstable_by_key(Rank::key);
    true
}

/// Only decimal strings that fit the signed PHP integer domain have
/// exactly the same ordering as their parsed values. Leave float syntax,
/// overflow, whitespace and non-numeric comparisons to PHP.
pub(super) fn decimal(bytes: &[u8]) -> Option<i64> {
    std::str::from_utf8(bytes).ok()?.parse().ok()
}

/// The non-indexed iterator stops after the first tag. A missing priority
/// may still need a PHP default method, and a constraint may affect other
/// entries even if this one has no declared priority.
pub(super) fn direct(declared: bool, needs_default: bool, constrained: bool) -> bool {
    !constrained && (declared || !needs_default)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn names_belong_only_to_distinct_keys_for_the_declared_type() {
        let id = b"App\\Controller";
        assert_eq!(reference(id, Some(id), false), Reference::Named);
        assert_eq!(reference(id, Some(id), true), Reference::Typed);
        assert_eq!(
            reference(id, Some(b"app\\controller"), false),
            Reference::Typed
        );
        assert_eq!(reference(b"00", Some(b"00"), false), Reference::Named);
    }

    #[test]
    fn false_class_names_follow_the_plain_constructor() {
        for class in [None, Some(b"".as_slice()), Some(b"0")] {
            assert_eq!(reference(b"handler", class, false), Reference::Plain);
        }
    }

    fn order(input: &[(i64, i64)]) -> Vec<u32> {
        let mut ranks: Vec<_> = input
            .iter()
            .enumerate()
            .map(|(i, &(priority, occurrence))| Rank {
                priority,
                occurrence,
                source: i as u32,
                reference: Reference::Plain,
            })
            .collect();
        reorder(&mut ranks);
        assert!(!reorder(&mut ranks));
        ranks.into_iter().map(|row| row.source).collect()
    }

    #[test]
    fn handles_the_full_signed_domain_without_negation() {
        assert_eq!(
            order(&[
                (i64::MIN, 0),
                (0, 0),
                (i64::MAX, 2),
                (i64::MAX, 0),
                (i64::MIN, 0)
            ]),
            [3, 2, 1, 0, 4]
        );
    }

    #[test]
    fn equal_priorities_interleave_occurrences_across_services() {
        assert_eq!(
            order(&[(1, 0), (1, 1), (1, 0), (1, 1), (1, 2), (1, 0)]),
            [0, 2, 5, 1, 3, 4]
        );
    }

    #[test]
    fn ordering_matches_two_stable_passes() {
        for size in [0, 1, 2, 15, 16, 17, 31, 32, 257] {
            let input: Vec<_> = (0..size).map(|i| ((i * 7) % 11 - 4, i % 3)).collect();
            let mut expected: Vec<_> = (0..input.len() as u32).collect();
            expected.sort_by_key(|&i| input[i as usize].1);
            expected.sort_by_key(|&i| Reverse(input[i as usize].0));
            assert_eq!(order(&input), expected);
        }
    }

    #[test]
    fn declared_priorities_bypass_defaults_but_not_constraints() {
        assert!(direct(true, true, false));
        assert!(direct(false, false, false));
        assert!(!direct(false, true, false));
        assert!(!direct(true, false, true));
    }

    #[test]
    fn accepts_signed_decimal_strings_only_in_range() {
        assert_eq!(decimal(b"+00012"), Some(12));
        assert_eq!(decimal(b"-0"), Some(0));
        assert_eq!(decimal(b"-9223372036854775808"), Some(i64::MIN));
        assert_eq!(decimal(b"9223372036854775807"), Some(i64::MAX));
        for key in [
            b"".as_slice(),
            b" 2",
            b"5.0",
            b"1e3",
            b"1\0",
            b"\xff",
            b"9223372036854775808",
            b"-9223372036854775809",
        ] {
            assert_eq!(decimal(key), None);
        }
    }
}
