//! Decisions for ArrayNode. PHP retains child dispatch and error construction.

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub(super) enum Xml {
    KeepPlural,
    MoveList,
    Wrap,
}

// An empty array and an array whose cursor is past the end are single items.
pub(super) fn xml(has_plural: bool, numeric_cursor: bool) -> Xml {
    if has_plural {
        Xml::KeepPlural
    } else if numeric_cursor {
        Xml::MoveList
    } else {
        Xml::Wrap
    }
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub(super) struct Merge {
    pub allow_new: bool,
    pub keep_extra: bool,
}

impl Merge {
    // Existing child values always require the child merge. New child
    // arrays also invoke it to apply nested auto-enable rules.
    pub(super) fn assign(self, exists: bool, child: bool, incoming_array: bool) -> bool {
        if exists {
            !child && self.keep_extra
        } else {
            self.allow_new && !(incoming_array && child)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn an_existing_plural_wins_regardless_of_the_cursor() {
        assert_eq!(xml(true, true), Xml::KeepPlural);
        assert_eq!(xml(true, false), Xml::KeepPlural);
    }

    #[test]
    fn only_a_current_integer_key_preserves_a_list() {
        assert_eq!(xml(false, true), Xml::MoveList);
        assert_eq!(xml(false, false), Xml::Wrap);
    }

    #[test]
    fn allow_new_does_not_change_existing_keys() {
        for allow_new in [false, true] {
            for keep_extra in [false, true] {
                let mode = Merge {
                    allow_new,
                    keep_extra,
                };
                assert_eq!(mode.assign(false, false, false), allow_new);
                assert_eq!(mode.assign(true, false, false), keep_extra);
                assert_eq!(mode.assign(true, false, true), keep_extra);
            }
        }
    }

    #[test]
    fn child_arrays_and_conflicts_require_php() {
        let mode = Merge {
            allow_new: true,
            keep_extra: true,
        };
        assert!(!mode.assign(false, true, true));
        assert!(mode.assign(false, true, false));
        assert!(!mode.assign(true, true, true));
        assert!(!mode.assign(true, true, false));
    }
}
