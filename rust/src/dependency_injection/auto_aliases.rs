//! Select an existing auto-alias target against the live builder. The
//! caller commits each alias in PHP before testing the next format.

use super::{entry, parameter_resolution::literal, placeholders};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

const MAX_LENGTH: usize = 65_536;

fn append(out: &mut Vec<u8>, bytes: &[u8]) -> Option<()> {
    (bytes.len() <= MAX_LENGTH - out.len()).then_some(())?;
    out.extend_from_slice(bytes);
    Some(())
}

// The same parameter may occur in several branches. Bound total work as
// well as depth, including empty replacements and shared subexpressions.
fn expand<'a>(
    out: &mut Vec<u8>,
    mut text: &[u8],
    lookup: &impl Fn(&[u8]) -> Option<&'a [u8]>,
    resolved: bool,
    remaining: &mut u8,
    depth: u8,
) -> Option<()> {
    if depth == 0 || text.len() > MAX_LENGTH {
        return None;
    }
    while let Some(token) = placeholders::next(text) {
        *remaining = remaining.checked_sub(1)?;
        if token.name.starts_with(b"env(") {
            return None;
        }
        append(out, token.literal)?;
        let value = lookup(token.name)?;
        if value.len() > MAX_LENGTH {
            return None;
        }
        if literal(value) {
            append(out, value)?;
        } else if resolved {
            // A resolved bag escapes percent signs through escapeValue().
            return None;
        } else {
            expand(out, value, lookup, false, remaining, depth - 1)?;
        }
        text = token.tail;
    }
    append(out, text)
}

#[cold]
#[unsafe(no_mangle)]
extern "C" fn symfony_auto_alias_builtin(environment: bool) -> bool {
    use crate::values::builtin_function;
    if environment {
        builtin_function(
            r"symfony\component\dependencyinjection\parameterbag\str_starts_with",
            "str_starts_with",
        )
    } else {
        builtin_function(
            r"symfony\component\dependencyinjection\parameterbag\str_contains",
            "str_contains",
        )
    }
}

unsafe extern "C" {
    fn symfony_zend_auto_alias_parameters(
        bag: *const std::ffi::c_void,
        whole: bool,
        resolved: &mut bool,
    ) -> *const ZendHashTable;
}

fn formatted(bag: *const std::ffi::c_void, format: &[u8]) -> Option<Zval> {
    // Leave escaped-only templates and every non-string substitution to
    // PHP, including whole placeholders that preserve their original type.
    let whole = placeholders::next(format)?.whole();
    let mut resolved = false;
    // SAFETY: The adapter roots the live bag for this synchronous read.
    // It rejects unbound call sites and observable parameter callbacks.
    let params = unsafe { symfony_zend_auto_alias_parameters(bag, whole, &mut resolved).as_ref()? };
    let lookup = |key: &[u8]| {
        // SAFETY: Keys are borrowed byte strings. Zend does not invoke
        // callbacks when finding an entry in the bag's ordinary array.
        let value = unsafe {
            ext_php_rs::ffi::zend_hash_str_find(params, key.as_ptr().cast(), key.len()).as_ref()?
        };
        if value.is_reference() || value.is_indirect() {
            return None;
        }
        Some(value.zend_str()?.as_bytes())
    };
    let mut bytes = Vec::with_capacity(format.len());
    expand(&mut bytes, format, &lookup, resolved, &mut 128, 16)?;
    let mut id = Zval::null();
    id.set_zend_string(ZendStr::new(&bytes, false));
    Some(id)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_auto_alias(
    out: &mut Zval,
    definitions: &ZendHashTable,
    aliases: &ZendHashTable,
    bag: *const std::ffi::c_void,
    format: &Zval,
) {
    let Some(text) = format.zend_str() else {
        return;
    };
    let value;
    let target = if literal(text.as_bytes()) {
        format
    } else {
        let Some(rendered) = formatted(bag, text.as_bytes()) else {
            return;
        };
        value = rendered;
        &value
    };
    if entry(definitions, target).is_some() || entry(aliases, target).is_some() {
        *out = target.shallow_clone();
    } else {
        out.set_bool(false);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn render(text: &[u8], resolved: bool) -> Option<Vec<u8>> {
        let mut out = Vec::new();
        expand(
            &mut out,
            text,
            &|key| match key {
                b"id" => Some(b"%db%.%role%"),
                b"db" => Some(b"mysql"),
                b"role" => Some(b"read"),
                b"binary" => Some(b"\xff\x00"),
                b"env(DB)" => Some(b"ignored"),
                b"empty" => Some(b""),
                b"cycle" => Some(b"%cycle%"),
                _ => None,
            },
            resolved,
            &mut 128,
            16,
        )?;
        Some(out)
    }

    #[test]
    fn nested_names_and_adjacent_parameters_keep_their_bytes() {
        assert_eq!(
            render(b"%id%:%db%%binary%", false).as_deref(),
            Some(b"mysql.read:mysql\xff\x00".as_slice())
        );
        assert_eq!(
            render(b"%%db%%:%empty%:%role%", true).as_deref(),
            Some(b"%%db%%::read".as_slice())
        );
        assert_eq!(
            render(b"%db%-%db%", true).as_deref(),
            Some(b"mysql-mysql".as_slice())
        );
    }

    #[test]
    fn delegates_dynamic_and_recursive_parameters() {
        assert_eq!(render(b"%id%", true), None);
        for input in [b"%env(DB)%".as_slice(), b"%missing%", b"%cycle%"] {
            assert_eq!(render(input, false), None);
        }
    }

    #[test]
    fn expansion_budgets_cover_empty_values_and_long_outputs() {
        assert_eq!(render(&b"%empty%".repeat(129), false), None);
        assert_eq!(render(&b"%empty%".repeat(128), false), Some(vec![]));
        let mut input = vec![b'.'; MAX_LENGTH - 4];
        input.extend(b"%db%");
        assert_eq!(render(&input, false), None);
    }
}
