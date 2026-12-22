//! ResolveAutowireInlineAttributesPass runs after a definition's children.
//! Keep reflection callbacks in PHP, including unrelated parameter attributes
//! whose class may need autoloading for ReflectionAttribute::IS_INSTANCEOF.

use super::{ScanMode, definition_roots, symfony_zend_path_fragment, symfony_zend_service_tags};
use crate::values::builtin_function;
use ext_php_rs::ffi::zend_arg_info;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::ffi::c_void;
use std::io::Write;

unsafe extern "C" {
    fn symfony_zend_autowire_class(value: &Zval, wired: &mut bool) -> *const Zval;
    fn symfony_zend_inline_attribute(value: &Zval, attribute: *const c_void) -> bool;
}

pub(super) fn inactive(value: &Zval) -> Option<bool> {
    let mut wired = false;
    // SAFETY: The scanner owns this ordinary definition throughout the read.
    let class = unsafe { symfony_zend_autowire_class(value, &mut wired).as_ref()? };
    if !wired || class.is_null() || matches!(class.zend_str()?.as_bytes(), b"" | b"0") {
        return Some(true);
    }
    // Abstract services can have inline dependencies. Only the ignore tag
    // suppresses inspection and it never suppresses traversal of children.
    // SAFETY: The tags belong to the same definition. No callbacks can run.
    let tags = unsafe { symfony_zend_service_tags(value).as_ref()? };
    Some(
        tags.get("container.ignore_attributes")
            .is_some_and(|v| !v.dereference().is_null()),
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_autowire_inline_walk(
    out: &mut Zval,
    definitions: &ZendHashTable,
    start: usize,
    observed: bool,
) {
    definition_roots(
        out,
        definitions,
        start,
        observed,
        ScanMode::AutowireInline,
        true,
    );
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Input {
    Missing,
    EmptyString,
    Supplied,
    Inline,
}

#[derive(Debug, PartialEq, Eq)]
enum Source {
    Skip,
    Reflect,
    Explicit,
}

fn select(input: Input, named: bool, annotated: bool, loaded: bool) -> Option<Source> {
    match input {
        Input::Inline => Some(Source::Explicit),
        Input::Supplied => Some(Source::Skip),
        Input::EmptyString if named => Some(Source::Skip),
        Input::Missing | Input::EmptyString if !loaded => None,
        Input::Missing | Input::EmptyString if annotated => Some(Source::Reflect),
        Input::Missing | Input::EmptyString => Some(Source::Skip),
    }
}

fn string_slot<'a>(table: &'a ZendHashTable, key: &[u8]) -> Option<&'a Zval> {
    // SAFETY: The table owns the borrowed slot until the bridge returns.
    unsafe { symfony_zend_path_fragment(table, key.as_ptr(), key.len()).as_ref() }
}

fn plan(
    parameters: &[zend_arg_info],
    attributes: u64,
    arguments: &ZendHashTable,
    child: bool,
    attribute: *const c_void,
) -> Option<Zval> {
    let loaded = !attribute.is_null();
    let mut result = Zval::null();
    if arguments.is_empty() && attributes == 0 && loaded {
        return Some(result);
    }
    let mut key = Vec::new();
    let mut sources = None;
    for (index, parameter) in parameters.iter().enumerate() {
        let mut named = false;
        let slot = if arguments.is_empty() {
            None
        } else {
            // SAFETY: The live user method owns the parameter's byte string.
            let name = unsafe { parameter.name.as_ref()? };
            key.clear();
            key.push(b'$');
            key.extend_from_slice(name.as_bytes());
            if let Some(value) = string_slot(arguments, &key) {
                named = true;
                Some(value)
            } else if child {
                key.clear();
                write!(key, "index_{index}").ok()?;
                string_slot(arguments, &key)
            } else {
                arguments.get_index(index as i64)
            }
        };
        let input = match slot {
            None => Input::Missing,
            // A preceding attribute constructor could rebind a later argument.
            Some(value) if value.is_reference() => return None,
            Some(value) if value.zend_str().is_some_and(|s| s.as_bytes().is_empty()) => {
                Input::EmptyString
            }
            Some(value) if value.is_object() => {
                // SAFETY: Zend checks the object against an already linked class.
                if unsafe { symfony_zend_inline_attribute(value, attribute) } {
                    Input::Inline
                } else {
                    Input::Supplied
                }
            }
            Some(_) => Input::Supplied,
        };
        let mut source = Zval::null();
        match select(input, named, attributes & (1 << index) != 0, loaded)? {
            Source::Skip => continue,
            Source::Reflect => {}
            Source::Explicit if child || named => source.set_zend_string(ZendStr::new(&key, false)),
            Source::Explicit => source.set_long(index as i64),
        }
        sources
            .get_or_insert_with(|| ZendHashTable::with_capacity(1))
            .insert(index as i64, source)
            .ok()?;
    }
    if let Some(table) = sources {
        result.set_hashtable(table);
    }
    Some(result)
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_autowire_inline(
    out: &mut Zval,
    params: *const zend_arg_info,
    count: u32,
    attributes: u64,
    arguments: &ZendHashTable,
    child: bool,
    attribute: *const c_void,
) -> bool {
    // Keep user hooks in ContainerBuilder::__construct and setDefinition.
    if !builtin_function(
        r"symfony\component\dependencyinjection\interface_exists",
        "interface_exists",
    ) || !builtin_function(r"symfony\component\dependencyinjection\strcspn", "strcspn")
    {
        return false;
    }
    if count == 0 {
        return true;
    }
    // SAFETY: The adapter accepts only non-variadic user methods with 1..=64
    // descriptors and keeps the method alive for this callback-free scan.
    let parameters = unsafe { std::slice::from_raw_parts(params, count as usize) };
    let Some(result) = plan(parameters, attributes, arguments, child, attribute) else {
        return false;
    };
    *out = result;
    true
}

#[cfg(test)]
mod tests {
    use super::{Input::*, Source::*, select};

    #[test]
    fn only_positional_empty_strings_are_placeholders() {
        assert_eq!(Some(Skip), select(EmptyString, true, true, true));
        assert_eq!(Some(Reflect), select(EmptyString, false, true, true));
        assert_eq!(Some(Skip), select(EmptyString, false, false, true));
        assert_eq!(Some(Skip), select(Supplied, false, true, true));
        assert_eq!(Some(Explicit), select(Inline, true, true, true));
    }

    #[test]
    fn reflection_can_autoload_the_filter_even_without_attributes() {
        assert_eq!(None, select(Missing, false, false, false));
        assert_eq!(None, select(EmptyString, false, true, false));
        assert_eq!(Some(Skip), select(EmptyString, true, false, false));
        assert_eq!(Some(Skip), select(Missing, false, false, true));
        assert_eq!(Some(Reflect), select(Missing, false, true, true));
    }
}
