//! Emit an EnvClosureArgument without reading the environment. Only known
//! placeholders of the compiled builder may become runtime getEnv calls.
use super::constructor_arguments::{Arguments, EXPORT, ID};
use super::{ArgumentTables, container_maps::quoted, locator_dump};
use crate::values::{builtin_function, dense_buckets};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::ffi::c_void;

unsafe extern "C" {
    fn symfony_zend_env_placeholders(builder: *const c_void) -> *const ZendHashTable;
    fn symfony_zend_env_count(
        pending: &mut Zval,
        builder: *const c_void,
        name: &ZendStr,
        occurrences: usize,
    ) -> bool;
}

const REPLACE: i64 = 256;
const TRIM_START: i64 = 512;
const TRIM_END: i64 = 2048;
const UNCAST: i64 = 1024;
const WRAPPER: &[u8] = br"new \Symfony\Component\DependencyInjection\Argument\EnvClosure(";

pub(super) fn builtins(sites: i64) -> bool {
    macro_rules! di {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\", $name),
                $name,
            )
        };
    }
    macro_rules! dumper {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    super::argument_builtins(sites)
        && (sites & REPLACE == 0
            || (di!("preg_match_all")
                && di!("array_flip")
                && di!("preg_replace_callback")
                && dumper!("str_ends_with")))
        && (sites & (TRIM_START | TRIM_END) == 0 || dumper!("substr"))
        && (sites & UNCAST == 0 || dumper!("substr_replace"))
}

struct Token<'a> {
    start: usize,
    raw: &'a [u8],
    name: Option<&'a [u8]>,
}

// Match the shortest complete suffix, as in ContainerBuilder's ungreedy
// pattern. Leave ambiguous spellings and non-ASCII input to PHP's PCRE.
fn tokens(text: &[u8]) -> Option<Vec<Token<'_>>> {
    if text.len() > 4096 || !text.is_ascii() {
        return None;
    }
    let mut result = Vec::new();
    let mut from = 0;
    while let Some(offset) = memchr::memchr2_iter(b'e', b'E', &text[from..]).find(|&i| {
        text[from + i..]
            .get(..4)
            .is_some_and(|p| p.eq_ignore_ascii_case(b"env_"))
    }) {
        let start = from + offset;
        let rest = &text[start..];
        if !rest.starts_with(b"env_")
            || *rest.get(20)? != b'_'
            || !rest[4..20].iter().all(u8::is_ascii_hexdigit)
            || result.len() == 64
        {
            return None;
        }
        let mut i = 21;
        loop {
            let byte = *rest.get(i)?;
            if byte == b'_' && i > 21 && rest.get(i + 1..i + 33)?.iter().all(u8::is_ascii_hexdigit)
            {
                break;
            }
            if byte != b'_' && !byte.is_ascii_alphanumeric() {
                return None;
            }
            i += 1;
        }
        let raw = &rest[..i + 33];
        result.push(Token {
            start,
            raw,
            name: None,
        });
        from = start + raw.len();
    }
    (!result.is_empty()).then_some(result)
}

