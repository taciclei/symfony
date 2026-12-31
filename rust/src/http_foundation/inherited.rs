//! Find what a child class keeps from the Symfony class it extends.
//!
//! The readers of a bag or a request skip virtual calls. They remain valid for
//! a child that overrides none of the methods they replace and that declares
//! none of the properties again.

use ext_php_rs::ffi::{
    ZEND_ACC_PRIVATE, zend_class_entry, zend_function, zend_hash_str_find, zend_property_info,
};
use ext_php_rs::types::{ZendHashTable, ZendStr};
use std::cell::Cell;

/// A class that children extend. The names of the methods are in lower case.
/// An overridden method that is in no list invalidates everything.
struct Known {
    name: &'static [u8],
    /// Methods that read the state.
    readers: &'static [&'static [u8]],
    /// Methods that change the state. A constructor calls them too.
    writers: &'static [&'static [u8]],
    /// Methods that the replaced readers and removals call themselves.
    called: &'static [&'static [u8]],
}

static KNOWN: [Known; 4] = [
    Known {
        name: br"Symfony\Component\HttpFoundation\HeaderBag",
        readers: &[
            b"__tostring",
            b"all",
            b"contains",
            b"count",
            b"get",
            b"getcachecontroldirective",
            b"getdate",
            b"getiterator",
            b"has",
            b"hascachecontroldirective",
            b"keys",
        ],
        writers: &[
            b"add",
            b"addcachecontroldirective",
            b"getcachecontrolheader",
            b"parsecachecontrol",
            b"remove",
            b"removecachecontroldirective",
            b"replace",
            b"set",
        ],
        called: &[b"all"],
    },
    Known {
        name: br"Symfony\Component\HttpFoundation\ResponseHeaderBag",
        readers: &[
            b"__tostring",
            b"all",
            b"allpreservecase",
            b"allpreservecasewithoutcookies",
            b"contains",
            b"count",
            b"get",
            b"getcachecontroldirective",
            b"getcookies",
            b"getdate",
            b"getiterator",
            b"has",
            b"hascachecontroldirective",
            b"keys",
        ],
        writers: &[
            b"add",
            b"addcachecontroldirective",
            b"clearcookie",
            b"computecachecontrolvalue",
            b"getcachecontrolheader",
            b"makedisposition",
            b"parsecachecontrol",
            b"remove",
            b"removecachecontroldirective",
            b"removecookie",
            b"replace",
            b"set",
            b"setcookie",
        ],
        called: &[b"all", b"getcookies"],
    },
    // The other readers of a parameter check its class themselves. This one
    // calls neither get() nor filter() to find an integer.
    Known {
        name: br"Symfony\Component\HttpFoundation\ParameterBag",
        readers: &[],
        writers: &[
            b"add",
            b"all",
            b"count",
            b"getiterator",
            b"has",
            b"keys",
            b"remove",
            b"replace",
            b"set",
        ],
        called: &[],
    },
    // The session readers only accept Request itself. The locale has its own
    // readers too.
    Known {
        name: br"Symfony\Component\HttpFoundation\Request",
        readers: &[],
        writers: &[
            b"__clone",
            b"create",
            b"createfromglobals",
            b"duplicate",
            b"getdefaultlocale",
            b"getlocale",
            b"getpayload",
            b"getsession",
            b"hassession",
            b"initialize",
            b"overrideglobals",
            b"setdefaultlocale",
            b"setfactory",
            b"setlocale",
            b"setmethod",
            b"setrequestformat",
            b"setsession",
            b"setsessionfactory",
            b"toarray",
        ],
        called: &[],
    },
];

/// What stays valid for a child, one flag for each use. The bridge has the
/// same list of uses.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
struct Kept([bool; 3]);

const READS: usize = 0;
const WRITES: usize = 1;
const OWN: usize = 2;
const NOTHING: Kept = Kept([false; 3]);
const EVERYTHING: Kept = Kept([true; 3]);

/// Compare the methods that a child overrides with the ones of its parent.
/// Its constructor runs before any reader and does not count.
fn kept<'a>(overridden: impl Iterator<Item = &'a [u8]>, known: &Known) -> Kept {
    let mut kept = EVERYTHING;
    for name in overridden.filter(|name| *name != b"__construct") {
        if known.writers.contains(&name) {
            kept.0[WRITES] = false;
        } else if known.readers.contains(&name) {
            kept.0[READS] = false;
            kept.0[OWN] &= !known.called.contains(&name);
        } else {
            return NOTHING;
        }
    }
    kept
}

#[derive(Clone, Copy)]
struct Entry {
    child: *const zend_class_entry,
    base: *mut zend_class_entry,
    kept: Kept,
}

const EMPTY: Entry = Entry {
    child: std::ptr::null(),
    base: std::ptr::null_mut(),
    kept: NOTHING,
};
const SIZE: usize = 128;
const USER_CLASS: std::ffi::c_char = 2;

thread_local! {
    // Zend keeps the address of a class for the whole request.
    static CLASSES: Cell<[Entry; SIZE]> = const { Cell::new([EMPTY; SIZE]) };
}

pub(super) fn reset() {
    CLASSES.set([EMPTY; SIZE]);
}

