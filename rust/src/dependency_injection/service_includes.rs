//! Render an ordered set of already exported PHP file expressions.
//! The shared loader and inline proxies publish their new file keys only
//! after the entire block has been produced.

use super::service_blocks::LIMIT;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Mode {
    Service,
    Proxy,
    InlineProxy,
    Hot,
    HotProxy,
}

impl Mode {
    pub fn parse(name: &[u8]) -> Option<Self> {
        Some(match name {
            b"service" => Self::Service,
            b"proxy" => Self::Proxy,
            b"inline_proxy" => Self::InlineProxy,
            b"hot" => Self::Hot,
            b"hot_proxy" => Self::HotProxy,
            _ => return None,
        })
    }

    pub fn hot(self) -> bool {
        matches!(self, Self::Hot | Self::HotProxy)
    }

    pub fn publish(self) -> bool {
        self.hot() || self == Self::InlineProxy
    }
}

// An empty hot path with a separate proxy file is common in split containers.
// Send the literal straight to Zend without building a temporary buffer.
pub(super) const PROXY_ONLY: &[u8] =
    b"\n        $this->privates['service_container'] = static function ($container) {\n            include_once __DIR__.'/proxy-classes.php';\n        };\n";

const OPEN: &[u8] =
    b"\n        $this->privates['service_container'] = static function ($container) {";
const CLOSE: &[u8] = b"\n        };\n";
const PROXIES: &[u8] = b"__DIR__.'/proxy-classes.php'";

/// With one new file Zend can concatenate the three slices directly.
pub(super) fn single(mode: Mode, file: &[u8]) -> Option<(&'static [u8], &'static [u8])> {
    let (before, after): (&[u8], &[u8]) = match mode {
        Mode::Service => (b"        include_once ", b";\n"),
        Mode::Proxy | Mode::InlineProxy => (b"include_once ", b";\n"),
        Mode::Hot | Mode::HotProxy => {
            let before = &PROXY_ONLY[..OPEN.len() + b"\n            include_once ".len()];
            let after: &[u8] = if mode == Mode::HotProxy {
                b";\n            include_once __DIR__.'/proxy-classes.php';\n        };\n"
            } else {
                b";\n        };\n"
            };
            (before, after)
        }
    };
    (file.len() <= LIMIT - before.len() - after.len()).then_some((before, after))
}

pub(super) fn render<'a>(
    mode: Mode,
    files: impl Iterator<Item = Option<&'a [u8]>>,
    count: usize,
) -> Option<Vec<u8>> {
    let mut code = Vec::new();
    let (prefix, suffix): (&[u8], &[u8]) = match mode {
        Mode::Service => (b"        include_once ", b";\n"),
        Mode::Proxy | Mode::InlineProxy => (b"include_once ", b";\n"),
        Mode::Hot | Mode::HotProxy => (b"\n            include_once ", b";"),
    };
    let mut add = |file: &[u8]| {
        let open = code.is_empty() && mode.hot();
        let extra = prefix.len() + suffix.len() + if open { OPEN.len() } else { 0 };
        let len = file.len().checked_add(extra)?;
        if len > LIMIT - code.len() {
            return None;
        }
        if code.is_empty() {
            let remaining =
                (file.len() + prefix.len() + suffix.len()) * count.saturating_sub(1).min(15);
            let tail = if mode.hot() { CLOSE.len() } else { 0 }
                + if mode == Mode::HotProxy {
                    prefix.len() + PROXIES.len() + suffix.len()
                } else {
                    0
                };
            code.try_reserve((len + remaining + tail).min(LIMIT)).ok()?;
        }
        if open {
            code.extend_from_slice(OPEN);
        }
        code.extend_from_slice(prefix);
        code.extend_from_slice(file);
        code.extend_from_slice(suffix);
        Some(())
    };
    for file in files {
        add(file?)?;
    }
    if mode == Mode::HotProxy {
        add(PROXIES)?;
    }
    if mode.hot() && !code.is_empty() {
        if code.len() + CLOSE.len() > LIMIT {
            return None;
        }
        code.extend_from_slice(CLOSE);
    }
    Some(code)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn service_and_proxy_indentation_and_binary_paths() {
        let names = [Some(b"'a\0\xff'".as_slice()), Some(b"0")];
        assert_eq!(
            render(Mode::Service, names.into_iter(), 2).unwrap(),
            b"        include_once 'a\0\xff';\n        include_once 0;\n"
        );
        for mode in [Mode::Proxy, Mode::InlineProxy] {
            assert_eq!(
                render(mode, names.into_iter(), 2).unwrap(),
                b"include_once 'a\0\xff';\ninclude_once 0;\n"
            );
        }
        assert!(!Mode::Proxy.publish());
        assert!(Mode::InlineProxy.publish());
    }

    #[test]
    fn the_loader_is_empty_unless_it_has_work() {
        assert!(render(Mode::Hot, std::iter::empty(), 0).unwrap().is_empty());
        let expected = b"\n        $this->privates['service_container'] = static function ($container) {\n            include_once __DIR__.'/proxy-classes.php';\n        };\n";
        assert_eq!(
            render(Mode::HotProxy, std::iter::empty(), 0).unwrap(),
            expected
        );
        assert_eq!(PROXY_ONLY, expected);
        let files = [Some(b"__DIR__.'/parent.php'".as_slice())];
        assert_eq!(
            render(Mode::HotProxy, files.into_iter(), 1).unwrap(),
            [
                OPEN,
                b"\n            include_once __DIR__.'/parent.php';",
                &expected[OPEN.len()..]
            ]
            .concat()
        );
    }

    #[test]
    fn direct_output_matches_the_full_writer() {
        for mode in [
            Mode::Service,
            Mode::Proxy,
            Mode::InlineProxy,
            Mode::Hot,
            Mode::HotProxy,
        ] {
            for file in [b"".as_slice(), b"0", b"__DIR__.'/a\0\xff'"] {
                let (before, after) = single(mode, file).unwrap();
                let batch = render(mode, std::iter::once(Some(file)), 1).unwrap();
                assert_eq!([before, file, after].concat(), batch);
            }
        }
    }

    #[test]
    fn reject_incomplete_batches_and_limit_the_entire_output() {
        assert!(Mode::parse(b"other").is_none());
        let files = [Some(b"prefix".as_slice()), None];
        assert!(render(Mode::InlineProxy, files.into_iter(), 2).is_none());
        let file = vec![b'x'; LIMIT - OPEN.len() - 27];
        assert!(render(Mode::Hot, std::iter::once(Some(file.as_slice())), 1).is_none());
    }
}
