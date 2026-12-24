//! Several PHP call sites can need the same function. Check each name once
//! per batch. A later batch must see any newly defined namespace overrides.
use super::circular_services::SLOT;
use super::constructor_arguments::{ARRAY, CLASS, EXPORT, ID, SEARCH, TEXT};
use super::service_setup::METHOD;

pub(super) fn available(
    sites: i64,
    mut lookup: impl FnMut(&'static str, &'static str) -> bool,
) -> bool {
    macro_rules! dumper {
        ($name:literal) => {
            lookup(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    // The service slot exports its own ID at a separate PHP call site.
    let sites = if sites & SLOT != 0 {
        sites | ID | EXPORT
    } else {
        sites
    };
    (sites & EXPORT == 0 || dumper!("var_export"))
        && (sites & ID == 0 || dumper!("str_contains"))
        && (sites & CLASS == 0 || (dumper!("str_starts_with") && dumper!("substr")))
        && (sites & (CLASS | TEXT) == 0 || (dumper!("preg_match") && dumper!("str_replace")))
        && (sites & (ARRAY | ID) == 0 || dumper!("sprintf"))
        && (sites & ARRAY == 0 || dumper!("array_is_list"))
        && (sites & SEARCH == 0 || dumper!("array_search"))
        && (sites & TEXT == 0 || dumper!("preg_replace_callback"))
        && (sites & METHOD == 0
            || lookup(
                r"symfony\component\dependencyinjection\array_values",
                "array_values",
            ))
        && (sites & (ARRAY | METHOD) == 0 || dumper!("implode"))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::BTreeSet;

    #[test]
    fn each_combination_checks_only_the_required_names_once() {
        let required: &[(i64, &[&str])] = &[
            (EXPORT, &["var_export"]),
            (ID, &["str_contains", "sprintf"]),
            (
                TEXT,
                &["preg_match", "str_replace", "preg_replace_callback"],
            ),
            (ARRAY, &["sprintf", "array_is_list", "implode"]),
            (SEARCH, &["array_search"]),
            (
                CLASS,
                &["str_starts_with", "preg_match", "str_replace", "substr"],
            ),
            (METHOD, &["array_values", "implode"]),
            (SLOT, &["var_export", "str_contains", "sprintf"]),
        ];
        for sites in 0..=255 {
            let mut seen = BTreeSet::new();
            assert!(available(sites, |local, global| {
                let namespace = if global == "array_values" {
                    r"symfony\component\dependencyinjection"
                } else {
                    r"symfony\component\dependencyinjection\dumper"
                };
                assert_eq!(local, format!(r"{namespace}\{global}"));
                assert!(seen.insert(global), "duplicate {global} for {sites}");
                true
            }));
            let expected = required
                .iter()
                .filter(|(mask, _)| sites & mask != 0)
                .flat_map(|(_, names)| names.iter().copied())
                .collect();
            assert_eq!(seen, expected, "sites {sites}");
        }
    }

    #[test]
    fn a_late_override_affects_only_calls_using_that_name() {
        let sites = CLASS | TEXT;
        assert!(available(sites, |_, _| true));
        let overridden = |_: &str, global: &str| global != "preg_match";
        assert!(!available(sites, overridden));
        assert!(!available(CLASS, overridden));
        assert!(available(ARRAY, overridden));
    }
}
