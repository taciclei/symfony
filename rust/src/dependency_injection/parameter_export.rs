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

#[cfg(test)]
mod tests {
    use super::*;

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
