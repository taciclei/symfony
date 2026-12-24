//! Files that declare a class, its interfaces, parents and traits.

use std::ffi::OsStr;
use std::os::unix::ffi::OsStrExt;

use ext_php_rs::ffi::zend_class_entry;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_class_file(class: *const zend_class_entry) -> *const ZendStr;
    fn symfony_zend_class_parent(class: *const zend_class_entry) -> *const zend_class_entry;
    fn symfony_zend_class_interface(
        class: *const zend_class_entry,
        index: u32,
    ) -> *const zend_class_entry;
    /// 1 with a trait, 0 after the last one, -1 when PHP must look it up.
    fn symfony_zend_class_trait(
        class: *const zend_class_entry,
        index: u32,
        found: *mut *const zend_class_entry,
    ) -> i32;
    /// True when the file was not known yet.
    fn symfony_zend_add_file(files: *mut Zval, file: *const ZendStr) -> bool;
    fn symfony_zend_remove_file(files: *mut Zval, file: *const ZendStr);
}

/// The vendor directory itself is not excluded, nor a sibling with a longer name.
fn excluded(file: &[u8], vendor: &[u8]) -> bool {
    file.get(vendor.len()) == Some(&b'/') && file.starts_with(vendor)
}

struct Files<'a> {
    out: &'a mut Zval,
    vendors: Vec<&'a [u8]>,
    /// Known files that PHP would leave out.
    ignored: Vec<*const ZendStr>,
}

impl Files<'_> {
    fn declare(&mut self, class: &zend_class_entry) -> Option<()> {
        // SAFETY: C reads immutable metadata of a linked class. The class owns
        // the string, and no userland code runs during the walk.
        let Some(file) = (unsafe { symfony_zend_class_file(class).as_ref() }) else {
            return Some(());
        };
        if self.ignored.contains(&std::ptr::from_ref(file)) {
            return Some(());
        }
        let path = file.as_bytes();
        // Other stream wrappers stay in PHP.
        if !path.starts_with(b"/") {
            return None;
        }
        // SAFETY: The array is new and unshared. C copies the key.
        if !unsafe { symfony_zend_add_file(self.out, file) } {
            return Some(());
        }
        let regular = || std::fs::metadata(OsStr::from_bytes(path)).is_ok_and(|m| m.is_file());
        if self.vendors.iter().any(|v| excluded(path, v)) || !regular() {
            // SAFETY: As above. Only the last insertion is undone.
            unsafe { symfony_zend_remove_file(self.out, file) };
            self.ignored.push(file);
        }
        Some(())
    }

    fn load(&mut self, class: &zend_class_entry) -> Option<()> {
        for index in 0.. {
            // SAFETY: C checks the index and returns a linked class or null.
            let Some(interface) = (unsafe { symfony_zend_class_interface(class, index).as_ref() })
            else {
                break;
            };
            self.load(interface)?;
        }
        let mut current = Some(class);
        while let Some(class) = current {
            self.declare(class)?;
            for index in 0.. {
                let mut used = std::ptr::null();
                // SAFETY: C checks the index and only finds loaded traits.
                match unsafe { symfony_zend_class_trait(class, index, &raw mut used) } {
                    0 => break,
                    // SAFETY: C returned a loaded trait.
                    1 => self.load(unsafe { used.as_ref() }?)?,
                    _ => return None,
                }
            }
            // SAFETY: C returns the linked parent or null.
            current = unsafe { symfony_zend_class_parent(class).as_ref() };
        }
        Some(())
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_class_files(
    out: &mut Zval,
    class: &zend_class_entry,
    vendors: &ZendHashTable,
) -> bool {
    let vendors: Option<Vec<_>> = vendors
        .values()
        .map(|v| v.zend_str().map(ZendStr::as_bytes))
        .collect();
    let Some(vendors) = vendors else {
        return false;
    };
    Files {
        out,
        vendors,
        ignored: Vec::new(),
    }
    .load(class)
    .is_some()
}

#[cfg(test)]
mod tests {
    use super::excluded;

    #[test]
    fn a_vendor_excludes_only_its_contents() {
        assert!(excluded(b"/app/vendor/a.php", b"/app/vendor"));
        assert!(!excluded(b"/app/vendor", b"/app/vendor"));
        assert!(!excluded(b"/app/vendors/a.php", b"/app/vendor"));
        assert!(!excluded(b"/lib/vendor/a.php", b"/app/vendor"));
        assert!(excluded(b"/a.php", b""));
    }
}
