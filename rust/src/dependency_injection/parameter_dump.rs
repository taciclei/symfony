//! Compile references to frozen parameters. A missing or dynamic name must
//! still be looked up by the generated container when the service runs.
use super::constructor_arguments::{ARRAY, Arguments, EXPORT, ID};
use super::{
    ArgumentTables, argument_builtins, container_maps::quoted, locator_dump::lookup, slot,
};
use crate::values::visit;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

#[repr(C)]
struct Parameters<'a> {
    values: &'a ZendHashTable,
    dynamic: &'a ZendHashTable,
    deprecated: &'a ZendHashTable,
    required: &'a ZendHashTable,
}

unsafe extern "C" {
    fn symfony_zend_dump_parameters<'a>(
        tables: &'a ArgumentTables<'a>,
        parameters: *mut Parameters<'a>,
    ) -> bool;
}

/// Resolve a plain Parameter in a statement without publishing a cache
/// change. The first export of a string still belongs to dumpParameter().
pub(super) fn argument(
    tables: &ArgumentTables<'_>,
    name: &Zval,
    out: &mut Arguments,
) -> Option<()> {
    if !name.is_string() || name.is_reference() || name.is_indirect() {
        return None;
    }
    let mut fields = std::mem::MaybeUninit::uninit();
    // SAFETY: The live dumper owns the four tables. Only a successful
    // check of the exact frozen bag initializes every pointer.
    let parameters = unsafe {
        if !symfony_zend_dump_parameters(tables, fields.as_mut_ptr()) {
            return None;
        }
        fields.assume_init()
    };
    let value = slot(parameters.values, name)?;
    if slot(parameters.dynamic, name).is_some_and(|flag| flag.bool() != Some(false)) {
        return None;
    }
    parameters.validate(name, value)?;
    if let Some(text) = value.zend_str() {
        let literal = slot(tables.exported, value)?;
        if literal.is_reference() || literal.is_indirect() {
            return None;
        }
        tables.unchanged(text.as_bytes())?;
        out.visit(0)?;
        return out.raw(literal.zend_str()?.as_bytes());
    }
    if value.is_array() {
        return None;
    }
    tables.argument::<false>(value, out, 0)
}

fn access(bytes: &mut Vec<u8>, name: &[u8], dynamic: bool) -> Option<()> {
    if name.len() > 4096 {
        return None;
    }
    bytes.try_reserve(32 + 2 * name.len()).ok()?;
    bytes.extend_from_slice(if dynamic {
        b"$container->getParameter("
    } else {
        b"$container->parameters["
    });
    quoted(bytes, name)?;
    bytes.push(if dynamic { b')' } else { b']' });
    Some(())
}

// A nonempty parameter is always read from the container. Walk its leaves
// in PHP order to populate the export cache without building a discarded
// array expression. A callback at any depth aborts the entire delta.
struct ParameterExports<'a, 'b> {
    tables: &'a ArgumentTables<'a>,
    pending: &'b mut Zval,
    scratch: Vec<u8>,
    sites: i64,
    remaining: usize,
    budget: usize,
}

impl ParameterExports<'_, '_> {
    fn text(&mut self, key: &[u8]) -> Option<()> {
        self.budget = self.budget.checked_sub(key.len())?;
        if key.len() > 4096 {
            return None;
        }
        let pending = self.pending.array()?;
        if !pending.is_empty() && lookup(pending, key).is_some() {
            return Some(());
        }
        if let Some(saved) = lookup(self.tables.exported, key) {
            self.tables.unchanged(key)?;
            if saved.is_indirect() || saved.is_reference() || !saved.is_string() {
                return None;
            }
            return Some(());
        }
        self.scratch.clear();
        self.tables
            .export_into(self.pending, &mut self.sites, &mut self.scratch, key, false)
    }

