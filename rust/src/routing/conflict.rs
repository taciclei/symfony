// Count the prefixes that cannot match. A missing prefix asks the caller
// to use the original scan. Stop at the first possible match, including
// the empty prefix, so the caller can evaluate the full rule in order.
pub(super) fn first_candidate<'a>(
    url: &[u8],
    prefixes: impl IntoIterator<Item = Option<&'a [u8]>>,
) -> Option<usize> {
    let mut skipped = 0;
    for prefix in prefixes {
        if url.starts_with(prefix?) {
            break;
        }
        skipped += 1;
    }
    Some(skipped)
}

#[cfg(test)]
mod tests {
    use super::first_candidate;

    #[test]
    fn keeps_the_first_possible_rule() {
        let prefixes: &[&[u8]] = &[b"/api/v2", b"/app", b"/api", b"/api/v1", b""];
        let index = |url: &[u8]| first_candidate(url, prefixes.iter().copied().map(Some));
        assert_eq!(Some(0), index(b"/api/v2/list"));
        assert_eq!(Some(2), index(b"/api/v1"));
        assert_eq!(Some(4), index(b"/"));
        assert_eq!(Some(4), index(b""));
    }

    #[test]
    fn compares_bytes_without_normalizing() {
        let prefixes: &[&[u8]] = &[b"/n\0", b"/\xff", b"/a"];
        let index = |url: &[u8]| first_candidate(url, prefixes.iter().copied().map(Some));
        assert_eq!(Some(0), index(b"/n\0/end"));
        assert_eq!(Some(1), index(b"/\xff"));
        assert_eq!(Some(3), index(b"/A"));
        assert_eq!(Some(0), first_candidate(b"/a", []));
    }

    #[test]
    fn only_needs_valid_prefixes_up_to_the_first_candidate() {
        let prefixes = [Some(b"/x".as_slice()), None];
        assert_eq!(None, first_candidate(b"/y", prefixes));
        assert_eq!(Some(0), first_candidate(b"/x", prefixes));
    }
}