fn substitute(text: &[u8], tokens: &[Token<'_>], out: &mut Vec<u8>) -> Option<i64> {
    let mut sites = REPLACE | EXPORT | ID | locator_dump::ENV_EXPORT;
    // The two substr calls bind independently in PHP. A namespace
    // override can be defined after only one side has been trimmed.
    let whole =
        tokens.first()?.start == 0 && tokens.last()?.start + tokens.last()?.raw.len() == text.len();
    let mut from = 0;
    for token in tokens {
        if from != 0 || token.start != 0 {
            quoted(out, &text[from..token.start])?;
            out.push(b'.');
        } else {
            sites |= TRIM_START;
        }
        out.extend_from_slice(b"$container->getEnv('");
        // doExport removes the first string: when both ends are placeholders.
        if whole && from == 0 {
            sites |= UNCAST;
        } else {
            out.extend_from_slice(b"string:");
        }
        out.extend_from_slice(token.name?);
        out.extend_from_slice(b"')");
        from = token.start + token.raw.len();
        if from < text.len() {
            out.push(b'.');
        } else {
            sites |= TRIM_END;
        }
    }
    if from < text.len() {
        quoted(out, &text[from..])?;
    }
    Some(sites)
}

impl ArgumentTables<'_> {
    pub(super) fn env_expression(
        &self,
        text: &[u8],
        out: &mut Arguments,
        exports: &mut Zval,
        counts: &mut Zval,
    ) -> Option<()> {
        // ContainerBuilder creates a new preg_replace_callback closure
        // for each export. Its strtolower call may bind a late override.
        if !builtin_function(
            r"symfony\component\dependencyinjection\strtolower",
            "strtolower",
        ) {
            return None;
        }
        let mut parts = tokens(text)?;
        // SAFETY: The exact compiled builder roots this map for the entire
        // render. All writes go to private deltas, never to the live map.
        let map = unsafe { symfony_zend_env_placeholders(self.builder).as_ref()? };
        if map.len() > 4096 {
            return None;
        }
        let mut remaining = parts.len();
        for row in dense_buckets(map)? {
            // SAFETY: This live, dense bucket owns its string key.
            let name = unsafe { row.key.as_ref()? };
            let values = row.val.array()?;
            let mut hits = 0;
            for value in dense_buckets(values)? {
                let placeholder = value.val.zend_str()?.as_bytes();
                let mut seen = false;
                for part in &mut parts {
                    if part.raw == placeholder {
                        if part.name.is_some() {
                            return None;
                        }
                        part.name = Some(name.as_bytes());
                        remaining -= 1;
                        seen = true;
                    }
                }
                // PHP counts each distinct placeholder once per export.
                hits += usize::from(seen);
            }
            if hits > 0 {
                if name.as_bytes().len() > 4096 || name.as_bytes().contains(&b'\'') {
                    return None;
                }
                // SAFETY: Zend copies the name and checked integer to a private map.
                if !unsafe { symfony_zend_env_count(counts, self.builder, name, hits) } {
                    return None;
                }
            }
        }
        if remaining != 0 {
            return None;
        }
        let start = out.bytes.len();
        out.sites |= substitute(text, &parts, &mut out.bytes)?;
        let literal = &out.bytes[start..];
        // SAFETY: Zend copies both slices before the output buffer can grow.
        unsafe {
            locator_dump::symfony_zend_locator_cache(
                exports,
                text.as_ptr(),
                text.len(),
                literal.as_ptr(),
                literal.len(),
            );
        }
        Some(())
    }

    fn env_literal(
        &self,
        value: &Zval,
        out: &mut Arguments,
        exports: &mut Zval,
        counts: &mut Zval,
    ) -> Option<()> {
        let text = value.zend_str()?.as_bytes();
        if text.len() > 4096 {
            return None;
        }
        if let Some(saved) =
            super::slot(self.exported, value).or_else(|| super::slot(exports.array()?, value))
        {
            if saved.is_reference() {
                return None;
            }
            self.unchanged(text)?;
            return out.raw(saved.zend_str()?.as_bytes());
        }
        if text.len() >= 38 && super::service_classes::has_env_marker(text) {
            self.unchanged(text)?;
            return self.env_expression(text, out, exports, counts);
        }
        self.export_into(exports, &mut out.sites, &mut out.bytes, text, false)
    }

    fn env_closure(
        &self,
        value: &Zval,
        default: &Zval,
        stringable: bool,
        exports: &mut Zval,
        counts: &mut Zval,
    ) -> Option<Arguments> {
        if default.is_reference()
            || default.is_indirect()
            || default.is_object()
            || default.is_array()
        {
            return None;
        }
        let wrapped = stringable || !default.is_null();
        let mut out = Arguments::default();
        if wrapped {
            // Leave room for a lookup, a fallback and the invocation suffix.
            out.bytes.try_reserve(192).ok()?;
            out.raw(WRAPPER)?;
        }
        out.raw(b"fn () => ")?;
        self.env_literal(value, &mut out, exports, counts)?;
        // Even a discarded NULL default runs var_export in PHP.
        if !wrapped {
            out.sites |= EXPORT;
            return Some(out);
        }
        out.raw(b", ")?;
        if default.zend_str().is_some() {
            self.env_literal(default, &mut out, exports, counts)?;
        } else {
            self.argument::<false>(default, &mut out, 0)?;
        }
        out.raw(if stringable {
            b")"
        } else {
            b")->__invoke(...)"
        })?;
        Some(out)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_env_closure_dump(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    value: &Zval,
    default: &Zval,
    stringable: bool,
    exports: &mut Zval,
    counts: &mut Zval,
    bound: i64,
) {
    let Some(code) = tables.env_closure(value, default, stringable, exports, counts) else {
        return;
    };
    let missing = code.sites & !bound;
    if missing == 0 {
        out.set_zend_string(ZendStr::new(&code.bytes, false));
    } else if builtins(missing) {
        out.set_long(missing);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const KEY: &str = "env_0123456789abcdef_FEATURE_FLAG_0123456789abcdef0123456789abcdef";

    #[test]
    fn preserve_composition_and_string_processors() {
        for (input, expected) in [
            (KEY.to_owned(), "$container->getEnv('FLAG')"),
            (format!("a{KEY}"), "'a'.$container->getEnv('string:FLAG')"),
            (format!("{KEY}b"), "$container->getEnv('string:FLAG').'b'"),
            (
                format!("a{KEY}b"),
                "'a'.$container->getEnv('string:FLAG').'b'",
            ),
            (
                format!("{KEY}{KEY}"),
                "$container->getEnv('FLAG').''.$container->getEnv('string:FLAG')",
            ),
        ] {
            let mut parts = tokens(input.as_bytes()).unwrap();
            for p in &mut parts {
                p.name = Some(b"FLAG");
            }
            let mut output = Vec::new();
            substitute(input.as_bytes(), &parts, &mut output).unwrap();
            assert_eq!(output, expected.as_bytes());
        }
    }

    #[test]
    fn invalid_or_unresolved_markers_do_not_render() {
        for text in [
            "env_",
            "ENV_0123456789abcdef_x",
            "env_0123456789abcdef_x_",
            "ordinary",
        ] {
            assert!(tokens(text.as_bytes()).is_none());
        }
        let parts = tokens(KEY.as_bytes()).unwrap();
        assert!(substitute(KEY.as_bytes(), &parts, &mut Vec::new()).is_none());
        assert!(tokens(KEY.repeat(65).as_bytes()).is_none());
    }
}
