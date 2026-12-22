//! Selection is valid only until a PHP hook, exception or class resolution
//! can change the next match. In that case discard the tentative result.

#[derive(Debug, PartialEq, Eq)]
pub(super) enum Decision {
    Include,
    Skip,
    Defer,
}

#[inline]
pub(super) fn select<'a>(
    resources: bool,
    excluded: bool,
    reject_abstract: bool,
    concrete: impl FnOnce() -> bool,
    class: impl FnOnce() -> Option<&'a [u8]>,
) -> Decision {
    use Decision::*;
    if !resources && excluded {
        return Skip;
    }
    if resources != excluded || (reject_abstract && !concrete()) {
        return Defer;
    }
    if resources {
        match class() {
            None | Some(b"" | b"0") => return Defer,
            Some(name) if name.contains(&b'%') => return Defer,
            _ => {}
        }
    }
    Include
}

#[cfg(test)]
mod tests {
    use super::{Decision::*, select};

    #[test]
    fn services_check_exclusion_before_abstractness_and_never_need_a_class() {
        assert_eq!(select(false, true, true, || panic!(), || panic!()), Skip);
        assert_eq!(select(false, false, true, || false, || panic!()), Defer);
        assert_eq!(
            select(false, false, false, || panic!(), || panic!()),
            Include
        );
    }

    #[test]
    fn resources_need_a_marker_and_may_need_reflection() {
        assert_eq!(select(true, false, false, || panic!(), || panic!()), Defer);
        assert_eq!(select(true, true, true, || false, || panic!()), Defer);
        assert_eq!(
            select(true, true, false, || panic!(), || Some(b"Model")),
            Include
        );
    }

    #[test]
    fn only_nonempty_literal_resource_classes_are_ready() {
        let resource = |name: Option<&[u8]>| select(true, true, true, || true, || name);
        for name in [
            None,
            Some(b"".as_slice()),
            Some(b"0"),
            Some(b"%%"),
            Some(b"App\\%type%"),
        ] {
            assert_eq!(resource(name), Defer);
        }
        for name in [b"00".as_slice(), b"App\\Class\xff", b"Model\0"] {
            assert_eq!(resource(Some(name)), Include);
        }
    }
}
