//! Resolve one service query against the currently visible entries.
//! An existing public instance wins over an alias with the same name.
#[derive(Debug, PartialEq, Eq)]
pub(crate) enum Selection<'a, K: ?Sized, V: ?Sized> {
    Shared(&'a V),
    Container,
    Factory(&'a K, &'a V),
    Make(&'a K),
    Scoped,
}

#[inline]
pub(crate) fn select<'a, K: ?Sized, V: ?Sized>(
    id: &'a K,
    service: impl Fn(&K) -> Option<&'a V>,
    alias: impl FnOnce(&K) -> Option<&'a K>,
    valid: impl FnOnce(&K) -> bool,
    is_container: impl FnOnce(&K) -> bool,
    factory: impl FnOnce(&K) -> Option<&'a V>,
) -> Selection<'a, K, V> {
    if let Some(instance) = service(id) {
        return Selection::Shared(instance);
    }
    after_miss(id, service, alias, valid, is_container, factory)
}

// Preloaded calls can finish the direct read without even touching the
// remaining maps. Both entry points share the one-alias rule after a miss.
#[inline]
pub(crate) fn after_miss<'a, K: ?Sized, V: ?Sized>(
    id: &'a K,
    service: impl Fn(&K) -> Option<&'a V>,
    alias: impl FnOnce(&K) -> Option<&'a K>,
    valid: impl FnOnce(&K) -> bool,
    is_container: impl FnOnce(&K) -> bool,
    factory: impl FnOnce(&K) -> Option<&'a V>,
) -> Selection<'a, K, V> {
    let target = if let Some(name) = alias(id) {
        if !valid(name) {
            return Selection::Scoped;
        }
        if let Some(instance) = service(name) {
            return Selection::Shared(instance);
        }
        name
    } else {
        id
    };
    if is_container(target) {
        Selection::Container
    } else if let Some(create) = factory(target) {
        Selection::Factory(target, create)
    } else {
        Selection::Make(target)
    }
}

#[cfg(test)]
mod tests {
    use super::{Selection::*, select};

    #[test]
    fn direct_service_precedes_alias_and_all_later_reads() {
        let instance = String::from("live");
        let result = select(
            "id",
            |_| Some(&instance),
            |_| unreachable!(),
            |_| unreachable!(),
            |_| unreachable!(),
            |_| unreachable!(),
        );
        let Shared(found) = result else {
            panic!("no shared service")
        };
        assert!(std::ptr::eq(found, &instance));
    }

    #[test]
    fn resolve_only_one_alias_and_consult_the_target_service_before_the_container() {
        let instance = 42;
        let result = select(
            "alias",
            |id| (id == "service_container").then_some(&instance),
            |_| Some("service_container"),
            |_| true,
            |_| unreachable!(),
            |_| unreachable!(),
        );
        assert_eq!(Shared(&instance), result);
    }

    #[test]
    fn factory_and_make_receive_the_resolved_name() {
        let factory = 32;
        for (alias, expected) in [
            (None, Make("first")),
            (Some("first"), Make("first")),
            (Some("service_container"), Container),
            (Some("next"), Factory("next", &factory)),
            (Some(""), Make("")),
            (Some("a\0b"), Make("a\0b")),
        ] {
            let result = select(
                "first",
                |_| None,
                |_| alias,
                |_| true,
                |id| id == "service_container",
                |id| (id == "next").then_some(&factory),
            );
            assert_eq!(expected, result);
        }
    }

    #[test]
    fn invalid_alias_requires_scoped_access() {
        let result = select(
            "id",
            |name| {
                assert_eq!(name, "id");
                None::<&str>
            },
            |_| Some("invalid"),
            |_| false,
            |_| unreachable!(),
            |_| unreachable!(),
        );
        assert_eq!(Scoped, result);
    }
}
