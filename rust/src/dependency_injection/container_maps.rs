//! Source entries shared by the maps in a generated container.
//! Keys and values are PHP byte strings, including non-UTF-8 names.

/// Cache final IDs only when the map has indirect aliases. A linked
/// alias may be deprecated even though its caller is visible.
pub(super) struct Targets<T> {
    resolved: Vec<Option<T>>,
    path: Vec<usize>,
}

impl<T: Copy> Targets<T> {
    pub(super) fn new() -> Self {
        Self {
            resolved: Vec::new(),
            path: Vec::new(),
        }
    }

    pub(super) fn resolve(
        &mut self,
        count: usize,
        mut id: T,
        position: impl Fn(T) -> usize,
        mut read: impl FnMut(usize) -> Option<T>,
    ) -> Option<T> {
        let mut index = position(id);
        if index == count {
            return Some(id);
        }
        if self.resolved.is_empty() {
            self.resolved.try_reserve_exact(count).ok()?;
            self.resolved.resize(count, None);
        }
        self.path.clear();
        while index != count {
            if let Some(target) = *self.resolved.get(index)? {
                id = target;
                break;
            }
            // An acyclic walk cannot cross more slots than the table owns.
            if self.path.len() == count {
                return None;
            }
            self.path.try_reserve(1).ok()?;
            self.path.push(index);
            id = read(index)?;
            index = position(id);
        }
        for &slot in &self.path {
            self.resolved[slot] = Some(id);
        }
        Some(id)
    }
}

pub(super) fn quoted(out: &mut Vec<u8>, bytes: &[u8]) -> Option<()> {
    write_quoted(bytes, |piece| out.extend_from_slice(piece))
}

pub(super) fn write_quoted(bytes: &[u8], mut write: impl FnMut(&[u8])) -> Option<()> {
    write(b"'");
    let mut start = 0;
    for (i, &byte) in bytes.iter().enumerate() {
        match byte {
            b'\n' | 0 => return None,
            b'\\' | b'\'' => {
                write(&bytes[start..i]);
                write(b"\\");
                start = i;
            }
            _ => {}
        }
    }
    write(&bytes[start..]);
    write(b"'");
    Some(())
}

pub(super) fn flag(out: &mut Vec<u8>, key: &[u8], files: bool) -> Option<()> {
    let space = key.len().checked_mul(2)?.checked_add(24)?;
    out.try_reserve(space).ok()?;
    out.extend_from_slice(if files { b"    " } else { b"            " });
    quoted(out, key)?;
    out.extend_from_slice(b" => true,\n");
    Some(())
}

pub(super) fn append(out: &mut Vec<u8>, key: &[u8], value: &[u8]) -> Option<()> {
    // Two quotes per string and one extra byte per possible escape.
    let space = key
        .len()
        .checked_add(value.len())?
        .checked_mul(2)?
        .checked_add(22)?;
    out.try_reserve(space).ok()?;
    out.extend_from_slice(b"            ");
    quoted(out, key)?;
    out.extend_from_slice(b" => ");
    quoted(out, value)?;
    out.extend_from_slice(b",\n");
    Some(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_shared_chain_is_read_once() {
        let mut targets = Targets::new();
        let mut reads = 0;
        for start in 0..=10_000 {
            let end = targets.resolve(
                10_000,
                start,
                |i| i,
                |i| {
                    reads += 1;
                    Some(i + 1)
                },
            );
            assert_eq!(Some(10_000), end);
        }
        assert_eq!(10_000, reads);
    }

    #[test]
    fn cycles_and_unreadable_targets_defer() {
        let mut targets = Targets::new();
        assert_eq!(
            None,
            targets.resolve(3, 0, |i| i, |i| Some(if i == 2 { 1 } else { i + 1 }))
        );
        assert_eq!(None, targets.resolve(3, 0, |i| i, |_| None));
    }

    #[test]
    fn quote_only_backslashes_and_apostrophes() {
        let mut out = Vec::new();
        append(&mut out, b"a'b", b"Cart\\Page").unwrap();
        append(&mut out, b"\xff", b"\\'\t\r").unwrap();
        assert_eq!(
            out,
            b"            'a\\'b' => 'Cart\\\\Page',\n            '\xff' => '\\\\\\'\t\r',\n"
        );
    }

    #[test]
    fn complex_exports_use_php() {
        for id in [b"a\0b", b"a\nb"] {
            assert!(append(&mut Vec::new(), id, b"service").is_none());
            assert!(append(&mut Vec::new(), b"id", id).is_none());
        }
    }
}
