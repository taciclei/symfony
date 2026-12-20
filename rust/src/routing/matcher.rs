use crate::values::builtin_function;
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::Function;
use std::mem::MaybeUninit;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_route_attributes_builtin))
        .function(wrap_function!(symfony_rust_route_scheme_builtin))
        .function(wrap_function!(symfony_rust_route_method_builtin))
        .function(wrap_function!(symfony_rust_route_slash_builtin))
        .function(wrap_function!(symfony_rust_route_prefix_builtin))
}

#[php_function]
pub fn symfony_rust_route_attributes_builtin() -> bool {
    builtin_function(
        r"symfony\component\routing\matcher\array_replace",
        "array_replace",
    ) && builtin_function(
        r"symfony\component\routing\matcher\preg_match",
        "preg_match",
    )
}

#[php_function]
pub fn symfony_rust_route_slash_builtin() -> bool {
    builtin_function(r"symfony\component\routing\matcher\strrpos", "strrpos")
        && builtin_function(
            r"symfony\component\routing\matcher\substr_replace",
            "substr_replace",
        )
}

unsafe extern "C" {
    fn symfony_zend_route_map_observed() -> bool;
}

#[php_function]
pub fn symfony_rust_route_prefix_builtin() -> bool {
    // SAFETY: Only inspect engine flags. Observers must see both PHP calls.
    let observed = unsafe { symfony_zend_route_map_observed() };
    !observed
        && builtin_function(r"symfony\component\routing\matcher\rtrim", "rtrim")
        && builtin_function(
            r"symfony\component\routing\matcher\str_starts_with",
            "str_starts_with",
        )
}

#[php_function]
pub fn symfony_rust_route_method_builtin() -> bool {
    Function::try_from_function("in_array")
        .is_some_and(|f| matches!(f.function_type(), Ok(FunctionType::Internal)))
}

#[php_function]
pub fn symfony_rust_route_scheme_builtin() -> bool {
    builtin_function(r"symfony\component\routing\strtolower", "strtolower")
        && symfony_rust_route_method_builtin()
}

// A route restored from serialized data can contain mixed case. Only the
// query is lowercased before strict comparison with each stored scheme.
fn has_scheme<'a>(query: &[u8], mut schemes: impl Iterator<Item = &'a [u8]>) -> bool {
    // Compare the common schemes at fixed widths, including HTTPS
    // requests that are already normalized by RequestContext.
    match query {
        b"http" => return schemes.any(|scheme| scheme == b"http"),
        b"https" => return schemes.any(|scheme| scheme == b"https"),
        _ => {}
    }
    if query.len() <= 16 {
        return schemes.any(|scheme| {
            scheme.len() == query.len()
                && query
                    .iter()
                    .zip(scheme)
                    .all(|(&a, &b)| a.to_ascii_lowercase() == b)
        });
    }

    // Bound temporary storage even for custom scheme names. Lowercase
    // short strings once, and compare longer ones one block at a time.
    let mut buffer = [0; 256];
    if let Some(lower) = buffer.get_mut(..query.len()) {
        lower.copy_from_slice(query);
        lower.make_ascii_lowercase();
        return schemes.any(|scheme| scheme == lower);
    }
    schemes.any(|scheme| {
        scheme.len() == query.len()
            && query
                .chunks(256)
                .zip(scheme.chunks(256))
                .all(|(input, stored)| {
                    let lower = &mut buffer[..input.len()];
                    lower.copy_from_slice(input);
                    lower.make_ascii_lowercase();
                    lower == stored
                })
    })
}

