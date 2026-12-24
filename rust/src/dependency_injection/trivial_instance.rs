//! Decide when a private service can be written directly at its use site.
//! The caller supplies checked fields and a bounded walk of argument values.
//! PHP handles dynamic values that may affect later comparisons.

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Decision {
    Inline,
    Factory,
    Inspect,
}

pub(super) fn construction(fields: u16, argument_count: usize) -> Decision {
    const ERRORS: u16 = 1;
    if fields & ERRORS != 0 {
        // An erroneous definition throws when used. Do not evaluate its
        // error messages or walk any constructor arguments here.
        Decision::Inline
    } else if fields != 0 || argument_count > 3 {
        Decision::Factory
    } else if argument_count == 0 {
        Decision::Inline
    } else {
        Decision::Inspect
    }
}

#[derive(Debug, Default)]
pub(super) struct Inspection {
    pub(super) export: bool,
}

impl Inspection {
    /// Integer array keys, including zero, and truthy scalar arguments
    /// use the same PHP export function twice in the original comparison.
    pub(super) fn literal(&mut self) {
        self.export = true;
    }

    pub(super) fn array(&self, count: usize, nested: bool) -> Decision {
        if count == 0 {
            Decision::Inline
        } else if nested || count > 3 {
            Decision::Factory
        } else {
            Decision::Inspect
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn errors_win_before_all_setup_and_argument_checks() {
        for fields in 0..512 {
            assert_eq!(construction(fields | 1, 4), Decision::Inline);
            if fields != 0 && fields & 1 == 0 {
                assert_eq!(construction(fields, 0), Decision::Factory);
            }
        }
    }

    #[test]
    fn only_short_nonempty_argument_lists_need_inspection() {
        assert_eq!(construction(0, 0), Decision::Inline);
        assert_eq!(construction(0, 3), Decision::Inspect);
        assert_eq!(construction(0, 4), Decision::Factory);
    }

    #[test]
    fn empty_nested_arrays_are_falsey() {
        let mut walk = Inspection::default();
        assert_eq!(walk.array(0, true), Decision::Inline);
        assert_eq!(walk.array(1, true), Decision::Factory);
        assert_eq!(walk.array(3, false), Decision::Inspect);
        assert_eq!(walk.array(4, false), Decision::Factory);
        assert!(!walk.export);
        walk.literal();
        assert!(walk.export);
    }
}
