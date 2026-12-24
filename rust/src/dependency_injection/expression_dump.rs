//! Expression factories take a locator. The ordinary positional argument
//! list is discarded, but computing it can still call into user code.

use super::constructor_arguments::EXPORT;
use super::instance_statements::TAIL;
use crate::values::{builtin_function, visit};
use ext_php_rs::types::{ZendHashTable, Zval};

fn ready(prefix: &[u8], bound: i64) -> bool {
    bound & EXPORT != 0 && (matches!(prefix, b"" | b"0") || bound & TAIL != 0)
}

fn literal(value: &Zval) -> bool {
    !value.is_reference()
        && !value.is_indirect()
        && (value.is_long() || value.is_bool() || value.is_null())
}

pub(super) fn discard_arguments(values: &ZendHashTable, prefix: &[u8], bound: i64) -> bool {
    // Only the original doExport and prefix calls can establish these
    // bindings. A custom factory predicate can still select a regular call.
    !values.is_empty()
        && ready(prefix, bound)
        && visit(values, |entry| literal(entry.value))
        && builtin_function(
            r"symfony\component\dependencyinjection\dumper\str_starts_with",
            "str_starts_with",
        )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn false_prefixes_only_need_the_scalar_export_site() {
        for prefix in [b"".as_slice(), b"0"] {
            assert!(!ready(prefix, TAIL));
            assert!(ready(prefix, EXPORT));
        }
    }

    #[test]
    fn a_prefix_hook_can_replace_the_factory_before_selection() {
        for prefix in [b"return ".as_slice(), b"(", b"\0"] {
            assert!(!ready(prefix, EXPORT));
            assert!(!ready(prefix, TAIL));
            assert!(ready(prefix, EXPORT | TAIL));
        }
    }
}
