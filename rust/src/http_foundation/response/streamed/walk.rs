use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::types::Zval;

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
    while cursor.0.valid() {
        // Keep references live until key() has run, as in Zend's foreach fetch.
        let value = cursor
            .0
            .get_current_data()
            .ok_or_else(|| PhpException::from("Missing stream value."))?
            .shallow_clone();
        let name = if key.is_some() {
            Some(match cursor.0.get_current_key() {
                Some(name) => name,
                None => {
                    // Zend can omit the key callback or throw inside it.
                    pending_exception()?;
                    (cursor.0.index as i64).into_zval(false)?
                }
            })
        } else {
            None
        };
        assign_fetched(item, value)?;
        if let (Some(key), Some(name)) = (key.as_deref_mut(), name) {
            assign_fetched(key, name)?;
        }
        if !visit(item, key.as_deref())? {
            break;
        }
        cursor.0.index = cursor.0.index.wrapping_add(1);
        if !cursor.0.move_forward() {
            return Err(PhpException::from("Unable to advance the stream iterator."));
        }
    }
    pending_exception()?;
    drop(cursor);
    drop(values);
    pending_exception()
}
