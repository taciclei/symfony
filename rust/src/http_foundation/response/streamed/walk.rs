use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::ZEND_RESULT_CODE_SUCCESS;
use ext_php_rs::types::{ZendIterator, Zval};

use crate::registry::{copy, key_value, pending_exception};
use crate::values::Property;

// The iterator has already given us an owned value. Transfer it to the
// assignment unless we must read through a live reference after key().
// Keep that reference rooted until the previous slot's destructor returns.
fn assign_fetched(slot: &mut Property, value: Zval) -> PhpResult {
    if value.is_reference() || value.is_indirect() {
        slot.set(copy(&value))?;
        drop(value);
    } else {
        slot.set(value)?;
    }
    // Releasing the last temporary can itself run a destructor.
    pending_exception()
}

pub(super) fn each(
    values: &Zval,
    item: &mut Property,
    key: Option<&mut Property>,
    mut visit: impl FnMut(&Property, Option<&Property>) -> PhpResult,
) -> PhpResult {
    each_until(values, item, key, |item, key| {
        visit(item, key)?;
        Ok(true)
    })
}

pub(super) fn each_until(
    values: &Zval,
    item: &mut Property,
    mut key: Option<&mut Property>,
    mut visit: impl FnMut(&Property, Option<&Property>) -> PhpResult<bool>,
) -> PhpResult {
    if let Some(values) = values.dereference().array() {
        for (name, value) in values.iter() {
            item.set(copy(value))?;
            if let Some(key) = key.as_deref_mut() {
                key.set(key_value(name)?)?;
            }
            if !visit(item, key.as_deref())? {
                break;
            }
        }
        return Ok(());
    }
    let mut values = copy(values);
    let cursor = crate::OwnedIterator(
        values
            .traversable()
            .ok_or_else(|| PhpException::from("Missing stream iterator."))?,
    );
    cursor.0.index = 0;
    if !cursor.0.rewind() {
        return Err(PhpException::from("Unable to rewind the stream iterator."));
    }
    while let Some((value, name)) = fetch(cursor.0, key.is_some())? {
        assign_fetched(item, value)?;
        if let (Some(key), Some(name)) = (key.as_deref_mut(), name) {
            assign_fetched(key, name)?;
        }
        if !visit(item, key.as_deref())? {
            break;
        }
        cursor.0.index = cursor.0.index.wrapping_add(1);
        // SAFETY: The owned cursor keeps the vtable live. Only the cursor
        // itself crosses the call, after releasing both fetched temporaries.
        unsafe {
            if let Some(advance) = (*cursor.0.funcs).move_forward {
                advance(cursor.0);
            }
        }
        pending_exception()?;
    }
    drop(cursor);
    drop(values);
    pending_exception()
}

// Match Zend's foreach order. Use the request-local exception check after
// each operation instead of locking the executor globals for each callback.
fn fetch(cursor: &mut ZendIterator, keyed: bool) -> PhpResult<Option<(Zval, Option<Zval>)>> {
    // SAFETY: The iterator is rooted by OwnedIterator. Its vtable is live
    // for each call, and no borrow of the current value survives key().
    unsafe {
        if let Some(valid) = (*cursor.funcs).valid {
            let status = valid(cursor);
            pending_exception()?;
            if status != ZEND_RESULT_CODE_SUCCESS {
                return Ok(None);
            }
        }
        let current = (*cursor.funcs)
            .get_current_data
            .ok_or_else(|| PhpException::from("Missing stream value."))?;
        let value = current(cursor);
        pending_exception()?;
        // Zend owns this pointer and may return null. Retain the zval,
        // including a possible live reference, before asking for the key.
        let value = value
            .as_ref()
            .ok_or_else(|| PhpException::from("Missing stream value."))?
            .shallow_clone();
        let key = if !keyed {
            None
        } else if let Some(get_key) = (*cursor.funcs).get_current_key {
            let mut key = Zval::new();
            get_key(cursor, &raw mut key);
            pending_exception()?;
            Some(key)
        } else {
            Some((cursor.index as i64).into_zval(false)?)
        };
        Ok(Some((value, key)))
    }
}
