//! Byte rules for autowiring hints. PHP identifiers are not restricted to UTF-8.
use std::borrow::Cow;

fn identifier(bytes: &[u8]) -> bool {
    let Some((&first, rest)) = bytes.split_first() else {
        return false;
    };
    let letter = |c: u8| c.is_ascii_alphabetic() || c == b'_' || c >= 0x7f;
    letter(first) && rest.iter().all(|&c| letter(c) || c.is_ascii_digit())
}

/// Match a qualified service type and its optional " $name" suffix.
/// PCRE's end assertion also accepts a single final newline.
pub(super) fn alias(id: &[u8]) -> Option<(&[u8], &[u8])> {
    let id = id.strip_suffix(b"\n").unwrap_or(id);
    let (ty, name) = if let Some(end) = id.iter().position(|&c| c == b' ') {
        let name = id[end..].strip_prefix(b" $")?;
        if !identifier(name) {
            return None;
        }
        (&id[..end], name)
    } else {
        (id, &[][..])
    };
    ty.split(|&c| c == b'\\')
        .all(identifier)
        .then_some((ty, name))
}

/// Preserve high bytes. Only the first ASCII letter of each word can change case.
pub(super) fn target(name: &[u8]) -> Cow<'_, [u8]> {
    let valid = |c: u8| c.is_ascii_alphanumeric() || c >= 0x7f;
    if !name.first().is_some_and(u8::is_ascii_uppercase) && name.iter().all(|&c| valid(c)) {
        return Cow::Borrowed(name);
    }
    let mut result = Vec::with_capacity(name.len());
    let mut next_word = false;
    for &ch in name {
        if !valid(ch) {
            next_word = true;
            continue;
        }
        result.push(if result.is_empty() {
            ch.to_ascii_lowercase()
        } else if next_word {
            ch.to_ascii_uppercase()
        } else {
            ch
        });
        next_word = false;
    }
    Cow::Owned(result)
}

fn scalar(ty: &[u8]) -> bool {
    matches!(
        ty,
        b"int"
            | b"string"
            | b"array"
            | b"bool"
            | b"float"
            | b"iterable"
            | b"object"
            | b"callable"
            | b"null"
    )
}

/// Split only at the outer operator. Numeric strings use PHP's regular sort.
/// A repeated class is meaningful here, so sorting must retain duplicates.
pub(super) fn filtered(ty: &[u8]) -> Option<Cow<'_, [u8]>> {
    let glue = if ty.contains(&b'|') {
        b'|'
    } else if ty.contains(&b'&') {
        b'&'
    } else {
        return None;
    };
    let mut first = None;
    let mut parts = Vec::new();
    let mut ordered = true;
    for part in ty.split(|&c| c == glue) {
        if scalar(part) {
            ordered = false;
            continue;
        }
        if part.first().is_some_and(|c| {
            c.is_ascii_digit() || c.is_ascii_whitespace() || matches!(c, b'+' | b'-' | b'.' | 0x0b)
        }) {
            return None;
        }
        if parts.is_empty() {
            let Some(head) = first else {
                first = Some(part);
                continue;
            };
            parts.reserve(4);
            parts.push(head);
        }
        if parts.last().is_some_and(|&prev| prev > part) {
            ordered = false;
        }
        parts.push(part);
    }
    if ordered {
        return Some(Cow::Borrowed(ty));
    }
    match parts.as_slice() {
        [] => Some(Cow::Borrowed(first.unwrap_or_default())),
        _ => {
            parts.sort_unstable();
            Some(Cow::Owned(parts.join(&glue)))
        }
    }
}

