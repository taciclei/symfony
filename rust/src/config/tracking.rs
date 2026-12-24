//! Render the class and visibility markers used by the configuration cache.
//! The actual metadata file always keeps its original PHP representation.
use std::borrow::Cow;

const PREFIX: &[u8] = b"Tracking\\";

// The extra byte can hold the delimiter before a signed timestamp.
fn decimal(buffer: &mut [u8; 21], mut number: u64) -> usize {
    let mut start = buffer.len();
    loop {
        start -= 1;
        buffer[start] = b'0' + (number % 10) as u8;
        number /= 10;
        if number == 0 {
            return start;
        }
    }
}

#[derive(Clone, Copy)]
enum Marker {
    Class,
    Visibility,
}

fn rewrite(input: &[u8], marker: Marker) -> Option<Cow<'_, [u8]>> {
    let start: &[u8] = match marker {
        Marker::Class => b";O:",
        Marker::Visibility => b"s:",
    };
    let mut search = 0;
    let mut copied = 0;
    let mut out = Vec::new();
    while let Some(distance) = input[search..].iter().position(|byte| *byte == start[0]) {
        let pos = search + distance;
        search = pos + 1;
        let Some(tail) = input[pos..].strip_prefix(start) else {
            continue;
        };
        let digits = tail.iter().take_while(|byte| byte.is_ascii_digit()).count();
        if digits == 0 || !tail[digits..].starts_with(b":\"") {
            continue;
        }
        let after_quote = pos + start.len() + digits + 2;
        let end = match marker {
            Marker::Class => after_quote,
            Marker::Visibility => {
                let Some(scope) = input[after_quote..].strip_prefix(b"\0") else {
                    continue;
                };
                let Some(n) = scope.iter().position(|b| *b == 0) else {
                    continue;
                };
                if n == 0 {
                    continue;
                }
                after_quote + n + 2
            }
        };
        // Decline unusual lengths that could trigger PHP numeric conversion.
        if digits > 18 {
            return None;
        }
        let length = tail[..digits]
            .iter()
            .fold(0_u64, |acc, c| acc * 10 + u64::from(c - b'0'));
        let adjusted = match marker {
            Marker::Class => length + PREFIX.len() as u64,
            Marker::Visibility => length.checked_sub((end - after_quote) as u64)?,
        };
        if copied == 0 {
            let extra = if matches!(marker, Marker::Class) {
                (input.len() / 4).max(16)
            } else {
                0
            };
            out.reserve(input.len() + extra);
        }
        out.extend_from_slice(&input[copied..pos + start.len()]);
        let mut digits = [0; 21];
        let start = decimal(&mut digits, adjusted);
        out.extend_from_slice(&digits[start..]);
        out.extend_from_slice(b":\"");
        if matches!(marker, Marker::Class) {
            out.extend_from_slice(PREFIX);
        }
        search = end;
        copied = end;
    }
    if copied == 0 {
        return Some(Cow::Borrowed(input));
    }
    out.extend_from_slice(&input[copied..]);
    Some(Cow::Owned(out))
}

pub(super) fn tracking(input: &[u8]) -> Option<Cow<'_, [u8]>> {
    // Match the order of PHP's two passes, including embedded markers.
    let classes = rewrite(input, Marker::Class)?;
    if !classes.contains(&0) {
        return Some(classes);
    }
    match rewrite(&classes, Marker::Visibility)? {
        Cow::Borrowed(_) => Some(classes),
        Cow::Owned(bytes) => Some(Cow::Owned(bytes)),
    }
}

/// The standard resource string followed by the exact signed metadata time.
#[derive(Clone, Copy)]
pub(super) enum Resource {
    File,
    Exists,
    Reflection,
    Class,
    Composer,
}

pub(super) struct CacheKey {
    local: [u8; 256],
    long: Vec<u8>,
    digits: [u8; 21],
    start: usize,
}

impl CacheKey {
    pub(super) fn new(timestamp: i64) -> Self {
        let mut digits = [0; 21];
        let mut start = decimal(&mut digits, timestamp.unsigned_abs());
        if timestamp < 0 {
            start -= 1;
            digits[start] = b'-';
        }
        start -= 1;
        digits[start] = b':';
        Self {
            local: [0; 256],
            long: Vec::new(),
            digits,
            start,
        }
    }

