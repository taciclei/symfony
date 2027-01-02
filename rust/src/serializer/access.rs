//! Whether the property accessor uses a public property itself, and not a method.
use super::{ACCESSOR, call, is, scoped};
use crate::values::declared_field;
use ext_php_rs::ffi::zend_property_info;
use ext_php_rs::prelude::PhpResult;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::ClassEntry;
use std::ffi::{c_char, c_void};

const EXTRACTOR: &str = r"Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor";
const ATTRIBUTE: &[u8] = b"symfony\\component\\propertyinfo\\attribute\\withaccessors";

unsafe extern "C" {
    fn zend_get_attribute_str(
        attributes: *const ZendHashTable,
        name: *const c_char,
        length: usize,
    ) -> *const c_void;
}

/// Whether this extractor only chooses a method that has the name of the property
/// at its end, or that starts with "add". Another one can choose any method.
pub(super) fn standard(accessor: &Zval, extractor: &'static str) -> bool {
    const PUBLIC: i64 = 1;
    declared_field(accessor, ACCESSOR, extractor).is_some_and(|extractor| {
        is(extractor, &[EXTRACTOR])
            && declared_field(extractor, EXTRACTOR, "propertyReflectionFlags")
                .and_then(Zval::long)
                .is_some_and(|flags| flags & PUBLIC != 0)
            && declared_field(extractor, EXTRACTOR, "arrayMutatorPrefixes")
                .and_then(Zval::array)
                .is_some_and(|prefixes| {
                    prefixes
                        .values()
                        .all(|prefix| matches!(prefix.str(), Some("add" | "remove")))
                })
    })
}

/// Whether #[WithAccessors] can give other methods to a property.
pub(super) fn renamed(class: &ClassEntry, name: &str) -> bool {
    // SAFETY: The class owns the descriptor and its attributes.
    unsafe {
        class
            .properties_info
            .get(name)
            .and_then(|info| info.ptr::<zend_property_info>()?.as_ref())
            .is_some_and(|info| {
                !info.attributes.is_null()
                    && !zend_get_attribute_str(
                        info.attributes,
                        ATTRIBUTE.as_ptr().cast(),
                        ATTRIBUTE.len(),
                    )
                    .is_null()
            })
    }
}

/// Whether the accessor has a cache, where another extractor can have written.
fn cached(accessor: &Zval) -> bool {
    declared_field(accessor, ACCESSOR, "cacheItemPool").is_some_and(|pool| {
        !pool.is_null() && !is(pool, &[r"Symfony\Component\Cache\Adapter\NullAdapter"])
    })
}

fn chosen(info: &Zval, attribute: &Zval, kind: &str) -> PhpResult<bool> {
    Ok(!info.is_null()
        && call(info, c"gettype", [])?.str() == Some(kind)
        && (kind == "none" || call(info, c"getname", [])?.str() == attribute.str()))
}

/// Whether the cache of the accessor, if any, agrees to read the property itself.
pub(super) fn reads(accessor: &Zval, class: &Zval, attribute: &Zval) -> PhpResult<bool> {
    if !cached(accessor) {
        return Ok(true);
    }
    let info = scoped(accessor, "getReadInfo", vec![class, attribute])?;
    chosen(&info, attribute, "property")
}

/// The same to write one value or a list.
pub(super) fn writes(
    accessor: &Zval,
    class: &Zval,
    attribute: &Zval,
    kind: &str,
) -> PhpResult<bool> {
    if !cached(accessor) {
        return Ok(true);
    }
    for value in [Zval::null(), Zval::new_array()] {
        let info = scoped(accessor, "getWriteInfo", vec![class, attribute, &value])?;
        if !chosen(&info, attribute, kind)? {
            return Ok(false);
        }
    }
    Ok(true)
}
