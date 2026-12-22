//! Symfony's POSIX dump pattern contains a mandatory absolute prefix and
//! nested greedy literal groups. Match bytes, including partial components.
//! Unknown patterns, flags and platforms keep the original PHP implementation.

const HEADER: &[u8] = br"#(^|file://|[:;, \|\r\n])";
const QUOTED: &[u8] = br".\+*?[^]$(){}=!<>|:-#";
const MAX_GROUPS: usize = 6;

/// Recover only the grammar emitted by PhpDumper. In particular, an escape
/// cannot introduce a character class, a backreference or an assertion.
pub(super) fn parse(pattern: &[u8], groups: usize) -> Option<Vec<Vec<u8>>> {
    if groups > MAX_GROUPS || pattern.len() > 8192 {
        return None;
    }
    let mut body = pattern.strip_prefix(HEADER)?.strip_suffix(b"#")?;
    for _ in 0..groups {
        body = body.strip_suffix(b")?")?;
    }
    let mut parts = Vec::with_capacity(groups + 1);
    for i in 0..=groups {
        if i > 0 {
            body = body.strip_prefix(b"(")?;
        }
        let mut part = Vec::new();
        while let Some((&byte, rest)) = body.split_first() {
            if byte == b'(' {
                break;
            }
            body = rest;
            if byte == b'\\' {
                let (&literal, rest) = body.split_first()?;
                if !QUOTED.contains(&literal) {
                    return None;
                }
                part.push(literal);
                body = rest;
            } else if byte == 0 || QUOTED.contains(&byte) {
                return None;
            } else {
                part.push(byte);
            }
        }
        if !part.starts_with(b"/") {
            return None;
        }
        parts.push(part);
    }
    body.is_empty().then_some(parts)
}

#[derive(Debug, PartialEq)]
pub(super) struct Location {
    pub(super) start: usize,
    pub(super) end: usize,
    pub(super) up: usize,
}

fn first(value: &[u8], root: &[u8]) -> Option<usize> {
    for pos in memchr::memchr_iter(b'/', value) {
        if pos != 0 && !b":;, |\r\n".contains(&value[pos - 1]) {
            continue;
        }
        let rest = &value[pos..];
        // A match at the start of "file://" precedes one at its colon,
        // including when the required root itself is just "/".
        if value[..pos].ends_with(b"file:")
            && rest
                .strip_prefix(b"//")
                .is_some_and(|s| s.starts_with(root))
        {
            return Some(pos + 2);
        }
        if rest.starts_with(root) {
            return Some(pos);
        }
    }
    None
}

pub(super) fn locate<'a>(
    value: &[u8],
    root: &[u8],
    mut optional: impl ExactSizeIterator<Item = Option<&'a [u8]>>,
) -> Option<Option<Location>> {
    if !root.starts_with(b"/") || optional.len() > MAX_GROUPS || value.len() > 16384 {
        return None;
    }
    let Some(start) = first(value, root) else {
        return Some(None);
    };
    let mut end = start + root.len();
    let mut up = optional.len();
    for part in &mut optional {
        let part = part?;
        if !value[end..].starts_with(part) {
            break;
        }
        end += part.len();
        up -= 1;
    }
    Some(Some(Location { start, end, up }))
}

impl Location {
    pub(super) fn directory(&self, split: bool) -> &'static [u8] {
        const PARENTS: [&[u8]; 7] = [
            br"\dirname(__DIR__, 1)",
            br"\dirname(__DIR__, 2)",
            br"\dirname(__DIR__, 3)",
            br"\dirname(__DIR__, 4)",
            br"\dirname(__DIR__, 5)",
            br"\dirname(__DIR__, 6)",
            br"\dirname(__DIR__, 7)",
        ];
        match (self.up, split) {
            (0, false) => b"__DIR__",
            (0, true) => b"$container->targetDir.''",
            (n, _) => PARENTS[n - 1 + usize::from(split)],
        }
    }
}

