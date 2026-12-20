use crate::values::builtin_function;
use ext_php_rs::types::Zval;
use std::mem::MaybeUninit;

// Track each conditional PHP call until its name has been bound by the VM.
const CARET: i64 = 1;
const PREFIX: i64 = 2;
const START: i64 = 4;
const DOLLAR: i64 = 8;
const SEARCH: i64 = 16;
const END: i64 = 32;
const SUFFIX: i64 = 64;

fn requirement(raw: &[u8]) -> (&[u8], i64) {
    let (body, mut calls) = if let Some(tail) = raw.strip_prefix(b"^") {
        (tail, CARET)
    } else if let Some(tail) = raw.strip_prefix(br"\A") {
        (tail, PREFIX | START)
    } else {
        (raw, if raw.is_empty() { 0 } else { PREFIX })
    };
    calls |= SUFFIX;
    if let Some(head) = body.strip_suffix(b"$") {
        return (head, calls | DOLLAR);
    }
    calls |= SEARCH;
    // Symfony compares the position of the first literal \z with the end.
    if let Some(head) = body.strip_suffix(br"\z")
        && memchr::memmem::find(head, br"\z").is_none()
    {
        return (head, calls | END);
    }
    (body, calls)
}

// An empty body must throw from PHP after the preceding writes. Also
// leave unbound conditional calls to the original sanitizer.
pub(super) fn needs_stripping(raw: &[u8], seen: i64) -> Option<bool> {
    let (body, calls) = requirement(raw);
    (!body.is_empty() && calls & !seen == 0).then_some(body.len() != raw.len())
}

fn standard_requirement_functions() -> bool {
    builtin_function(
        r"symfony\component\routing\str_starts_with",
        "str_starts_with",
    ) && builtin_function(r"symfony\component\routing\str_ends_with", "str_ends_with")
        && builtin_function(r"symfony\component\routing\substr", "substr")
        && builtin_function(r"symfony\component\routing\strpos", "strpos")
}

// The PHP adapter remembers which conditional calls have run. Return
// a new mask for the PHP branch, or the final string for bound calls.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_requirement(result: &mut MaybeUninit<Zval>, regex: &Zval, seen: i64) {
    let mut output = Zval::null();
    let Some(raw) = regex.zend_str().map(|s| s.as_bytes()) else {
        output.set_long(-1);
        result.write(output);
        return;
    };
    let (body, calls) = requirement(raw);
    if calls & !seen != 0 {
        output.set_long(if standard_requirement_functions() {
            seen | calls
        } else {
            -1
        });
    } else if body.len() == raw.len() {
        output = regex.shallow_clone();
    } else {
        output.set_zend_string(ext_php_rs::types::ZendStr::new(body, false));
    }
    result.write(output);
}

#[cfg(test)]
mod tests {
    use super::{CARET, DOLLAR, END, PREFIX, SEARCH, START, SUFFIX, requirement};

    #[test]
    fn strip_only_the_first_pair_of_outer_anchors() {
        assert_eq!(requirement(br"^\Ax\z$").0, br"\Ax\z");
        assert_eq!(requirement(br"\A^x$\z").0, b"^x$");
        assert_eq!(requirement(br"a\zb\z").0, br"a\zb\z");
        assert_eq!(requirement(br"\\z").0, br"\");
        assert_eq!(requirement(b"^\0\xff$").0, b"\0\xff");
        assert_eq!(requirement(br"\A\z").0, b"");
    }

    #[test]
    fn conditional_calls_follow_the_original_branches() {
        assert_eq!(requirement(b"").1, SUFFIX | SEARCH);
        assert_eq!(requirement(b"x").1, PREFIX | SUFFIX | SEARCH);
        assert_eq!(requirement(b"^x$").1, CARET | SUFFIX | DOLLAR);
        assert_eq!(
            requirement(br"\Ax\z").1,
            PREFIX | START | SUFFIX | SEARCH | END
        );
        assert_eq!(requirement(br"^x\zy\z").1, CARET | SUFFIX | SEARCH);
    }
}
