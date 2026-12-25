use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

use crate::registry::copy;
use crate::values::{declared_field, lookup_string};

const PATH: &str = r"Symfony\Component\PropertyAccess\PropertyPath";
const ACCESS: &str = r"Symfony\Component\PropertyInfo\PropertyReadInfo";

unsafe extern "C" {
    fn symfony_zend_public_slot(value: *const Zval, name: *const ZendStr) -> *const Zval;
}

/// Read a public property that PropertyAccessor already resolved. Accessors,
/// hooks, lazy objects and uninitialized properties are left to PHP.
fn property<'a>(object: &'a Zval, name: &Zval, cache: &ZendHashTable) -> Option<&'a Zval> {
    // SAFETY: A live object keeps its class and the name of that class.
    let class = unsafe { &*(*object.object()?.ce).name };
    let class = cache.get(class.as_str().ok()?)?.dereference().array()?;
    let access = lookup_string(class, name)?;
    if declared_field(access, ACCESS, "type")?.str()? != "property"
        || declared_field(access, ACCESS, "visibility")?.str()? != "public"
    {
        return None;
    }
    let name = declared_field(access, ACCESS, "name")?.zend_str()?;
    // SAFETY: The object owns the slot. No PHP code runs before the copy.
    unsafe { symfony_zend_public_slot(object, name).as_ref() }
}

/// Follow "name.name[key]" without running any PHP code.
fn read<'a>(root: &'a Zval, path: &Zval, cache: &ZendHashTable) -> Option<&'a Zval> {
    let text = path.str()?;
    let bytes = text.as_bytes();
    let mut value = root;
    let mut rest = 0;
    while rest < bytes.len() {
        let first = rest == 0;
        let index = bytes[rest] == b'[';
        if !first && !index && bytes[rest] != b'.' {
            return None;
        }
        let start = rest + usize::from(index || !first);
        let end = bytes[start..]
            .iter()
            .position(|byte| match byte {
                b']' => index,
                b'.' | b'[' => !index,
                _ => false,
            })
            .map(|length| start + length);
        let end = if index {
            end?
        } else {
            end.unwrap_or(text.len())
        };
        // Leave escapes, optional segments, wildcards and mistakes to PHP.
        if end == start
            || bytes[start..end]
                .iter()
                .any(|byte| matches!(byte, b'\\' | b'?' | b'*' | b']' | b'\n'))
        {
            return None;
        }
        rest = end + usize::from(index);
        let mut name = Zval::new();
        name.set_string(&text[start..end], false).ok()?;
        value = if index {
            lookup_string(value.array()?, &name)?
        } else {
            property(value, &name, cache)?
        }
        .dereference();
    }
    (rest > 0).then_some(value)
}

// Null leaves the call to PHP. Nothing has run then, and reading again a
// property that contains null has no effect.
#[php_function]
pub fn symfony_rust_read_path(root: &Zval, path: &Zval, cache: &Zval) -> Option<Zval> {
    let path = path.dereference();
    let path = if path.is_string() {
        path
    } else {
        declared_field(path, PATH, "pathAsString")?
    };
    read(root.dereference(), path, cache.dereference().array()?).map(copy)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_read_path))
}
