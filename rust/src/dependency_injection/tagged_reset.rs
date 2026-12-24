//! Plan the kernel.reset calls for one service, in declaration order.
//! A direct call is either a method name or a tuple forwarding true.
//! Optional methods and live references require PHP at invocation time.

use crate::values::visit;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_reset_method(
        methods: &mut ZendHashTable,
        name: &ZendStr,
        strip: bool,
        optional: bool,
        mode: Option<&ZendStr>,
    );
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
struct Method {
    strip: bool,
    optional: bool,
}

fn compile(name: &[u8], invalid: Option<&[u8]>, mode: Option<&[u8]>) -> Option<Method> {
    if !matches!(mode, None | Some(b"flag" | b"only")) {
        return None;
    }
    let strip = name.first() == Some(&b'?');
    Some(Method {
        strip,
        optional: strip || invalid == Some(b"ignore"),
    })
}

// addTag() on a non-shared definition can change the next declaration.
// Leave references, conversions and all partial writes on error to PHP.
#[unsafe(no_mangle)]
extern "C" fn symfony_reset_methods(out: &mut Zval, tags: &ZendHashTable, substring: bool) {
    let mut methods = ZendHashTable::with_capacity(tags.nNumOfElements);
    let complete = visit(tags, |entry| {
        if !entry.value.is_array() {
            return false;
        }
        let Some(row) = entry.value.array() else {
            return false;
        };
        let Some(name) = row
            .get("method")
            .filter(|v| v.is_string())
            .and_then(Zval::zend_str)
        else {
            return false;
        };
        // Most declarations contain only the method name.
        let (invalid, mode) = if row.nNumOfElements == 1 {
            (None, None)
        } else {
            let invalid = row.get("on_invalid");
            if invalid.is_some_and(Zval::is_reference) {
                return false;
            }
            let mode = match row.get("on_shutdown") {
                None => None,
                Some(v) if v.is_null() => None,
                Some(v) if v.is_string() => v.zend_str(),
                _ => return false,
            };
            (invalid, mode)
        };
        let Some(method) = compile(
            name.as_bytes(),
            invalid.and_then(Zval::zend_str).map(ZendStr::as_bytes),
            mode.map(ZendStr::as_bytes),
        ) else {
            return false;
        };
        if method.strip && !substring {
            return false;
        }
        // SAFETY: The tag owns both strings until the fresh list has copied
        // them. A stripped name starts with '?' and therefore has at least one byte.
        unsafe {
            symfony_zend_reset_method(&mut methods, name, method.strip, method.optional, mode);
        }
        true
    });
    if complete {
        out.set_hashtable(methods);
    }
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Call<T> {
    Keep,
    Name(T),
    Skip,
    Scoped,
}

#[inline]
pub(super) fn short<T>(name: &[u8]) -> Call<T> {
    match name.first() {
        None | Some(b'?') => Call::Scoped,
        Some(_) => Call::Keep,
    }
}

#[inline]
pub(super) fn tagged<T>(name: T, mode: Option<&[u8]>, shutdown: bool) -> Call<T> {
    match mode {
        Some(b"only") if !shutdown => Call::Skip,
        Some(b"flag") if shutdown => Call::Keep,
        None | Some(b"only" | b"flag") => Call::Name(name),
        Some(_) => Call::Scoped,
    }
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Batch {
    Original,
    Build(usize),
    Scoped,
}

// Validate before allocating. A late reference invalidates the entire
// plan, and an unchanged list can be passed straight back to the caller.
#[inline]
pub(super) fn batch<T>(calls: impl Iterator<Item = Call<T>>) -> Batch {
    let mut unchanged = true;
    let mut count = 0;
    for call in calls {
        match call {
            Call::Scoped => return Batch::Scoped,
            Call::Skip => {
                unchanged = false;
                continue;
            }
            Call::Name(_) => unchanged = false,
            Call::Keep => {}
        }
        count += 1;
    }
    if unchanged {
        Batch::Original
    } else {
        Batch::Build(count)
    }
}

#[cfg(test)]
mod tests {
    use super::{Batch, Call::*, Method, batch, compile, short, tagged};

    #[test]
    fn compilation_strips_exactly_one_prefix() {
        for name in [b"?".as_slice(), b"??close", b"?\0\xff"] {
            let method = compile(name, None, None).unwrap();
            assert!(method.optional);
            assert_eq!(&name[1..], &name[usize::from(method.strip)..]);
        }
        assert_eq!(
            Some(Method {
                strip: false,
                optional: false
            }),
            compile(b"", None, None)
        );
    }

    #[test]
    fn ignoring_missing_methods_does_not_shorten_the_name() {
        for invalid in [b"ignore".as_slice(), b"Ignore", b"ignore\0"] {
            let method = compile(b"clear", Some(invalid), Some(b"flag")).unwrap();
            assert_eq!(method.optional, invalid == b"ignore");
            assert!(!method.strip);
        }
    }

    #[test]
    fn only_runtime_shutdown_modes_compile() {
        for mode in [b"only".as_slice(), b"flag", b"FLAG", b"only\0", b""] {
            let compiled = compile(b"reset", None, Some(mode));
            assert_eq!(compiled.is_none(), tagged(1, Some(mode), false) == Scoped);
        }
    }

    #[test]
    fn only_defers_without_forwarding_the_flag() {
        assert_eq!(Skip, tagged("close", Some(b"only"), false));
        assert_eq!(Name("close"), tagged("close", Some(b"only"), true));
    }

    #[test]
    fn flag_forwards_true_only_at_shutdown() {
        assert_eq!(Name("reset"), tagged("reset", Some(b"flag"), false));
        assert_eq!(Keep, tagged("reset", Some(b"flag"), true));
    }

    #[test]
    fn null_and_unknown_modes_stay_distinct() {
        for shutdown in [true, false] {
            assert_eq!(Name(1), tagged(1, None, shutdown));
            for unknown in [b"".as_slice(), b"FLAG", b"only\0", b"\xff"] {
                assert_eq!(Scoped, tagged(1, Some(unknown), shutdown));
            }
        }
    }

    #[test]
    fn short_names_leave_optional_lookups_and_diagnostics_in_scope() {
        assert_eq!(Keep, short::<()>(b"clear"));
        assert_eq!(Keep, short::<()>(b"\xff\0"));
        assert_eq!(Scoped, short::<()>(b"?clear"));
        assert_eq!(Scoped, short::<()>(b""));
    }

    #[test]
    fn late_fallback_is_atomic_and_skips_preserve_order() {
        assert_eq!(
            Batch::Scoped,
            batch([Keep, Name(1), Skip, Scoped].into_iter())
        );
        assert_eq!(
            Batch::Build(2),
            batch([Skip, Keep, Name(2), Skip].into_iter())
        );
        assert_eq!(Batch::Build(0), batch([Skip::<()>].into_iter()));
        assert_eq!(Batch::Original, batch([Keep::<()>, Keep].into_iter()));
    }
}
