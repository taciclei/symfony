//! Source for default parameters, including the dynamic parameter flags.
//! PHP observes exports in value-before-key order even in a nested map.
use super::constructor_arguments::Arguments;
use super::{ArgumentTables, argument_builtins, locator_dump::lookup};
use crate::values::{Entry, builtin_function, visit};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_parameter_enum(value: &Zval, case: &mut *const ZendStr) -> *const ZendStr;
}

// The empty and nonempty cases bind different str_repeat call sites.
const CLOSE: i64 = 1 << 22;
const ROW: i64 = 1 << 23;
const LIMIT: usize = 1 << 20;
const SPACES: &[u8] = &[b' '; 256];

fn builtins(missing: i64) -> bool {
    argument_builtins(missing)
        && (missing & (CLOSE | ROW) == 0
            || builtin_function(
                r"symfony\component\dependencyinjection\dumper\str_repeat",
                "str_repeat",
            ))
        && (missing & CLOSE == 0
            || builtin_function(
                r"symfony\component\dependencyinjection\dumper\implode",
                "implode",
            ))
}

fn close(code: &mut Arguments, indent: usize) -> Option<()> {
    code.sites |= CLOSE;
    code.raw(b"\n")?;
    code.raw(SPACES.get(..indent.checked_sub(4)?)?)?;
    code.raw(b"]")
}

// Rotate only the current row. Keys precede values in the generated source
// but must reach the export cache after all of the value's children.
fn finish_key(code: &mut Arguments, start: usize, key: usize) -> Option<()> {
    code.raw(b" => ")?;
    code.bytes[start..].rotate_left(key - start);
    Some(())
}

struct Export<'a, 'b> {
    tables: &'a ArgumentTables<'a>,
    pending: &'b mut Zval,
    counts: Option<&'b mut Zval>,
    code: Arguments,
    has_enum: bool,
}

impl Export<'_, '_> {
    fn text(&mut self, bytes: &[u8]) -> Option<()> {
        let pending = self.pending.array()?;
        if !pending.is_empty()
            && let Some(saved) = lookup(pending, bytes)
        {
            return self.code.raw(saved.zend_str()?.as_bytes());
        }
        if bytes.len() >= 38
            && let Some(counts) = self.counts.as_deref_mut()
            && super::service_classes::has_env_marker(bytes)
            && lookup(self.tables.exported, bytes).is_none()
        {
            self.tables.unchanged(bytes)?;
            return self
                .tables
                .env_expression(bytes, &mut self.code, self.pending, counts);
        }
        self.tables.export_into(
            self.pending,
            &mut self.code.sites,
            &mut self.code.bytes,
            bytes,
            false,
        )
    }

    fn value(&mut self, value: &Zval, indent: usize, depth: u8) -> Option<()> {
        if value.is_reference() || value.is_indirect() {
            return None;
        }
        if let Some(text) = value.zend_str() {
            self.code.visit(depth)?;
            self.text(text.as_bytes())
        } else if let Some(nested) = value.array() {
            self.code.visit(depth)?;
            self.array(nested, indent + 4, depth + 1)
        } else if value.is_object() {
            self.code.visit(depth)?;
            let mut case = std::ptr::null();
            // SAFETY: The input array roots the case. Both strings belong to
            // Zend. The bridge excludes enums implementing ArgumentInterface.
            let (class, case) = unsafe {
                let class = symfony_zend_parameter_enum(value, &mut case).as_ref()?;
                (class.as_bytes(), case.as_ref()?.as_bytes())
            };
            self.has_enum = true;
            self.code.raw(b"\\")?;
            self.code.raw(class)?;
            self.code.raw(b"::")?;
            self.code.raw(case)
        } else {
            self.tables.argument::<false>(value, &mut self.code, depth)
        }
    }

    fn row(&mut self, entry: Entry<'_>, indent: usize, depth: u8) -> Option<()> {
        self.code.sites |= ROW;
        self.code.raw(&SPACES[..indent])?;
        if let Some(key) = entry.key {
            let start = self.code.bytes.len();
            self.value(entry.value, indent, depth)?;
            let offset = self.code.bytes.len();
            self.text(key.as_bytes())?;
            finish_key(&mut self.code, start, offset)?;
        } else {
            // Numeric keys never touch the export cache.
            self.code.integer(entry.index as i64)?;
            self.code.raw(b" => ")?;
            self.value(entry.value, indent, depth)?;
        }
        self.code.raw(b",")?;
        (self.code.bytes.len() <= LIMIT).then_some(())
    }

