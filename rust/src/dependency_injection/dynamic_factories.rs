//! Emit a complete dynamic call. Local variables use the two-item PHP
//! callable syntax. Services and mapped definitions use a method call.

use super::constructor_arguments::Arguments;
use super::instance_statements::Tail;
use super::{instance_expressions, object_factories};

const LOCAL: i64 = 1 << 17;
const LOCAL_JOIN: i64 = 1 << 18;
const OBJECT: i64 = 1 << 19;
const OBJECT_JOIN: i64 = 1 << 20;
const INLINE: i64 = 1 << 26;
const INLINE_JOIN: i64 = 1 << 27;
pub(super) const RESET_JOIN: i64 = 1 << 28;

pub(super) fn available(
    missing: i64,
    mut builtin: impl FnMut(&'static str, &'static str) -> bool,
) -> bool {
    if missing & (LOCAL | LOCAL_JOIN | OBJECT | OBJECT_JOIN | INLINE | INLINE_JOIN | RESET_JOIN)
        == 0
    {
        return true;
    }
    builtin(
        r"symfony\component\dependencyinjection\dumper\preg_match",
        "preg_match",
    ) && builtin(
        r"symfony\component\dependencyinjection\dumper\sprintf",
        "sprintf",
    ) && (missing & (LOCAL | INLINE) == 0
        || builtin(
            r"symfony\component\dependencyinjection\dumper\str_starts_with",
            "str_starts_with",
        ))
        && (missing & (LOCAL_JOIN | OBJECT_JOIN | INLINE_JOIN | RESET_JOIN) == 0
            || builtin(
                r"symfony\component\dependencyinjection\dumper\implode",
                "implode",
            ))
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub(super) enum Call {
    Factory,
    Pair,
    Invoke,
}

pub(super) fn begin(
    out: &mut Arguments,
    prefix: &[u8],
    local: Option<&[u8]>,
    method: &[u8],
    has_args: bool,
    receiver: impl FnOnce(&mut Arguments) -> Option<()>,
) -> Option<Tail> {
    if !instance_expressions::valid_method(method) {
        return None;
    }
    let tail = Tail::prepare(out, prefix)?;
    if local.is_some() {
        out.sites |= LOCAL;
        if has_args {
            out.sites |= LOCAL_JOIN;
        }
    } else {
        out.sites |= OBJECT;
        if has_args {
            out.sites |= OBJECT_JOIN;
        }
    }
    out.raw(prefix)?;
    if let Some(name) = local {
        out.raw(b"[$")?;
        out.raw(name)?;
        out.raw(b", '")?;
        out.raw(method)?;
        out.raw(b"'](")?;
    } else {
        receiver(out)?;
        object_factories::open(out, method)?;
    }
    Some(tail)
}

/// PHP uses a method call only for a constructor expression. Any other
/// receiver expression is the first element of an array callable.
pub(super) fn inline(
    out: &mut Arguments,
    prefix: &[u8],
    method: &[u8],
    constructor: bool,
    has_args: bool,
    receiver: impl FnOnce(&mut Arguments) -> Option<()>,
) -> Option<Tail> {
    if !instance_expressions::valid_method(method) {
        return None;
    }
    let tail = Tail::prepare(out, prefix)?;
    out.raw(prefix)?;
    out.raw(if constructor { b"(" } else { b"[" })?;
    receiver(out)?;
    // addNewInstance binds the outer sites before calling dumpValue.
    // Leave new inner bindings to the recursive PHP call itself.
    if out.missing() & !super::instance_statements::TAIL != 0 {
        return None;
    }
    if constructor {
        out.sites |= INLINE;
        if has_args {
            out.sites |= INLINE_JOIN;
        }
        out.raw(b")")?;
        object_factories::open(out, method)?;
    } else {
        out.sites |= LOCAL;
        if has_args {
            out.sites |= LOCAL_JOIN;
        }
        out.raw(b", '")?;
        out.raw(method)?;
        out.raw(b"'](")?;
    }
    Some(tail)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn constructor_receivers_bind_their_own_join() {
        let mut first = Arguments::with_bindings(LOCAL | LOCAL_JOIN | OBJECT | OBJECT_JOIN);
        inline(&mut first, b"", b"get", true, false, |o| o.raw(b"new X()")).unwrap();
        assert_eq!(first.missing(), INLINE);
        assert!(!available(first.missing(), |_, name| name != "str_starts_with"));
        assert!(available(first.missing(), |_, name| name != "implode"));
        let mut next = Arguments::with_bindings(first.sites);
        inline(&mut next, b"", b"get", true, true, |o| o.raw(b"new X()")).unwrap();
        assert_eq!(next.missing(), INLINE_JOIN);
        assert!(!available(next.missing(), |_, name| name != "implode"));
    }

    #[test]
    fn only_constructors_use_direct_method_syntax() {
        let mut out = Arguments::default();
        let tail = inline(&mut out, b"return (", b"load", false, true, |o| {
            inline(o, b"", b"shop", true, false, |o| o.raw(br"new \Store(7)"))?.finish(o)
        })
        .unwrap();
        out.name(b"id").unwrap();
        out.integer(42).unwrap();
        tail.finish(&mut out).unwrap();
        assert_eq!(
            out.bytes,
            b"return ([(new \\Store(7))->shop(), 'load'](id: 42));\n"
        );
    }

    #[test]
    fn do_not_bind_an_unseen_nested_site_from_the_parent() {
        let mut out = Arguments::with_bindings(0);
        assert!(inline(&mut out, b"", b"make", true, false, |o| o.integer(1)).is_none());
        assert_eq!(out.sites & INLINE, 0);
        assert!(
            inline(
                &mut out,
                b"",
                b"wrong-name",
                true,
                false,
                |_| unreachable!()
            )
            .is_none()
        );
    }

    #[test]
    fn a_new_return_prefix_can_wrap_an_already_bound_receiver() {
        let mut out = Arguments::with_bindings(INLINE);
        inline(&mut out, b"return ((", b"get", true, false, |o| {
            o.raw(b"new X()")
        })
        .unwrap()
        .finish(&mut out)
        .unwrap();
        assert_eq!(out.missing(), super::super::instance_statements::TAIL);
    }

    #[test]
    fn reset_joins_are_distinct_from_both_factory_joins() {
        assert!(!available(RESET_JOIN, |_, name| name != "implode"));
        assert!(available(RESET_JOIN, |_, name| name != "str_starts_with"));
    }

    #[test]
    fn local_arrays_keep_the_variable_bytes_and_method_quotes() {
        let mut out = Arguments::default();
        let tail = begin(
            &mut out,
            b"return ((",
            Some(b"x\xff"),
            b"read",
            true,
            |_| unreachable!(),
        )
        .unwrap();
        out.integer(-7).unwrap();
        tail.finish(&mut out).unwrap();
        assert_eq!(out.bytes, b"return (([$x\xff, 'read'](-7)));\n");
    }

    #[test]
    fn services_use_the_resolved_receiver_before_parameters() {
        let mut out = Arguments::default();
        begin(&mut out, b"0", None, b"build", false, |o| {
            o.service(b"$container")
        })
        .unwrap()
        .finish(&mut out)
        .unwrap();
        assert_eq!(out.bytes, b"0$container->build()");
        assert!(begin(&mut out, b"", None, b"get", false, |_| None).is_none());
    }

    #[test]
    fn object_and_variable_joins_are_independent() {
        let mut seen = 0;
        for local in [None, Some(b"v" as &[u8])] {
            let mut empty = Arguments::with_bindings(seen);
            begin(&mut empty, b"", local, b"f", false, |o| o.raw(b"$v")).unwrap();
            assert_ne!(empty.missing(), 0);
            assert!(available(empty.missing(), |_, name| name != "implode"));
            seen |= empty.sites;
            let mut call = Arguments::with_bindings(seen);
            begin(&mut call, b"", local, b"f", true, |o| o.raw(b"$v")).unwrap();
            assert!(!available(call.missing(), |_, name| name != "implode"));
            seen |= call.sites;
        }
    }

    #[test]
    fn validate_the_method_before_inspecting_a_service() {
        for method in [b"" as &[u8], b"2wrong", b"bad-name", b"missing\n", b"x'y"] {
            let mut out = Arguments::default();
            assert!(begin(&mut out, b"", None, method, false, |_| unreachable!()).is_none());
            assert!(out.bytes.is_empty());
        }
    }
}
