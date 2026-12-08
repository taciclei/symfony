use ext_php_rs::convert::{IntoZval, IntoZvalDyn};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, copy, key_value, pending_exception};

unsafe extern "C" {
    fn symfony_zend_assign_key(array: *mut Zval, key: *mut Zval, value: *mut Zval);
    fn symfony_zend_reference(value: *mut Zval, result: *mut Zval);
}

// Own the reference container, not a borrow into a property that a PHP callback can replace.
pub(crate) struct Property(Zval);

impl Property {
    pub(crate) fn at(properties: &ZendHashTable, index: i64) -> PhpResult<Self> {
        properties
            .get_index(index)
            .filter(|value| value.is_reference())
            .map(|value| Self(value.shallow_clone()))
            .ok_or_else(|| PhpException::from("Expected a PHP property reference."))
    }

    pub(crate) fn value(&self) -> &Zval {
        &self.0
    }

    pub(crate) fn value_mut(&mut self) -> &mut Zval {
        &mut self.0
    }

    pub(crate) fn set(&mut self, value: Zval) -> PhpResult {
        crate::registry::assign(&mut self.0, value)
    }
}

pub(crate) fn assign_key(array: &mut Zval, key: &Zval, value: &Zval) -> PhpResult {
    crate::listener_array(array)?;
    crate::registry::key(key)?;
    let mut key = copy(key);
    let mut value = copy(value);
    // SAFETY: The array reference and operands are rooted. Zend performs typed-reference assignment and copy-on-write before any destructor runs.
    unsafe { symfony_zend_assign_key(array, &mut key, &mut value) };
    pending_exception()
}

pub(crate) fn call_arguments(callable: &Zval, arguments: &ZendHashTable) -> PhpResult<Zval> {
    Ok(callable.try_call(
        arguments
            .iter()
            .map(|(_, arg)| arg as &dyn IntoZvalDyn)
            .collect(),
    )?)
}

pub(crate) fn method_arguments(
    target: &Zval,
    method: &str,
    arguments: &ZendHashTable,
) -> PhpResult<Zval> {
    target.call_method(
        method,
        arguments
            .iter()
            .map(|(_, arg)| arg as &dyn IntoZvalDyn)
            .collect(),
    )
}

pub(crate) fn call_variadic(callable: &Zval, arguments: &ZendHashTable) -> PhpResult {
    let values: Vec<_> = arguments
        .iter()
        .map(|(_, value)| {
            let mut value = copy(value);
            let mut reference = Zval::null();
            // SAFETY: Argument unpacking passes references to local copies of the wrapper's variadic arguments. The owned zvals live until the call returns.
            unsafe { symfony_zend_reference(&mut value, &mut reference) };
            reference
        })
        .collect();
    callable.try_call(
        values
            .iter()
            .map(|value| value as &dyn IntoZvalDyn)
            .collect(),
    )?;
    Ok(())
}

pub(crate) fn each(
    values: &Zval,
    iterate: &Zval,
    mut visit: impl FnMut(Zval, Zval) -> PhpResult,
) -> PhpResult {
    if let Some(values) = values.array() {
        for (key, value) in values.iter() {
            visit(key_value(key)?, copy(value))?;
        }
        return Ok(());
    }
    // PHP supplies only the iteration scope and engine warnings for non-array input.
    let mut generator = iterate.try_call(vec![values])?;
    let cursor = crate::OwnedIterator(
        generator
            .traversable()
            .ok_or_else(|| PhpException::from("Missing map iterator."))?,
    );
    if !cursor.0.rewind() {
        return Err(PhpException::from("Unable to rewind the map iterator."));
    }
    while cursor.0.valid() {
        let key = cursor
            .0
            .get_current_key()
            .ok_or_else(|| PhpException::from("Missing map key."))?;
        let value = copy(
            cursor
                .0
                .get_current_data()
                .ok_or_else(|| PhpException::from("Missing map value."))?,
        );
        visit(key, value)?;
        if !cursor.0.move_forward() {
            return Err(PhpException::from("Unable to advance the map iterator."));
        }
    }
    pending_exception()
}

pub(crate) fn pair(row: &Zval) -> PhpResult<(Zval, Zval)> {
    Ok((
        crate::subscriber::read(row, 0_i64.into_zval(false)?, false)?,
        crate::subscriber::read(row, 1_i64.into_zval(false)?, false)?,
    ))
}

pub(crate) fn empty(value: &Zval) -> PhpResult<bool> {
    Ok(array(value)?.is_empty())
}

pub(crate) trait CheckedCall {
    fn call_method(&self, method: &str, arguments: Vec<&dyn IntoZvalDyn>) -> PhpResult<Zval>;
}

impl CheckedCall for Zval {
    fn call_method(&self, method: &str, arguments: Vec<&dyn IntoZvalDyn>) -> PhpResult<Zval> {
        let result = self.try_call_method(method, arguments)?;
        // ext-php-rs method calls can return an undefined zval with a pending PHP exception.
        pending_exception()?;
        Ok(result)
    }
}
