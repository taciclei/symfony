//! Attribute configurators receive a concrete PHP reflector. Reflection names
//! are case-sensitive here even though PHP normally resolves classes by name
//! without regard to case.

#[derive(Clone, Copy, Default, Debug, PartialEq, Eq)]
pub(super) struct Targets(u8);

impl Targets {
    const CLASS: u8 = 1;
    const METHOD: u8 = 2;
    const PROPERTY: u8 = 4;
    const PARAMETER: u8 = 8;
    const ALL: u8 = 15;

    /// A lone Reflector includes every target. In a union that name does not
    /// add to the four explicit types, including when the union contains null.
    pub(super) fn from_names<'a>(
        names: impl ExactSizeIterator<Item = Option<&'a [u8]>>,
    ) -> Option<Self> {
        let lone = names.len() == 1;
        let mut mask = 0;
        for name in names {
            mask |= match name? {
                b"Reflector" if lone => Self::ALL,
                b"ReflectionClass" => Self::CLASS,
                b"ReflectionMethod" => Self::METHOD,
                b"ReflectionProperty" => Self::PROPERTY,
                b"ReflectionParameter" => Self::PARAMETER,
                _ => 0,
            };
        }
        Some(Self(mask))
    }

    pub(super) fn bits(self) -> u8 {
        self.0
    }
}

/// The registration pass accepts abstract definitions. The recursive pass
/// inspects abstract services only when the container excluded them.
pub(super) fn accepts(
    automatic: bool,
    recursive: bool,
    abstract_service: bool,
    excluded: bool,
    ignore: bool,
) -> bool {
    automatic && (!recursive || !abstract_service || excluded) && !ignore
}

/// Plan the missing keys without mutating the PHP map. The caller inserts
/// them in reverse order, just like the return path from the PHP recursion.
/// An alias can have its own cache entry before its canonical name.
pub(super) fn lookup<T: Copy, V>(
    requested: T,
    hierarchy: impl Iterator<Item = T>,
    mut same: impl FnMut(T, T) -> bool,
    mut cached: impl FnMut(T) -> Option<V>,
    pending: &mut [T],
) -> Option<(usize, Option<V>)> {
    let mut length = 0;
    let mut last = None;
    for name in std::iter::once(requested).chain(hierarchy) {
        if last.is_some_and(|previous| same(previous, name)) {
            continue;
        }
        if let Some(value) = cached(name) {
            return Some((length, Some(value)));
        }
        *pending.get_mut(length)? = name;
        length += 1;
        last = Some(name);
    }
    Some((length, None))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn targets(types: &[&[u8]]) -> u8 {
        Targets::from_names(types.iter().copied().map(Some))
            .unwrap()
            .bits()
    }

    #[test]
    fn reflector_is_special_only_when_alone() {
        assert_eq!(targets(&[b"Reflector"]), 15);
        assert_eq!(targets(&[b"Reflector", b"ReflectionProperty"]), 4);
        assert_eq!(targets(&[b"Reflector", b"null"]), 0);
        assert_eq!(targets(&[b"reflector"]), 0);
    }

    #[test]
    fn named_types_combine_independently_of_order_and_repetition() {
        let names: &[&[u8]] = &[
            b"ReflectionClass",
            b"ReflectionMethod",
            b"ReflectionProperty",
            b"ReflectionParameter",
        ];
        for value in 0..16 {
            let mut selected: Vec<_> = names
                .iter()
                .enumerate()
                .filter_map(|(i, name)| (value & (1 << i) != 0).then_some(*name))
                .collect();
            selected.reverse();
            selected.extend_from_within(..);
            assert_eq!(targets(&selected), value);
        }
    }

    #[test]
    fn unsupported_names_are_ignored_and_invalid_entries_fall_back() {
        assert_eq!(
            targets(&[
                b"Object",
                b"foo\\ReflectionClass",
                b"ReflectionClass\0",
                b"Reflection\xff"
            ]),
            0
        );
        assert!(
            Targets::from_names([Some(b"ReflectionMethod".as_slice()), None].into_iter()).is_none()
        );
    }

    #[test]
    fn registration_and_recursive_walk_have_distinct_abstract_rules() {
        for flags in 0..32 {
            let auto = flags & 1 != 0;
            let recursive = flags & 2 != 0;
            let abs = flags & 4 != 0;
            let excluded = flags & 8 != 0;
            let ignored = flags & 16 != 0;
            let expected = if !auto || ignored {
                false
            } else if abs && recursive {
                excluded
            } else {
                true
            };
            assert_eq!(accepts(auto, recursive, abs, excluded, ignored), expected);
        }
    }

    #[test]
    fn aliases_and_parents_fill_outward_from_the_first_cached_type() {
        let mut pending = [""; 4];
        let result = lookup(
            "Alias",
            ["Leaf", "Base", "Root"].into_iter(),
            |a, b| a == b,
            |key| matches!(key, "Base" | "Root").then_some(key),
            &mut pending,
        );
        assert_eq!(result, Some((2, Some("Base"))));
        assert_eq!(pending[..2], ["Alias", "Leaf"]);
    }

    #[test]
    fn unknown_ancestors_and_known_empty_entries_are_distinct() {
        let mut pending = [""; 3];
        let path = || ["Leaf", "Base", "Root"].into_iter();
        assert_eq!(
            lookup(
                "Leaf",
                path(),
                |a, b| a == b,
                |_| None::<usize>,
                &mut pending
            ),
            Some((3, None))
        );
        assert_eq!(pending, ["Leaf", "Base", "Root"]);
        assert_eq!(
            lookup(
                "Leaf",
                path(),
                |a, b| a == b,
                |k| (k == "Base").then_some(0),
                &mut pending
            ),
            Some((1, Some(0)))
        );
        assert_eq!(
            lookup(
                "Leaf",
                path(),
                |a, b| a == b,
                |_| None::<usize>,
                &mut pending[..2]
            ),
            None
        );
    }
}
