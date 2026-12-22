//! Special cases in PhpDumper::addNewInstance. Preserve the discarded
//! argument's PHP binding sites as well as those of the final expression.

use super::constructor_arguments::{ARRAY, Arguments, SEARCH, TEXT};
use super::instance_statements::{self, Tail};

const CURRENT: i64 = 1 << 14;
const CALLABLE: i64 = 1 << 15;
const SPLIT: i64 = 1 << 16;

pub(super) fn available(
    missing: i64,
    mut builtin: impl FnMut(&'static str, &'static str) -> bool,
) -> bool {
    (missing & CURRENT == 0
        || builtin(
            r"symfony\component\dependencyinjection\dumper\array_keys",
            "array_keys",
        ))
        && (missing & CALLABLE == 0
            || builtin(
                r"symfony\component\dependencyinjection\dumper\str_contains",
                "str_contains",
            ))
        && (missing & SPLIT == 0
            || builtin(
                r"symfony\component\dependencyinjection\dumper\explode",
                "explode",
            ))
}

/// The caller has already established that both arrays are lists and that
/// no parameter can replace the outer list while dumping the arguments.
pub(super) fn current(
    out: &mut Arguments,
    prefix: &[u8],
    emit: impl FnOnce(&mut Arguments) -> Option<()>,
) -> Option<()> {
    out.sites |= CURRENT | ARRAY | SEARCH;
    let tail = Tail::prepare(out, prefix)?;
    out.raw(prefix)?;
    emit(out)?;
    tail.close(out)
}

/// A list with any other length still calls the PHP function.
pub(super) fn current_call(out: &mut Arguments, prefix: &[u8], saved: &[u8]) -> Option<Tail> {
    out.sites |= CURRENT;
    instance_statements::begin_function(out, prefix, saved, true)
}

pub(super) enum Callable<'a> {
    Function,
    Static(&'a [u8]),
    Pair(&'a [u8]),
}

impl<'a> Callable<'a> {
    /// Only split a string callable. A two-item list already contains its
    /// receiver and method, and does not execute explode() in PHP.
    pub(super) fn parse(name: &'a [u8]) -> Option<(&'a [u8], Self)> {
        if name.len() > 4096
            || name.starts_with(b"@=")
            || memchr::memchr2(b'%', b'/', name).is_some()
        {
            return None;
        }
        if let Some(pos) = memchr::memmem::find(name, b"::") {
            Some((&name[..pos], Self::Static(&name[pos + 2..])))
        } else {
            Some((name, Self::Function))
        }
    }

    pub(super) fn render(self, out: &mut Arguments, prefix: &[u8], literal: &[u8]) -> Option<()> {
        out.sites |= TEXT;
        let method = match self {
            Self::Function => {
                out.sites |= CALLABLE;
                None
            }
            Self::Static(name) => {
                out.sites |= CALLABLE | SPLIT;
                Some(name)
            }
            Self::Pair(name) => {
                out.sites |= ARRAY | SEARCH;
                Some(name)
            }
        };
        let tail = if let Some(method) = method {
            instance_statements::begin(out, prefix, literal, Some(method), true)?
        } else {
            instance_statements::begin_function(out, prefix, literal, true)?
        };
        out.raw(b"...")?;
        tail.finish(out)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn single_element_uses_the_value_without_a_call() {
        for (prefix, expected) in [
            (b"" as &[u8], b"7" as &[u8]),
            (b"0", b"07"),
            (b"return ((", b"return ((7));\n"),
            (b"$x = ", b"$x = 7;\n"),
        ] {
            let mut out = Arguments::default();
            current(&mut out, prefix, |out| out.integer(7)).unwrap();
            assert_eq!(out.bytes, expected);
        }
        assert!(current(&mut Arguments::default(), b")", |_| Some(())).is_none());
        assert!(current(&mut Arguments::default(), b"", |_| None).is_none());
    }

    #[test]
    fn ordinary_current_keeps_the_argument_list() {
        let mut out = Arguments::default();
        let tail = current_call(&mut out, b"return ", b"'current'").unwrap();
        out.raw(b"[7, 8]").unwrap();
        tail.finish(&mut out).unwrap();
        assert_eq!(out.bytes, b"return \\current([7, 8]);\n");
        assert!(!available(out.sites, |_, name| name != "array_keys"));
    }

    #[test]
    fn callable_strings_and_lists_emit_first_class_callables() {
        for (raw, literal, expected) in [
            (
                b"strval" as &[u8],
                b"'strval'" as &[u8],
                br"\strval(...)" as &[u8],
            ),
            (
                br"Shop\Item::load",
                br"'Shop\\Item'",
                br"\Shop\Item::load(...)",
            ),
            (b"f\xff", b"'f\xff'", b"\\f\xff(...)"),
        ] {
            let mut out = Arguments::default();
            let (_, target) = Callable::parse(raw).unwrap();
            target.render(&mut out, b"", literal).unwrap();
            assert_eq!(out.bytes, expected);
        }
        let mut out = Arguments::default();
        Callable::Pair(b"load")
            .render(&mut out, b"return (", br"'Shop\\Item'")
            .unwrap();
        assert_eq!(out.bytes, b"return (\\Shop\\Item::load(...));\n");
    }

    #[test]
    fn a_string_split_binds_independently_of_a_pair_or_function() {
        let mut out = Arguments::default();
        Callable::Pair(b"load")
            .render(&mut out, b"", b"'Item'")
            .unwrap();
        assert!(available(out.sites, |_, name| name != "explode"));
        Callable::Function.render(&mut out, b"", b"'load'").unwrap();
        assert!(!available(out.sites, |_, name| name != "str_contains"));
        let mut next = Arguments::with_bindings(out.sites);
        Callable::Static(b"load")
            .render(&mut next, b"", b"'Item'")
            .unwrap();
        assert_eq!(next.missing(), SPLIT);
        assert!(!available(next.missing(), |_, name| name != "explode"));
    }

    #[test]
    fn expressions_and_bad_identifiers_delegate() {
        for name in [b"@=service()" as &[u8], b"%method%", b"a/b"] {
            assert!(Callable::parse(name).is_none());
        }
        for name in [b"Item::bad-name" as &[u8], b"Item::", b"Item::a::b"] {
            let (class, call) = Callable::parse(name).unwrap();
            assert_eq!(class, b"Item");
            assert!(
                call.render(&mut Arguments::default(), b"", b"'Item'")
                    .is_none()
            );
        }
    }
}
