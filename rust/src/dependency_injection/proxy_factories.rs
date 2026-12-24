//! Render factories for loaded classes and derive short wrapper names from
//! the same salt, canonical class and interface list used by the PHP dumper.
use super::service_blocks::LIMIT;

pub(super) const CLASSIFY: i64 = 1;
pub(super) const EXPORT: i64 = 2;
pub(super) const TRIM: i64 = 4;
pub(super) const NAME: i64 = 8;

/// The built-in proxy tag is a list of interface names. Reproduce the
/// serialized bytes only for that shape. Any other value stays in PHP.
pub(super) fn generated_name<'a>(
    declared: &[u8],
    class: &[u8],
    salt: &[u8],
    interfaces: impl ExactSizeIterator<Item = Option<&'a [u8]>>,
    hash: impl FnOnce(&[u8]) -> u64,
) -> Option<Vec<u8>> {
    if declared.len() > 4096
        || salt.len() > 4096
        || class.len() > 4096
        || memchr::memchr2(0, b'\n', declared).is_some()
        || interfaces.len() > 64
    {
        return None;
    }
    let mut key = Vec::with_capacity(salt.len() + class.len() + 96);
    key.extend_from_slice(salt);
    key.push(b'+');
    key.extend_from_slice(class);
    key.extend_from_slice(b"+a:");
    let mut number = itoa::Buffer::new();
    key.extend_from_slice(number.format(interfaces.len()).as_bytes());
    key.extend_from_slice(b":{");
    for (index, interface) in interfaces.enumerate() {
        let value = interface?;
        if value.len() > 4096 {
            return None;
        }
        key.extend_from_slice(b"i:");
        key.extend_from_slice(number.format(index).as_bytes());
        key.extend_from_slice(b";a:1:{s:9:\"interface\";s:");
        key.extend_from_slice(number.format(value.len()).as_bytes());
        key.extend_from_slice(b":\"");
        key.extend_from_slice(value);
        key.extend_from_slice(b"\";}");
    }
    key.push(b'}');
    let bits = hash(&key);
    let short = declared.rsplit(|&c| c == b'\\').next()?;
    let mut name = Vec::with_capacity(short.len() + 12);
    name.extend_from_slice(short);
    name.extend_from_slice(b"Proxy");
    for pos in (0..7).rev() {
        let digit = b"0123456789abcdef"[((bits >> (4 * pos)) & 15) as usize];
        name.push(if pos == 6 {
            digit.to_ascii_uppercase()
        } else {
            digit
        });
    }
    Some(name)
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Kind {
    Ghost,
    Proxy,
    Wrapper,
    Generated,
}

pub(super) struct Factory<'a> {
    id: &'a [u8],
    class: &'a [u8],
    code: &'a [u8],
    kind: Kind,
    public: Option<bool>,
}

impl<'a> Factory<'a> {
    pub(super) fn plan(
        id: &'a [u8],
        declared: &[u8],
        class: &'a [u8],
        code: &'a [u8],
        public: Option<bool>,
        generated: bool,
    ) -> Option<Self> {
        if class.len() > 4096 || id.len() > 4096 || code.len() > LIMIT {
            return None;
        }
        let kind = if memchr::memmem::find(code, b"$proxy").is_some() {
            Kind::Ghost
        } else if generated {
            Kind::Generated
        } else if declared.strip_prefix(b"\\").unwrap_or(declared) == class {
            Kind::Proxy
        } else {
            Kind::Wrapper
        };
        Some(Self {
            id,
            class,
            code,
            kind,
            public,
        })
    }

    pub(super) fn needs_name(&self) -> bool {
        self.kind == Kind::Generated
    }

    pub(super) fn sites(&self) -> i64 {
        CLASSIFY
            | if self.public.is_some() { EXPORT } else { 0 }
            | if self.kind != Kind::Ghost { TRIM } else { 0 }
            | if self.needs_name() { NAME } else { 0 }
    }

