//! Select an argument from a compact map emitted by PhpDumper. Inspect a
//! registry only after confirming the factory is Container::getService.

#[derive(Debug, Eq, PartialEq)]
pub(super) enum Row<'a, T> {
    Inline(&'a T),
    Invoke(&'a [T]),
    Scoped,
}

#[inline]
pub(super) fn row<T>(values: &[T]) -> Row<'_, T> {
    match values {
        [value] => Row::Inline(value),
        [_, _, ..] => Row::Invoke(values),
        [] => Row::Scoped,
    }
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Registry {
    Public,
    Private,
    Unshared,
}

#[derive(Debug, Eq, PartialEq)]
pub(super) enum Target<T> {
    Container,
    Shared(T),
    Absent,
    Invoke,
}

#[inline(always)]
pub(super) fn resolve<T>(
    registry: Registry,
    container: bool,
    error: bool,
    method: bool,
    existing: impl FnOnce(Registry) -> Option<T>,
) -> Target<T> {
    if container {
        return Target::Container;
    }
    if error {
        return Target::Invoke;
    }
    if registry != Registry::Unshared
        && let Some(value) = existing(registry)
    {
        return Target::Shared(value);
    }
    if method {
        Target::Invoke
    } else {
        Target::Absent
    }
}

#[cfg(test)]
mod tests {
    use super::{Registry::*, Row, Target::*, resolve, row};

    #[test]
    fn one_argument_is_a_value_even_when_null() {
        assert_eq!(Row::Inline(&None), row(&[None::<u8>]));
        assert_eq!(Row::Scoped, row::<u8>(&[]));
        assert_eq!(Row::Invoke(&[1, 2]), row(&[1, 2]));
    }

    #[test]
    fn identity_precedes_errors_and_errors_precede_registry_reads() {
        let unexpected = |_| -> Option<u8> { panic!("unexpected registry read") };
        assert_eq!(Container, resolve(Public, true, true, true, unexpected));
        assert_eq!(Invoke, resolve(Private, false, true, false, unexpected));
    }

    #[test]
    fn optional_lookups_still_read_shared_values() {
        for registry in [Public, Private] {
            for method in [true, false] {
                assert_eq!(
                    Shared(false),
                    resolve(registry, false, false, method, |key| {
                        assert_eq!(registry, key);
                        Some(false)
                    })
                );
            }
        }
    }

    #[test]
    fn only_declared_misses_need_the_factory() {
        for registry in [Unshared, Public, Private] {
            let absent = |key| {
                assert_ne!(Unshared, key);
                None::<u8>
            };
            assert_eq!(Absent, resolve(registry, false, false, false, absent));
            assert_eq!(Invoke, resolve(registry, false, false, true, absent));
        }
    }
}
