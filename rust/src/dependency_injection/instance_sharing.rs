//! Choose where the constructor or factory result goes. A wither can
//! replace the object during setup, so it cannot be published here.

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum Assignment {
    Return,
    Local,
    ReturnShared,
    LocalShared,
}

impl Assignment {
    pub(super) fn select(
        shared: bool,
        single_use: bool,
        wither: bool,
        circular: bool,
        simple: bool,
    ) -> Self {
        match (shared && !single_use && !wither, simple, circular) {
            (true, true, false) => Self::ReturnShared,
            (true, _, _) => Self::LocalShared,
            (false, true, _) => Self::Return,
            (false, false, _) => Self::Local,
        }
    }

    pub(super) fn shared(self) -> bool {
        matches!(self, Self::LocalShared | Self::ReturnShared)
    }

    pub(super) fn parts(self) -> (&'static [u8], &'static [u8]) {
        match self {
            Self::Return => (b"        return ", b""),
            Self::ReturnShared => (b"        return ", b" = "),
            Self::Local | Self::LocalShared => (b"        $instance = ", b""),
        }
    }
}

/// A reentrant factory may have published a different instance during
/// construction. Keep that instance, otherwise publish the new one.
pub(super) fn guard(slot: &[u8], simple: bool) -> Option<Vec<u8>> {
    if slot.len() > super::service_blocks::LIMIT / 4 {
        return None;
    }
    let mut code = Vec::new();
    code.try_reserve(128 + slot.len() * 3).ok()?;
    code.extend_from_slice(b"\n        if (isset(");
    code.extend_from_slice(slot);
    code.extend_from_slice(b")) {\n            return ");
    code.extend_from_slice(slot);
    code.extend_from_slice(b";\n        }\n\n        ");
    if simple {
        code.extend_from_slice(b"return ");
    }
    code.extend_from_slice(slot);
    code.extend_from_slice(b" = $instance;\n");
    Some(code)
}

#[cfg(test)]
mod tests {
    use super::Assignment::*;
    use super::*;

    #[test]
    fn a_shared_constructor_can_return_directly_only_without_a_cycle() {
        assert_eq!(
            Assignment::select(true, false, false, false, true),
            ReturnShared
        );
        assert_eq!(
            Assignment::select(true, false, false, true, true),
            LocalShared
        );
        assert_eq!(
            Assignment::select(true, false, false, false, false),
            LocalShared
        );
        assert_eq!(
            Assignment::select(true, false, false, true, false),
            LocalShared
        );
        assert!(LocalShared.shared());
        assert!(ReturnShared.shared());
    }

    #[test]
    fn withers_and_private_single_use_services_defer_publication() {
        for (shared, single, wither) in [
            (false, false, false),
            (true, true, false),
            (true, false, true),
        ] {
            for circular in [true, false] {
                assert_eq!(
                    Assignment::select(shared, single, wither, circular, true),
                    Return
                );
                assert_eq!(
                    Assignment::select(shared, single, wither, circular, false),
                    Local
                );
            }
        }
        assert!(!Local.shared());
        assert!(!Return.shared());
    }

    #[test]
    fn only_a_shared_return_embeds_the_slot() {
        assert_eq!(ReturnShared.parts().1, b" = ");
        assert_eq!(Return.parts().1, b"");
        assert_eq!(Local.parts(), LocalShared.parts());
        assert_eq!(Local.parts().0, b"        $instance = ");
    }

    #[test]
    fn reentry_reuses_the_exact_exported_slot() {
        assert_eq!(guard(b"slot", true).unwrap(),
            b"\n        if (isset(slot)) {\n            return slot;\n        }\n\n        return slot = $instance;\n");
        assert!(
            guard(b"x\xff", false)
                .unwrap()
                .ends_with(b"\n        x\xff = $instance;\n")
        );
        assert!(guard(&vec![0; super::super::service_blocks::LIMIT / 4 + 1], true).is_none());
    }
}
