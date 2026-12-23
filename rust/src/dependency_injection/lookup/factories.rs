//! Runtime ServiceLocator. Read the current factory before checking recursion.
//! PHP invokes the selected closure and removes the guard in its own finally.
use std::mem;
use std::ptr::{self, NonNull};

use ext_php_rs::ffi::{
    ZEND_USER_FUNCTION, zend_class_entry, zend_execute_data, zend_function, zend_hash_add_new,
    zend_hash_next_index_insert,
};
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};

use super::{Bindings, bindings, callback::closure, stable_method, store, table};
use crate::dependency_injection::{
    entry,
    factory::{self, Selection},
    slot,
};
use crate::values::{builtin_function, private_array_offset, visit};

mod message;
mod types;

const LOCATOR: &str = r"Symfony\Component\DependencyInjection\ServiceLocator";

#[derive(Clone, Copy)]
pub(super) struct Layout {
    owner: NonNull<zend_class_entry>,
    scope: NonNull<zend_class_entry>,
    get: *mut zend_function,
    types: *mut zend_function,
    factories: usize,
    loading: usize,
}

#[cold]
unsafe fn bind(object: &ZendObject, scope: &zend_class_entry) -> Option<Layout> {
    if scope.name()? != LOCATOR || !object.instance_of(scope) {
        return None;
    }
    let class = object.get_class_entry();
    Some(Layout {
        owner: NonNull::from(class),
        scope: NonNull::from(scope),
        get: ptr::null_mut(),
        types: ptr::null_mut(),
        factories: private_array_offset(class, scope, "factories")?,
        loading: private_array_offset(class, scope, "loading")?,
    })
}

fn accepts(name: &[u8], declared: u32, types: bool) -> bool {
    if types {
        declared == 0 && name == b"getProvidedServices"
    } else {
        declared == 1 && name == b"get"
    }
}

#[cold]
unsafe fn inspect(frame: &zend_execute_data, object: &ZendObject, types: bool) -> Option<Layout> {
    // SAFETY: The active PHP frame owns its function and declaring scope.
    let (method, scope, name) = unsafe {
        let method = &frame.func.as_ref()?.common;
        (
            method,
            method.scope.as_ref()?,
            method.function_name.as_ref()?,
        )
    };
    if u32::from(method.type_) != ZEND_USER_FUNCTION
        || !accepts(name.as_bytes(), method.num_args, types)
    {
        return None;
    }
    // SAFETY: Only the current executor can see these class offsets.
    let mut layout = unsafe {
        match bindings().runtime {
            Some(layout)
                if layout.owner.as_ptr() == object.ce && ptr::eq(layout.scope.as_ptr(), scope) =>
            {
                layout
            }
            _ => bind(object, scope)?,
        }
    };
    if stable_method(method.fn_flags) {
        if types {
            layout.types = frame.func;
        } else {
            layout.get = frame.func;
        }
    }
    // SAFETY: Ordinary methods live for the request. Never save a
    // first-class callable or retain the underlying PHP objects.
    unsafe {
        store(Bindings {
            runtime: Some(layout),
            ..bindings()
        })
    };
    Some(layout)
}

unsafe extern "C" {
    fn zend_hash_index_add_new(map: *mut ZendHashTable, index: u64, value: *mut Zval) -> *mut Zval;
    fn symfony_zend_factory_mark(loading: *mut Zval, id: *const Zval);
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
}

enum Key<'a> {
    Name(&'a ZendStr),
    Index(u64),
    Append,
}

// A new array owns each transferred value. The source still roots every
// string key. Keys from a single traversal are unique in the new table.
fn insert(map: &mut ZendHashTable, key: Key<'_>, mut value: Zval) -> bool {
    // SAFETY: The table is private and the value is live. On success Zend
    // copies the slot without incrementing its reference count.
    let written = unsafe {
        match key {
            Key::Name(name) => zend_hash_add_new(map, ptr::from_ref(name).cast_mut(), &mut value),
            Key::Index(index) => zend_hash_index_add_new(map, index, &mut value),
            Key::Append => zend_hash_next_index_insert(map, &mut value),
        }
    };
    if written.is_null() {
        return false;
    }
    mem::forget(value);
    true
}

