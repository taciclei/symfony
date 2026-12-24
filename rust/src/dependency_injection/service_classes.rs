//! Prepare the literal class of an eager service in PhpDumper.
//! PHP owns the export cache and binds each namespace call on first use.
use super::{container_maps, literal_class};
use memchr::{memchr2, memchr2_iter};

const CLASS: i64 = 1;
const EXPORT: i64 = 2;
const ENV: i64 = 4;

#[derive(Debug, PartialEq)]
pub(super) enum Plan {
    Bind(i64),
    Cached,
    Export(Vec<u8>),
}

#[cold]
fn available(sites: i64, mut lookup: impl FnMut(&'static str, &'static str) -> bool) -> bool {
    macro_rules! dumper {
        ($name:literal) => {
            lookup(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    // Class validation and doExport each have their own str_contains.
    (sites & (CLASS | EXPORT) == 0 || dumper!("str_contains"))
        && (sites & CLASS == 0
            || (dumper!("str_starts_with")
                && dumper!("preg_match")
                && dumper!("str_replace")
                && dumper!("preg_replace_callback")))
        && (sites & EXPORT == 0 || dumper!("var_export"))
        && (sites & ENV == 0 || lookup(r"symfony\component\dependencyinjection\stripos", "stripos"))
}

pub(super) fn has_env_marker(bytes: &[u8]) -> bool {
    memchr2_iter(b'e', b'E', bytes).any(|i| {
        bytes[i..]
            .get(..4)
            .is_some_and(|s| s.eq_ignore_ascii_case(b"env_"))
    })
}

pub(super) fn prepare(
    name: &[u8],
    cached: Option<&[u8]>,
    bound: i64,
    lookup: impl FnMut(&'static str, &'static str) -> bool,
) -> Option<Plan> {
    if name.is_empty()
        || name.len() > literal_class::MAX_LITERAL
        || memchr2(b'%', b'/', name).is_some()
    {
        return None;
    }
    let mut sites = CLASS;
    let result = if let Some(literal) = cached {
        literal_class::write(literal, |_| {})?;
        Plan::Cached
    } else {
        let mut literal = Vec::with_capacity(2 * name.len() + 2);
        container_maps::quoted(&mut literal, name)?;
        literal_class::write(&literal, |_| {})?;
        sites |= EXPORT;
        // ContainerBuilder inspects the exported bytes, including quotes
        // and doubled backslashes. Preserve every possible env lookup.
        if literal.len() >= 38 {
            if has_env_marker(&literal) {
                return None;
            }
            sites |= ENV;
        }
        Plan::Export(literal)
    };
    let missing = sites & !bound;
    if missing == 0 {
        Some(result)
    } else {
        available(missing, lookup).then_some(Plan::Bind(missing))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn builtin(_: &str, _: &str) -> bool {
        true
    }

    #[test]
    fn export_the_same_literal_including_root_and_binary_bytes() {
        for (name, expected) in [
            (b"Item".as_slice(), b"'Item'".as_slice()),
            (br"\Shop\Item", br"'\\Shop\\Item'"),
            (b"\xffShop\\\x7f_42", b"'\xffShop\\\\\x7f_42'"),
        ] {
            let sites = CLASS | EXPORT;
            assert_eq!(prepare(name, None, 0, builtin), Some(Plan::Bind(sites)));
            assert_eq!(
                prepare(name, None, sites, builtin),
                Some(Plan::Export(expected.to_vec()))
            );
            assert_eq!(
                prepare(name, Some(expected), sites, builtin),
                Some(Plan::Cached)
            );
        }
    }

    #[test]
    fn a_cache_hit_does_not_bind_the_exporter() {
        let missing = |_: &str, name: &str| name != "var_export";
        assert_eq!(
            prepare(b"Cart", Some(b"'Cart'"), 0, missing),
            Some(Plan::Bind(CLASS))
        );
        assert_eq!(
            prepare(b"Cart", Some(b"'Cart'"), CLASS, missing),
            Some(Plan::Cached)
        );
        assert_eq!(prepare(b"Page", None, CLASS, missing), None);
        assert_eq!(
            prepare(b"Page", None, CLASS, builtin),
            Some(Plan::Bind(EXPORT))
        );
        assert_eq!(
            prepare(b"Page", None, CLASS, |_, name| name != "str_contains"),
            None
        );
    }

    #[test]
    fn environment_search_starts_at_38_exported_bytes() {
        let bound = CLASS | EXPORT;
        assert!(matches!(
            prepare(&[b'A'; 35], None, bound, builtin),
            Some(Plan::Export(_))
        ));
        assert_eq!(
            prepare(&[b'A'; 36], None, bound, builtin),
            Some(Plan::Bind(ENV))
        );
        let mut qualified = [b'X'; 35];
        qualified[3] = b'\\';
        assert_eq!(
            prepare(&qualified, None, bound, builtin),
            Some(Plan::Bind(ENV))
        );
        assert_eq!(
            prepare(&qualified, None, bound, |_, name| name != "stripos"),
            None
        );
        qualified[4..8].copy_from_slice(b"eNv_");
        assert_eq!(prepare(&qualified, None, bound | ENV, builtin), None);
    }

    #[test]
    fn leave_placeholders_paths_and_invalid_classes_to_php() {
        for name in [
            b"".as_slice(),
            b"0",
            b"A\nB",
            b"A\0B",
            b"Q'R",
            b"Q/",
            b"%class%",
            b"abc%%",
            b"Shop\\",
            b"\\\\Shop",
            b"Shop\\2nd",
            b"bad-name",
            b"Item$",
        ] {
            assert_eq!(prepare(name, None, i64::MAX, builtin), None);
        }
        for literal in [
            b"'bad-name'".as_slice(),
            b"'%class%'",
            b"__DIR__",
            b"'A' . 'B'",
        ] {
            assert_eq!(prepare(b"Page", Some(literal), i64::MAX, builtin), None);
        }
        assert_eq!(
            prepare(b"%class%", Some(b"'Page'"), i64::MAX, builtin),
            None
        );
        let max = literal_class::MAX_LITERAL;
        assert!(matches!(
            prepare(&vec![b'A'; max - 2], None, i64::MAX, builtin),
            Some(Plan::Export(_))
        ));
        assert_eq!(prepare(&vec![b'A'; max - 1], None, i64::MAX, builtin), None);
    }

    #[test]
    fn a_late_override_blocks_only_a_new_call_site() {
        for name in [
            "str_replace",
            "preg_match",
            "preg_replace_callback",
            "str_starts_with",
            "str_contains",
            "var_export",
        ] {
            let lookup = |_: &str, global: &str| global != name;
            assert_eq!(prepare(b"Cart", None, 0, lookup), None);
            assert_eq!(
                prepare(b"Cart", None, CLASS | EXPORT, lookup),
                Some(Plan::Export(b"'Cart'".to_vec()))
            );
        }
    }
}
