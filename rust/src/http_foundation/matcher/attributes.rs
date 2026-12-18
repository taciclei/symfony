use crate::http_foundation::packed;
use crate::registry::{array, copy, key};
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::mem::MaybeUninit;

use super::super::internal::symfony_zend_match_cached;
use super::pattern::{symfony_rust_matcher_prepare, symfony_zend_next_pair};

// Keep a bounded set of recently prepared rule arrays in a PHP static.
// Entries alternate between source arrays and their prepared PCRE frames.
// The total rule budget is shared, even when matchers alternate on a route.
const PAIRS: usize = 8;
const RULES: usize = 64;

#[php_function]
#[php(sensitive(rules, previous, bag))]
pub fn symfony_rust_matcher_extend(rules: &Zval, previous: &Zval, bag: &Zval) -> PhpResult<Zval> {
    let source = array(rules.dereference())?;
    if source.is_empty() || source.len() > RULES || source.nTableSize > 128 {
        return Ok(Zval::null());
    }
    let empty = Zval::null();
    let frames = symfony_rust_matcher_prepare(source, &empty, &empty, bag)?;
    if !frames.is_array() {
        return Ok(empty);
    }
    let mut budget = RULES - source.len();
    let mut next = ZendHashTable::with_capacity((PAIRS * 2) as u32);
    next.push(copy(rules))?;
    next.push(frames)?;
    if let Some(items) = previous.dereference().array().and_then(packed) {
        for pair in items.as_chunks::<2>().0.iter().take(PAIRS - 1) {
            let (Some(old), Some(matches)) = (pair[0].array(), pair[1].array()) else {
                break;
            };
            if old.len() > budget || old.len() != matches.len() {
                break;
            }
            budget -= old.len();
            next.push(copy(&pair[0]))?;
            next.push(copy(&pair[1]))?;
        }
    }
    let mut out = Zval::null();
    out.set_hashtable(next);
    Ok(out)
}

// The returned slot belongs to the argument. Its lifetime ends with this
// call from Zend. Identity is stricter than PHP's value equality for arrays
// containing newly introduced references.
#[unsafe(no_mangle)]
extern "C" fn symfony_matcher_frames(rules: &ZendHashTable, plan: &ZendHashTable) -> *const Zval {
    if let Some(items) = packed(plan) {
        for pair in items.as_chunks::<2>().0.iter().take(PAIRS) {
            if pair[0]
                .array()
                .is_some_and(|source| std::ptr::eq(source, rules))
                && pair[1].is_array()
            {
                return &pair[1];
            }
        }
    }
    std::ptr::null()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_matcher_extend))
}

unsafe extern "C" {
    fn symfony_zend_pcre_defaults() -> bool;
    fn symfony_zend_ascii_pcre() -> bool;
}

// The frame has Symfony's exact delimiters, dot-all and end-only flags.
// Reject modifiers, escapes, metacharacters, and any non-default PCRE state.
fn anchored(pattern: &[u8], subject: &[u8]) -> Option<bool> {
    let literal = pattern.strip_prefix(b"{^")?.strip_suffix(b"$}sD")?;
    if literal == b"[0-9]+" || literal == br"\d+" {
        // Only use the locale-dependent shorthand with ASCII character tables.
        // SAFETY: Both helpers only inspect the current thread's PHP globals.
        let standard = unsafe {
            symfony_zend_pcre_defaults() && (literal[0] != b'\\' || symfony_zend_ascii_pcre())
        };
        if !standard || subject.len() > 128 {
            return None;
        }
        return Some(!subject.is_empty() && subject.iter().all(u8::is_ascii_digit));
    }
    if literal.len() > 128
        || !literal
            .iter()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'_' | b'-' | b'/' | b' '))
    {
        return None;
    }
    // SAFETY: Read the current request's error and limit flags without calling PHP.
    unsafe { symfony_zend_pcre_defaults() }.then(|| literal == subject)
}

// Null tells PHP to call preg_match with its normal warning and error handling.
#[unsafe(no_mangle)]
extern "C" fn symfony_matcher_compare(pattern: &Zval, value: &Zval) -> i32 {
    let (Some(frame), Some(subject)) = (pattern.zend_str(), value.zend_str()) else {
        return 0;
    };
    if let Some(matched) = anchored(frame.as_bytes(), subject.as_bytes()) {
        return i32::from(matched);
    }

    let mut result = Zval::null();
    // SAFETY: Both strings are rooted. The helper borrows them read-only
    // and only executes a compiled pattern with observers disabled.
    if !unsafe { symfony_zend_match_cached(pattern, value, &mut result) } {
        return -1;
    }
    i32::from(result.long() == Some(1))
}

// PHP resumes at the first uncompiled pattern. Do not retry an earlier
// successful PCRE call, even if a later warning invokes user code.
fn remaining(frames: &ZendHashTable, offset: usize) -> PhpResult<Zval> {
    let mut suffix = ZendHashTable::with_capacity(frames.len() as u32);
    let mut entries = frames.iter();
    let mut index = 0;
    while let Some((name, pattern)) = entries.next_zval() {
        if index >= offset {
            suffix.insert(key(&name)?, copy(pattern))?;
        }
        index += 1;
    }
    let mut result = Zval::null();
    result.set_hashtable(suffix);
    Ok(result)
}

// A concrete bag owns the complete value map for this operation. When PCRE
// needs compilation PHP must receive the original pattern and subject to
// preserve its warning handler and the order of the remaining bag reads.
#[unsafe(no_mangle)]
extern "C" fn symfony_matcher_run(
    frames: &ZendHashTable,
    attributes: &ZendHashTable,
    result: &mut MaybeUninit<Zval>,
) -> bool {
    let mut position = 0;
    let mut completed = 0;
    let matched = loop {
        let mut pattern = Zval::null();
        let mut value = Zval::null();
        // SAFETY: The bridge roots both arrays. Zend bounds the position and
        // writes an owned copy of each entry to distinct output slots.
        if !unsafe {
            symfony_zend_next_pair(frames, attributes, &mut position, &mut pattern, &mut value)
        } {
            break true;
        }
        match symfony_matcher_compare(&pattern, &value) {
            1 => completed += 1,
            0 => break false,
            _ => {
                if completed != 0
                    && let Ok(suffix) = remaining(frames, completed)
                {
                    result.write(suffix);
                    return true;
                }
                return false;
            }
        }
    };
    let mut outcome = Zval::null();
    outcome.set_bool(matched);
    result.write(outcome);
    true
}
