//! Decide whether the service id should be tested as a class name.
//! The PHP pass checks parent cycles before asking this question.

pub(super) fn needs_name(synthetic: bool, has_errors: bool, class: Option<&[u8]>) -> bool {
    !synthetic && !has_errors && class.is_none()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_a_missing_class_uses_the_identifier() {
        assert!(needs_name(false, false, None));
        for name in [b"".as_slice(), b"0", b"App\\Controller", b"\0\xff"] {
            assert!(!needs_name(false, false, Some(name)));
        }
    }

    #[test]
    fn synthetic_and_deferred_failures_do_not_autoload() {
        assert!(!needs_name(true, false, None));
        assert!(!needs_name(false, true, None));
        assert!(!needs_name(true, true, None));
    }
}
