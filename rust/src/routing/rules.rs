use crate::values::builtin_function;
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::ZendStr;
use ext_php_rs::zend::Function;
use std::mem::MaybeUninit;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_route_map_builtin))
}

unsafe extern "C" {
    fn symfony_zend_route_map_observed() -> bool;
    fn symfony_zend_route_buffer(len: usize, contents: &mut *mut MaybeUninit<u8>) -> *mut ZendStr;
}

#[php_function]
pub fn symfony_rust_route_map_builtin() -> bool {
    // SAFETY: Only inspect engine flags. Even empty maps must remain visible to observers.
    let observed = unsafe { symfony_zend_route_map_observed() };
    !observed
        && builtin_function(r"symfony\component\routing\array_map", "array_map")
        && ["strtolower", "strtoupper"].into_iter().all(|name| {
            Function::try_from_function(name)
                .is_some_and(|f| matches!(f.function_type(), Ok(FunctionType::Internal)))
        })
}

fn needs_conversion<const UPPER: bool>(bytes: &[u8]) -> bool {
    if UPPER {
        bytes.iter().any(u8::is_ascii_lowercase)
    } else {
        bytes.iter().any(u8::is_ascii_uppercase)
    }
}

// Reuse short tokens that already have the requested case. Convert
// longer strings in one pass. Zend owns each newly published string.
fn normalized<const UPPER: bool>(bytes: &[u8]) -> *mut ZendStr {
    if bytes.len() <= 32 && !needs_conversion::<UPPER>(bytes) {
        return std::ptr::null_mut();
    }

    if bytes.len() <= 32 {
        return copy_case::<UPPER, 32>(bytes);
    }
    let mut buffer = std::ptr::null_mut();
    // SAFETY: Zend returns a new allocation with a trailing NUL. The
    // input length has already fit in a Zend string. All other bytes are
    // uninitialized until we fill the entire slice below.
    unsafe {
        let output = symfony_zend_route_buffer(bytes.len(), &mut buffer);
        let target = std::slice::from_raw_parts_mut(buffer, bytes.len());
        write_case::<UPPER>(bytes, target);
        output
    }
}

fn write_case<const UPPER: bool>(bytes: &[u8], target: &mut [MaybeUninit<u8>]) {
    for (&byte, slot) in bytes.iter().zip(target) {
        slot.write(if UPPER {
            byte.to_ascii_uppercase()
        } else {
            byte.to_ascii_lowercase()
        });
    }
}

fn copy_case<const UPPER: bool, const SIZE: usize>(bytes: &[u8]) -> *mut ZendStr {
    let mut buffer = [0; SIZE];
    let slice = &mut buffer[..bytes.len()];
    slice.copy_from_slice(bytes);
    normalize::<UPPER>(slice);
    ZendStr::new(slice, false).into_raw()
}

// Zend can share one-byte strings. Always change a private copy.
fn normalize<const UPPER: bool>(slice: &mut [u8]) {
    if UPPER {
        slice.make_ascii_uppercase();
    } else {
        slice.make_ascii_lowercase();
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_rule(input: &ZendStr, upper: bool) -> *mut ZendStr {
    if upper {
        normalized::<true>(input.as_bytes())
    } else {
        normalized::<false>(input.as_bytes())
    }
}

#[cfg(test)]
mod tests {
    use super::{needs_conversion, normalize};

    #[test]
    fn only_ascii_letters_change_case() {
        for byte in 0..=u8::MAX {
            let mut method = [byte];
            let mut scheme = [byte];
            normalize::<true>(&mut method);
            normalize::<false>(&mut scheme);
            assert_eq!(
                method[0],
                if byte.is_ascii_lowercase() {
                    byte - 32
                } else {
                    byte
                }
            );
            assert_eq!(
                scheme[0],
                if byte.is_ascii_uppercase() {
                    byte + 32
                } else {
                    byte
                }
            );
            assert_eq!(needs_conversion::<true>(&[byte]), method[0] != byte);
            assert_eq!(needs_conversion::<false>(&[byte]), scheme[0] != byte);
        }
    }

    #[test]
    fn unchanged_tokens_can_be_shared() {
        assert!(!needs_conversion::<true>(b"GET\0\xff"));
        assert!(!needs_conversion::<false>(b"web+http"));
        assert!(!needs_conversion::<false>(b""));
        assert!(needs_conversion::<true>(b"GEt"));
        assert!(needs_conversion::<false>(b"Http"));
    }
}
