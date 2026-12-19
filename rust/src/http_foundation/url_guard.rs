use crate::values::builtin_function;
use ext_php_rs::types::Zval;
use std::cell::Cell;

unsafe extern "C" {
    fn symfony_zend_stack_returns_value(helper: &Zval) -> bool;
    fn symfony_zend_pcre_defaults() -> bool;
}

// PHP binds unqualified functions when each instruction is first reached.
// Let PHP execute the first call at each step, including the shared OPcache
// call site for str_starts_with() later in getAbsoluteUrl().
#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
enum Bound {
    Cold,
    Contains,
    Starts,
    Scheme,
    Custom,
}

thread_local! {
    static ABSOLUTE: Cell<Bound> = const { Cell::new(Bound::Cold) };
    static RELATIVE: Cell<Bound> = const { Cell::new(Bound::Cold) };
}

pub(super) fn reset() {
    ABSOLUTE.set(Bound::Cold);
    RELATIVE.set(Bound::Cold);
}

#[cold]
fn bind(before: Bound, reached: Bound) -> Bound {
    macro_rules! resolved {
        ($name:literal) => {
            builtin_function(
                concat!("symfony\\component\\httpfoundation\\", $name),
                $name,
            )
        };
    }
    if before < Bound::Contains && !resolved!("str_contains")
        || before < Bound::Starts && reached >= Bound::Starts && !resolved!("str_starts_with")
        || reached == Bound::Scheme && !resolved!("preg_match")
    {
        Bound::Custom
    } else {
        reached
    }
}

// The PHP pattern is /^[a-z][a-z0-9+.-]*:/i. Leave locale-sensitive
// sequences, resource limits and the observable PCRE error state to PHP.
fn scheme(path: &[u8]) -> Option<bool> {
    // SAFETY: The bridge reads this request's PCRE settings and error state.
    if !unsafe { symfony_zend_pcre_defaults() } {
        return None;
    }
    for (index, &byte) in path.iter().enumerate() {
        match byte {
            b'a'..=b'z' | b'A'..=b'Z' => {}
            b'0'..=b'9' | b'+' | b'.' | b'-' if index > 0 => {}
            b':' => return Some(index > 0),
            0x80..=0xff => return None,
            _ => return Some(false),
        }
    }
    Some(false)
}

// For a three-byte needle, the last byte determines the safe shift.
// A colon can begin a separator. Any other non-slash rules out all three starts.
#[inline]
fn has_separator(mut path: &[u8]) -> bool {
    while let [first, second, third, ..] = path {
        let skip = match *third {
            b'/' if *first == b':' && *second == b'/' => return true,
            b'/' => 1,
            b':' => 2,
            _ => 3,
        };
        path = &path[skip..];
    }
    false
}

fn external(path: &[u8], absolute: bool) -> Option<bool> {
    let site = if absolute { &ABSOLUTE } else { &RELATIVE };
    let before = site.get();
    // Bound the scan even when a long scheme has no terminating colon.
    if before == Bound::Custom || path.len() > 4096 {
        return None;
    }
    if before >= Bound::Starts {
        if path.starts_with(b"//") {
            return Some(true);
        }
        if !absolute {
            return Some(has_separator(path));
        }
    }
    let reached = if has_separator(path) {
        Bound::Contains
    } else if !absolute || path.starts_with(b"//") {
        Bound::Starts
    } else {
        Bound::Scheme
    };
    if before < reached {
        site.set(bind(before, reached));
        return None;
    }
    match reached {
        Bound::Scheme => scheme(path),
        Bound::Starts => Some(path.starts_with(b"//")),
        _ => Some(true),
    }
}

// The PHP caller performs the selected method call in its original scope.
// An unresolved binding defers the entire guard to PHP.
#[repr(i32)]
enum Route {
    Php = -1,
    Scoped = 0,
    External = 1,
    Root = 2,
    Direct = 3,
    Sibling = 4,
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_url_route(helper: &Zval, path: &Zval, absolute: bool) -> Route {
    let Some(path) = path.zend_str().map(|s| s.as_bytes()) else {
        return Route::Php;
    };
    match external(path, absolute) {
        None => return Route::Php,
        Some(true) => return Route::External,
        Some(false) => {}
    }
    // The relative caller snapshots the request before calling its virtual method.
    if !absolute {
        return Route::Direct;
    }
    // An external URL must not read the stack, even on an uninitialized helper.
    // SAFETY: The slot is rooted by the helper. Zend inspects the method's
    // declaration without invoking it. Reference getters need a snapshot.
    if !unsafe { symfony_zend_stack_returns_value(helper) } {
        return Route::Scoped;
    }
    match path.first() {
        Some(b'/') => Route::Root,
        None | Some(b'#' | b'?') => Route::Direct,
        _ => Route::Sibling,
    }
}
