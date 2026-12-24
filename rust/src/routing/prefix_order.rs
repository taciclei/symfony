//! Skip exclusive siblings from the end of a matcher prefix tree.
//! The caller keeps the original insertion and merging logic.
type Sibling<'a> = (&'a [u8], &'a [u8]);

/// Return the number of siblings left to examine, including the first
/// possible match. Zero means the route must be appended at this level.
pub(super) fn remaining<'a>(
    parent: &[u8],
    prefix: &[u8],
    literal: &[u8],
    siblings: impl DoubleEndedIterator<Item = Option<Sibling<'a>>> + ExactSizeIterator,
) -> Option<usize> {
    let next = prefix.strip_prefix(parent)?.first().copied();
    let dynamic = literal == parent && prefix != parent;
    for (i, sibling) in siblings.enumerate().rev() {
        let (other, other_literal) = sibling?;
        if let (Some(a), Some(&b)) = (next, other.get(parent.len())) {
            // A shared byte might start a group, an escape or a character.
            // A UTF-8 continuation mismatch may also trigger a PCRE call.
            if a == b || a & 0xc0 == 0x80 {
                return Some(i + 1);
            }
        }
        // The common pattern is exactly the parent here. Two routes with
        // no literal suffix, or a dynamic route without one, block reordering.
        if dynamic || (other_literal == parent && (other != parent || literal == parent)) {
            return Some(0);
        }
    }
    Some(0)
}

#[cfg(test)]
mod tests {
    use super::{Sibling, remaining};

    fn find(rows: &[Sibling<'_>], full: &[u8], text: &[u8]) -> Option<usize> {
        remaining(b"/", full, text, rows.iter().copied().map(Some))
    }

    #[test]
    fn search_runs_from_the_last_sibling() {
        let rows: &[Sibling] = &[(b"/ax", b"/ax"), (b"/ay", b"/ay"), (b"/z", b"/z")];
        assert_eq!(find(rows, b"/a", b"/a"), Some(2));
        assert_eq!(find(rows, b"/z", b"/z"), Some(3));
        assert_eq!(find(rows, b"/b", b"/b"), Some(0));
        assert_eq!(find(rows, b"unrelated", b"unrelated"), None);
    }

    #[test]
    fn a_wildcard_blocks_reordering_in_either_direction() {
        let rows: &[Sibling] = &[(b"/a", b"/a"), (b"/(.*)", b"/"), (b"/zz", b"/zz")];
        assert_eq!(find(rows, b"/ab", b"/ab"), Some(0));
        assert_eq!(find(rows, b"/(x)", b"/"), Some(0));
        assert_eq!(find(&rows[..2], b"/(x)", b"/"), Some(2));
    }

    #[test]
    fn a_plain_parent_allows_literals_to_pass() {
        let rows: &[Sibling] = &[(b"/abc", b"/abc"), (b"/", b"/")];
        assert_eq!(find(rows, b"/ax", b"/ax"), Some(1));
        assert_eq!(find(rows, b"/", b"/"), Some(0));
    }

    #[test]
    fn possible_character_checks_and_unavailable_rows_stop_the_scan() {
        let rows: &[Sibling] = &[(b"/b", b"/b")];
        assert_eq!(find(rows, b"/\x80", b"/\x80"), Some(1));
        assert_eq!(remaining(b"/", b"/a", b"/a", [None].into_iter()), None);
        let known: Sibling = (b"/ab", b"/ab");
        assert_eq!(
            remaining(b"/", b"/a", b"/a", [None, Some(known)].into_iter()),
            Some(2)
        );
    }
}
