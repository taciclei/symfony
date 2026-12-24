use crate::values::{builtin_function, packed};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::mem::{ManuallyDrop, MaybeUninit};

unsafe extern "C" {
    fn symfony_zend_entry_index(map: &mut ZendHashTable, key: &ZendStr, index: usize);
    fn symfony_zend_entry_defaults(
        result: &mut MaybeUninit<Zval>,
        defaults: &ZendHashTable,
        name: &Zval,
        canonical: bool,
    );
    fn symfony_zend_entry_pack(result: &mut MaybeUninit<Zval>, fields: *const Zval);
}

// The normal accessors return lists of method and scheme names. PHP handles
// other shapes, including associative keys and values that require warnings.
fn restrictions(values: &Zval) -> Option<Zval> {
    let list = packed(values.array()?)?;
    if list.is_empty() {
        return Some(Zval::new());
    }
    let mut result = Zval::new_array();
    let map = result.array_mut()?;
    for (index, value) in list.iter().enumerate() {
        let key = value.zend_str()?;
        // SAFETY: The list roots the string. The fresh map contains only
        // integer offsets and Zend handles numeric string keys and duplicates.
        unsafe { symfony_zend_entry_index(map, key, index) }
    }
    Some(result)
}

fn entry(
    [_, name, vars, slash, variable]: &[Zval; 5],
    defaults: &Zval,
    condition: &Zval,
    methods: &Zval,
    schemes: &Zval,
) -> Option<[Zval; 7]> {
    if !condition.zend_str()?.as_bytes().is_empty()
        || !name.is_string()
        || !(vars.is_string() || vars.is_array() || vars.is_null())
        || !slash.is_bool()
        || !variable.is_bool()
        || !builtin_function(
            r"symfony\component\routing\matcher\dumper\array_flip",
            "array_flip",
        )
    {
        return None;
    }
    let defaults = defaults.array()?;
    let canonical = defaults
        .get("_canonical_route")
        .map(Zval::dereference)
        .filter(|v| !v.is_null());
    let methods = restrictions(methods)?;
    let schemes = restrictions(schemes)?;
    let mut attributes = MaybeUninit::uninit();
    // SAFETY: The helper initializes a new array from the borrowed defaults.
    // The chosen name is copied by value, including when it was a reference.
    let attributes = unsafe {
        symfony_zend_entry_defaults(
            &mut attributes,
            defaults,
            canonical.unwrap_or(name),
            canonical.is_some(),
        );
        attributes.assume_init()
    };
    Some([
        attributes,
        vars.shallow_clone(),
        methods,
        schemes,
        slash.shallow_clone(),
        variable.shallow_clone(),
        Zval::new(),
    ])
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_entry(
    result: &mut MaybeUninit<Zval>,
    args: &[Zval; 5],
    defaults: &Zval,
    condition: &Zval,
    methods: &Zval,
    schemes: &Zval,
) -> bool {
    let Some(fields) = entry(args, defaults, condition, methods, schemes) else {
        return false;
    };
    let fields = ManuallyDrop::new(fields);
    // SAFETY: Transfer all seven initialized values into a packed Zend array.
    // No field remains owned by Rust after this call.
    unsafe { symfony_zend_entry_pack(result, fields.as_ptr()) };
    true
}
