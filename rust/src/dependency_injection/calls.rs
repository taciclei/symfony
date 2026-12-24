//! The compiler stores an optional third field only for calls returning
//! a clone. Method names are compared byte for byte, including case.

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Row {
    Reuse,
    Pair,
    Triple,
}

// The PHP adder rejects both false strings. Let it report the exception
// after applying every valid call that precedes the offending tuple.
pub(super) fn row(name: &[u8], clone: bool, width: usize, fresh: bool) -> Option<Row> {
    if name.is_empty() || name == b"0" {
        return None;
    }
    Some(if fresh && width == 2 + usize::from(clone) {
        Row::Reuse
    } else if clone {
        Row::Triple
    } else {
        Row::Pair
    })
}

// A lookup may stop at the first hit. Removal visits every matching
// original position without renumbering the survivors. An unsupported
// tuple asks the caller to discard the tentative result and retry in PHP.
pub(super) fn scan<'a>(
    names: impl Iterator<Item = (usize, Option<&'a [u8]>)>,
    method: &[u8],
    mut matched: impl FnMut(usize) -> bool,
) -> Option<bool> {
    let mut found = false;
    for (index, name) in names {
        if name? == method {
            found = true;
            if !matched(index) {
                break;
            }
        }
    }
    Some(found)
}

#[cfg(test)]
mod tests {
    use super::{Row, row, scan};

    #[test]
    fn php_false_names_require_the_original_error_path() {
        assert_eq!(row(b"", false, 2, true), None);
        assert_eq!(row(b"0", false, 2, true), None);
        assert_eq!(row(b"00", false, 2, true), Some(Row::Reuse));
    }

    #[test]
    fn only_true_flags_use_a_third_field() {
        assert_eq!(row(b"f", true, 3, true), Some(Row::Reuse));
        assert_eq!(row(b"f", false, 3, true), Some(Row::Pair));
        assert_eq!(row(b"f", true, 4, true), Some(Row::Triple));
        assert_eq!(row(b"f", false, 2, false), Some(Row::Pair));
    }

    #[test]
    fn lookup_stops_before_a_later_unsupported_tuple() {
        let items = [(0, Some(b"m".as_slice())), (3, None)];
        assert_eq!(scan(items.into_iter(), b"m", |_| false), Some(true));
        assert_eq!(scan(items.into_iter(), b"m", |_| true), None);
        assert_eq!(scan(items.into_iter(), b"M", |_| false), None);
    }

    #[test]
    fn removal_retains_sparse_positions_and_case() {
        let names: &[(usize, &[u8])] = &[(4, b"m\0\xff"), (8, b"M\0\xff"), (11, b"m\0\xff")];
        let mut removed = Vec::new();
        let found = scan(names.iter().map(|&(i, n)| (i, Some(n))), b"m\0\xff", |i| {
            removed.push(i);
            true
        });
        assert_eq!(found, Some(true));
        assert_eq!(removed, [4, 11]);
    }
}
