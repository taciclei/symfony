//! Byte-level names emitted by PhpDumper. The caller owns the method
//! table, the name cache and the variable counter for this dump.

/// Strip the namespace only if the last separator has a suffix. Word
/// boundaries are applied before filtering punctuation. A dot contributes
/// an underscore, while an input underscore only begins a new word.
fn method_prefix(id: &[u8]) -> Vec<u8> {
    let short = id.rsplit(|&b| b == b'\\').next().unwrap_or_default();
    let bytes = if short.is_empty() { id } else { short };
    let mut out = Vec::with_capacity(bytes.len() + 12);
    out.extend_from_slice(b"get");
    let mut word = true;
    for &ch in bytes {
        match ch {
            b'.' | b'\\' => {
                out.push(b'_');
                word = true;
            }
            b'_' | b' ' | b'\t'..=b'\r' => word = true,
            _ => {
                if ch.is_ascii_alphanumeric() || ch >= 0x7f {
                    out.push(if word { ch.to_ascii_uppercase() } else { ch });
                }
                word = false;
            }
        }
    }
    out
}

/// Find the first available method. Reserve its lowercase key only after
/// the caller has accepted both the name and the original service ID.
pub(super) fn method(id: &[u8], mut used: impl FnMut(&[u8]) -> bool) -> Option<(Vec<u8>, Vec<u8>)> {
    let mut name = method_prefix(id);
    let prefix = name.len();
    let mut key = Vec::with_capacity(name.capacity());
    key.extend_from_slice(&name);
    key.make_ascii_lowercase();
    key.extend_from_slice(b"service");
    let mut suffix = 1u64;
    while used(&key) {
        // Reuse the lowercase lookup buffer for every collision. Append
        // the decimal suffix to the mixed-case name only once, on success.
        use std::io::Write;
        suffix = suffix.checked_add(1)?;
        key.truncate(prefix);
        write!(key, "{suffix}").ok()?;
        key.extend_from_slice(b"service");
    }
    name.extend_from_slice(&key[prefix..key.len() - b"service".len()]);
    name.extend_from_slice(b"Service");
    Some((name, key))
}

#[derive(Debug)]
pub(super) struct Local {
    bytes: [u8; 16],
    len: usize,
    pub next: i64,
}

impl Local {
    pub(super) fn name(&self) -> &[u8] {
        &self.bytes[..self.len]
    }
}

/// Least significant position first. Subsequent positions are one-based
/// and add digits and the underscore to the alphabet. Keep PHP's division
/// behavior for large counters outside the exactly representable range.
pub(super) fn variable(mut index: i64, mut reserved: impl FnMut(&[u8]) -> bool) -> Option<Local> {
    const REST: &[u8] = b"abcdefghijklmnopqrstuvwxyz0123456789_";
    while (0..(1_i64 << 53)).contains(&index) {
        let mut bytes = [0; 16];
        bytes[0] = b'a' + (index % 26) as u8;
        let mut len = 1;
        let mut q = index / 26;
        while q != 0 {
            q -= 1;
            bytes[len] = REST[(q % REST.len() as i64) as usize];
            len += 1;
            q /= REST.len() as i64;
        }
        index += 1;
        let local = Local {
            bytes,
            len,
            next: index,
        };
        if !reserved(local.name()) {
            return Some(local);
        }
    }
    None
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn camelization_precedes_filtering() {
        for (id, expected) in [
            (b"foo--bar".as_slice(), b"getFoobar".as_slice()),
            (b"foo_bar", b"getFooBar"),
            (b"foo.bar", b"getFoo_Bar"),
            (b"foo.\tbar", b"getFoo_Bar"),
            (b"A\\B\\", b"getA_B_"),
            (b"A\\B\\c", b"getC"),
            (b"0\0\x7f\x80\xff_z", b"get0\x7f\x80\xffZ"),
            (b"!/", b"get"),
        ] {
            assert_eq!(method_prefix(id), expected);
        }
    }

    #[test]
    fn collision_checks_fold_ascii_and_append_decimal_suffixes() {
        let mut calls = 0;
        let (name, key) = method(b"App\\MobilePage", |candidate| {
            calls += 1;
            assert!(candidate.starts_with(b"getmobilepage"));
            calls < 12
        })
        .unwrap();
        assert_eq!(name, b"getMobilePage12Service");
        assert_eq!(key, b"getmobilepage12service");
    }

    #[test]
    fn locals_cross_each_radix_and_skip_consecutive_reserved_words() {
        for (i, expected) in [
            (0, b"a".as_slice()),
            (25, b"z"),
            (26, b"aa"),
            (702, b"a0"),
            (987, b"z_"),
            (988, b"aaa"),
            (685171, b"this"),
        ] {
            let local = variable(i, |_| false).unwrap();
            assert_eq!(local.name(), expected);
            assert_eq!(local.next, i + 1);
        }
        let result = variable(25, |name| matches!(name, b"z" | b"aa" | b"ba")).unwrap();
        assert_eq!(result.name(), b"ca");
        assert_eq!(result.next, 29);
        assert!(variable(-1, |_| false).is_none());
        assert!(variable(1_i64 << 53, |_| false).is_none());
    }
}