/// The fast path only accepts aliases with identical direct targets.
/// A difference can still converge through other aliases, so PHP retries
/// the original loop with its recursive name and alias resolution rules.
pub(super) fn common<'a, 'b, T>(
    types: impl Iterator<Item = Option<&'a [u8]>>,
    prefix: &[u8],
    suffix: &[u8],
    mut lookup: impl FnMut(&[u8]) -> Option<(&'b [u8], T)>,
) -> Option<T> {
    let mut buffer = Vec::new();
    let mut found = None;
    for ty in types {
        let ty = ty?;
        let id = if prefix.is_empty() && suffix.is_empty() {
            ty
        } else {
            buffer.clear();
            buffer.reserve(prefix.len() + ty.len() + suffix.len());
            buffer.extend_from_slice(prefix);
            buffer.extend_from_slice(ty);
            buffer.extend_from_slice(suffix);
            &buffer[..]
        };
        let current = lookup(id)?;
        if let Some((first, _)) = &found {
            if *first != current.0 {
                return None;
            }
        } else {
            found = Some(current);
        }
    }
    found.map(|pair| pair.1)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn combined_targets_use_the_first_matching_alias() {
        let types = [Some(&b"A"[..]), Some(&b"B"[..])];
        assert_eq!(
            common(types.into_iter(), b".", b" $foo", |id| match id {
                b".A $foo" => Some((&b"client"[..], 1)),
                b".B $foo" => Some((&b"client"[..], 2)),
                _ => None,
            }),
            Some(1)
        );
        assert_eq!(
            common(types.into_iter(), b"", b"", |id| match id {
                b"A" => Some((&b"first"[..], 1)),
                b"B" => Some((&b"next"[..], 2)),
                _ => None,
            }),
            None
        );
        assert_eq!(
            common(types.into_iter(), b"", b"", |id| (id == b"A")
                .then_some((&b"client"[..], 1))),
            None
        );
    }

    #[test]
    fn unexpected_plain_input_delegates() {
        assert!(filtered(b"int").is_none());
        assert!(filtered(b"Example").is_none());
    }

    #[test]
    fn optional_alias_and_final_newline() {
        assert_eq!(
            alias(b"A\\B2 $arg_1\n"),
            Some((b"A\\B2".as_slice(), b"arg_1".as_slice()))
        );
        assert_eq!(
            alias(b"\x7f\\\xff\n"),
            Some((b"\x7f\\\xff".as_slice(), b"".as_slice()))
        );
    }

    #[test]
    fn reject_empty_segments_and_illegal_names() {
        for id in [
            b"".as_slice(),
            b"\\A",
            b"A\\",
            b"A\\\\B",
            b"1",
            b"A $",
            b"A $2nd",
            b"A $a-b",
            b"A\n\n",
            b"A\0",
        ] {
            assert_eq!(alias(id), None);
        }
    }

    #[test]
    fn target_preserves_bytes_and_internal_capitals() {
        assert_eq!(&*target(b"  My_X.y--z\0UX \xffok"), b"myXYZUX\xffok");
        assert_eq!(&*target(b"0_name"), b"0Name");
        assert_eq!(&*target(b"!!!"), b"");
        assert!(matches!(target(b"someName"), Cow::Borrowed(_)));
    }

    #[test]
    fn union_precedes_intersection() {
        assert_eq!(&*filtered(b"Z|(Y&X)|int|Z|null").unwrap(), b"(Y&X)|Z|Z");
        assert_eq!(&*filtered(b"B&A").unwrap(), b"A&B");
        assert_eq!(
            &*filtered(b"int|string|float|array|bool|null|iterable|object|callable").unwrap(),
            b""
        );
        assert_eq!(&*filtered(b"false|string|A").unwrap(), b"A|false");
    }

    #[test]
    fn ordered_hints_are_borrowed_and_numeric_strings_defer() {
        assert!(matches!(filtered(b"A|B"), Some(Cow::Borrowed(_))));
        assert!(matches!(filtered(b"int|A"), Some(Cow::Borrowed(b"A"))));
        assert!(filtered(b"10|2").is_none());
        assert!(filtered(b" .5|+2").is_none());
    }
}
