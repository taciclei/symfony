use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendIterator, Zval};
use ext_php_rs::zend::ExecutorGlobals;

unsafe extern "C" {
    fn zend_iterator_dtor(iterator: *mut ZendIterator);
}

struct OwnedIterator<'a>(&'a mut ZendIterator);

impl Drop for OwnedIterator<'_> {
    fn drop(&mut self) {
        // get_iterator gives the caller an owned iterator reference, as in PHP foreach.
        unsafe { zend_iterator_dtor(self.0) };
    }
}

#[php_function]
pub fn symfony_rust_call_listeners(
    listeners: &mut Zval,
    arguments: &ZendHashTable,
    stoppable: bool,
) -> PhpResult {
    let event = arguments
        .get_index(0)
        .ok_or_else(|| PhpException::from("Missing event."))?;
    let event_name = arguments
        .get_index(1)
        .ok_or_else(|| PhpException::from("Missing event name."))?;
    let dispatcher = arguments
        .get_index(2)
        .ok_or_else(|| PhpException::from("Missing dispatcher."))?;
    let mut listeners = listeners.shallow_clone();
    if let Some(array) = listeners.array() {
        for (_, listener) in array.iter() {
            if propagation_stopped(event, stoppable)? {
                break;
            }
            listener.try_call(vec![event, event_name, dispatcher])?;
        }
        return Ok(());
    }

    let mut current = None;
    let iterator = OwnedIterator(
        listeners
            .traversable()
            .ok_or_else(|| PhpException::from("Unable to create the event listener iterator."))?,
    );
    if !iterator.0.rewind() {
        return Err(PhpException::from(
            "Unable to rewind the event listener iterator.",
        ));
    }

    while iterator.0.valid() {
        let listener = iterator
            .0
            .get_current_data()
            .ok_or_else(|| PhpException::from("Unable to read the event listener iterator."))?
            .shallow_clone();
        drop(current.replace(listener));
        if propagation_stopped(event, stoppable)? {
            break;
        }
        if let Some(listener) = current.as_ref() {
            listener.try_call(vec![event, event_name, dispatcher])?;
        }
        if !iterator.0.move_forward() {
            return Err(PhpException::from(
                "Unable to advance the event listener iterator.",
            ));
        }
    }
    if ExecutorGlobals::has_exception() {
        return Err(PhpException::from(
            "The event listener iterator threw an exception.",
        ));
    }
    Ok(())
}

fn propagation_stopped(event: &Zval, stoppable: bool) -> PhpResult<bool> {
    Ok(stoppable
        && event
            .try_call_method("isPropagationStopped", vec![])?
            .bool()
            == Some(true))
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .name("symfony_rust")
        .function(wrap_function!(symfony_rust_call_listeners))
}
