//! Arrays of literals and service references in PhpDumper, including the maps produced by resource tags.
//! PHP searches for an identical parameter before handing us the root array.
use super::constructor_arguments::{Arguments, TEXT};
use super::{ArgumentTables, dumper_text, percent};
use crate::values::{Entry, visit};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_dump_is_list(values: &ZendHashTable) -> bool;
}

const LIMIT: usize = 1 << 20;

// PHP caches the original export and collapses doubled percent signs only
// in the expression. Real parameter lookups must go through dumpParameter.
fn interpolate(bytes: &mut Vec<u8>, start: usize) -> Option<()> {
    let text = &bytes[start..];
    let Some(offset) = percent(text) else {
        return Some(());
    };
    if dumper_text::Parts::new(text).next().is_some() {
        return None;
    }
    let mut read = start + offset;
    let mut write = read;
    while read < bytes.len() {
        let b = bytes[read];
        bytes[write] = b;
        write += 1;
        read += 1;
        if b == b'%' && bytes.get(read) == Some(&b'%') {
            read += 1;
        }
    }
    bytes.truncate(write);
    Some(())
}

struct ArrayDump<'a, 'b> {
    tables: &'a ArgumentTables<'a>,
    exports: &'b mut Zval,
    code: Arguments,
    interpolate: bool,
}

impl ArrayDump<'_, '_> {
    fn text(&mut self, text: &[u8]) -> Option<()> {
        let out = &mut self.code;
        if self.interpolate {
            if dumper_text::whole(text).is_some() {
                return None;
            }
            out.sites |= TEXT;
        }
        let start = out.bytes.len();
        // Repeated class names and nested keys can reuse an export that
        // this same batch already validated.
        let pending = self.exports.array()?;
        let saved = if pending.is_empty() {
            None
        } else {
            super::locator_dump::lookup(pending, text)
        };
        if let Some(saved) = saved {
            out.raw(saved.zend_str()?.as_bytes())?;
        } else {
            self.tables
                .export_into(self.exports, &mut out.sites, &mut out.bytes, text, false)?;
        }
        if self.interpolate {
            interpolate(&mut out.bytes, start)?;
        }
        Some(())
    }

    fn item(&mut self, row: Entry<'_>, list: bool, depth: u8) -> Option<()> {
        let value = row.value;
        if value.is_reference() || value.is_indirect() {
            return None;
        }
        if !list {
            if let Some(key) = row.key {
                self.text(key.as_bytes())?;
            } else {
                self.code.integer(row.index as i64)?;
            }
            self.code.raw(b" => ")?;
        }
        if let Some(text) = value.zend_str() {
            self.code.visit(depth)?;
            self.text(text.as_bytes())?;
        } else if let Some(items) = value.array() {
            self.code.visit(depth)?;
            self.array(items, depth + 1)?;
        } else if value.is_object() {
            self.code.visit(depth)?;
            let mut mode = 0;
            let mut typed = false;
            // SAFETY: The array roots the object and the bridge checks the
            // exact Reference layout. Custom string conversions stay in PHP.
            let id =
                unsafe { super::symfony_zend_reference_id(value, &mut mode, &mut typed).as_ref() };
            if let Some(id) = id {
                self.tables.reference_argument::<false>(
                    mode,
                    id,
                    &mut self.code,
                    Some(self.exports),
                )?;
            } else {
                self.tables.variable(value, &mut self.code)?;
            }
        } else {
            self.tables
                .argument::<false>(value, &mut self.code, depth)?;
        }
        (self.code.bytes.len() <= LIMIT).then_some(())
    }

    fn array(&mut self, values: &ZendHashTable, depth: u8) -> Option<()> {
        // A nested array may itself stand for a parameter. The original
        // strict search can be omitted only when no size could match.
        let search = depth != 0 && self.interpolate && !values.is_empty();
        if search {
            self.tables.distinct(values.len())?;
        }
        self.code.array(search)?;
        // SAFETY: The caller roots the input and all nested arrays. Zend
        // knows whether holes or mixed storage still form a PHP list.
        let list = unsafe { symfony_zend_dump_is_list(values) };
        let mut first = true;
        if !visit(values, |row| {
            if !first && self.code.raw(b", ").is_none() {
                return false;
            }
            first = false;
            self.item(row, list, depth).is_some()
        }) {
            return None;
        }
        self.code.raw(b"]")
    }
}

