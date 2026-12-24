//! A locator is local to one definition. Reference IDs are PHP strings
//! and can contain arbitrary bytes. Matching is strict and case sensitive.
pub(super) fn active(locator: &[u8]) -> bool {
    !matches!(locator, b"" | b"0")
}

pub(super) fn positions<'a>(
    count: usize,
    mut reference: impl FnMut(usize) -> Option<Option<&'a [u8]>>,
) -> Option<Vec<usize>> {
    let mut slots = Vec::new();
    for i in 0..count {
        if let Some(
            b"Psr\\Container\\ContainerInterface"
            | b"Symfony\\Contracts\\Service\\ServiceProviderInterface",
        ) = reference(i)?
        {
            slots.push(i);
        }
    }
    Some(slots)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn php_string_truthiness() {
        for id in [b"".as_slice(), b"0"] {
            assert!(!active(id));
        }
        for id in [b"00".as_slice(), b"0\0", b"\xff", b" "] {
            assert!(active(id));
        }
    }

    #[test]
    fn preserve_distinct_occurrences_and_field_order() {
        let psr = b"Psr\\Container\\ContainerInterface".as_slice();
        let service = b"Symfony\\Contracts\\Service\\ServiceProviderInterface".as_slice();
        let ids = [Some(psr), None, Some(service), Some(psr)];
        assert_eq!(positions(ids.len(), |i| Some(ids[i])), Some(vec![0, 2, 3]));
    }

    #[test]
    fn a_similar_name_or_suffix_does_not_match() {
        let ids: [&[u8]; 4] = [
            b"psr\\Container\\ContainerInterface",
            b"Psr\\Container\\ContainerInterface\0",
            b"\\Psr\\Container\\ContainerInterface",
            b"Symfony\\Component\\DependencyInjection\\ContainerInterface",
        ];
        assert_eq!(positions(ids.len(), |i| Some(Some(ids[i]))), Some(vec![]));
    }

    #[test]
    fn callbacks_discard_the_whole_plan() {
        assert_eq!(
            positions(3, |i| match i {
                0 => Some(Some(b"Psr\\Container\\ContainerInterface")),
                1 => None,
                _ => panic!(),
            }),
            None
        );
    }
}
