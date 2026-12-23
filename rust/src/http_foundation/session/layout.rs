//! Reuse property positions for the current request. The storage registry,
//! proxy, usage counter and bag are read from their owners on every call.
use crate::values::declared_field;
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendObject, Zval};
use std::cell::Cell;
use std::mem::{offset_of, size_of};

const NATIVE: &str = r"Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage";
const MEMORY: &str = r"Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage";
const SESSION: &str = r"Symfony\Component\HttpFoundation\Session\Session";
const PROXY: &str = r"Symfony\Component\HttpFoundation\Session\SessionBagProxy";

#[derive(Clone, Copy)]
struct Layout<const N: usize> {
    owner: usize,
    positions: [usize; N],
}

// Only the identity of the class and the property positions are retained.
// A failed lookup for a subclass leaves the previous valid layout intact.
fn resolve<const N: usize>(
    cache: &Cell<Option<Layout<N>>>,
    owner: usize,
    bind: impl FnOnce() -> Option<[usize; N]>,
) -> Option<[usize; N]> {
    if let Some(layout) = cache.get()
        && layout.owner == owner
    {
        return Some(layout.positions);
    }
    let positions = bind()?;
    cache.set(Some(Layout { owner, positions }));
    Some(positions)
}

thread_local! {
    static STORAGE_FIELDS: Cell<Option<Layout<2>>> = const { Cell::new(None) };
    static PROXY_FIELDS: Cell<Option<Layout<3>>> = const { Cell::new(None) };
    static SESSION_FIELDS: Cell<Option<Layout<1>>> = const { Cell::new(None) };
}

pub(in crate::http_foundation) fn reset() {
    STORAGE_FIELDS.set(None);
    PROXY_FIELDS.set(None);
    SESSION_FIELDS.set(None);
}

// Zend may change the declaration order. Derive indexes from the live slots
// after validating each named property, never from a particular Symfony build.
fn position(start: usize, address: usize, count: usize) -> Option<usize> {
    let bytes = address.checked_sub(start)?;
    let index = bytes / size_of::<Zval>();
    (bytes.is_multiple_of(size_of::<Zval>()) && index < count).then_some(index)
}

impl<const N: usize> Layout<N> {
    #[cold]
    fn bind(value: &Zval, classes: &[&str], names: [&'static str; N]) -> Option<[usize; N]> {
        let object = value.object()?;
        let class = object.get_class_entry();
        let name = class.name()?;
        if !classes.contains(&name) {
            return None;
        }
        let start = std::ptr::from_ref(object).addr() + offset_of!(ZendObject, properties_table);
        let count = usize::try_from(class.default_properties_count).ok()?;
        let mut positions = [0; N];
        for (index, field) in positions.iter_mut().zip(names) {
            let slot = declared_field(value, name, field)?;
            *index = position(start, std::ptr::from_ref(slot).addr(), count)?;
        }
        Some(positions)
    }

    fn read<'a>(
        cache: &Cell<Option<Self>>,
        value: &'a Zval,
        classes: &[&str],
        names: [&'static str; N],
    ) -> Option<[&'a Zval; N]> {
        let value = value.dereference();
        if !value.is_object() {
            return None;
        }
        let object = value.object()?;
        if object.is_lazy() {
            return None;
        }
        let positions = resolve(cache, object.ce.addr(), || {
            Self::bind(value, classes, names)
        })?;
        let count = usize::try_from(object.get_class_entry().default_properties_count).ok()?;
        // SAFETY: value roots this non-lazy Zend object and its trailing array
        // of default_properties_count zvals. Use the original allocation pointer
        // from the checked object zval. No PHP callback runs during these reads.
        let fields = unsafe {
            let slots = value
                .value
                .obj
                .byte_add(offset_of!(ZendObject, properties_table));
            std::slice::from_raw_parts(slots.cast::<Zval>(), count)
        };
        let mut result = [value; N];
        for (slot, position) in result.iter_mut().zip(positions) {
            let field = fields.get(position)?;
            if matches!(field.get_type(), DataType::Undef) {
                return None;
            }
            *slot = field;
        }
        Some(result)
    }
}

pub(super) fn storage(value: &Zval) -> Option<[&Zval; 2]> {
    STORAGE_FIELDS.with(|cache| Layout::read(cache, value, &[NATIVE, MEMORY], ["started", "bags"]))
}

pub(super) fn proxy(value: &Zval) -> Option<[&Zval; 3]> {
    PROXY_FIELDS.with(|cache| {
        Layout::read(
            cache,
            value,
            &[PROXY],
            ["usageReporter", "usageIndex", "bag"],
        )
    })
}

pub(super) fn counter(value: &Zval) -> Option<&Zval> {
    SESSION_FIELDS.with(|cache| Some(Layout::read(cache, value, &[SESSION], ["usageIndex"])?[0]))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn slots_must_be_aligned_and_inside_the_declared_table() {
        let size = size_of::<Zval>();
        let start = 3 * size;
        assert_eq!(position(start, start, 0), None);
        assert_eq!(position(start, start - size, 3), None);
        assert_eq!(position(start, start + 1, 3), None);
        assert_eq!(position(start, start + 3 * size, 3), None);
        assert_eq!(position(start, start, 3), Some(0));
        assert_eq!(position(start, start + 2 * size, 3), Some(2));
    }

    #[test]
    fn only_a_matching_class_reuses_its_positions() {
        let cache = Cell::new(None);
        assert_eq!(resolve(&cache, 1, || Some([1, 2])), Some([1, 2]));
        assert_eq!(resolve(&cache, 1, || unreachable!()), Some([1, 2]));
        assert_eq!(resolve(&cache, 2, || None), None);
        assert_eq!(resolve(&cache, 1, || unreachable!()), Some([1, 2]));
        assert_eq!(resolve(&cache, 3, || Some([2, 0])), Some([2, 0]));
        assert_eq!(resolve(&cache, 1, || None), None);
    }

    #[test]
    fn requests_forget_all_class_identities() {
        STORAGE_FIELDS.set(Some(Layout {
            owner: 1,
            positions: [0, 1],
        }));
        PROXY_FIELDS.set(Some(Layout {
            owner: 2,
            positions: [2, 1, 0],
        }));
        SESSION_FIELDS.set(Some(Layout {
            owner: 3,
            positions: [0],
        }));
        reset();
        assert!(STORAGE_FIELDS.get().is_none());
        assert!(PROXY_FIELDS.get().is_none());
        assert!(SESSION_FIELDS.get().is_none());
    }
}