unsafe extern "C" {
    fn symfony_zend_stage_receiver(pending: &mut Zval, tables: &ArgumentTables<'_>) -> bool;
}

/// A new dumper has no exports for the private receiver yet. Visit its
/// positional arguments before the class, exactly as addNewInstance does.
/// Only stage values that cannot call back or require parameter resolution.
pub(super) fn receiver(
    tables: &ArgumentTables<'_>,
    class: &[u8],
    arguments: &ZendHashTable,
    out: &mut Arguments,
) -> Option<(Zval, i64)> {
    if arguments.len() > 4096 || class.len() > 4096 || memchr::memchr2(b'%', b'/', class).is_some()
    {
        return None;
    }
    let mut pending = Zval::new();
    // SAFETY: The checked dumper roots the current frame. The bridge
    // initializes a private array only for the real dumper invocation.
    if !unsafe { symfony_zend_stage_receiver(&mut pending, tables) } {
        return None;
    }
    let mut dump = ArrayDump {
        tables,
        exports: &mut pending,
        code: Arguments::default(),
        interpolate: true,
    };
    for (i, value) in crate::values::packed(arguments)?.iter().enumerate() {
        if i > 0 {
            dump.code.raw(b", ")?;
        }
        if dump.code.bytes.len() > LIMIT
            || value.is_reference()
            || value.is_indirect()
            || value.is_object()
        {
            return None;
        }
        if let Some(text) = value.zend_str() {
            dump.code.visit(0)?;
            dump.text(text.as_bytes())?;
        } else if let Some(array) = value.array() {
            dump.array(array, 1)?;
        } else {
            tables.argument::<false>(value, &mut dump.code, 0)?;
        }
    }
    let mut literal = Vec::with_capacity(class.len() + 2);
    let mut sites = dump.code.sites | TEXT;
    tables.export_into(dump.exports, &mut sites, &mut literal, class, true)?;
    let tail = super::instance_statements::begin(out, b"", &literal, None, !arguments.is_empty())?;
    out.raw(&dump.code.bytes)?;
    tail.finish(out)?;
    Some((pending, sites))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_array_dump(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    values: &ZendHashTable,
    exports: &mut Zval,
    interpolate: bool,
    bound: i64,
) {
    // Empty maps still bind array_is_list and implode on the first call.
    // Avoid allocating a scratch buffer for this common case.
    if values.is_empty() {
        let missing = super::constructor_arguments::ARRAY & !bound;
        if missing == 0 {
            out.set_zend_string(ZendStr::new(b"[]", false));
        } else if super::argument_builtins(missing) {
            out.set_long(missing);
        }
        return;
    }

    let mut dump = ArrayDump {
        tables,
        exports,
        code: Arguments::default(),
        interpolate,
    };
    if dump.code.bytes.try_reserve(32 + values.len() * 32).is_err()
        || dump.array(values, 0).is_none()
    {
        return;
    }
    let code = dump.code;
    // SAFETY: Inspect only this request's PCRE error and configured limits.
    if code.sites & TEXT != 0 && !unsafe { super::symfony_zend_pcre_defaults() } {
        return;
    }
    let missing = code.sites & !bound;
    if missing == 0 {
        out.set_zend_string(ZendStr::new(&code.bytes, false));
    } else if super::argument_builtins(missing) {
        out.set_long(missing);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn escapes_only_the_current_literal_once() {
        for (input, expected) in [
            ("'plain'", "'plain'"),
            ("'a%%b'", "'a%b'"),
            ("'%%id%%'", "'%id%'"),
            ("'%%%%%'", "'%%%'"),
            ("'100% done'", "'100% done'"),
        ] {
            let mut bytes = format!("['%%', {input}").into_bytes();
            interpolate(&mut bytes, 7).unwrap();
            assert_eq!(bytes, format!("['%%', {expected}").as_bytes());
        }
    }

    #[test]
    fn a_parameter_aborts_before_compaction() {
        for original in ["'a%id%b'", "'%%:%service%'", "'%id%%'"] {
            let mut bytes = original.as_bytes().to_vec();
            assert!(interpolate(&mut bytes, 0).is_none());
            assert_eq!(bytes, original.as_bytes());
        }
    }
}
