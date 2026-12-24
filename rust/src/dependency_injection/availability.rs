//! Container availability reads exactly one alias and never creates a service.

#[inline]
pub(crate) fn available<'a, K: ?Sized>(
    id: &'a K,
    alias: Option<&'a K>,
    initialized_only: bool,
    is_container: impl FnOnce(&K) -> bool,
    stored: impl FnOnce(&K) -> bool,
    declared: impl FnOnce(&K) -> bool,
) -> bool {
    let target = alias.unwrap_or(id);
    if initialized_only {
        return !is_container(target) && stored(target);
    }
    stored(target) || is_container(target) || declared(target)
}

#[cfg(test)]
mod tests {
    use super::available;

    #[test]
    fn one_alias_takes_precedence_over_the_requested_service() {
        for initialized in [false, true] {
            assert!(!available(
                "old",
                Some("new"),
                initialized,
                |_| false,
                |id| id == "old",
                |id| id == "old"
            ));
            assert!(available(
                "old",
                Some("new"),
                initialized,
                |_| false,
                |id| id == "new",
                |_| unreachable!()
            ));
        }
    }

    #[test]
    fn the_container_is_available_but_never_initialized() {
        let own = |id: &str| id == "service_container";
        assert!(available(
            "self",
            Some("service_container"),
            false,
            own,
            |_| false,
            |_| unreachable!()
        ));
        assert!(!available(
            "service_container",
            None,
            true,
            own,
            |_| unreachable!(),
            |_| unreachable!()
        ));
    }

    #[test]
    fn a_declaration_does_not_initialize_the_service() {
        assert!(available(
            "service",
            None,
            false,
            |_| false,
            |_| false,
            |_| true
        ));
        assert!(!available(
            "service",
            None,
            true,
            |_| false,
            |_| false,
            |_| unreachable!()
        ));
    }
}
