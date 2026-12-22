//! PhpDumper preload order is observable. Keep the input strings borrowed
//! until the complete chain is known to be safe. The first four names
//! need no temporary heap allocation.

pub(super) const TAG: i64 = 1;
pub(super) const CLASS: i64 = 2;
pub(super) const FACTORY: i64 = 4;
pub(super) const PREFIX: i64 = 8;
pub(super) const CONTAINS: i64 = 16;
pub(super) const SPLIT: i64 = 32;

#[derive(Clone, Copy)]
#[repr(C)]
pub(super) struct Name<T> {
    pub(super) source: T,
    pub(super) start: usize,
    pub(super) len: usize,
}

pub(super) struct Names<T> {
    pub sites: i64,
    inline: Option<([Name<T>; 4], usize)>,
    many: Vec<Name<T>>,
}

impl<T: Copy> Names<T> {
    pub fn new() -> Self {
        Self {
            sites: 0,
            inline: None,
            many: Vec::new(),
        }
    }

    #[inline]
    pub fn push(&mut self, source: T, bytes: &[u8], site: i64) -> Option<()> {
        // PHP tests getClass() for truthiness, but never tests a tag or
        // factory class that way. "0" and "" are valid entries there.
        if site == CLASS && matches!(bytes, b"" | b"0") {
            return Some(());
        }
        self.sites |= site;
        let mut start = 0;
        let mut end = bytes.len();
        while start < end && bytes[start] == b'\\' {
            start += 1;
        }
        while end > start && bytes[end - 1] == b'\\' {
            end -= 1;
        }
        let entry = Name {
            source,
            start,
            len: end - start,
        };
        if let Some((items, count)) = &mut self.inline {
            if let Some(next) = items.get_mut(*count) {
                *next = entry;
                *count += 1;
                return Some(());
            }
            self.many.reserve(8);
            self.many.extend_from_slice(items);
            self.inline = None;
        } else if self.many.is_empty() {
            self.inline = Some(([entry; 4], 1));
            return Some(());
        } else if self.many.len() >= 4096 {
            return None;
        }
        self.many.push(entry);
        Some(())
    }

    pub fn callable(&mut self, source: T, bytes: &[u8]) -> Option<()> {
        self.sites |= PREFIX;
        if bytes.starts_with(b"@=") {
            return Some(());
        }
        self.sites |= CONTAINS;
        if let Some(end) = bytes.windows(2).position(|v| v == b"::") {
            self.sites |= SPLIT;
            self.push(source, &bytes[..end], FACTORY)?;
        }
        Some(())
    }

    pub fn entries(&self) -> &[Name<T>] {
        match &self.inline {
            Some((items, count)) => &items[..*count],
            None => &self.many,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn duplicates_and_php_truthiness_depend_on_the_site() {
        let mut names = Names::new();
        for (kind, value) in [
            (CLASS, b"0".as_slice()),
            (CLASS, b""),
            (TAG, b"0"),
            (TAG, b"\\A\\"),
            (CLASS, b"\\\\A"),
            (FACTORY, b"\\"),
        ] {
            names.push(value, value, kind).unwrap();
        }
        let output: Vec<_> = names
            .entries()
            .iter()
            .map(|e| &e.source[e.start..][..e.len])
            .collect();
        assert_eq!(output, [b"0".as_slice(), b"A", b"A", b""]);
        assert_eq!(names.sites, TAG | CLASS | FACTORY);
    }

    #[test]
    fn raw_factory_uses_only_the_first_separator() {
        let mut names = Names::new();
        names.callable((), b"@=A::create").unwrap();
        assert_eq!(names.sites, PREFIX);
        names.callable((), b"function").unwrap();
        assert_eq!(names.sites, PREFIX | CONTAINS);
        names.callable((), b"\\a\0\xff\\::make::again").unwrap();
        assert_eq!(names.sites, PREFIX | CONTAINS | SPLIT | FACTORY);
        let [name] = names.entries() else {
            panic!("expected one class")
        };
        assert_eq!((name.start, name.len), (1, 3));
    }

    #[test]
    fn oversized_collections_delegate() {
        let mut names = Names::new();
        for _ in 0..4096 {
            names.push((), b"A", TAG).unwrap();
        }
        assert!(names.push((), b"A", CLASS).is_none());
    }
}