    pub(super) fn build(&mut self, kind: Resource, name: &[u8]) -> &[u8] {
        let prefix: &[u8] = match kind {
            Resource::File | Resource::Class | Resource::Composer => b"",
            Resource::Exists => b"existence.",
            Resource::Reflection => b"reflection.",
        };
        let suffix = &self.digits[self.start..];
        let end = prefix.len() + name.len();
        let len = end + suffix.len();
        let buffer = if len <= self.local.len() {
            &mut self.local[..len]
        } else {
            self.long.resize(len, 0);
            &mut self.long[..]
        };
        buffer[..prefix.len()].copy_from_slice(prefix);
        buffer[prefix.len()..end].copy_from_slice(name);
        buffer[end..].copy_from_slice(suffix);
        buffer
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Step {
    Continue,
    Stale,
    Delegate,
}

pub(super) fn cached(value: Option<bool>) -> Step {
    match value {
        Some(true) => Step::Continue,
        Some(false) => Step::Stale,
        None => Step::Delegate,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn key_reuse_preserves_signed_times_and_binary_names() {
        let mut key = CacheKey::new(-1);
        assert_eq!(
            key.build(Resource::Reflection, b"A\\Class"),
            b"reflection.A\\Class:-1"
        );
        assert_eq!(key.build(Resource::Exists, b"\xff"), b"existence.\xff:-1");
        for kind in [Resource::File, Resource::Class, Resource::Composer] {
            assert_eq!(key.build(kind, b"file:x"), b"file:x:-1");
        }
    }

    #[test]
    fn long_keys_do_not_truncate_or_affect_the_next_name() {
        for timestamp in [0, i64::MIN, i64::MAX] {
            let mut key = CacheKey::new(timestamp);
            for n in [286, 500, 288, 254, 2, 0] {
                let name = "a".repeat(n);
                assert_eq!(
                    key.build(Resource::File, name.as_bytes()),
                    format!("{name}:{timestamp}").as_bytes()
                );
            }
        }
    }

    #[test]
    fn a_miss_requires_php_even_if_the_next_resource_is_stale() {
        assert_eq!(cached(Some(false)), Step::Stale);
        assert_eq!(cached(Some(true)), Step::Continue);
        assert_eq!(cached(None), Step::Delegate);
    }

    #[test]
    fn unchanged_input_is_borrowed() {
        for input in [
            b"a:0:{}".as_slice(),
            b"s:3:\"abc\";",
            b"s:2:\"\0\0\";",
            b"O:1:\"A\":0:{}",
        ] {
            assert!(matches!(tracking(input),Some(Cow::Borrowed(bytes)) if bytes == input));
        }
    }

    #[test]
    fn nested_classes_and_private_names_use_byte_lengths() {
        let raw = b"a:1:{i:0;O:1:\"A\":1:{s:4:\"\0A\0x\";O:2:\"BC\":0:{}}}";
        let expected = b"a:1:{i:0;O:10:\"Tracking\\A\":1:{s:1:\"x\";O:11:\"Tracking\\BC\":0:{}}}";
        assert_eq!(tracking(raw).as_deref(), Some(expected.as_slice()));
    }

    #[test]
    fn protected_path_and_non_utf8_bytes() {
        assert_eq!(
            tracking(b"s:5:\"\0*\0\xffx\";").as_deref(),
            Some(b"s:2:\"\xffx\";".as_slice())
        );
    }

    #[test]
    fn only_matching_markers_change() {
        assert_eq!(
            tracking(b";O:0:\";O:a:\";O:9:").as_deref(),
            Some(b";O:9:\"Tracking\\;O:a:\";O:9:".as_slice())
        );
    }

    #[test]
    fn php_handles_numeric_overflow_and_short_fields() {
        assert!(tracking(b";O:99999999999999999999:\"").is_none());
        assert!(tracking(b"s:1:\"\0Owner\0x\"").is_none());
    }
}
