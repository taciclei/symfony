//! The data of an error response: its trace and the attributes of its class.
use crate::values::{dense_buckets, packed, visit};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{ZEND_ACC_LINKED, zend_array_dup, zend_class_entry};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;

/// The fields of a flattened frame, in their order.
const FIELDS: [&[u8]; 8] = [
    b"namespace",
    b"short_class",
    b"class",
    b"type",
    b"function",
    b"file",
    b"line",
    b"args",
];
const CLASS: usize = 2;
const ARGUMENTS: usize = 7;

/// The values that isset() finds in a frame, in the order of the fields.
fn values(entry: &ZendHashTable) -> Option<[Option<&Zval>; 8]> {
    let mut values = [None; 8];
    let supported = visit(entry, |entry| {
        let value = entry.value.dereference();
        let field = entry.key.and_then(|key| {
            let key = key.as_bytes();
            FIELDS[CLASS..].iter().position(|field| *field == key)
        });
        if let Some(field) = field.filter(|_| !value.is_null()) {
            values[CLASS + field] = Some(value);
        }
        true
    });
    let valid = supported
        && values[CLASS].is_none_or(Zval::is_string)
        && values[ARGUMENTS].is_none_or(|value| value.array().is_some_and(ZendHashTable::is_empty));
    valid.then_some(values)
}

fn text(value: &[u8]) -> Zval {
    let mut text = Zval::new();
    text.set_zend_string(ZendStr::new(value, false));
    text
}

/// Replace a field whose value in the model is a scalar or an empty text.
fn set(frame: &mut ZBox<ZendHashTable>, field: usize, value: Zval) {
    let value = std::mem::ManuallyDrop::new(value);
    // SAFETY: The frame is a copy of the model, which has these eight fields
    // in dense buckets, and nothing else uses it. Its bucket keeps the link
    // to the next key, which is not in the copied parts.
    unsafe {
        let buckets = frame.__bindgen_anon_1.arData;
        let target = &mut (*buckets.add(field)).val;
        std::ptr::drop_in_place(target);
        target.value = value.value;
        target.u1 = value.u1;
    }
}

fn flatten(trace: &Zval, model: &Zval) -> Option<Zval> {
    let trace = packed(trace.dereference().array()?)?;
    // Check everything first, so that a refusal stays cheap.
    for entry in trace {
        values(entry.dereference().array()?)?;
    }
    let model = model.dereference();
    let fields = dense_buckets(model.array()?)?;
    let is_model = fields.len() == FIELDS.len()
        && fields.iter().zip(FIELDS).all(|(bucket, field)| {
            // SAFETY: A bucket has no key, or a live one.
            unsafe { bucket.key.as_ref() }.is_some_and(|key| key.as_bytes() == field)
        });
    if !is_model {
        return None;
    }
    let mut frames = ZendHashTable::with_capacity(u32::try_from(trace.len() + 1).ok()?);
    frames.push(model.shallow_clone()).ok()?;
    for entry in trace {
        let values = values(entry.dereference().array()?)?;
        // SAFETY: The model is a live array, and the copy belongs to the box.
        let mut frame = unsafe {
            ZBox::from_raw(zend_array_dup(
                std::ptr::from_ref(model.array()?).cast_mut(),
            ))
        };
        if let Some(class) = values[CLASS] {
            let name = class.zend_str()?.as_bytes();
            let end = name.iter().rposition(|byte| *byte == b'\\');
            if let Some(end) = end.filter(|end| *end > 0) {
                set(&mut frame, 0, text(&name[..end]));
            }
            let short = match end {
                Some(end) => text(&name[end + 1..]),
                None => class.shallow_clone(),
            };
            set(&mut frame, 1, short);
            set(&mut frame, CLASS, class.shallow_clone());
        }
        if let Some(call_type) = values[3] {
            set(&mut frame, 3, call_type.shallow_clone());
        }
        for (field, value) in values.iter().enumerate().take(ARGUMENTS).skip(4) {
            let value = value.map_or_else(Zval::null, Zval::shallow_clone);
            set(&mut frame, field, value);
        }
        frames.push(frame).ok()?;
    }
    let mut result = Zval::new();
    result.set_hashtable(frames);
    Some(result)
}

/// Return the trace of FlattenException::setTrace(), or null for the traces
/// with arguments. The model is the first frame.
#[php_function]
pub fn symfony_rust_error_trace(trace: &Zval, model: &Zval) -> Zval {
    flatten(trace, model).unwrap_or_else(Zval::null)
}

fn plain(class: &zend_class_entry) -> bool {
    // SAFETY: PHP linked this class, so that it knows its parent and its
    // interfaces. They live as long as it does.
    unsafe {
        let mut current = Some(class);
        while let Some(class) = current {
            if !class.attributes.is_null() || class.ce_flags & ZEND_ACC_LINKED == 0 {
                return false;
            }
            current = class.__bindgen_anon_1.parent.as_ref();
        }
        let count = class.num_interfaces as usize;
        count == 0
            || std::slice::from_raw_parts(class.__bindgen_anon_3.interfaces, count)
                .iter()
                .all(|interface| (**interface).attributes.is_null())
    }
}

/// Tell whether a class, its parents and its interfaces have no attribute.
#[php_function]
pub fn symfony_rust_error_plain_class(class: &str) -> bool {
    ClassEntry::try_find(class).is_some_and(plain)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_error_trace))
        .function(wrap_function!(symfony_rust_error_plain_class))
}