    fn array(&mut self, values: &ZendHashTable, indent: usize, depth: u8) -> Option<()> {
        if !(4..=SPACES.len()).contains(&indent) || depth > 32 {
            return None;
        }
        self.code.raw(b"[\n")?;
        let mut first = true;
        if !visit(values, |item| {
            if !first && self.code.raw(b"\n").is_none() {
                return false;
            }
            first = false;
            self.row(item, indent, depth).is_some()
        }) {
            return None;
        }
        close(&mut self.code, indent)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_export(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    values: &ZendHashTable,
    indent: usize,
    exports: &mut Zval,
    bound: i64,
) -> bool {
    let mut batch = Export {
        tables,
        pending: exports,
        counts: None,
        code: Arguments::default(),
        has_enum: false,
    };
    if batch
        .code
        .bytes
        .try_reserve(80 + values.len() * 40)
        .is_err()
        || batch.array(values, indent, 0).is_none()
        || batch.code.bytes.len() > LIMIT
    {
        return false;
    }
    let missing = batch.code.sites & !bound;
    if missing == 0 {
        out.set_zend_string(ZendStr::new(&batch.code.bytes, false));
        return batch.has_enum;
    }
    if builtins(missing) {
        out.set_long(missing);
    }
    false
}

// The outer exporter normally wraps each value in [0 => ...] and
// immediately splits that row again. Generate its final form directly.
const SPLIT: i64 = 1 << 24;
const MATCH: i64 = 1 << 25;

fn default_builtins(missing: i64) -> bool {
    macro_rules! dumper {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    super::env_closure_dump::builtins(missing)
        && (missing & SPLIT == 0
            || (dumper!("explode")
                && dumper!("substr")
                && dumper!("rtrim")
                && dumper!("implode")
                && dumper!("str_repeat")))
        && (missing & MATCH == 0 || dumper!("preg_match"))
}

// Inspect only the exported value. Literal quotes inside ordinary strings
// are escaped, so a quoted example must not become a runtime lookup.
// Ambiguous processor names and locale-dependent matches stay with PCRE.
fn runtime_lookup(value: &[u8]) -> Option<bool> {
    for pos in memchr::memchr_iter(b'$', value) {
        let Some(tail) = value[pos..].strip_prefix(b"$container->") else {
            continue;
        };
        if tail.starts_with(b"targetDir.''") {
            return Some(true);
        }
        if let Some(args) = tail.strip_prefix(b"getEnv('") {
            let end = memchr::memchr(b'\'', args)?;
            let name = &args[..end];
            if args.get(end + 1) != Some(&b')') || name.len() > 4096 {
                return None;
            }
            let mut parts = name.rsplit(|&b| b == b':');
            let word = |b: &u8| b.is_ascii_alphanumeric() || matches!(b, b'_' | b'.');
            if !parts.next()?.iter().all(word)
                || !parts.all(|part| part.iter().all(|b| word(b) || matches!(b, b'-' | b'\\')))
            {
                return None;
            }
            return Some(true);
        }
    }
    Some(false)
}

impl Export<'_, '_> {
    fn default_row(
        &mut self,
        entry: Entry<'_>,
        dynamic: &mut Zval,
        emitted: &mut usize,
    ) -> Option<()> {
        let mut number = itoa::Buffer::new();
        let name = if let Some(key) = entry.key {
            let key = key.as_bytes();
            // resolveEnvPlaceholders runs before the value, even on a cache hit.
            if key.len() >= 38 {
                if super::service_classes::has_env_marker(key) {
                    return None;
                }
                self.code.sites |= super::locator_dump::ENV_EXPORT;
            }
            key
        } else {
            number.format(entry.index as i64).as_bytes()
        };
        let before = self.code.bytes.len();
        if before > 2 {
            self.code.raw(b"\n")?;
        }
        let row = self.code.bytes.len();
        self.code.raw(&SPACES[..12])?;
        let start = self.code.bytes.len();
        self.has_enum = false;
        self.value(entry.value, 12, 0)?;
        let offset = self.code.bytes.len();
        let deferred = if self.has_enum {
            true
        } else {
            self.code.sites |= MATCH;
            runtime_lookup(&self.code.bytes[start..])?
        };
        if entry.key.is_some() {
            self.text(name)?;
        } else {
            self.code.integer(entry.index as i64)?;
        }
        finish_key(&mut self.code, start, offset)?;
        self.code.raw(b",")?;
        let bytes = &self.code.bytes[row..];
        *emitted = emitted.checked_add(bytes.len() + 1)?;
        if *emitted > LIMIT {
            return None;
        }
        if deferred {
            // SAFETY: The private dynamic map copies both slices. PHP numeric
            // keys are normalized by the same Zend symbol table operation.
            unsafe {
                super::locator_dump::symfony_zend_locator_cache(
                    dynamic,
                    name.as_ptr(),
                    name.len(),
                    bytes.as_ptr(),
                    bytes.len(),
                );
            }
            self.code.bytes.truncate(before);
        }
        Some(())
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_defaults(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    values: &ZendHashTable,
    dynamic: &mut Zval,
    exports: &mut Zval,
    counts: &mut Zval,
    mut bound: i64,
    tail: bool,
    first_enum: bool,
) -> i64 {
    use super::constructor_arguments::{EXPORT, ID};
    let base = SPLIT | ROW | CLOSE | EXPORT;
    if tail {
        // The PHP loop already exported a value and its key into an empty
        // cache. A string key guarantees that str_contains ran at least once.
        bound = base | if first_enum { 0 } else { MATCH };
    }
    let mut batch = Export {
        tables,
        pending: exports,
        counts: Some(counts),
        code: Arguments::default(),
        has_enum: false,
    };
    // Include the synthetic zero key and both indentation calls in the
    // PHP binding check even though their temporary text never exists.
    batch.code.sites = base;
    let mut emitted = 12;
    let mut first = tail;
    if batch
        .code
        .bytes
        .try_reserve(80 + values.len() * 48)
        .is_err()
        || batch.code.raw(b"[\n").is_none()
        || !visit(values, |entry| {
            if first {
                first = false;
                if entry.key.is_some() {
                    bound |= ID;
                }
                return true;
            }
            batch.default_row(entry, dynamic, &mut emitted).is_some()
        })
    {
        return 0;
    }
    // SAFETY: The bridge only reads request-local PCRE settings. Do not
    // suppress a PHP call that could change preg_last_error().
    if batch.code.sites & MATCH != 0 && !unsafe { super::symfony_zend_pcre_defaults() } {
        return 0;
    }
    let missing = batch.code.sites & !bound;
    if tail {
        let sites = bound | missing;
        if !default_builtins(sites) {
            return 0;
        }
        if missing != 0 || values.len() == 1 {
            out.set_long(sites);
        } else {
            // PHP still joins the first and remaining rows at its original
            // implode and str_repeat call sites, including an empty tail.
            out.set_zend_string(ZendStr::new(&batch.code.bytes[2..], false));
        }
        return sites;
    }
    if missing == 0 {
        if close(&mut batch.code, 12).is_some() {
            out.set_zend_string(ZendStr::new(&batch.code.bytes, false));
        }
    } else if default_builtins(missing) {
        out.set_long(missing);
    }
    0
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dynamic_lookups_require_the_exact_generated_syntax() {
        assert_eq!(
            runtime_lookup(br"'$container->getEnv(\'SKU\')'"),
            Some(false)
        );
        assert_eq!(
            runtime_lookup(b"'$container->targetDir.\\'\\''"),
            Some(false)
        );
        assert_eq!(runtime_lookup(b"'$container->getEnv'"), Some(false));
        assert_eq!(
            runtime_lookup(b"($container->targetDir.''.'/file')"),
            Some(true)
        );
        assert_eq!(
            runtime_lookup(br"['key' => $container->getEnv('string:App\Mode:SHOP.A')]"),
            Some(true)
        );
        assert_eq!(
            runtime_lookup(b"$container->getEnv('a-b:ENV_1')"),
            Some(true)
        );
        assert_eq!(runtime_lookup(b"$container->getEnv('')"), Some(true));
    }

    #[test]
    fn uncertain_matches_are_left_to_php() {
        for name in ["A-B", "a:SHOP/X", "café", "bad processors:ID"] {
            assert_eq!(
                runtime_lookup(format!("$container->getEnv('{name}')").as_bytes()),
                None
            );
        }
        assert_eq!(runtime_lookup(b"$container->getEnv('X'"), None);
        assert_eq!(runtime_lookup(b"$container->getEnv('"), None);
    }

    #[test]
    fn value_first_cache_order_still_places_key_first_in_source() {
        let mut code = Arguments::default();
        code.raw(b"previous\n    ").unwrap();
        let start = code.bytes.len();
        code.raw(b"[\n        0 => 42,\n    ]").unwrap();
        let offset = code.bytes.len();
        code.raw(b"'sku'").unwrap();
        finish_key(&mut code, start, offset).unwrap();
        assert_eq!(
            code.bytes,
            b"previous\n    'sku' => [\n        0 => 42,\n    ]"
        );
    }

    #[test]
    fn closing_indent_is_one_level_less_even_for_empty_maps() {
        for indent in [4, 8, 12, 16, 256] {
            let mut code = Arguments::default();
            code.raw(b"[\n").unwrap();
            close(&mut code, indent).unwrap();
            assert_eq!(
                code.bytes,
                format!("[\n\n{}]", " ".repeat(indent - 4)).as_bytes()
            );
            assert_eq!(code.sites, CLOSE);
        }
        assert!(close(&mut Arguments::default(), 3).is_none());
    }
}
