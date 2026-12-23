//! Emit service closures in PHP evaluation order. The expression follows
//! aliases, whereas the Closure attribute describes the declared reference.
use super::constructor_arguments::{Arguments, CLASS, TEXT};
use super::{ArgumentTables, entry};
use crate::values::{builtin_function, declared_field};
use ext_php_rs::types::{ZendStr, Zval};

const TYPE: i64 = 256;
const EXPLICIT_NULLABLE: i64 = 512;

fn builtins(sites: i64) -> bool {
    super::argument_builtins(sites)
        && (sites & TYPE == 0
            || builtin_function(
                r"symfony\component\dependencyinjection\dumper\str_replace",
                "str_replace",
            ))
        && (sites & EXPLICIT_NULLABLE == 0
            || builtin_function(
                r"symfony\component\dependencyinjection\dumper\substr",
                "substr",
            ))
        && (sites & CLASS == 0
            || builtin_function(
                r"symfony\component\dependencyinjection\dumper\implode",
                "implode",
            ))
}

fn return_type(out: &mut Arguments, name: &[u8], behavior: i64) -> Option<()> {
    if name.len() > 4096 {
        return None;
    }
    out.sites |= TYPE;
    let explicit = name.strip_prefix(b"?");
    if explicit.is_some() {
        out.sites |= EXPLICIT_NULLABLE;
    }
    let name = explicit.unwrap_or(name);
    // EXCEPTION_ON_INVALID_REFERENCE (1) and runtime exceptions are required.
    out.raw(if explicit.is_some() || behavior > 1 {
        b": ?\\"
    } else {
        b": \\"
    })?;
    let mut from = 0;
    for i in memchr::memchr2_iter(b'|', b'&', name) {
        out.raw(&name[from..=i])?;
        out.raw(b"\\")?;
        from = i + 1;
    }
    out.raw(&name[from..])
}

impl ArgumentTables<'_> {
    fn closure_literal(&self, text: &[u8], exports: &mut Zval, out: &mut Arguments) -> Option<()> {
        out.sites |= TEXT;
        self.export_into(exports, &mut out.sites, &mut out.bytes, text, true)
    }

    fn closure(&self, value: &Zval, exports: &mut Zval) -> Option<Arguments> {
        if value.is_indirect() || value.is_reference() {
            return None;
        }
        let mut out = Arguments::default();
        if !value.is_object() {
            out.raw(b"fn () => ")?;
            if let Some(text) = value.zend_str() {
                self.closure_literal(text.as_bytes(), exports, &mut out)?;
            } else {
                self.argument::<false>(value, &mut out, 0)?;
            }
            return Some(out);
        }

        let mut mode = 0;
        let mut typed = false;
        // SAFETY: The argument roots this object. Zend admits only initialized
        // Reference and TypedReference instances with the exact field layout.
        let id =
            unsafe { super::symfony_zend_reference_id(value, &mut mode, &mut typed).as_ref()? };
        self.reference_argument::<false>(mode, id, &mut out, Some(exports))?;
        let body = out.bytes.len();
        let name = id.zend_str()?.as_bytes();
        out.raw(br"#[\Closure(name: ")?;
        self.closure_literal(name, exports, &mut out)?;
        if let Some(definition) = entry(self.calls.definitions, id) {
            if entry(self.calls.aliases, id).is_some() {
                return None;
            }
            let class = declared_field(
                definition,
                r"Symfony\Component\DependencyInjection\Definition",
                "class",
            )?;
            if class.is_reference() {
                return None;
            }
            if !class.is_null() {
                let class = class.zend_str()?.as_bytes();
                if !class.is_empty() && class != b"0" && class != name {
                    out.raw(b", class: ")?;
                    self.closure_literal(class, exports, &mut out)?;
                }
            }
        }
        out.raw(b")] fn ()")?;
        if typed {
            let ty = declared_field(
                value,
                r"Symfony\Component\DependencyInjection\TypedReference",
                "type",
            )?;
            if ty.is_reference() {
                return None;
            }
            return_type(&mut out, ty.zend_str()?.as_bytes(), mode)?;
        }
        out.raw(b" => ")?;
        // PHP dumps the body first, including its class export. Keep that
        // cache order, then move the prefix into place in the same buffer.
        out.bytes.rotate_left(body);
        Some(out)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_closure_dump(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    value: &Zval,
    exports: &mut Zval,
    bound: i64,
) {
    let Some(code) = tables.closure(value, exports) else {
        return;
    };
    // SAFETY: The query only reads this request's PCRE settings.
    if code.sites & TEXT != 0 && !unsafe { super::symfony_zend_pcre_defaults() } {
        return;
    }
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

    #[test]
    fn invalid_behavior_and_explicit_nullable_prefix_are_independent() {
        for mode in 0..=4 {
            let mut out = Arguments::default();
            return_type(&mut out, b"Item", mode).unwrap();
            assert_eq!(out.sites, TYPE);
            let expected: &[u8] = if mode > 1 { br": ?\Item" } else { br": \Item" };
            assert_eq!(out.bytes, expected);
            out.bytes.clear();
            return_type(&mut out, b"?Item", mode).unwrap();
            assert_eq!(out.sites, TYPE | EXPLICIT_NULLABLE);
            assert_eq!(out.bytes, br": ?\Item");
        }
    }

    #[test]
    fn preserve_compound_type_spelling_and_binary_names() {
        let mut out = Arguments::default();
        return_type(&mut out, b"App\\A|B&C\xff", 1).unwrap();
        assert_eq!(out.bytes, b": \\App\\A|\\B&\\C\xff");
        out.bytes.clear();
        return_type(&mut out, b"?\\A", 1).unwrap();
        assert_eq!(out.bytes, br": ?\\A");
    }

    #[test]
    fn oversized_type_returns_control_to_php() {
        let mut out = Arguments::default();
        assert!(return_type(&mut out, &[b'A'; 4097], 1).is_none());
        assert_eq!(out.sites, 0);
        assert!(out.bytes.is_empty());
    }
}
