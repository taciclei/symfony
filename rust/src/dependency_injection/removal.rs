//! Keep the PHP key snapshot but read each object only when its turn comes.
//! Logging or resolving an environment placeholder may change a later flag.

use super::{
    plain_message, retention_slot, symfony_zend_iterator_root, symfony_zend_reference_abstract,
    symfony_zend_retention_public,
    tagged_iterators::{Root, Step, walk},
};
use crate::values::{dense_buckets, packed};
use ext_php_rs::{
    flags::DataType,
    types::{ZendHashTable, Zval},
};

fn candidate(flag: i32, alias: bool) -> Root {
    match flag {
        0 if alias => Root::Visit,
        1 if !alias => Root::Visit,
        0 | 1 => Root::Skip,
        _ => Root::Custom,
    }
}

unsafe extern "C" {
    fn symfony_zend_alias_log_step(
        out: &mut Zval,
        entries: &ZendHashTable,
        slot: usize,
        next: usize,
        prefix: *const u8,
        before: usize,
        suffix: *const u8,
        after: usize,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_removal_plan(
    out: &mut Zval,
    entries: &ZendHashTable,
    start: usize,
    alias: bool,
    observed: bool,
    direct: bool,
) {
    let step = walk(entries.nNumUsed as usize, start, |i| {
        let Some(value) = retention_slot(entries, i) else {
            return Root::Custom;
        };
        if matches!(value.get_type(), DataType::Undef) {
            return Root::Skip;
        }
        if observed {
            return Root::Custom;
        }
        // SAFETY: Both readers reject custom objects and uninitialized flags.
        let flag = unsafe {
            if alias {
                symfony_zend_retention_public(value, true)
            } else {
                symfony_zend_reference_abstract(value)
            }
        };
        candidate(flag, alias)
    });
    match step {
        Some(Step::Done(_)) => out.set_bool(true),
        Some(Step::Visit {
            slot,
            next,
            previous: None,
        }) if alias => {
            const PREFIX: &[u8] = b"Removed service \"";
            const SUFFIX: &[u8] = b"\"; reason: private alias.";
            // SAFETY: The selected alias key is rooted by the snapshot. Both
            // literals are static and the bridge copies the complete message.
            unsafe {
                symfony_zend_alias_log_step(
                    out,
                    entries,
                    slot,
                    next,
                    if direct {
                        PREFIX.as_ptr()
                    } else {
                        std::ptr::null()
                    },
                    PREFIX.len(),
                    SUFFIX.as_ptr(),
                    SUFFIX.len(),
                );
            }
        }
        Some(Step::Visit {
            slot,
            next,
            previous,
        }) => {
            // SAFETY: The table owns the key until Zend copies it. The third
            // element requests a PHP read when resuming at a custom object.
            unsafe {
                symfony_zend_iterator_root(out, entries, slot, next, previous.is_some(), usize::MAX)
            };
        }
        None => {}
    }
}

// The discarded result of resolveEnvPlaceholders() needs no rebuilt array.
// Keys count too, including the mangled private property names of Definition.
fn plain(text: &[u8]) -> bool {
    text.len() < 38 || plain_message(text)
}

fn literal(value: &Zval, depth: u8, budget: &mut usize) -> bool {
    if value.is_reference() {
        return false;
    }
    if let Some(text) = value.zend_str() {
        return plain(text.as_bytes());
    }
    if let Some(array) = value.array() {
        return depth > 0 && fields(array, depth - 1, budget);
    }
    // A nested definition might be lazy or have its own placeholders.
    !value.is_object()
}

fn fields(array: &ZendHashTable, depth: u8, budget: &mut usize) -> bool {
    let Some(left) = budget.checked_sub(array.nNumUsed as usize) else {
        return false;
    };
    *budget = left;
    if let Some(items) = packed(array) {
        return items.iter().all(|v| literal(v, depth, budget));
    }
    dense_buckets(array).is_some_and(|items| {
        items.iter().all(|b| {
            // SAFETY: Dense mixed buckets own their optional string keys.
            let key = unsafe { b.key.as_ref() };
            key.is_none_or(|name| plain(name.as_bytes())) && literal(&b.val, depth, budget)
        })
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_plain_abstract(properties: &ZendHashTable) -> bool {
    fields(properties, 32, &mut 65_536)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn opposite_flags_select_abstract_definitions_and_private_aliases() {
        for alias in [true, false] {
            assert_eq!(candidate(i32::from(alias), alias), Root::Skip);
            assert_eq!(candidate(i32::from(!alias), alias), Root::Visit);
            assert_eq!(candidate(-1, alias), Root::Custom);
        }
    }

    #[test]
    fn resumes_at_a_live_flag_after_removal() {
        let mut flags = [0, 1, 0, 0];
        let Some(Step::Visit { slot: 1, next, .. }) = walk(4, 0, |i| candidate(flags[i], false))
        else {
            panic!("expected a removal");
        };
        flags[3] = 1;
        assert_eq!(
            walk(4, next, |i| candidate(flags[i], false)),
            Some(Step::Visit {
                slot: 3,
                next: 0,
                previous: None
            })
        );
    }

    #[test]
    fn keeps_php_environment_marker_threshold_for_keys_and_values() {
        let mut value = b"\0ENV_".to_vec();
        value.resize(37, 0xff);
        assert!(plain(&value));
        value.push(0);
        assert!(!plain(&value));
        assert!(plain(
            b"\0Symfony\\Component\\DependencyInjection\\Definition\0abstract"
        ));
    }
}
