//! Build a complete constructor or factory statement in one buffer.
//! PHP binds each namespace function at its original site on first use.

use super::constructor_arguments::{ARRAY, Arguments, CLASS, EXPORT, ID, TEXT};
use super::{instance_expressions, literal_class};

const CONSTRUCTOR: i64 = 256;
const FACTORY: i64 = 512;
const FACTORY_ARGS: i64 = 1024;
pub(super) const TAIL: i64 = 2048;
const FUNCTION: i64 = 4096;
const FUNCTION_ARGS: i64 = 8192;

pub(super) fn available(
    missing: i64,
    mut builtin: impl FnMut(&'static str, &'static str) -> bool,
) -> bool {
    if !super::dynamic_factories::available(missing, &mut builtin)
        || !super::special_factories::available(missing, &mut builtin)
    {
        return false;
    }
    if missing & TAIL != 0
        && (!builtin(
            r"symfony\component\dependencyinjection\dumper\substr_count",
            "substr_count",
        ) || !builtin(
            r"symfony\component\dependencyinjection\dumper\str_repeat",
            "str_repeat",
        ))
    {
        return false;
    }
    let sites = if missing & (CONSTRUCTOR | FACTORY | FACTORY_ARGS | FUNCTION | FUNCTION_ARGS) != 0
    {
        missing | ARRAY | CLASS | ID | EXPORT | TEXT
    } else {
        missing
    };
    super::dumper_builtins::available(sites, builtin)
}

#[derive(Debug, PartialEq)]
pub(super) struct Tail(Option<usize>);

impl Tail {
    fn parse(prefix: &[u8]) -> Option<Self> {
        if matches!(prefix, b"" | b"0") {
            return Some(Self(None));
        }
        if prefix.len() > 65536 {
            return None;
        }
        // Match substr_count on the entire byte string, including quoted IDs.
        let opens = memchr::memchr_iter(b'(', prefix).count();
        let closes = memchr::memchr_iter(b')', prefix).count();
        let count = opens.checked_sub(closes)?;
        (count <= 4096).then_some(Self(Some(count)))
    }

    pub(super) fn prepare(out: &mut Arguments, prefix: &[u8]) -> Option<Self> {
        let tail = Self::parse(prefix)?;
        if tail.0.is_some() {
            out.sites |= TAIL;
        }
        Some(tail)
    }

    pub(super) fn finish(self, out: &mut Arguments) -> Option<()> {
        out.raw(b")")?;
        self.close(out)
    }

    pub(super) fn close(self, out: &mut Arguments) -> Option<()> {
        if let Some(count) = self.0 {
            out.raw(&[b')'; 4096][..count])?;
            out.raw(b";\n")?;
        }
        Some(())
    }
}

enum Target<'a> {
    Constructor,
    Static(&'a [u8]),
    Function,
}

pub(super) fn begin(
    out: &mut Arguments,
    prefix: &[u8],
    literal: &[u8],
    method: Option<&[u8]>,
    has_args: bool,
) -> Option<Tail> {
    open(
        out,
        prefix,
        literal,
        method.map_or(Target::Constructor, Target::Static),
        has_args,
    )
}

/// After PHP has formatted a constructor or a static call with arguments,
/// reuse just those sites. Argument values have their own binding protocol.
pub(super) fn binding(
    literal: &[u8],
    method: Option<&[u8]>,
    prefix: &[u8],
    builtin: impl FnMut(&'static str, &'static str) -> bool,
) -> Option<i64> {
    let mut out = Arguments::with_bindings(0);
    begin(&mut out, prefix, literal, method, true)?.finish(&mut out)?;
    available(out.sites, builtin).then_some(out.sites)
}

pub(super) fn begin_function(
    out: &mut Arguments,
    prefix: &[u8],
    literal: &[u8],
    has_args: bool,
) -> Option<Tail> {
    open(out, prefix, literal, Target::Function, has_args)
}