    pub(super) fn render(&self, generated: Option<&[u8]>) -> Option<Vec<u8>> {
        let class = if self.needs_name() {
            generated?
        } else {
            self.class
        };
        // The largest expansion is PHP's concatenation for a NUL byte.
        let capacity = self.code.len() + class.len() * 2 + self.id.len() * 12 + 256;
        let mut out = Vec::new();
        out.try_reserve(capacity.min(LIMIT)).ok()?;
        out.extend_from_slice(b"        if (true === $lazyLoad) {\n            return ");
        if let Some(public) = self.public {
            out.extend_from_slice(if public {
                b"$container->services['"
            } else {
                b"$container->privates['"
            });
            let mut start = 0;
            for index in memchr::memchr3_iter(0, b'\'', b'\\', self.id) {
                out.extend_from_slice(&self.id[start..index]);
                match self.id[index] {
                    0 => out.extend_from_slice(br#"' . "\0" . '"#),
                    byte => out.extend_from_slice(&[b'\\', byte]),
                }
                start = index + 1;
            }
            out.extend_from_slice(&self.id[start..]);
            out.extend_from_slice(b"'] = ");
        }
        let tail: &[u8] = match self.kind {
            Kind::Ghost | Kind::Proxy => {
                out.extend_from_slice(b"new \\ReflectionClass('");
                out.extend_from_slice(class);
                if self.kind == Kind::Ghost {
                    out.extend_from_slice(
                        b"')->newLazyGhost(static function ($proxy) use ($container) { ",
                    );
                    b"; });\n        }\n\n"
                } else {
                    out.extend_from_slice(b"')->newLazyProxy(static fn () => ");
                    b");\n        }\n\n"
                }
            }
            Kind::Wrapper | Kind::Generated => {
                out.extend_from_slice(b"$container->createProxy('");
                out.extend_from_slice(class);
                out.extend_from_slice(b"', static fn () => \\");
                out.extend_from_slice(class);
                out.extend_from_slice(b"::createLazyProxy(static fn () => ");
                b"));\n        }\n\n"
            }
        };
        if out.len() + self.code.len() + tail.len() > LIMIT {
            return None;
        }
        out.extend_from_slice(self.code);
        out.extend_from_slice(tail);
        Some(out)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_ghost_precedes_proxy_class_generation() {
        let plan = Factory::plan(
            b"cart",
            br"\Shop\Cart",
            br"Shop\Cart",
            b"make($proxy)",
            Some(true),
            true,
        )
        .unwrap();
        assert_eq!(plan.sites(), CLASSIFY | EXPORT);
        assert_eq!(plan.render(None).unwrap(),b"        if (true === $lazyLoad) {\n            return $container->services['cart'] = new \\ReflectionClass('Shop\\Cart')->newLazyGhost(static function ($proxy) use ($container) { make($proxy); });\n        }\n\n");
    }

    #[test]
    fn a_leading_separator_is_not_an_alias() {
        let direct = Factory::plan(b"", br"\Page", b"Page", b"x()", None, false).unwrap();
        assert_eq!(direct.sites(), CLASSIFY | TRIM);
        assert_eq!(direct.render(None).unwrap(), b"        if (true === $lazyLoad) {\n            return new \\ReflectionClass('Page')->newLazyProxy(static fn () => x());\n        }\n\n");
        let alias = Factory::plan(b"", b"page", b"Page", b"x()", None, false).unwrap();
        assert_eq!(alias.render(None).unwrap(),b"        if (true === $lazyLoad) {\n            return $container->createProxy('Page', static fn () => \\Page::createLazyProxy(static fn () => x()));\n        }\n\n");
    }

    #[test]
    fn a_private_slot_uses_var_export_even_for_binary_ids() {
        let plan = Factory::plan(b"a'\0\\\n\xff", b"A", b"A", b"x", Some(false), true).unwrap();
        assert_eq!(plan.sites(), CLASSIFY | EXPORT | TRIM | NAME);
        assert_eq!(plan.render(None), None);
        assert_eq!(plan.render(Some(b"B")).unwrap(),b"        if (true === $lazyLoad) {\n            return $container->privates['a\\'' . \"\\0\" . '\\\\\n\xff'] = $container->createProxy('B', static fn () => \\B::createLazyProxy(static fn () => x));\n        }\n\n");
    }

    #[test]
    fn proxy_suffix_uses_the_serialized_interface_list_in_order() {
        let name = generated_name(
            br"\Shop\Page",
            br"Shop\Page",
            b"salt",
            [Some(&b"A"[..]), Some(&b"B\0\xff"[..])].into_iter(),
            |bytes| {
                assert_eq!(bytes,b"salt+Shop\\Page+a:2:{i:0;a:1:{s:9:\"interface\";s:1:\"A\";}i:1;a:1:{s:9:\"interface\";s:3:\"B\0\xff\";}}");
                0xfabcd012
            },
        );
        assert_eq!(name.unwrap(), b"PageProxyAbcd012");
        let empty = generated_name(b"object", b"stdClass", b"", std::iter::empty(), |bytes| {
            assert_eq!(bytes, b"+stdClass+a:0:{}");
            35
        });
        assert_eq!(empty.unwrap(), b"objectProxy0000023");
    }

    #[test]
    fn unhandled_tag_shapes_never_reach_the_hash() {
        let no_hash = |_: &[u8]| panic!("unsupported input");
        assert_eq!(
            generated_name(b"A", b"A", b"", [None].into_iter(), no_hash),
            None
        );
        assert_eq!(
            generated_name(b"A", b"A", b"", [Some(&b"I"[..]); 65].into_iter(), no_hash),
            None
        );
        assert_eq!(
            generated_name(b"A\nB", b"A", b"", std::iter::empty(), no_hash),
            None
        );
    }

    #[test]
    fn output_limit_includes_the_wrapper_and_slot() {
        let emit =
            |code: &[u8]| Factory::plan(b"key", b"X", b"X", code, Some(false), false)?.render(None);
        let len = LIMIT - emit(b"").unwrap().len();
        assert_eq!(emit(&vec![b'a'; len]).unwrap().len(), LIMIT);
        assert_eq!(emit(&vec![b'a'; len + 1]), None);
        assert!(Factory::plan(&[b'k'; 4097], b"X", b"X", b"", None, false).is_none());
    }
}
