//! Service visibility for ContainerBuilder and the tables emitted by PhpDumper.
//! The caller supplies the existing order, including PHP's sort for removed IDs.

#[derive(Clone, Copy)]
pub(super) enum Table {
    Synthetic,
    Private,
}

impl Table {
    pub(super) fn includes(self, flags: u8, id: &[u8]) -> Option<bool> {
        // Reading flags must succeed even on a hidden ID. Application
        // definitions still receive isSynthetic() or isPublic() in PHP.
        const SYNTHETIC: u8 = 1;
        const PUBLIC: u8 = 2;
        if flags > (SYNTHETIC | PUBLIC) {
            return None;
        }
        Some(match self {
            Self::Synthetic => flags & SYNTHETIC != 0 && id != b"service_container",
            Self::Private => flags & PUBLIC == 0 && !id.starts_with(b"."),
        })
    }
}

/// The builder skips hidden IDs *before* invoking isPrivate(). Unlike
/// PhpDumper, this also applies to aliases and integer keys.
pub(super) fn removed(id: Option<&[u8]>, public: impl FnOnce() -> i32) -> Option<bool> {
    if id.is_some_and(|id| id.starts_with(b".")) {
        return Some(false);
    }
    match public() {
        0 => Some(true),
        1 => Some(false),
        _ => None,
    }
}

/// ContainerBuilder::ANONYMOUS_ID_REGEXP under the C locale. IDs with
/// line breaks that need exporting use the original PHP exporter.
pub(super) fn anonymous(id: &[u8]) -> bool {
    let Some(bytes) = id.strip_prefix(b".") else {
        return false;
    };
    let digits = bytes.iter().take_while(|b| b.is_ascii_digit()).count();
    if digits == 0 || bytes.get(digits) != Some(&b'_') {
        return false;
    }
    let Some((stem, tail)) = bytes[digits + 1..].split_last_chunk::<8>() else {
        return false;
    };
    !stem.contains(&b'~')
        && tail[0] == b'~'
        && tail[1..]
            .iter()
            .all(|&b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_'))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn builder_skips_hidden_services_before_reading_visibility() {
        assert_eq!(removed(Some(b".hidden"), || panic!()), Some(false));
        assert_eq!(removed(Some(b"visible"), || -1), None);
        assert_eq!(removed(Some(b""), || 0), Some(true));
        assert_eq!(removed(Some(b"0.1"), || 1), Some(false));
    }

    #[test]
    fn numeric_ids_have_no_hidden_prefix() {
        assert_eq!(removed(None, || 0), Some(true));
        assert_eq!(removed(None, || 1), Some(false));
        assert_eq!(removed(None, || -1), None);
    }

    #[test]
    fn synthetic_and_private_are_independent() {
        assert_eq!(Table::Synthetic.includes(1, b"external"), Some(true));
        assert_eq!(Table::Private.includes(1, b"external"), Some(true));
        assert_eq!(Table::Private.includes(3, b"external"), Some(false));
        assert_eq!(Table::Private.includes(0, b".hidden"), Some(false));
        assert_eq!(Table::Private.includes(0, b""), Some(true));
        assert_eq!(
            Table::Synthetic.includes(3, b"service_container"),
            Some(false)
        );
        assert_eq!(Table::Synthetic.includes(255, b"service_container"), None);
        assert_eq!(Table::Private.includes(255, b".hidden"), None);
    }

    #[test]
    fn anonymous_ids_require_the_exact_suffix() {
        for value in [".1_~1234567", ".09_a.b~A0_.z9Z", ".123_a b~xyz...."] {
            assert!(anonymous(value.as_bytes()), "{value}");
        }
        for value in [
            "",
            ".",
            "._~1234567",
            ".0~1234567",
            ".9_a~b~1234567",
            ".9_x~123456",
            ".9_a~12345678",
            ".9_x~123-abc",
            "9_x~1234567",
        ] {
            assert!(!anonymous(value.as_bytes()), "{value}");
        }
    }
}
