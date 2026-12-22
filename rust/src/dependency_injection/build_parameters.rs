//! Names are PHP byte strings. Only a leading ASCII dot marks a build parameter.

pub(super) fn select<'a, T: 'a>(
    entries: &'a [T],
    key: impl Fn(&'a T) -> Option<&'a [u8]> + 'a,
) -> impl Iterator<Item = &'a T> {
    entries
        .iter()
        .filter(move |entry| key(entry).is_some_and(|name| name.first() == Some(&b'.')))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_first_byte_counts() {
        let names: &[&[u8]] = &[b"plain", b".", b"abc.def", b"", b"..", b" .", b".build"];
        let matches: Vec<_> = select(names, |name| Some(*name)).copied().collect();
        assert_eq!(matches, [names[1], names[4], names[6]]);
    }

    #[test]
    fn accepts_binary_names_and_skips_integer_keys() {
        let names = [
            None,
            Some(b".\0\xff".as_slice()),
            Some(b"\xff.x"),
            Some(b".\xff"),
        ];
        assert_eq!(
            select(&names, |name| *name).copied().collect::<Vec<_>>(),
            [names[1], names[3]]
        );
    }

    #[test]
    fn keeps_registration_order_and_values() {
        let entries = [(".z", 8), ("live", 1), (".a", 4), (".Z", 9)];
        let ids: Vec<_> = select(&entries, |(key, _)| Some(key.as_bytes()))
            .map(|(_, id)| *id)
            .collect();
        assert_eq!(ids, [8, 4, 9]);
    }

    #[test]
    fn empty_input_and_no_matches() {
        assert!(select::<u8>(&[], |_| None).next().is_none());
        assert!(select(&[0; 256], |_| Some(b"runtime")).next().is_none());
    }
}
