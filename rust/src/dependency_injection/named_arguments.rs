//! Match service arguments against a reflected PHP signature, in input order.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Key<'a> {
    Position(i64),
    Name(&'a [u8]),
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Target {
    Position(i64),
    Parameter(usize),
    Expand(usize),
}

/// Explicit positions and variadic elements keep their numeric keys. A
/// parameter name is needed when Symfony later restores a gap in the list.
/// Type keys and unknown names still need PHP autoloading or diagnostics.
pub(super) fn target<'a>(
    key: Key<'_>,
    mut names: impl ExactSizeIterator<Item = &'a [u8]>,
    variadic: bool,
    array: bool,
) -> Option<Target> {
    let name = match key {
        Key::Position(index) => return Some(Target::Position(index)),
        Key::Name(key) => key.strip_prefix(b"$")?,
    };
    let count = names.len();
    let index = names.position(|parameter| parameter == name)?;
    if variadic && array && index + 1 == count {
        Some(Target::Expand(index))
    } else {
        Some(Target::Parameter(index))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn lookup(key: Key<'_>, variadic: bool, array: bool) -> Option<Target> {
        target(
            key,
            [b"arg".as_slice(), b"tail"].into_iter(),
            variadic,
            array,
        )
    }

    #[test]
    fn explicit_positions_do_not_need_a_signature() {
        for index in [i64::MIN, -1, 0, 7, i64::MAX] {
            assert_eq!(
                target(Key::Position(index), std::iter::empty(), false, false),
                Some(Target::Position(index))
            );
        }
    }

    #[test]
    fn names_are_exact_and_binary() {
        assert_eq!(
            lookup(Key::Name(b"$arg"), true, true),
            Some(Target::Parameter(0))
        );
        for key in [
            b"arg".as_slice(),
            b"$ARG",
            b"$arg\0",
            b"$$arg",
            b"",
            b"$",
            b"Service",
        ] {
            assert_eq!(lookup(Key::Name(key), false, false), None);
        }
        assert_eq!(
            target(
                Key::Name(b"$\xff"),
                [b"\xff".as_slice()].into_iter(),
                false,
                false
            ),
            Some(Target::Parameter(0))
        );
    }

    #[test]
    fn expand_only_an_array_bound_by_name_to_the_variadic_parameter() {
        assert_eq!(
            lookup(Key::Name(b"$tail"), true, true),
            Some(Target::Expand(1))
        );
        assert_eq!(
            lookup(Key::Position(1), true, true),
            Some(Target::Position(1))
        );
        assert_eq!(
            lookup(Key::Name(b"$tail"), true, false),
            Some(Target::Parameter(1))
        );
        assert_eq!(
            lookup(Key::Name(b"$tail"), false, true),
            Some(Target::Parameter(1))
        );
    }

    #[test]
    fn stop_at_first_match() {
        let names = (0..4).map(|i| {
            assert!(i < 2);
            if i == 0 {
                b"a".as_slice()
            } else {
                b"b".as_slice()
            }
        });
        assert_eq!(
            target(Key::Name(b"$b"), names, true, true),
            Some(Target::Parameter(1))
        );
    }
}
