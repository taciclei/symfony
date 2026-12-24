//! Resolve a service factory against the current loading chain. A
//! recursive lookup must still check that the service exists first.

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Selection<T> {
    Scoped,
    Cycle,
    Invoke(T),
}

#[inline]
pub(super) fn select<T>(factory: Option<T>, active: impl FnOnce() -> Option<bool>) -> Selection<T> {
    let Some(factory) = factory else {
        return Selection::Scoped;
    };
    match active() {
        None => Selection::Invoke(factory),
        Some(true) => Selection::Cycle,
        // Writing through an existing null reference needs PHP assignment.
        Some(false) => Selection::Scoped,
    }
}

// ReflectionNamedType omits the question mark, but the engine's formatted
// spelling already includes it for nullable single types.
#[inline]
pub(super) fn prefix_nullable(formatted: &[u8], nullable: bool) -> bool {
    nullable && !formatted.starts_with(b"?")
}

#[derive(Clone, Copy)]
pub(super) enum Key<'a> {
    Name(&'a [u8]),
    Index(i64),
}

fn push_index(out: &mut Vec<u8>, index: i64) {
    let mut digits = [0; 20];
    let mut pos = digits.len();
    let mut value = index.unsigned_abs();
    loop {
        pos -= 1;
        digits[pos] = b'0' + (value % 10) as u8;
        value /= 10;
        if value == 0 {
            break;
        }
    }
    if index < 0 {
        out.push(b'-');
    }
    out.extend_from_slice(&digits[pos..]);
}

// Service identifiers can contain arbitrary bytes, including NUL.
pub(super) fn message<'a>(
    id: &[u8],
    caller: Option<&[u8]>,
    keys: impl ExactSizeIterator<Item = Key<'a>>,
) -> Vec<u8> {
    let count = keys.len();
    let mut out = Vec::with_capacity(128 + id.len() + caller.map_or(0, <[u8]>::len) + count * 16);
    out.extend_from_slice(b"Service \"");
    out.extend_from_slice(id);
    out.extend_from_slice(b"\" not found: ");
    if let Some(name) = caller {
        out.extend_from_slice(b"the container inside \"");
        out.extend_from_slice(name);
        out.extend_from_slice(b"\" is a smaller service locator that ");
    } else {
        out.extend_from_slice(b"the current service locator ");
    }
    if count == 0 {
        out.extend_from_slice(b"is empty...");
        return out;
    }

    out.extend_from_slice(b"only knows about the ");
    for (i, key) in keys.enumerate() {
        if i > 0 {
            if i + 1 == count {
                out.extend_from_slice(b" and ");
            } else {
                out.extend_from_slice(b", ");
            }
        }
        out.push(b'"');
        match key {
            Key::Name(name) => out.extend_from_slice(name),
            Key::Index(index) => push_index(&mut out, index),
        }
        out.push(b'"');
    }
    out.extend_from_slice(if count == 1 {
        b" service."
    } else {
        b" services."
    });
    out
}

#[cfg(test)]
mod tests {
    use super::{Key::*, Selection::*, message, prefix_nullable, select};

    #[test]
    fn empty_and_single_service_descriptions() {
        assert_eq!(
            message(b"x", None, [].into_iter()),
            b"Service \"x\" not found: the current service locator is empty..."
        );
        assert_eq!(message(b"%s",Some(b"Cart"),[Index(i64::MIN)].into_iter()), b"Service \"%s\" not found: the container inside \"Cart\" is a smaller service locator that only knows about the \"-9223372036854775808\" service.");
    }

    #[test]
    fn service_names_use_their_original_bytes_and_order() {
        let keys = [Name(b"a\0\xff"), Index(12), Name(b"01")];
        assert_eq!(message(b"y",None,keys.into_iter()), b"Service \"y\" not found: the current service locator only knows about the \"a\0\xff\", \"12\" and \"01\" services.");
    }

    #[test]
    fn missing_is_checked_before_recursion() {
        assert_eq!(
            Scoped,
            select::<u8>(None, || panic!("unexpected guard read"))
        );
    }

    #[test]
    fn a_live_factory_must_be_invoked_every_time() {
        assert_eq!(Invoke(0), select(Some(0), || None));
        assert_eq!(Invoke(1), select(Some(1), || None));
    }

    #[test]
    fn null_guards_keep_php_assignment_semantics() {
        assert_eq!(Scoped, select(Some(1), || Some(false)));
        assert_eq!(Cycle, select(Some(1), || Some(true)));
    }

    #[test]
    fn nullable_types_get_exactly_one_prefix() {
        assert!(!prefix_nullable(b"int", false));
        assert!(!prefix_nullable(b"?int", true));
        for formatted in [
            b"null".as_slice(),
            b"mixed",
            b"int|string|null",
            b"(A&B)|null",
        ] {
            assert!(prefix_nullable(formatted, true));
        }
    }
}