fn open(
    out: &mut Arguments,
    prefix: &[u8],
    literal: &[u8],
    target: Target<'_>,
    has_args: bool,
) -> Option<Tail> {
    let tail = Tail::prepare(out, prefix)?;
    let mut fixed = prefix.len() + tail.0.unwrap_or(0);
    match target {
        Target::Constructor => out.sites |= CONSTRUCTOR,
        Target::Static(name) => {
            if !instance_expressions::valid_method(name) {
                return None;
            }
            fixed += name.len();
            out.sites |= FACTORY;
            if has_args {
                out.sites |= FACTORY_ARGS;
            }
        }
        Target::Function => {
            out.sites |= FUNCTION;
            if has_args {
                out.sites |= FUNCTION_ARGS;
            }
        }
    }
    // Missing bindings only need a validation pass. PHP will render the statement.
    if literal.len() > literal_class::MAX_LITERAL {
        return None;
    }
    if out.missing() == 0 {
        out.bytes
            .try_reserve(fixed + literal.len() + if has_args { 96 } else { 16 })
            .ok()?;
    }
    out.raw(prefix)?;
    if matches!(target, Target::Constructor) {
        out.raw(b"new ")?;
    }
    out.qualified_name(literal)?;
    if let Target::Static(name) = target {
        out.raw(b"::")?;
        out.raw(name)?;
    }
    out.raw(b"(")?;
    Some(tail)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn expressions_and_php_false_prefixes_have_no_terminator() {
        for prefix in [b"" as &[u8], b"0"] {
            let mut out = Arguments::default();
            let tail = begin(&mut out, prefix, b"'Book'", None, false).unwrap();
            tail.finish(&mut out).unwrap();
            assert_eq!(out.bytes, [prefix, br"new \Book()"].concat());
            assert_eq!(out.sites, CONSTRUCTOR);
        }
    }

    #[test]
    fn byte_counts_include_quotes_and_unordered_parentheses() {
        let mut out = Arguments::default();
        let tail = begin(
            &mut out,
            b")return ((['('] ",
            br"'Shop\\Book'",
            Some(b"get"),
            true,
        )
        .unwrap();
        out.raw(b"42").unwrap();
        tail.finish(&mut out).unwrap();
        assert_eq!(out.bytes, b")return ((['('] \\Shop\\Book::get(42)));\n");
        assert_eq!(out.sites, TAIL | FACTORY | FACTORY_ARGS);
    }

    #[test]
    fn preserve_factory_join_binding_for_the_first_argument_list() {
        let mut out = Arguments::with_bindings(FACTORY | TAIL);
        let tail = begin(&mut out, b"return ", b"'Store'", Some(b"make"), false).unwrap();
        tail.finish(&mut out).unwrap();
        assert_eq!(out.missing(), 0);
        assert_eq!(out.bytes, b"return \\Store::make();\n");
        let mut out = Arguments::with_bindings(FACTORY | TAIL);
        begin(&mut out, b"return ", b"'Store'", Some(b"make"), true).unwrap();
        assert_eq!(out.missing(), FACTORY_ARGS);
    }

    #[test]
    fn negative_repeats_and_dynamic_calls_stay_in_php() {
        assert_eq!(Tail::parse(b"return )"), None);
        assert_eq!(Tail::parse(&[b'('; 4097]), None);
        assert_eq!(Tail::parse(&[b'x'; 65537]), None);
        assert!(begin(&mut Arguments::default(), b"", b"$class", None, false).is_none());
        assert!(begin(&mut Arguments::default(), b"", b"'A'", Some(b"bad!"), false).is_none());
    }
}

#[cfg(test)]
mod binding_tests {
    use super::*;

    #[test]
    fn reuse_only_the_sites_that_the_first_expression_exercised() {
        for (prefix, tail) in [(b"".as_slice(), 0), (b"0", 0), (b"return (", TAIL)] {
            for (method, expected) in [
                (None, CONSTRUCTOR),
                (Some(b"load".as_slice()), FACTORY | FACTORY_ARGS),
            ] {
                let sites = binding(br"'Shop\\Cart'", method, prefix, |_, _| true).unwrap();
                assert_eq!(sites, expected | tail);
                let mut out = Arguments::with_bindings(sites);
                begin(&mut out, prefix, br"'Shop\\Cart'", method, true).unwrap();
                assert_eq!(0, out.missing());
                out.integer(42).unwrap();
                assert_eq!(EXPORT, out.missing());
            }
        }
    }

    #[test]
    fn a_namespace_override_only_blocks_the_sites_that_use_it() {
        for function in [
            "str_repeat",
            "substr_count",
            "implode",
            "var_export",
            "preg_match",
            "sprintf",
        ] {
            let available = |_: &str, global: &str| global != function;
            assert_eq!(None, binding(b"'A'", None, b"return ", available));
            assert_eq!(
                matches!(function, "str_repeat" | "substr_count"),
                binding(b"'A'", None, b"", available).is_some()
            );
        }
    }

    #[test]
    fn invalid_class_method_or_tail_never_grants_a_binding() {
        assert_eq!(None, binding(b"'A-B'", None, b"", |_, _| true));
        assert_eq!(None, binding(b"'A'", Some(b"create!"), b"", |_, _| true));
        assert_eq!(None, binding(b"'A'", None, b")", |_, _| true));
    }
}