/// Fragments have already been exported by PHP, including any environment
/// placeholders. Concatenate the original bytes without quoting them again.
pub(super) fn expression(before: &[u8], directory: &[u8], after: &[u8]) -> Option<Vec<u8>> {
    let len = before
        .len()
        .checked_add(after.len())?
        .checked_add(directory.len() + 4)?;
    if len > 1 << 20 {
        return None;
    }
    let mut code = Vec::new();
    code.try_reserve_exact(len).ok()?;
    code.push(b'(');
    if !before.is_empty() {
        code.extend_from_slice(before);
        code.push(b'.');
    }
    code.extend_from_slice(directory);
    if !after.is_empty() {
        code.push(b'.');
        code.extend_from_slice(after);
    }
    code.push(b')');
    Some(code)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn pattern(body: &[u8], groups: usize) -> Option<Vec<Vec<u8>>> {
        parse(&[HEADER, body, b"#"].concat(), groups)
    }

    fn find(input: &[u8]) -> Option<Location> {
        locate(
            input,
            b"/srv",
            [Some(&b"/var"[..]), Some(b"/cache")].into_iter(),
        )
        .unwrap()
    }

    #[test]
    fn quoted_components_and_binary_bytes_are_literal() {
        assert_eq!(
            pattern(br"/a\.b/c\#d(/cache\(v1\)(/\[a\]\-x)?)?", 2).unwrap(),
            [
                b"/a.b/c#d".to_vec(),
                b"/cache(v1)".to_vec(),
                b"/[a]-x".to_vec()
            ]
        );
        assert_eq!(pattern(b"/a\xff", 0).unwrap(), [b"/a\xff"]);
    }

    #[test]
    fn first_delimiter_wins_and_optional_groups_are_greedy() {
        for separator in b":;, |\r\n" {
            let bytes = [b"prefix", &[*separator][..], b"/srv/var; /srv/var/cache"].concat();
            assert_eq!(
                find(&bytes),
                Some(Location {
                    start: 7,
                    end: 15,
                    up: 1
                })
            );
        }
        assert_eq!(find(b"x/srv/var/cache"), None);
        assert_eq!(
            find(b"file:///srv/var/cache-suffix"),
            Some(Location {
                start: 7,
                end: 21,
                up: 0
            })
        );
        assert_eq!(find(b"/srv/other/cache").unwrap().up, 2);
        assert_eq!(find(b"\t/srv"), None);
    }

    #[test]
    fn root_file_uri_beats_the_colon() {
        assert_eq!(
            locate(b"file:///a", b"/", std::iter::empty())
                .unwrap()
                .unwrap()
                .start,
            7
        );
        assert_eq!(
            locate(b"file://a", b"/", std::iter::empty())
                .unwrap()
                .unwrap()
                .start,
            5
        );
    }

    #[test]
    fn a_split_container_lives_one_directory_deeper() {
        let here = find(b"/srv/var/cache").unwrap();
        assert_eq!(here.directory(false), b"__DIR__");
        assert_eq!(here.directory(true), b"$container->targetDir.''");
        let above = find(b"/srv").unwrap();
        assert_eq!(above.directory(false), br"\dirname(__DIR__, 2)");
        assert_eq!(above.directory(true), br"\dirname(__DIR__, 3)");
    }

    #[test]
    fn fragments_are_already_exported() {
        assert_eq!(
            expression(b"'file://'", b"__DIR__", b"'/a'").unwrap(),
            b"('file://'.__DIR__.'/a')"
        );
        assert_eq!(
            expression(b"", b"__DIR__", b"'/b'").unwrap(),
            b"(__DIR__.'/b')"
        );
        assert!(expression(&vec![0; 1 << 20], b"__DIR__", b"").is_none());
    }

    #[test]
    fn unknown_patterns_fall_back() {
        for body in [
            b"foo" as &[u8],
            b"/a.*",
            br"/a\d",
            b"/a|b",
            b"/a(/b)?",
            b"/a\\",
            b"/a\0",
        ] {
            assert!(pattern(body, 0).is_none());
        }
        assert!(pattern(b"/a(/b)?", 2).is_none());
        assert!(pattern(b"/a", 7).is_none());
        assert!(parse(b"#^/opt#", 0).is_none());
    }
}
