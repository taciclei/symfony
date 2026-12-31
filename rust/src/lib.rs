use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{PhpRef, ZendHashTable, ZendIterator, Zval};
use ext_php_rs::zend::ExecutorGlobals;

mod compiled;
mod compiler;
mod config;
mod debug;
mod dependency_injection;
mod dispatch;
mod dispatcher_slots;
mod error_handler;
mod frameless;
mod generic_event;
mod http_foundation;
mod http_kernel;
mod http_status;
mod json_path;
mod json_streamer;
mod mime;
mod native_trait;
mod object_mapper;
mod property_access;
mod registry;
mod relative_path;
mod routing;
mod runtime;
mod scoped;
mod serializer;
mod subscriber;
mod uid;
mod validator;
mod values;
mod wrapped;
mod yaml;

unsafe extern "C" {
    fn zend_iterator_dtor(iterator: *mut ZendIterator);
}

struct OwnedIterator<'a>(&'a mut ZendIterator);

impl Drop for OwnedIterator<'_> {
    fn drop(&mut self) {
        // SAFETY: get_iterator gives the caller an owned iterator reference, as in PHP foreach.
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
            // PHP passes $this to a reference parameter as a temporary copy.
            let dispatcher = &crate::values::temporary_reference(dispatcher);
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
            let dispatcher = &crate::values::temporary_reference(dispatcher);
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
    if !stoppable {
        return Ok(false);
    }
    match event.try_call_method("isPropagationStopped", vec![]) {
        Ok(stopped) => Ok(stopped.bool() == Some(true)),
        // A listener can replace the event through a reference.
        Err(error) => match event.dereference().object() {
            Some(object) if registry::pending_exception().is_ok() => Err(PhpException::new(
                format!(
                    "Call to undefined method {}::isPropagationStopped()",
                    object.get_class_name()?
                ),
                0,
                ext_php_rs::zend::ce::error(),
            )),
            _ => Err(error.into()),
        },
    }
}

#[php_function]
pub fn symfony_rust_add_listener(
    mut listeners: PhpRef<'_>,
    event_name: &Zval,
    listener: &Zval,
    priority: i64,
) -> PhpResult {
    let event_name = event_name
        .zend_str()
        .ok_or_else(|| PhpException::from("The event name must be a string."))?;
    let events = listener_array(&mut listeners)?;
    let priorities = events.entry(event_name).or_insert_with(Zval::new_array)?;
    let bucket = listener_array(priorities)?
        .entry(priority)
        .or_insert_with(Zval::new_array)?;
    listener_array(bucket)?.push(listener.dereference().shallow_clone())?;
    Ok(())
}

fn listener_array(value: &mut Zval) -> PhpResult<&mut ZendHashTable> {
    let value = value.dereference_mut();
    if let Some(array) = value.array()
        && array.is_immutable()
    {
        // array_mut() in ext-php-rs 0.17.2 does not restore zval refcount flags.
        let owned = array.to_owned();
        value.set_hashtable(owned);
    }
    value
        .array_mut()
        .ok_or_else(|| PhpException::from("The listener registry must contain arrays."))
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    let module = module
        .name("symfony_rust")
        .function(wrap_function!(symfony_rust_call_listeners))
        .function(wrap_function!(symfony_rust_add_listener));
    let module = registry::register(module);
    let module = dispatch::register(module);
    let module = subscriber::register(module);
    let module = scoped::register(module);
    let module = serializer::register(module);
    let module = property_access::register(module);
    let module = generic_event::register(module);
    let module = compiled::register(module);
    let module = wrapped::register(module);
    let module = debug::register(module);
    let module = compiler::register(module);
    let module = routing::register(module);
    let module = http_kernel::register(module);
    let module = yaml::register(module);
    let module = validator::register(module);
    let module = json_path::register(module);
    let module = json_streamer::register(module);
    let module = mime::register(module);
    let module = error_handler::register(module);
    let module = object_mapper::register(module);
    let module = uid::register(module);
    http_foundation::register(module)
}
