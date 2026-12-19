use crate::registry::{copy, pending_exception};
use crate::values::{builtin_function, declared_field};
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{Bucket, IS_UNDEF};
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals};

unsafe extern "C" {
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
}

const RATE_LIMIT: &str = r"Symfony\Component\RateLimiter\RateLimit";

// Cache only this capability in PHP, once an actual RateLimit has been
// returned. Old dependencies may expose getResetAt only on a subclass.
#[php_function]
pub fn symfony_rust_rate_limit_has_reset() -> bool {
    if !builtin_function(
        r"symfony\component\httpfoundation\ratelimiter\method_exists",
        "method_exists",
    ) {
        return false;
    }
    let loaded = ExecutorGlobals::get().class_table().is_some_and(|classes| {
        classes
            .get(r"symfony\component\ratelimiter\ratelimit")
            .is_some()
    });
    loaded
        && ClassEntry::try_find(RATE_LIMIT)
            .is_some_and(|class| class.function_table.get("getresetat").is_some())
}

// Return None when PHP must dispatch virtual getters or diagnose a missing field.
fn replace_current(current: &Zval, candidate: &Zval) -> Option<bool> {
    let accepted = declared_field(current, RATE_LIMIT, "accepted")?.bool()?;
    let next_accepted = declared_field(candidate, RATE_LIMIT, "accepted")?.bool()?;
    if accepted != next_accepted {
        return Some(!next_accepted);
    }

    let remaining = declared_field(current, RATE_LIMIT, "availableTokens")?.long()?;
    let next_remaining = declared_field(candidate, RATE_LIMIT, "availableTokens")?.long()?;
    if remaining != next_remaining {
        return Some(next_remaining < remaining);
    }

    let retry = copy(declared_field(current, RATE_LIMIT, "retryAfter")?.dereference());
    let next_retry = copy(declared_field(candidate, RATE_LIMIT, "retryAfter")?.dereference());
    // SAFETY: Owned zvals pin both dates across Zend's comparison. PHP
    // handles timezone, precision, and exceptions from invalid dates.
    Some(unsafe { symfony_zend_compare(&retry, &next_retry) < 0 })
}

#[php_function]
#[php(sensitive(current, candidate))]
pub fn symfony_rust_rate_limit_pick(current: &Zval, candidate: &Zval) -> PhpResult<Option<bool>> {
    let choice = replace_current(current, candidate);
    pending_exception()?;
    Ok(choice)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_rate_limit_has_reset))
        .function(wrap_function!(symfony_rust_rate_limit_pick))
}

unsafe extern "C" {
    fn symfony_zend_limiter_call(source: &Zval) -> bool;
}

#[inline]
fn invoke(source: &Zval) -> bool {
    // SAFETY: The caller pins the receiver until the PHP frame returns.
    unsafe { symfony_zend_limiter_call(source) }
}

#[inline]
fn reset<'a>(mut values: impl Iterator<Item = &'a Zval>, last: &mut Zval) {
    while let Some(value) = values.next() {
        if value.is_reference() {
            // PHP copies the referenced value before releasing the previous
            // loop variable. Its destructor can change a later reference.
            for next in std::iter::once(value).chain(values) {
                drop(std::mem::replace(last, copy(next)));
                if !invoke(last) {
                    return;
                }
            }
            return;
        }
        if !invoke(value) {
            // The interrupted loop variable outlives the foreach temporary.
            *last = copy(value);
            return;
        }
    }
}

// Deleted buckets retain a type tag. Skip them before reading the payload.
#[inline]
fn present(value: &&Zval) -> bool {
    // SAFETY: Zend initializes the tag even for a hole in a packed array.
    unsafe { u32::from(value.u1.v.type_) != IS_UNDEF }
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_request_limiter_reset(
    packed: *const Zval,
    mixed: *const Bucket,
    count: u32,
    last: &mut Zval,
) {
    // Zend pins a by-value snapshot of count slots, including
    // holes. Callbacks can rebind references, while structural writes
    // separate the original array from this snapshot.
    if !packed.is_null() {
        // SAFETY: A packed table has count contiguous slots in the snapshot.
        let values = unsafe { std::slice::from_raw_parts(packed, count as usize) };
        reset(values.iter().filter(present), last);
    } else {
        // SAFETY: With no packed storage the bridge supplies count mixed buckets.
        let entries = unsafe { std::slice::from_raw_parts(mixed, count as usize) };
        reset(
            entries.iter().map(|bucket| &bucket.val).filter(present),
            last,
        );
    }
}
