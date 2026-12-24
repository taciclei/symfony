//! Decisions shared by ordinary arrays and lists of configuration prototypes.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Extra {
    Keep,
    Drop,
    Delegate,
}

pub(super) fn extra(ignore: bool, remove: bool) -> Extra {
    match (ignore, remove) {
        (false, _) => Extra::Delegate,
        (true, true) => Extra::Drop,
        (true, false) => Extra::Keep,
    }
}

// A replacement can itself match a later pair. A single lookup would
// silently change chains like null -> false -> "disabled".
pub(super) fn replace<T: Copy>(
    mut value: T,
    pairs: impl IntoIterator<Item = Option<(T, T)>>,
    identical: impl Fn(T, T) -> Option<bool>,
) -> Option<T> {
    for pair in pairs {
        let (from, to) = pair?;
        if identical(value, from)? {
            value = to;
        }
    }
    Some(value)
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Item {
    Original,
    Unwrap,
    Delegate,
}

pub(super) fn keyed(list: bool, has_key: bool, remove: bool, fields: u32, has_value: bool) -> Item {
    match (has_key, remove, fields, has_value) {
        (false, _, _, _) if list => Item::Delegate,
        (false, _, _, _) => Item::Original,
        (true, true, 2, true) | (true, false, 1, true) => Item::Unwrap,
        (true, false, _, _) => Item::Original,
        _ => Item::Delegate,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn unknown_options_require_the_original_diagnostic() {
        for remove in [false, true] {
            assert_eq!(extra(false, remove), Extra::Delegate);
        }
        assert_eq!(extra(true, true), Extra::Drop);
        assert_eq!(extra(true, false), Extra::Keep);
    }

    #[test]
    fn equivalences_are_applied_once_in_order() {
        let pairs = [Some((1, 2)), Some((2, 3)), Some((3, 1))];
        assert_eq!(replace(1, pairs, |a, b| Some(a == b)), Some(1));
        assert_eq!(replace(3, pairs, |a, b| Some(a == b)), Some(1));
        assert_eq!(replace(4, pairs, |a, b| Some(a == b)), Some(4));
    }

    #[test]
    fn unsupported_comparisons_cancel_the_whole_walk() {
        assert_eq!(replace(1, [Some((1, 2)), None], |a, b| Some(a == b)), None);
        assert_eq!(replace(1, [Some((1, 2))], |_, _| None), None);
    }

    #[test]
    fn maps_can_keep_the_outer_key_but_lists_need_an_attribute() {
        assert_eq!(keyed(false, false, true, 1, true), Item::Original);
        assert_eq!(keyed(true, false, true, 1, true), Item::Delegate);
    }

    #[test]
    fn only_a_solitary_value_field_collapses() {
        assert_eq!(keyed(true, true, true, 2, true), Item::Unwrap);
        assert_eq!(keyed(true, true, false, 1, true), Item::Unwrap);
        assert_eq!(keyed(true, true, false, 2, true), Item::Original);
        assert_eq!(keyed(true, true, true, 2, false), Item::Delegate);
        assert_eq!(keyed(true, true, true, 3, true), Item::Delegate);
    }
}
