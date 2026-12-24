//! Symfony container field names are byte strings. Visibility prefixes
//! end at the last NUL, even for properties declared by a parent class.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Kind {
    Definition,
    Reference,
    Alias,
    Argument,
}

#[inline]
fn property(key: &[u8]) -> &[u8] {
    match key.iter().rposition(|&b| b == 0) {
        Some(i) => &key[i + 1..],
        None => key,
    }
}

impl Kind {
    // The adapter supplies a different predicate for each representation.
    // Compute it before allocating or copying any property name.
    #[inline]
    pub fn field(self, key: &[u8], omit: bool) -> Option<&[u8]> {
        match self {
            Self::Definition => {
                let shared = key == b"shared" || key.ends_with(b"\0shared");
                if omit != shared {
                    return None;
                }
                Some(if shared { b"shared" } else { property(key) })
            }
            Self::Reference => {
                let name = property(key);
                (!omit || name != b"invalidBehavior").then_some(name)
            }
            Self::Alias | Self::Argument if omit => None,
            Self::Alias | Self::Argument => Some(property(key)),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::Kind::*;

    #[test]
    fn visibility_and_binary_names() {
        for kind in [Definition, Reference, Alias, Argument] {
            for (key, name) in [
                (&b"\0Parent\0id"[..], &b"id"[..]),
                (b"\0*\0value", b"value"),
                (b"plain", b"plain"),
                (b"a\0b\0\0\xff", b"\xff"),
                (b"end\0", b""),
            ] {
                assert_eq!(kind.field(key, false), Some(name));
            }
        }
    }

    #[test]
    fn sharing_inverts_the_usual_definition_filter() {
        assert_eq!(
            Definition.field(b"\0Parent\0shared", true),
            Some(&b"shared"[..])
        );
        assert_eq!(Definition.field(b"shared", false), None);
        assert_eq!(Definition.field(b"Shared", true), None);
        assert_eq!(
            Definition.field(b"notshared", false),
            Some(&b"notshared"[..])
        );
    }

    #[test]
    fn only_the_default_reference_behavior_is_implicit() {
        assert_eq!(Reference.field(b"\0Base\0invalidBehavior", true), None);
        assert_eq!(Reference.field(b"id", true), Some(&b"id"[..]));
        assert_eq!(
            Reference.field(b"invalidBehavior", false),
            Some(&b"invalidBehavior"[..])
        );
    }

    #[test]
    fn alias_and_argument_filters_apply_to_every_property() {
        for kind in [Alias, Argument] {
            assert_eq!(kind.field(b"\0*\0shared", true), None);
            assert_eq!(kind.field(b"\0*\0shared", false), Some(&b"shared"[..]));
        }
    }
}
