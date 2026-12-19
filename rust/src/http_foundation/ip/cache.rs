use super::super::headers::cb;
use super::{perform, test};
use crate::registry::{array, insert, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
pub fn symfony_rust_ip_cache_get(calls: &ZendHashTable) -> PhpResult<Zval> {
    if !test(calls, "present")? {
        return Ok(Zval::null());
    }
    for operation in ["copy", "remove", "append"] {
        perform(calls, operation)?;
    }
    cb(calls, "result", vec![])
}

#[php_function]
pub fn symfony_rust_ip_cache_set(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult<Zval> {
    let count = cb(calls, "count", vec![])?
        .long()
        .ok_or_else(|| PhpException::from("Expected an IP cache count."))?;
    if count > 1000 {
        let snapshot = cb(calls, "cache", vec![])?;
        let mut selected = Zval::new_array();
        for (key, value) in array(&snapshot)?.iter().skip(500) {
            insert(&mut selected, &key_value(key)?, value.shallow_clone())?;
        }
        drop(snapshot);
        pending_exception()?;
        let mut temporary = Property::at(slots, 0)?;
        temporary.set(selected)?;
        perform(calls, "replace")?;
        temporary.set(Zval::null())?;
    }
    cb(calls, "store", vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_ip_cache_get))
        .function(wrap_function!(symfony_rust_ip_cache_set))
}