#[cold]
unsafe fn cycle(loading: &ZendHashTable, id: &Zval) -> Option<Zval> {
    // SAFETY: The first cycle must resolve both functions at the original
    // PHP call sites. A namespace override keeps using the trait.
    if !unsafe { bindings().cycle_ready } {
        let ready = builtin_function(r"symfony\contracts\service\array_values", "array_values")
            && builtin_function(r"symfony\contracts\service\array_search", "array_search");
        // SAFETY: Only this executor may change its request state.
        unsafe {
            store(Bindings {
                cycle_ready: ready,
                ..bindings()
            })
        };
        return None;
    }
    let mut path = None;
    let complete = visit(loading, |item| {
        if !item.value.is_string() {
            return false;
        }
        // array_search compares strings loosely, including "01" and "1".
        // SAFETY: Both values are strings. No conversion can call PHP.
        if path.is_none() && unsafe { symfony_zend_compare(item.value, id) } != 0 {
            return true;
        }
        let output =
            path.get_or_insert_with(|| ZendHashTable::with_capacity(loading.nNumOfElements + 1));
        // array_slice preserves string keys and renumbers integer keys.
        insert(
            output,
            item.key.map_or(Key::Append, Key::Name),
            item.value.shallow_clone(),
        )
    });
    let mut path = path?;
    if !complete || !insert(&mut path, Key::Append, id.shallow_clone()) {
        return None;
    }
    let mut value = Zval::new();
    value.set_hashtable(path);
    Some(value)
}

enum Action {
    Cycle(Zval),
    Guard { factory: Zval, loading: *mut Zval },
}

#[inline(always)]
unsafe fn select(frame: &zend_execute_data, id: &Zval) -> Option<Action> {
    if !id.is_string() {
        return None;
    }
    let object = frame.This.object()?;
    if object.is_lazy() {
        return None;
    }
    // SAFETY: Reuse the exact method and receiver class only. The cache
    // never holds a closure, the loading array or a selected factory.
    let layout = unsafe {
        match bindings().runtime {
            Some(layout) if layout.owner.as_ptr() == object.ce && layout.get == frame.func => {
                layout
            }
            _ => inspect(frame, object, false)?,
        }
    };
    // SAFETY: Both declared slots belong to the verified receiver. Unset
    // or referenced maps require the original PHP array operations.
    let (factories, loading) = unsafe {
        (
            table(&frame.This, layout.factories)?,
            table(&frame.This, layout.loading)?,
        )
    };
    match factory::select(entry(factories, id), || {
        slot(loading, id).map(|guard| !guard.dereference().is_null())
    }) {
        Selection::Scoped => None,
        // SAFETY: The live guard and identifier are borrowed only while
        // collecting the cycle. No user code executes during selection.
        Selection::Cycle => unsafe { cycle(loading, id).map(Action::Cycle) },
        Selection::Invoke(factory) => {
            closure(factory)?;
            // SAFETY: This is the same private slot checked above. Pin
            // the factory before separating a shared loading array.
            let loading = unsafe { frame.This.value.obj.byte_add(layout.loading).cast::<Zval>() };
            Some(Action::Guard {
                factory: factory.shallow_clone(),
                loading,
            })
        }
    }
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_factory_begin(result: *mut Zval, frame: *mut zend_execute_data) {
    const FIRST: usize = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());
    // SAFETY: The regular or frameless entry supplies the live caller.
    // Check the supplied count before reading the first argument. No map
    // borrow may survive the copy-on-write operation on the guard.
    unsafe {
        if !frame.is_null()
            && (*frame).This.is_object()
            && !(*frame).func.is_null()
            && (*frame).This.u2.num_args != 0
        {
            let id = frame.cast::<Zval>().add(FIRST);
            match select(&*frame, &*id) {
                Some(Action::Cycle(path)) => return result.write(path),
                Some(Action::Guard { factory, loading }) => {
                    result.write(factory);
                    return symfony_zend_factory_mark(loading, id);
                }
                None => {}
            }
        }
        result.write(Zval::new());
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_matching_locator_method_can_read_its_arguments() {
        assert!(accepts(b"get", 1, false));
        assert!(accepts(b"getProvidedServices", 0, true));
        assert!(!accepts(b"get", 1, true));
        assert!(!accepts(b"get", 0, false));
        assert!(!accepts(b"getProvidedServices", 1, true));
        for name in [b"get\0".as_slice(), b"doGet", b"describeFactories"] {
            assert!(!accepts(name, 1, false));
            assert!(!accepts(name, 0, true));
        }
    }
}
