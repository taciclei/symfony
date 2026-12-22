//! Decide which service references need the PHP diagnostic path.

/// An optional reference cannot trigger an exception here. The caller
/// checks the definition and alias tables only for required references.
/// Unresolved names must still consult services held by the parent container.
#[inline]
pub(super) fn checked(behavior: i64, known: impl FnOnce() -> bool) -> bool {
    behavior > 1 || known()
}

/// Reuse the edit-distance row across all service IDs in one diagnostic.
/// PHP compares bytes and accepts at most one edit per three input bytes.
#[derive(Default)]
pub(super) struct Alternatives {
    row: Vec<usize>,
}

impl Alternatives {
    pub(super) fn matches(&mut self, missing: &[u8], candidate: &[u8], current: &[u8]) -> bool {
        if candidate.is_empty() || candidate[0] == b'.' || candidate == current {
            return false;
        }
        let limit = missing.len() / 3;
        if candidate.len() >= missing.len() && memchr::memmem::find(candidate, missing).is_some() {
            return true;
        }
        if limit == 0 || missing.len().abs_diff(candidate.len()) > limit {
            return false;
        }

        // Shared namespace prefixes and service suffixes cost no edits.
        let mut a = missing;
        let mut b = candidate;
        while !a.is_empty() && a.first() == b.first() {
            a = &a[1..];
            b = &b[1..];
        }
        while !a.is_empty() && a.last() == b.last() {
            a = &a[..a.len() - 1];
            b = &b[..b.len() - 1];
        }
        if a.len().max(b.len()) <= limit {
            return true;
        }
        if a.len() < b.len() {
            std::mem::swap(&mut a, &mut b);
        }

        // Values outside the diagonal band already require too many edits.
        self.row.clear();
        self.row.extend(0..=b.len());
        for (i, &x) in a.iter().enumerate() {
            let start = i.saturating_sub(limit);
            let end = (i + limit + 1).min(b.len());
            let mut diagonal = self.row[start];
            let mut left = if start == 0 { i + 1 } else { limit + 1 };
            self.row[start] = left;
            let mut best = left;
            for (j, &y) in b.iter().enumerate().take(end).skip(start) {
                let up = self.row[j + 1];
                left = (1 + left.min(up)).min(diagonal + usize::from(x != y));
                diagonal = up;
                self.row[j + 1] = left;
                best = best.min(left);
            }
            if best > limit {
                return false;
            }
        }
        self.row[b.len()] <= limit
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn optional_references_do_not_lookup_the_target() {
        for behavior in [2, 3, 4, 5, i64::MAX] {
            assert!(checked(behavior, || panic!("unexpected lookup")));
        }
    }

    #[test]
    fn runtime_errors_and_required_references_use_one_lookup() {
        for behavior in [i64::MIN, -1, 0, 1] {
            for exists in [true, false] {
                let mut calls = 0;
                assert_eq!(
                    checked(behavior, || {
                        calls += 1;
                        exists
                    }),
                    exists
                );
                assert_eq!(calls, 1);
            }
        }
    }

    #[test]
    fn candidate_order_filters_and_byte_lengths() {
        let mut names = super::Alternatives::default();
        for id in [
            b"foo".as_slice(),
            b"food",
            b"foo.catalog",
            b"ffo",
            b"fo",
            b"f\xffo",
        ] {
            assert!(names.matches(b"foo", id, b"root"));
        }
        for id in [b"".as_slice(), b".foo", b"foob", b"bar", b"f"] {
            assert!(!names.matches(b"foo", id, b"foob"));
        }
        assert!(names.matches(b"", b"other", b""));
        assert!(!names.matches(b"ab", b"cb", b""));
    }

    #[test]
    fn band_matches_unrestricted_edit_distance() {
        fn word(code: usize) -> Vec<u8> {
            (0..code.ilog2())
                .map(|i| b'a' + ((code >> i) & 1) as u8)
                .collect()
        }
        let words: Vec<_> = (1..256).map(word).collect();
        let mut names = super::Alternatives::default();
        for a in &words {
            for b in &words {
                let mut d = [[0usize; 8]; 8];
                for i in 0..=a.len() {
                    for j in 0..=b.len() {
                        d[i][j] = if i == 0 || j == 0 {
                            i + j
                        } else {
                            (d[i - 1][j].min(d[i][j - 1]) + 1)
                                .min(d[i - 1][j - 1] + usize::from(a[i - 1] != b[j - 1]))
                        };
                    }
                }
                let expected = !b.is_empty()
                    && (d[a.len()][b.len()] <= a.len() / 3
                        || a.is_empty()
                        || b.windows(a.len()).any(|w| w == a));
                assert_eq!(names.matches(a, b, b""), expected, "{a:?}, {b:?}");
            }
        }
    }
}
