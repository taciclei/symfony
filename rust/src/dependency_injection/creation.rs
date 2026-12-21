//! Select the construction source while the container owns all three maps.
//! An occupied loading slot needs PHP's circular reference or reference-write
//! semantics. No declaration is inspected until that check is complete.

#[derive(Debug, PartialEq, Eq)]
pub(crate) enum Source<'a, T: ?Sized> {
    Occupied,
    Unavailable,
    File,
    Method(&'a T),
}

#[inline]
pub(crate) fn source<'a, T: ?Sized>(
    occupied: bool,
    ignore_uninitialized: bool,
    has_file: impl FnOnce() -> bool,
    method: impl FnOnce() -> Option<&'a T>,
) -> Source<'a, T> {
    if occupied {
        Source::Occupied
    } else if ignore_uninitialized {
        Source::Unavailable
    } else if has_file() {
        Source::File
    } else if let Some(name) = method() {
        Source::Method(name)
    } else {
        Source::Unavailable
    }
}

#[cfg(test)]
mod tests {
    use super::{Source::*, source};

    #[test]
    fn loading_takes_priority_even_when_initialization_is_disabled() {
        for skip in [false, true] {
            assert_eq!(
                Occupied,
                source::<str>(true, skip, || unreachable!(), || unreachable!())
            );
        }
    }

    #[test]
    fn skipping_initialization_does_not_read_plain_declaration_maps() {
        assert_eq!(
            Unavailable,
            source::<str>(false, true, || unreachable!(), || unreachable!())
        );
    }

    #[test]
    fn file_selection_never_reads_the_method_map() {
        assert_eq!(
            File,
            source::<str>(false, false, || true, || unreachable!())
        );
    }

    #[test]
    fn a_file_miss_keeps_the_exact_method_name_or_reports_absence() {
        for name in ["", "lazy", "a\0b"] {
            assert_eq!(Method(name), source(false, false, || false, || Some(name)));
        }
        assert_eq!(Unavailable, source::<str>(false, false, || false, || None));
    }
}
