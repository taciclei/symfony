//! Render the two parameter metadata tables without resolving placeholders
//! or touching PhpDumper's export cache. The bag stays owned by PHP.
use super::inheritance::numeric;
use crate::values::{builtin_function, dense_buckets, visit};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

const LIMIT: usize = 1 << 20;
const MULTILINE: i64 = 2;

pub(super) fn builtins(deprecated: bool, lines: bool) -> bool {
    macro_rules! dumper {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\dependencyinjection\dumper\", $name),
                $name,
            )
        };
    }
    dumper!("var_export")
        && (lines || (dumper!("ksort") && dumper!("str_contains")))
        && (!lines || dumper!("explode"))
        && (!(deprecated || lines) || (dumper!("array_map") && dumper!("implode")))
}

#[derive(Default)]
pub(super) struct Rows {
    pub(super) bytes: Vec<u8>,
    pub(super) multiline: bool,
}

impl Rows {
    fn literal(&mut self, text: &[u8]) -> Option<()> {
        if text.len() > 4096 {
            return None;
        }
        let out = &mut self.bytes;
        out.try_reserve(2 * text.len() + 16).ok()?;
        out.push(b'\'');
        let mut start = 0;
        for (i, &byte) in text.iter().enumerate() {
            match byte {
                b'\'' | b'\\' => {
                    out.extend_from_slice(&text[start..i]);
                    out.push(b'\\');
                    start = i;
                }
                0 | b'\n' => {
                    out.try_reserve(i - start + 12).ok()?;
                    out.extend_from_slice(&text[start..i]);
                    if byte == 0 {
                        out.extend_from_slice(br#"' . "\0" . '"#);
                    } else {
                        self.multiline = true;
                        out.extend_from_slice(br#"'."\n".'"#);
                    }
                    start = i + 1;
                }
                _ => {}
            }
        }
        out.extend_from_slice(&text[start..]);
        out.push(b'\'');
        (out.len() <= LIMIT).then_some(())
    }

    fn message(&mut self, value: &Zval) -> Option<()> {
        if value.is_reference() || value.is_indirect() {
            return None;
        }
        self.literal(value.zend_str()?.as_bytes())
    }

    fn row(&mut self, key: &[u8], value: &Zval, deprecated: bool) -> Option<()> {
        self.bytes.extend_from_slice(b"        ");
        self.literal(key)?;
        self.bytes.extend_from_slice(b" => ");
        if deprecated {
            if value.is_reference() || value.is_indirect() {
                return None;
            }
            let fields = value.array()?;
            if fields.nNumUsed > 16 {
                return None;
            }
            self.bytes.push(b'[');
            let mut first = true;
            // array_map preserves the iteration order, implode ignores keys.
            if !visit(fields, |field| {
                if !first {
                    self.bytes.extend_from_slice(b", ");
                }
                first = false;
                self.message(field.value).is_some()
            }) {
                return None;
            }
            self.bytes.push(b']');
        } else {
            self.message(value)?;
        }
        self.bytes.extend_from_slice(b",\n");
        (self.bytes.len() <= LIMIT).then_some(())
    }
}

pub(super) fn render(values: &ZendHashTable, deprecated: bool, tail: bool) -> Option<Rows> {
    let mut entries = dense_buckets(values)?;
    if tail {
        // PHP sorted the table and exported this row. A single-line string
        // key establishes both str_contains and the direct var_export.
        let (first, rest) = entries.split_first()?;
        // SAFETY: The live input table owns every key until this call returns.
        let key = unsafe { first.key.as_ref()? }.as_bytes();
        if key.len() > 4096 || key.contains(&b'\n') {
            return None;
        }
        if rest.is_empty() {
            return Some(Rows::default());
        }
        entries = rest;
    }
    let mut rows = Rows::default();
    rows.bytes
        .try_reserve(entries.len() * if deprecated { 112 } else { 64 })
        .ok()?;
    let mut sorted = Vec::new();
    if !tail && entries.len() > 1 {
        sorted.try_reserve(entries.len()).ok()?;
    }
    for entry in entries {
        // SAFETY: The input table roots all dense buckets throughout this call.
        let key = unsafe { entry.key.as_ref()? }.as_bytes();
        // SORT_REGULAR compares numeric strings by value. Let PHP handle
        // those and integer keys, including ties and mixed orderings.
        if key.len() > 4096 || numeric(key) {
            return None;
        }
        if tail || entries.len() == 1 {
            rows.row(key, &entry.val, deprecated)?;
        } else {
            sorted.push((key, &entry.val));
        }
    }
    // String keys are unique. Binary ordering is enough after the checks above.
    sorted.sort_unstable_by(|a, b| a.0.cmp(b.0));
    for (key, value) in sorted {
        rows.row(key, value, deprecated)?;
    }
    Some(rows)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_metadata(
    out: &mut Zval,
    values: &ZendHashTable,
    deprecated: bool,
    bound: i64,
) {
    let tail = bound == 0;
    if tail && !builtins(deprecated, false) {
        return;
    }
    let Some(rows) = render(values, deprecated, tail) else {
        return;
    };
    if rows.multiline {
        if bound != MULTILINE {
            if builtins(deprecated, true) {
                out.set_long(MULTILINE);
            }
            return;
        }
        // doExport creates a closure for each multiline value.
        if !builtin_function(
            r"symfony\component\dependencyinjection\dumper\var_export",
            "var_export",
        ) {
            return;
        }
    }
    out.set_zend_string(ZendStr::new(&rows.bytes, false));
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn export_keeps_opaque_bytes_and_percent_markers() {
        let mut rows = Rows::default();
        rows.literal(b"\xff%env(REGION)%\\O'Reilly").unwrap();
        assert_eq!(rows.bytes, b"'\xff%env(REGION)%\\\\O\\'Reilly'");
        assert!(!rows.multiline);
    }

    #[test]
    fn newlines_and_zero_bytes_use_distinct_separators() {
        let mut rows = Rows::default();
        rows.literal(b"\0\0\nX\r\n").unwrap();
        assert_eq!(
            rows.bytes,
            b"'' . \"\\0\" . '' . \"\\0\" . ''.\"\\n\".'X\r'.\"\\n\".''"
        );
        assert!(rows.multiline);
    }

    #[test]
    fn size_includes_escapes() {
        let mut rows = Rows::default();
        assert!(rows.literal(&[b'x'; 4097]).is_none());
        rows.bytes.resize(LIMIT - 4, 0);
        assert_eq!(rows.literal(b"'"), Some(()));
        assert_eq!(rows.bytes.len(), LIMIT);
        assert_eq!(rows.literal(b""), None);
    }
}
