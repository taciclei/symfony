//! Byte boundaries for merging routes in the compiled matcher's prefix tree.
//! PHP retains the PCRE probe for groups with unknown width.
pub(super) const BASE: i64 = 1;
pub(super) const GROUP: i64 = 2;
pub(super) const POSSESSIVE: i64 = 4;
pub(super) const UTF8: i64 = 8;

#[derive(Debug, PartialEq, Eq)]
pub(super) struct Lengths {
    pub full: usize,
    pub literal: usize,
    pub sites: i64,
}

// Match only the shape explicitly accepted by the dumper before the PCRE probe.
fn possessive(group: &[u8]) -> bool {
    group
        .strip_prefix(b"([")
        .and_then(|s| s.strip_suffix(b"]++)"))
        .is_some_and(|class| !class.is_empty() && !class.contains(&b']'))
}

fn group_end(left: &[u8], right: &[u8], start: usize, end: usize) -> Option<usize> {
    let mut depth = 1;
    let mut j = start + 1;
    while j < end && left[j] == right[j] {
        match left[j] {
            b'(' => depth += 1,
            b')' => {
                depth -= 1;
                if depth == 0 {
                    let after = j + 1;
                    if (left.get(after) == Some(&b'?')) != (right.get(after) == Some(&b'?')) {
                        return None;
                    }
                    return Some(after);
                }
            }
            b'\\' => {
                j += 1;
                if j == end || left[j] != right[j] {
                    return None;
                }
            }
            _ => {}
        }
        j += 1;
    }
    None
}

pub(super) fn scan(left: &[u8], right: &[u8], base: usize) -> Option<Lengths> {
    let end = left.len().min(right.len());
    let mut i = base.min(left.len());
    let mut literal = None;
    let mut sites = BASE;
    let identical = left == right;
    while i < end && left[i] == right[i] {
        match left[i] {
            b'(' => {
                literal.get_or_insert(i);
                let Some(after) = group_end(left, right, i, end) else {
                    break;
                };
                sites |= GROUP;
                if !identical {
                    if !possessive(&left[i..after]) {
                        return None;
                    }
                    sites |= POSSESSIVE;
                }
                i = after;
            }
            b'\\' => {
                if i + 1 == end || left[i + 1] != right[i + 1] {
                    break;
                }
                i += 2;
            }
            _ => i += 1,
        }
    }
    if i < end && left[i] & 0xc0 == 0x80 {
        // A failed UTF-8 test updates preg_last_error() in the caller.
        std::str::from_utf8(left).ok()?;
        std::str::from_utf8(right).ok()?;
        sites |= UTF8;
        while i > 0 && left[i] & 0xc0 == 0x80 {
            i -= 1;
        }
    }
    Some(Lengths {
        full: i,
        literal: literal.unwrap_or(i),
        sites,
    })
}

#[cfg(test)]
mod tests {
    use super::{BASE, GROUP, Lengths, POSSESSIVE, UTF8, scan};

    #[test]
    fn escaped_bytes_and_whole_characters() {
        assert_eq!(
            scan(br"/a\.b", br"/a\+b", 1),
            Some(Lengths {
                full: 2,
                literal: 2,
                sites: BASE
            })
        );
        assert_eq!(
            scan("/café".as_bytes(), "/cafè".as_bytes(), 1),
            Some(Lengths {
                full: 4,
                literal: 4,
                sites: BASE | UTF8
            })
        );
        assert_eq!(scan(b"/a\x80", b"/a\x81", 1), None);
    }

    #[test]
    fn nested_and_escaped_groups_remain_atomic() {
        let bytes = br"/x((ab)\))z";
        assert_eq!(
            scan(bytes, bytes, 1),
            Some(Lengths {
                full: bytes.len(),
                literal: 2,
                sites: BASE | GROUP
            })
        );
        assert_eq!(
            scan(b"/x(ab)?a", b"/x(ab)b", 1),
            Some(Lengths {
                full: 2,
                literal: 2,
                sites: BASE
            })
        );
        assert_eq!(
            scan(b"/x(a", b"/x(ab)", 1),
            Some(Lengths {
                full: 2,
                literal: 2,
                sites: BASE
            })
        );
    }

    #[test]
    fn only_a_possessive_class_skips_the_width_probe() {
        assert_eq!(
            scan(b"/a([^/]++)x", b"/a([^/]++)y", 1),
            Some(Lengths {
                full: 10,
                literal: 2,
                sites: BASE | GROUP | POSSESSIVE
            })
        );
        for group in ["/(a+)", "/([a]+)", "/([a]b]++)", "/(ab)", "/([]++)"] {
            assert!(
                scan(
                    format!("{group}x").as_bytes(),
                    format!("{group}y").as_bytes(),
                    1
                )
                .is_none()
            );
        }
    }

    #[test]
    fn base_offset_respects_php_substring_truncation() {
        assert_eq!(
            scan(b"/abc", b"/", 3),
            Some(Lengths {
                full: 3,
                literal: 3,
                sites: BASE
            })
        );
        assert_eq!(
            scan(b"", b"/other", 5),
            Some(Lengths {
                full: 0,
                literal: 0,
                sites: BASE
            })
        );
    }
}
