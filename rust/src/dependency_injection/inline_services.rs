//! Decide whether a service can be embedded in its consumer. The caller
//! applies connections in order before looking up a shared consumer.
#[derive(Clone, Copy)]
pub(super) struct Service {
    pub blocked: bool,
    pub shared: bool,
    pub public: bool,
    pub same: bool,
}

impl Service {
    pub(super) fn keep(self) -> bool {
        self.blocked || self.shared && (self.public || self.same)
    }
}

#[derive(Debug, PartialEq)]
pub(super) enum Action<T> {
    Inline,
    Keep,
    Revisit,
    CheckOwner(T),
}

/// A repeated edge from one source still has a single consumer. A factory
/// owned by another service cannot be duplicated across those occurrences.
pub(super) fn decide<'a, T: Copy>(
    service: Service,
    target: T,
    count: Option<usize>,
    mut edge: impl FnMut(usize) -> Option<(&'a [u8], T, bool)>,
    mut connect: impl FnMut(T),
    factory_uses_service: impl FnOnce() -> Option<bool>,
) -> Option<Action<T>> {
    use Action::*;
    if service.keep() {
        return Some(Keep);
    }
    let Some(count) = count else {
        return Some(if service.shared { Keep } else { Inline });
    };
    if service.shared {
        connect(target);
    }
    let mut first = None;
    let mut multiple = false;
    for i in 0..count {
        let (name, source, deferred) = edge(i)?;
        connect(source);
        if deferred {
            if !service.shared {
                connect(target);
            }
            return Some(Keep);
        }
        if service.shared {
            let (owner, _) = first.get_or_insert((name, source));
            multiple |= *owner != name;
        }
    }
    if !service.shared {
        return Some(Inline);
    }
    match first {
        Some((_, owner)) if !multiple => {
            if count > 1 && factory_uses_service()? {
                Some(Keep)
            } else {
                Some(CheckOwner(owner))
            }
        }
        _ => Some(Revisit),
    }
}

#[cfg(test)]
mod tests {
    use super::{Action::*, *};

    fn service(shared: bool) -> Service {
        Service {
            blocked: false,
            shared,
            public: false,
            same: false,
        }
    }

    #[test]
    fn public_and_self_protect_only_shared_targets() {
        for flag in 0..8 {
            for shared in [false, true] {
                let item = Service {
                    blocked: flag & 1 != 0,
                    public: flag & 2 != 0,
                    same: flag & 4 != 0,
                    shared,
                };
                assert_eq!(item.keep(), flag & 1 != 0 || shared && flag != 0);
            }
        }
    }

    #[test]
    fn deferred_edges_stop_at_the_first_weak_or_lazy_use() {
        for shared in [true, false] {
            let mut connected = Vec::new();
            let result = decide(
                service(shared),
                9,
                Some(3),
                |i| {
                    assert!(i < 2);
                    Some((b"owner", i, i == 1))
                },
                |s| connected.push(s),
                || panic!(),
            );
            assert_eq!(result, Some(Keep));
            assert_eq!(
                connected,
                if shared { vec![9, 0, 1] } else { vec![0, 1, 9] }
            );
        }
    }

    #[test]
    fn repeated_owner_only_blocks_service_factories() {
        for uses_service in [false, true] {
            let result = decide(
                service(true),
                0,
                Some(2),
                |i| Some((b"controller", i + 1, false)),
                |_| {},
                || Some(uses_service),
            );
            assert_eq!(
                result,
                Some(if uses_service { Keep } else { CheckOwner(1) })
            );
        }
        let result = decide(
            service(true),
            0,
            Some(2),
            |i| Some(([b"01", b"10"][i], i, false)),
            |_| {},
            || panic!(),
        );
        assert_eq!(result, Some(Revisit));
    }

    #[test]
    fn absent_nodes_and_empty_edges_are_distinct() {
        for (shared, count, expected) in [
            (true, None, Keep),
            (true, Some(0), Revisit),
            (false, None, Inline),
            (false, Some(0), Inline),
        ] {
            assert_eq!(
                decide(service(shared), 0, count, |_| panic!(), |_| {}, || panic!()),
                Some(expected)
            );
        }
    }

    #[test]
    fn unsupported_edges_or_factories_cancel_the_plan() {
        assert_eq!(
            decide(service(true), 0, Some(1), |_| None, |_| {}, || panic!()),
            None
        );
        assert_eq!(
            decide(
                service(true),
                0,
                Some(2),
                |_| Some((b"consumer", 1, false)),
                |_| {},
                || None
            ),
            None
        );
    }
}