    fn array(&mut self, items: &ZendHashTable, depth: u8) -> Option<()> {
        if depth > 32 {
            return None;
        }
        self.remaining = self.remaining.checked_sub(items.len())?;
        visit(items, |item| {
            let value = item.value;
            if value.is_reference()
                || value.is_indirect()
                || item
                    .key
                    .is_some_and(|key| self.text(key.as_bytes()).is_none())
            {
                return false;
            }
            if let Some(text) = value.zend_str() {
                self.text(text.as_bytes()).is_some()
            } else if let Some(nested) = value.array() {
                self.array(nested, depth + 1).is_some()
            } else {
                value.is_long() || value.is_bool() || value.is_null() || value.is_double()
            }
        })
        .then_some(())
    }
}

impl Parameters<'_> {
    fn validate(&self, name: &Zval, value: &Zval) -> Option<()> {
        // Only get() can trigger a deprecation or reject an empty value.
        if slot(self.deprecated, name).is_some()
            || slot(self.required, name).is_some()
            || value.is_reference()
            || value.is_indirect()
            || value.is_object()
            // PHP checks truthiness after rendering. Casting NaN to bool warns.
            || value.double().is_some_and(f64::is_nan)
        {
            return None;
        }
        Some(())
    }

    fn expression(
        &self,
        tables: &ArgumentTables<'_>,
        name: &Zval,
        exports: &mut Zval,
        bound: i64,
    ) -> Option<Zval> {
        let key = name.zend_str()?.as_bytes();
        let mut result = Zval::new();
        let mut code = Arguments::default();
        let value = slot(self.values, name);
        let dynamic = value.is_none()
            || match slot(self.dynamic, name) {
                None => false,
                Some(flag) => flag.bool()?,
            };

        if dynamic {
            code.sites = EXPORT | ID;
            access(&mut code.bytes, key, true)?;
        } else {
            let value = value?;
            self.validate(name, value)?;
            if let Some(array) = value.array() {
                if array.is_empty() {
                    code.sites = ARRAY;
                    code.raw(b"[]")?;
                } else {
                    let mut batch = ParameterExports {
                        tables,
                        pending: exports,
                        scratch: Vec::new(),
                        sites: ARRAY | EXPORT | ID,
                        remaining: 4096,
                        budget: 1 << 20,
                    };
                    batch.array(array, 0)?;
                    code.sites = batch.sites;
                    access(&mut code.bytes, key, false)?;
                }
            } else if let Some(text) = value.zend_str() {
                if let Some(saved) = slot(tables.exported, value) {
                    tables.unchanged(text.as_bytes())?;
                    if saved.is_reference() || saved.is_indirect() || !saved.is_string() {
                        return None;
                    }
                    return Some(saved.shallow_clone());
                }
                tables.export_into(
                    exports,
                    &mut code.sites,
                    &mut code.bytes,
                    text.as_bytes(),
                    false,
                )?;
            } else {
                tables.argument::<false>(value, &mut code, 0)?;
            }
        }
        let missing = code.sites & !bound;
        if missing == 0 {
            result.set_zend_string(ZendStr::new(&code.bytes, false));
        } else if argument_builtins(missing) {
            result.set_long(missing);
        } else {
            return None;
        }
        Some(result)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_dump(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    parameters: &Parameters<'_>,
    name: &Zval,
    exports: &mut Zval,
    bound: i64,
) {
    if let Some(code) = parameters.expression(tables, name, exports, bound) {
        *out = code;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parameter_names_are_quoted_once_without_interpolation() {
        let mut bytes = Vec::new();
        access(&mut bytes, br"App\O'Neil%%", false).unwrap();
        assert_eq!(bytes, br"$container->parameters['App\\O\'Neil%%']");
        bytes.clear();
        access(&mut bytes, b"0", true).unwrap();
        assert_eq!(bytes, b"$container->getParameter('0')");
    }

    #[test]
    fn leave_multiline_and_binary_names_to_php() {
        for key in [b"a\nb", b"a\0b"] {
            assert!(access(&mut vec![], key, false).is_none());
        }
        assert!(access(&mut vec![], &[b'p'; 4097], true).is_none());
    }
}
