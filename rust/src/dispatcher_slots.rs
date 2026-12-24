use std::mem::offset_of;

use ext_php_rs::convert::FromZvalMut;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::ext_php_rs_executor_globals;
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};

use crate::values::{Property, packed};

// The PHP adapter passes a temporary array of references to the dispatcher's
// properties. Keeping that array on the stack while a factory runs, or in
// a retained exception, makes Zend clone the references instead of the values.
// Remember the owning object and positions, then reacquire each live slot.
pub(crate) enum DispatcherSlots<'a> {
    Adapter(&'a ZendHashTable),
    Live { owner: Zval, positions: [usize; 7] },
}

fn fields(owner: &Zval) -> Option<&[Zval]> {
    let object = owner.object()?;
    if object.is_lazy() {
        return None;
    }
    let count = usize::try_from(object.get_class_entry().default_properties_count).ok()?;
    // SAFETY: The checked object roots its trailing declared property slots.
    // Never hold the resulting slice across a PHP call.
    unsafe {
        let start = owner
            .value
            .obj
            .byte_add(offset_of!(ZendObject, properties_table));
        Some(std::slice::from_raw_parts(start.cast::<Zval>(), count))
    }
}

fn bind(properties: &ZendHashTable) -> Option<(Zval, [usize; 7])> {
    if properties.gc.refcount != 1
        || properties.is_immutable()
        || !(1..=7).contains(&properties.len())
    {
        return None;
    }
    let slots = packed(properties)?;
    if !slots.iter().all(Zval::is_reference) {
        return None;
    }
    // SAFETY: These frames are live for the synchronous conversion. Only
    // the dispatcher method's receiver is copied, never a frame pointer.
    let owner = unsafe {
        let current = ext_php_rs_executor_globals()
            .as_ref()?
            .current_execute_data
            .as_ref()?;
        let caller = current.prev_execute_data.as_ref()?;
        let scope = caller.func.as_ref()?.common.scope.as_ref()?;
        if !matches!(
            scope.name()?,
            r"Symfony\Component\EventDispatcher\EventDispatcher"
                | r"Symfony\Component\EventDispatcher\CompiledEventDispatcher"
                | r"Symfony\Component\EventDispatcher\ScopedEventDispatcher"
                | r"Symfony\Component\EventDispatcher\Debug\TraceableEventDispatcher"
                | r"Symfony\Component\EventDispatcher\Debug\WrappedListener"
        ) || !caller.This.is_object()
            || !caller.This.object()?.instance_of(scope)
        {
            return None;
        }
        caller.This.shallow_clone()
    };
    let members = fields(&owner)?;
    let mut positions = [usize::MAX; 7];
    for (index, slot) in slots.iter().enumerate() {
        positions[index] = members.iter().position(|member| {
            // SAFETY: Both zvals have reference type. Compare container
            // identity only, without following either pointer.
            member.is_reference() && unsafe { member.value.ref_ == slot.value.ref_ }
        })?;
    }
    Some((owner, positions))
}

impl<'a> FromZvalMut<'a> for DispatcherSlots<'a> {
    const TYPE: DataType = DataType::Array;

    fn from_zval_mut(value: &'a mut Zval) -> Option<Self> {
        if value.is_array()
            && let Some((owner, positions)) = bind(value.array()?)
        {
            // The frame owns the only copy of this by-value argument. Every
            // reference is still rooted by the corresponding object property.
            value.array_mut()?.clear();
            return Some(Self::Live { owner, positions });
        }
        Some(Self::Adapter(value.array()?))
    }
}

impl DispatcherSlots<'_> {
    pub(crate) fn open(&self, index: i64) -> PhpResult<Property> {
        match self {
            Self::Adapter(slots) => Property::open(slots, index),
            Self::Live { owner, positions } => {
                let slot = positions
                    .get(index as usize)
                    .and_then(|position| fields(owner)?.get(*position))
                    .filter(|slot| slot.is_reference())
                    .ok_or_else(|| PhpException::from("Missing dispatcher property reference."))?;
                Ok(Property::from_slot(slot))
            }
        }
    }
}