// HEAD may use a GET route. A GET request cannot use a HEAD-only route.
fn accepts_method<'a>(request: &[u8], mut methods: impl Iterator<Item = &'a [u8]>) -> bool {
    if request == b"HEAD" {
        methods.any(|method| matches!(method, b"GET" | b"HEAD"))
    } else {
        methods.any(|method| method == request)
    }
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_route_accepts(
    request: &ZendStr,
    list: *const Zval,
    count: u32,
    scheme: bool,
) -> bool {
    // SAFETY: Zend supplies a nonempty packed table without holes. Both
    // arguments stay rooted and no callbacks run during the comparison.
    let values = unsafe { std::slice::from_raw_parts(list, count as usize) };
    // Only strings can satisfy PHP's strict membership test.
    let strings = values
        .iter()
        .filter_map(|value| value.dereference().zend_str().map(|s| s.as_bytes()));
    if scheme {
        has_scheme(request.as_bytes(), strings)
    } else {
        accepts_method(request.as_bytes(), strings)
    }
}

// Remove only slash bytes at the end of the compiled prefix. This is
// an early rejection check. PCRE still determines the final match.
fn matches_prefix(path: &[u8], mut prefix: &[u8]) -> bool {
    while let Some(shorter) = prefix.strip_suffix(b"/") {
        prefix = shorter;
    }
    path.starts_with(prefix)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_prefix_matches(path: &ZendStr, prefix: &ZendStr) -> bool {
    matches_prefix(path.as_bytes(), prefix.as_bytes())
}

// Symfony checks the last dollar byte, including in custom compiler output.
// Let PHP handle a missing or initial anchor and its negative string offset.
fn last_anchor(regex: &[u8]) -> Option<(usize, bool)> {
    let end = regex.iter().rposition(|&b| b == b'$')?;
    let previous = end.checked_sub(1)?;
    Some((end, regex[previous] == b'/'))
}

// Keep a small, bounded set of prepared expressions per request. A long
// custom regex can still use the same byte scan without retaining a copy.
const MAX_PATTERN_BYTES: usize = 512;
const MAX_EXPRESSIONS: usize = 32;

fn remember_pattern(bytes: usize, entries: usize) -> bool {
    bytes <= MAX_PATTERN_BYTES && entries < MAX_EXPRESSIONS
}

// A zero offset means that the output is complete, including null for
// unsupported patterns. A positive offset asks Zend to build the pair.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_slash(
    output: &mut MaybeUninit<Zval>,
    regex: &ZendStr,
    expressions: Option<&ZendHashTable>,
    slash: &mut bool,
    remember: &mut bool,
) -> usize {
    let bytes = regex.as_bytes();
    if bytes.len() <= MAX_PATTERN_BYTES
        && let Some(pair) = expressions.and_then(|table| table.get(regex))
    {
        output.write(pair.shallow_clone());
        return 0;
    }
    let Some((end, trailing)) = last_anchor(bytes) else {
        output.write(Zval::null());
        return 0;
    };
    *remember = remember_pattern(bytes.len(), expressions.map_or(0, |table| table.len()));
    *slash = trailing;
    end
}

#[cfg(test)]
mod tests {
    use super::{accepts_method, has_scheme, last_anchor, matches_prefix, remember_pattern};

    #[test]
    fn only_query_schemes_are_folded() {
        let schemes = [b"https".as_slice(), b"X", b"http", b"a\xff\0"];
        assert!(has_scheme(b"HtTpS", schemes.into_iter()));
        assert!(has_scheme(b"http", schemes.into_iter()));
        assert!(!has_scheme(b"X", schemes.into_iter()));
        assert!(has_scheme(b"A\xff\0", schemes.into_iter()));
        assert!(!has_scheme(b"A\xfe\0", schemes.into_iter()));
        assert!(!has_scheme(b"http", std::iter::empty()));
    }

    #[test]
    fn compare_every_byte_of_custom_schemes() {
        for size in [0, 1, 16, 17, 255, 256, 257, 512, 2049] {
            let upper = vec![b'X'; size];
            let mut stored = vec![b'x'; size];
            assert!(has_scheme(&upper, std::iter::once(stored.as_slice())));
            if let Some(last) = stored.last_mut() {
                *last = b'X';
                assert!(!has_scheme(&upper, std::iter::once(stored.as_slice())));
            }
        }
    }

    #[test]
    fn head_can_use_either_method() {
        for method in [b"GET".as_slice(), b"HEAD"] {
            assert!(accepts_method(
                b"HEAD",
                [b"POST".as_slice(), method].into_iter()
            ));
        }
        assert!(!accepts_method(b"GET", [b"HEAD".as_slice()].into_iter()));
        assert!(!accepts_method(
            b"HEAD",
            [b"get".as_slice(), b"HEAD "].into_iter()
        ));
    }

    #[test]
    fn extension_methods_match_exact_bytes() {
        let methods = [b"0".as_slice(), b"X\0\xff"];
        assert!(accepts_method(b"X\0\xff", methods.into_iter()));
        assert!(!accepts_method(b"X", methods.into_iter()));
        assert!(!accepts_method(b"00", methods.into_iter()));
    }

    #[test]
    fn expression_count_and_size_are_bounded_independently() {
        assert!(remember_pattern(512, 31));
        assert!(!remember_pattern(513, 0));
        assert!(!remember_pattern(1, 32));
    }

    #[test]
    fn only_trim_trailing_slashes_in_static_prefixes() {
        assert!(matches_prefix(b"/shopper", b"/shop///"));
        assert!(matches_prefix(b"/", b"///"));
        assert!(matches_prefix(b"", b""));
        assert!(!matches_prefix(b"/shop", b"//shop/"));
        assert!(!matches_prefix(b"/shop", b"/shop /"));
        assert!(!matches_prefix(b"/Shop", b"/shop/"));
    }

    #[test]
    fn compare_prefixes_as_bytes() {
        assert!(matches_prefix(b"/a\0\xffb", b"/a\0\xff/"));
        assert!(!matches_prefix(b"/a\0\xfe", b"/a\0\xff"));
        assert!(!matches_prefix(b"/a", b"/a\0"));
    }

    #[test]
    fn only_the_last_anchor_controls_slash_insertion() {
        for (regex, expected) in [
            (b"{^/$}sD".as_slice(), (3, true)),
            (b"/item$", (5, false)),
            (b"/$/$", (3, true)),
            (b"/$\0\xff$flags", (4, false)),
            (b"//$", (2, true)),
        ] {
            assert_eq!(last_anchor(regex), Some(expected));
        }
    }

    #[test]
    fn unusual_offsets_defer_to_php() {
        for regex in [b"".as_slice(), b"no dollar", b"$", b"$first/"] {
            assert_eq!(last_anchor(regex), None);
        }
    }
}