/// The Symfony class behind this one: the class itself, or the parent whose
/// code stays valid for this use.
///
/// # Safety
///
/// The class must be linked and alive.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_inherited_base(
    class: *mut zend_class_entry,
    usage: u8,
) -> *mut zend_class_entry {
    let home = (class.addr() >> 6) % SIZE;
    let entry = CLASSES.with(|classes| {
        // SAFETY: No reference to the table outlives the copy of an entry.
        unsafe {
            let table = classes.as_ptr().cast::<Entry>();
            for step in 0..4 {
                let place = table.add((home + step) % SIZE);
                let entry = *place;
                if std::ptr::eq(entry.child, class) {
                    return entry;
                }
                if entry.child.is_null() || step == 3 {
                    let entry = resolve(class);
                    place.write(entry);
                    return entry;
                }
            }
        }
        unreachable!()
    });
    if entry.kept.0.get(usize::from(usage)) == Some(&true) {
        entry.base
    } else {
        std::ptr::null_mut()
    }
}

/// # Safety
///
/// The class must be linked and alive.
#[cold]
unsafe fn resolve(child: *mut zend_class_entry) -> Entry {
    // SAFETY: A linked class keeps its parents, its methods and its properties.
    unsafe {
        let mut base = child;
        while let Some(class) = base.as_ref() {
            if class.type_ != USER_CLASS {
                break;
            }
            let name = class.name.cast::<ZendStr>();
            if let Some(known) = name
                .as_ref()
                .and_then(|name| KNOWN.iter().find(|known| known.name == name.as_bytes()))
            {
                let kept = if std::ptr::eq(base, child) {
                    EVERYTHING
                } else {
                    compare(&*child, base, known)
                };
                return Entry { child, base, kept };
            }
            base = class.__bindgen_anon_1.parent;
        }
    }
    Entry {
        child,
        base: std::ptr::null_mut(),
        kept: NOTHING,
    }
}

/// # Safety
///
/// The base must be a parent of the child. Both must be linked and alive.
unsafe fn compare(child: &zend_class_entry, base: *mut zend_class_entry, known: &Known) -> Kept {
    // SAFETY: The tables of a class only hold its methods and properties.
    unsafe {
        // The declaring classes from the base upwards are the original ones.
        let original = |scope: *mut zend_class_entry| {
            let mut class = base;
            while let Some(parent) = class.as_ref() {
                if std::ptr::eq(class, scope) {
                    return true;
                }
                class = parent.__bindgen_anon_1.parent;
            }
            false
        };
        let declared =
            pointers::<zend_property_info>(&child.properties_info).any(|(name, info)| {
                !original(info.ce)
                    && find::<zend_property_info>(&(*base).properties_info, name)
                        .is_some_and(|info| info.flags & ZEND_ACC_PRIVATE == 0)
            });
        if declared {
            return NOTHING;
        }
        let overridden =
            pointers::<zend_function>(&child.function_table).filter(|(name, method)| {
                !original(method.common.scope)
                    && find::<zend_function>(&(*base).function_table, name)
                        .is_some_and(|method| method.common.fn_flags & ZEND_ACC_PRIVATE == 0)
            });
        kept(overridden.map(|(name, _)| name), known)
    }
}

/// # Safety
///
/// Every value of the table must be a pointer to T.
unsafe fn pointers<'a, T: 'a>(table: &'a ZendHashTable) -> impl Iterator<Item = (&'a [u8], &'a T)> {
    // SAFETY: A table of a class has string keys and is never packed.
    unsafe {
        let start = table.__bindgen_anon_1.arData;
        (0..table.nNumUsed as usize).filter_map(move |index| {
            let bucket = &*start.add(index);
            if bucket.val.u1.type_info == 0 {
                return None;
            }
            Some((
                bucket.key.cast::<ZendStr>().as_ref()?.as_bytes(),
                bucket.val.value.ptr.cast::<T>().as_ref()?,
            ))
        })
    }
}

/// # Safety
///
/// Every value of the table must be a pointer to T.
unsafe fn find<'a, T>(table: &'a ZendHashTable, name: &[u8]) -> Option<&'a T> {
    // SAFETY: Zend reads the name synchronously.
    unsafe {
        zend_hash_str_find(table, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<T>()
            .as_ref()
    }
}

#[cfg(test)]
mod tests {
    use super::{EVERYTHING, KNOWN, Kept, NOTHING, kept};

    fn check(index: usize, overridden: &[&str], expected: Kept) {
        let overridden = overridden.iter().map(|name| name.as_bytes());
        assert_eq!(kept(overridden, &KNOWN[index]), expected);
    }

    #[test]
    fn a_request_keeps_the_readers_until_it_overrides_one() {
        let readers = Kept([true, false, true]);
        check(3, &[], EVERYTHING);
        check(3, &["__construct"], EVERYTHING);
        check(3, &["__construct", "duplicate"], readers);
        check(3, &["duplicate", "gethost"], NOTHING);
        check(3, &["gethost", "duplicate"], NOTHING);
    }

    #[test]
    fn a_header_bag_keeps_what_does_not_call_the_override() {
        check(0, &["set"], Kept([true, false, true]));
        check(0, &["get"], Kept([false, true, true]));
        check(0, &["all"], Kept([false, true, false]));
        check(0, &["get", "remove"], Kept([false, false, true]));
        check(0, &["get", "all", "set"], Kept([false; 3]));
        check(1, &["getcookies"], Kept([false, true, false]));
        check(1, &["unknown"], NOTHING);
    }

    #[test]
    fn every_method_has_a_single_role() {
        for known in &KNOWN {
            for list in [known.readers, known.writers] {
                assert!(list.is_sorted());
            }
            assert!(
                !known
                    .readers
                    .iter()
                    .any(|name| known.writers.contains(name))
            );
            assert!(known.called.iter().all(|name| known.readers.contains(name)));
        }
    }
}
