//! Determine how the first variable contributes to a compiled route's static prefix.

pub(super) enum Prefix {
    Empty,
    Text,
    Separator,
    Joined,
}

pub(super) fn select(
    has_text: bool,
    separator: &[u8],
    has_default: impl FnOnce() -> Option<bool>,
) -> Option<Prefix> {
    if !has_text {
        return Some(
            if has_default()? || separator == b"/" || separator.is_empty() {
                Prefix::Empty
            } else {
                Prefix::Separator
            },
        );
    }
    if separator == b"/" || has_default()? || separator.is_empty() {
        return Some(Prefix::Text);
    }
    Some(Prefix::Joined)
}

#[cfg(test)]
mod tests {
    use super::{Prefix, select};

    #[test]
    fn leading_variable_checks_the_default_even_for_a_slash() {
        assert!(select(false, b"/", || None).is_none());
        assert!(matches!(
            select(false, b"/", || Some(false)),
            Some(Prefix::Empty)
        ));
        assert!(matches!(
            select(false, b".", || Some(false)),
            Some(Prefix::Separator)
        ));
        assert!(matches!(
            select(false, b".", || Some(true)),
            Some(Prefix::Empty)
        ));
    }

    #[test]
    fn text_followed_by_a_slash_skips_default_lookup() {
        assert!(matches!(
            select(true, b"/", || panic!("unexpected lookup")),
            Some(Prefix::Text)
        ));
    }

    #[test]
    fn join_only_a_required_nonempty_separator() {
        assert!(matches!(
            select(true, b".", || Some(false)),
            Some(Prefix::Joined)
        ));
        assert!(matches!(
            select(true, b".", || Some(true)),
            Some(Prefix::Text)
        ));
        assert!(matches!(
            select(true, b"", || Some(false)),
            Some(Prefix::Text)
        ));
        assert!(select(true, b"", || None).is_none());
    }
}
