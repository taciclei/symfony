//! The declared properties of the exact standard classes.
use ext_php_rs::ffi::{ZEND_ACC_STATIC, zend_function, zend_hash_str_find, zend_property_info};
use ext_php_rs::types::{ZendObject, Zval};
use ext_php_rs::zend::ClassEntry;
use std::cell::Cell;

/// Borrow the value of a slot, behind its reference if there is one.
///
/// # Safety
///
/// The offset must come from a property descriptor of the class of the object.
#[inline]
pub(crate) unsafe fn slot(object: &ZendObject, offset: usize) -> &Zval {
    // SAFETY: The object owns the slots that its class describes.
    let slot = unsafe { &*std::ptr::from_ref(object).byte_add(offset).cast::<Zval>() };
    slot.dereference()
}

/// The slots of one class, valid until the end of the request.
#[derive(Clone, Copy)]
pub(crate) struct Layout<const N: usize> {
    class: *const ClassEntry,
    offsets: [usize; N],
}

impl<const N: usize> Layout<N> {
    pub(crate) const EMPTY: Self = Self {
        class: std::ptr::null(),
        offsets: [0; N],
    };

    /// Borrow the declared properties of an object of exactly this class.
    #[inline]
    pub(crate) fn read<'a>(
        cache: &Cell<Self>,
        object: &'a Zval,
        class_name: &[u8],
        names: [&str; N],
    ) -> Option<[&'a Zval; N]> {
        let object = object.dereference().object()?;
        let mut layout = cache.get();
        if !std::ptr::eq(object.ce, layout.class) {
            layout = Self::resolve(object.ce, class_name, names)?;
            cache.set(layout);
        }
        Some(layout.slots(object))
    }

    /// Accept the classes that inherit these methods and properties too.
    #[inline]
    pub(crate) fn read_inherited<'a>(
        cache: &Cell<Self>,
        object: &'a Zval,
        class_name: &[u8],
        names: [&str; N],
        methods: &[&str],
    ) -> Option<[&'a Zval; N]> {
        let object = object.dereference().object()?;
        let mut layout = cache.get();
        if !std::ptr::eq(object.ce, layout.class) {
            layout =
                Self::resolve_inherited(object.ce, class_name, names, methods).unwrap_or(Self {
                    class: object.ce,
                    ..Self::EMPTY
                });
            cache.set(layout);
        }
        // No property starts where the object itself does.
        (layout.offsets[0] != 0).then(|| layout.slots(object))
    }

    /// The same for the class of this layout only.
    #[inline(always)]
    pub(crate) fn read_known<'a>(&self, object: &'a Zval) -> Option<[&'a Zval; N]> {
        let object = object.dereference().object()?;
        std::ptr::eq(object.ce, self.class).then(|| self.slots(object))
    }

    #[inline(always)]
    fn slots<'a>(&self, object: &'a ZendObject) -> [&'a Zval; N] {
        self.offsets.map(|offset| {
            // SAFETY: The offset belongs to this exact class. The object owns
            // the slot, and no PHP code runs while it is borrowed. A lazy or
            // uninitialized object has undefined slots, which no reader accepts.
            unsafe { slot(object, offset) }
        })
    }

    pub(crate) fn offsets(&self) -> [usize; N] {
        self.offsets
    }

    #[cold]
    pub(crate) fn resolve(
        class: *mut ClassEntry,
        class_name: &[u8],
        names: [&str; N],
    ) -> Option<Self> {
        // SAFETY: A live object keeps its class, and the class its name and
        // its property descriptors.
        unsafe {
            let entry = class.as_ref()?;
            if entry.name.as_ref()?.as_bytes() != class_name {
                return None;
            }
            Self::declared(entry, None, names)
        }
    }

    #[cold]
    fn resolve_inherited(
        class: *mut ClassEntry,
        class_name: &[u8],
        names: [&str; N],
        methods: &[&str],
    ) -> Option<Self> {
        // SAFETY: A live object keeps its class, and the class its methods.
        unsafe {
            let entry = class.as_ref()?;
            if entry.name.as_ref()?.as_bytes() == class_name {
                return Self::declared(entry, None, names);
            }
            for method in methods {
                let method =
                    zend_hash_str_find(&entry.function_table, method.as_ptr().cast(), method.len())
                        .as_ref()?
                        .value
                        .ptr
                        .cast::<zend_function>()
                        .as_ref()?;
                if !named(method.common.scope, class_name) {
                    return None;
                }
            }
            Self::declared(entry, Some(class_name), names)
        }
    }

    /// # Safety
    ///
    /// The class must be alive.
    unsafe fn declared(
        entry: &ClassEntry,
        declarer: Option<&[u8]>,
        names: [&str; N],
    ) -> Option<Self> {
        // SAFETY: A class keeps its property descriptors.
        unsafe {
            let mut offsets = [0; N];
            for (offset, name) in offsets.iter_mut().zip(names) {
                let info =
                    zend_hash_str_find(&entry.properties_info, name.as_ptr().cast(), name.len())
                        .as_ref()?
                        .value
                        .ptr
                        .cast::<zend_property_info>()
                        .as_ref()?;
                if declarer.is_some_and(|declarer| !named(info.ce, declarer)) {
                    return None;
                }
                if info.flags & ZEND_ACC_STATIC != 0 || !info.hooks.is_null() {
                    return None;
                }
                *offset = info.offset as usize;
            }
            Some(Self {
                class: entry,
                offsets,
            })
        }
    }
}

/// # Safety
///
/// The class must be null or alive.
unsafe fn named(class: *const ClassEntry, name: &[u8]) -> bool {
    // SAFETY: The caller guarantees it, and a class owns its name.
    unsafe { class.as_ref().and_then(|class| class.name.as_ref()) }
        .is_some_and(|text| text.as_bytes() == name)
}
