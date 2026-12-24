//! Render ordinary service expressions using the dumper's existing names.
//! The PHP dumper allocates new names and evaluates user-defined methods.

use super::container_maps::quoted;

pub(super) const UNINITIALIZED: i64 = 4;
const EXCEPTION: i64 = 1;

pub(super) enum Call<'a> {
    Missing(Option<i64>),
    Synthetic(Option<i64>),
    Uninitialized,
    Factory { method: &'a [u8], file: bool },
}

#[derive(Clone, Copy)]
pub(super) struct Service {
    pub(super) public: bool,
    pub(super) shared: bool,
    pub(super) single_use: bool,
}

impl Service {
    pub(super) fn stored(self) -> bool {
        self.shared && !self.single_use
    }

    pub(super) fn render(self, id: &[u8], call: Call<'_>) -> Option<Vec<u8>> {
        let mut out = Vec::new();
        out.try_reserve(id.len().checked_mul(4)?.checked_add(192)?)
            .ok()?;
        if self.stored() {
            out.extend_from_slice(if self.public {
                b"($container->services["
            } else {
                b"($container->privates["
            });
            quoted(&mut out, id)?;
            out.extend_from_slice(b"] ?? ");
        }
        match call {
            Call::Missing(_) | Call::Synthetic(_) => {
                out.extend_from_slice(b"$container->get(");
                quoted(&mut out, id)?;
                match call {
                    Call::Missing(Some(mode)) if mode > EXCEPTION => {
                        out.extend_from_slice(b", ContainerInterface::NULL_ON_INVALID_REFERENCE");
                    }
                    Call::Synthetic(Some(mode)) => {
                        out.extend_from_slice(b", ");
                        out.extend_from_slice(mode.to_string().as_bytes());
                    }
                    _ => (),
                }
                out.push(b')');
            }
            Call::Uninitialized => out.extend_from_slice(b"null"),
            Call::Factory { method, file } => {
                out.try_reserve(method.len()).ok()?;
                if !self.shared {
                    out.extend_from_slice(b"(isset(");
                    let start = out.len();
                    out.extend_from_slice(b"$container->factories");
                    if !self.public {
                        out.extend_from_slice(b"['service_container']");
                    }
                    out.push(b'[');
                    quoted(&mut out, id)?;
                    out.push(b']');
                    let end = out.len();
                    out.extend_from_slice(b") ? ");
                    out.extend_from_within(start..end);
                    out.extend_from_slice(b"($container) : ");
                }
                if file {
                    out.extend_from_slice(b"$container->load('");
                    out.extend_from_slice(method);
                    out.extend_from_slice(b"')");
                } else {
                    out.extend_from_slice(b"self::");
                    out.extend_from_slice(method);
                    out.extend_from_slice(b"($container)");
                }
                if !self.shared {
                    out.push(b')');
                }
            }
        }
        if self.stored() {
            out.push(b')');
        }
        Some(out)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const PUBLIC: Service = Service {
        public: true,
        shared: true,
        single_use: false,
    };
    const PRIVATE: Service = Service {
        public: false,
        ..PUBLIC
    };

    #[test]
    fn missing_services_collapse_optional_modes() {
        let required = b"($container->services['a'] ?? $container->get('a'))";
        for mode in [None, Some(-1), Some(0), Some(1)] {
            assert_eq!(PUBLIC.render(b"a", Call::Missing(mode)).unwrap(), required);
        }
        for mode in [2, 3, i64::MAX] {
            assert_eq!(PUBLIC.render(b"a", Call::Missing(Some(mode))).unwrap(),
                b"($container->services['a'] ?? $container->get('a', ContainerInterface::NULL_ON_INVALID_REFERENCE))");
        }
    }

    #[test]
    fn synthetic_references_keep_the_original_behavior() {
        assert_eq!(
            PRIVATE
                .render(b"app", Call::Synthetic(Some(UNINITIALIZED)))
                .unwrap(),
            b"($container->privates['app'] ?? $container->get('app', 4))"
        );
        let service = Service {
            single_use: true,
            ..PRIVATE
        };
        assert_eq!(
            service.render(b"app", Call::Synthetic(None)).unwrap(),
            b"$container->get('app')"
        );
        assert!(!service.stored());
    }

    #[test]
    fn a_private_factory_can_override_loading_the_file() {
        let service = Service {
            shared: false,
            ..PRIVATE
        };
        let call = Call::Factory {
            method: b"getAService",
            file: true,
        };
        assert_eq!(service.render(b"a", call).unwrap(),
            b"(isset($container->factories['service_container']['a']) ? $container->factories['service_container']['a']($container) : $container->load('getAService'))");
        let call = Call::Factory {
            method: b"getAService",
            file: false,
        };
        assert_eq!(
            PUBLIC.render(b"a", call).unwrap(),
            b"($container->services['a'] ?? self::getAService($container))"
        );
    }

    #[test]
    fn identifiers_are_php_byte_strings() {
        assert_eq!(
            PUBLIC.render(b"a'\\\xff", Call::Uninitialized).unwrap(),
            b"($container->services['a\\'\\\\\xff'] ?? null)"
        );
        assert!(PUBLIC.render(b"multi\nline", Call::Uninitialized).is_none());
        assert!(PUBLIC.render(b"a\0b", Call::Uninitialized).is_none());
    }
}
