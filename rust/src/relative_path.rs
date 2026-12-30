use ext_php_rs::types::{ZendStr, Zval};
use std::borrow::Cow;

/// A relative reference retains complete directory components as bytes.
/// The target's last component belongs to the file, even when it is empty.
pub(crate) struct RelativePath<'a> {
    parents: usize,
    tail: &'a [u8],
}

impl<'a> RelativePath<'a> {
    // Both callers handle identical paths before removing the leading slash.
    pub(crate) fn between(base: &[u8], target: &'a [u8]) -> Self {
        let source = base.strip_prefix(b"/").unwrap_or(base);
        let target = target.strip_prefix(b"/").unwrap_or(target);
        let mut common = 0;
        for (index, (&left, &right)) in source.iter().zip(target).enumerate() {
            if left != right {
                break;
            }
            if left == b'/' {
                common = index + 1;
            }
        }
        Self {
            parents: source[common..].iter().filter(|&&c| c == b'/').count(),
            tail: &target[common..],
        }
    }

    pub(crate) fn needs_prefix(&self) -> bool {
        self.parents == 0
            && self
                .tail
                .first()
                .is_none_or(|b| *b <= 32 || b"/\\".contains(b))
    }

    pub(crate) fn contains_colon(&self) -> bool {
        self.tail.contains(&b':')
    }

    pub(crate) fn value(&self) -> Zval {
        let mut result = Zval::null();
        result.set_zend_string(ZendStr::new(self.render(), false));
        result
    }

    pub(crate) fn render(&self) -> Cow<'a, [u8]> {
        let escape = self.needs_prefix()
            || self.parents == 0
                && self
                    .tail
                    .iter()
                    .take_while(|&&c| c != b'/')
                    .any(|&c| c == b':');
        // A sibling reference needs only the new Zend string.
        if self.parents == 0 && !escape {
            return Cow::Borrowed(self.tail);
        }
        let mut path =
            Vec::with_capacity(self.parents * 3 + self.tail.len() + if escape { 2 } else { 0 });
        if escape {
            path.extend_from_slice(b"./");
        }
        for _ in 0..self.parents {
            path.extend_from_slice(b"../");
        }
        path.extend_from_slice(self.tail);
        Cow::Owned(path)
    }
}

#[cfg(test)]
mod tests {
    use super::RelativePath;

    #[test]
    fn compares_only_complete_directory_segments() {
        for (base, target, expected) in [
            (&b"/a/b/file"[..], &b"/a/b2/name"[..], &b"../b2/name"[..]),
            (b"/a/", b"/a//", b".//"),
            (b"a/file", b"/a/", b"./"),
            (b"/a/", b"a", b"../a"),
            (b"//dir/", b"", b"../../"),
            (b"relative", b"\xff/\x00", b"\xff/\x00"),
        ] {
            assert_eq!(RelativePath::between(base, target).render(), expected);
        }
    }

    #[test]
    fn prefixes_only_ambiguous_first_segments() {
        for (target, expected) in [
            (&b"/a/b:c"[..], &b"./b:c"[..]),
            (b"/a/b/c:d", b"b/c:d"),
            (b"/a/\\x", b"./\\x"),
            (b"/a/\0x", b"./\0x"),
            (b"/b:c", b"../b:c"),
        ] {
            assert_eq!(RelativePath::between(b"/a/file", target).render(), expected);
        }
    }
}
