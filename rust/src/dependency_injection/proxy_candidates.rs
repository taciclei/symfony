//! A lazy Closure::fromCallable definition is emitted directly. All other
//! lazy definitions still need their proxy dumper, in iteration order.

/// Only an ordered, zero-based pair can be strictly equal to the PHP literal.
pub(super) fn eligible(lazy: bool, pair: Option<(&[u8], &[u8])>) -> bool {
    lazy && pair != Some((b"Closure", b"fromCallable"))
}

/// Stop before any user code. The caller must revisit later definitions
/// after a proxy dumper or a custom getter has had a chance to change them.
pub(super) fn prefix(decisions: impl Iterator<Item = Option<bool>>) -> Option<usize> {
    let mut skipped = 0;
    for decision in decisions {
        if decision? {
            break;
        }
        skipped += 1;
    }
    Some(skipped)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_lazy_services_need_the_dumper() {
        assert!(!eligible(false, None));
        assert!(!eligible(false, Some((b"Maker", b"create"))));
        assert!(eligible(true, None));
        assert!(eligible(true, Some((b"Maker", b"create"))));
    }

    #[test]
    fn only_the_exact_closure_factory_is_exempt() {
        assert!(!eligible(true, Some((b"Closure", b"fromCallable"))));
        for pair in [
            (b"closure".as_slice(), b"fromCallable".as_slice()),
            (b"Closure", b"fromcallable"),
            (b"\\Closure", b"fromCallable"),
            (b"Closure", b"fromCallable\0"),
            (b"fromCallable", b"Closure"),
        ] {
            assert!(eligible(true, Some(pair)));
        }
    }

    #[test]
    fn empty_and_eager_tables_need_no_callbacks() {
        assert_eq!(prefix(std::iter::empty()), Some(0));
        assert_eq!(prefix([Some(false); 4].into_iter()), Some(4));
    }

    #[test]
    fn stop_on_the_first_callback_or_unknown_definition() {
        for stop in [None, Some(true)] {
            let mut input = [Some(false), stop, Some(false)].into_iter();
            assert_eq!(prefix(input.by_ref()), stop.map(|_| 1));
            assert_eq!(input.len(), 1);
        }
    }
}
