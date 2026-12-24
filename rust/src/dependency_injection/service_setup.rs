//! Service setup statements share a single bounded buffer with the argument
//! renderer. A failed traversal discards every line in the batch.
use super::constructor_arguments::Arguments;

pub(super) const METHOD: i64 = 64;

pub(super) fn receiver(out: &mut Arguments, variable: &[u8]) -> Option<()> {
    out.raw(b"$")?;
    out.raw(variable)?;
    out.raw(b"->")
}

pub(super) fn property(out: &mut Arguments, variable: &[u8], name: &[u8]) -> Option<()> {
    out.raw(b"        ")?;
    receiver(out, variable)?;
    out.raw(name)?;
    out.raw(b" = ")
}

pub(super) fn method(
    out: &mut Arguments,
    variable: &[u8],
    name: &[u8],
    wither: bool,
) -> Option<()> {
    out.sites |= METHOD;
    out.raw(b"        ")?;
    if wither {
        out.raw(b"$")?;
        out.raw(variable)?;
        out.raw(b" = ")?;
    }
    receiver(out, variable)?;
    out.raw(name)?;
    out.raw(b"(")
}

pub(super) fn configure(
    out: &mut Arguments,
    variable: &[u8],
    method: &[u8],
    is_static: bool,
) -> Option<()> {
    out.raw(if is_static { b"::" } else { b"->" })?;
    out.raw(method)?;
    out.raw(b"($")?;
    out.raw(variable)?;
    out.raw(b");\n")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn property_names_and_values_stay_in_order() {
        let mut out = Arguments::default();
        property(&mut out, b"a", b"count").unwrap();
        out.integer(-2).unwrap();
        out.raw(b";\n").unwrap();
        property(&mut out, b"a", b"v\xff\0").unwrap();
        out.raw(b"NULL;\n").unwrap();
        assert_eq!(
            out.bytes,
            b"        $a->count = -2;\n        $a->v\xff\0 = NULL;\n"
        );
    }

    #[test]
    fn only_withers_replace_the_receiver() {
        let mut out = Arguments::default();
        method(&mut out, b"item", b"load", false).unwrap();
        out.raw(b");\n").unwrap();
        method(&mut out, b"item", b"withId", true).unwrap();
        out.name(b"key").unwrap();
        out.integer(4).unwrap();
        out.raw(b");\n").unwrap();
        assert_eq!(
            out.bytes,
            b"        $item->load();\n        $item = $item->withId(key: 4);\n"
        );
    }

    #[test]
    fn configurator_receives_the_actual_service_variable() {
        let mut out = Arguments::default();
        out.raw(br"        \Shop\Setup").unwrap();
        configure(&mut out, b"item", b"apply", true).unwrap();
        out.raw(b"        $target").unwrap();
        configure(&mut out, b"instance", b"ready", false).unwrap();
        assert_eq!(
            out.bytes,
            b"        \\Shop\\Setup::apply($item);\n        $target->ready($instance);\n"
        );
    }

    #[test]
    fn a_long_variable_counts_twice_in_a_wither() {
        let mut out = Arguments::default();
        assert!(method(&mut out, &vec![b'a'; 1 << 19], b"withId", true).is_none());
    }
}
