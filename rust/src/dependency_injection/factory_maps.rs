//! Partition ordinary public definitions between methods and separate files.
//! Synthetic services have no generated factory. Deprecated hot services
//! stay in the file map so their deprecation runs on first use.

#[derive(Clone, Copy, PartialEq, Eq)]
pub(super) enum FactoryMap {
    Inline,
    Hot,
    Files,
}

impl FactoryMap {
    pub(super) fn from_mode(mode: u8) -> Option<Self> {
        match mode {
            0 => Some(Self::Inline),
            1 => Some(Self::Hot),
            2 => Some(Self::Files),
            _ => None,
        }
    }

    pub(super) fn selected(self, flags: u8) -> Option<bool> {
        const SYNTHETIC: u8 = 1;
        const PUBLIC: u8 = 2;
        const TAGGED: u8 = 4;
        const DEPRECATED: u8 = 8;
        if flags > 15 {
            return None;
        }
        let hot = flags & (TAGGED | DEPRECATED) == TAGGED;
        Some(
            flags & (SYNTHETIC | PUBLIC) == PUBLIC
                && match self {
                    Self::Inline => true,
                    Self::Hot => hot,
                    Self::Files => !hot,
                },
        )
    }
}

#[cfg(test)]
mod tests {
    use super::FactoryMap::*;

    #[test]
    fn split_maps_partition_every_public_factory() {
        for flags in 0..16 {
            let visible = flags & 3 == 2;
            let method = Hot.selected(flags).unwrap();
            let file = Files.selected(flags).unwrap();
            assert_eq!(Inline.selected(flags), Some(visible));
            assert_eq!(method || file, visible);
            assert!(!(method && file));
        }
    }

    #[test]
    fn a_deprecated_tagged_service_is_cold() {
        assert_eq!(Hot.selected(6), Some(true));
        assert_eq!(Hot.selected(14), Some(false));
        assert_eq!(Files.selected(14), Some(true));
        assert_eq!(Hot.selected(255), None);
    }
}
