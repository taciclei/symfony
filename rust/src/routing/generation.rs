//! Avoid flipping the variable list when the supplied keys already
//! identify all route parameters, possibly with one value from context.
use crate::values::packed;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};
use std::mem::MaybeUninit;

#[derive(Debug, PartialEq)]
enum Coverage {
    Complete,
    Missing(usize),
}

// Distinct variables must reach distinct slots. Counting lookups alone
// would let duplicate names silently consume an extra query parameter.
fn coverage<N, T: Copy + Eq>(
    names: &[N],
    supplied: usize,
    mut find: impl FnMut(&N) -> Option<Option<T>>,
) -> Option<Coverage> {
    let absent = names.len().checked_sub(supplied)?;
    let mut seen = [None; 16];
    if absent > 1 || names.is_empty() || names.len() > seen.len() {
        return None;
    }
    let mut result = Coverage::Complete;
    for (index, name) in names.iter().enumerate() {
        let Some(slot) = find(name)? else {
            if absent == 0 || result != Coverage::Complete {
                return None;
            }
            result = Coverage::Missing(index);
            continue;
        };
        if seen[..index].contains(&Some(slot)) {
            return None;
        }
        seen[index] = Some(slot);
    }
    Some(result)
}

fn parameter_slot(variables: &ZendHashTable, parameters: &ZendHashTable) -> Option<Coverage> {
    let names = packed(variables)?;
    coverage(names, parameters.len(), |name| {
        if !name.is_string() {
            return None;
        }
        let Some(value) = parameters.get(ArrayKey::ZendString(name.zend_str()?)) else {
            return Some(None);
        };
        // A context callback can change the target of a PHP reference.
        // Leave references and values requiring conversions to PHP.
        (value.is_scalar() || value.is_null()).then_some(Some(std::ptr::from_ref(value)))
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_parameter_slot(
    output: &mut MaybeUninit<Zval>,
    variables: &ZendHashTable,
    parameters: &ZendHashTable,
) {
    let mut result = Zval::null();
    match parameter_slot(variables, parameters) {
        Some(Coverage::Complete) => result.set_bool(true),
        Some(Coverage::Missing(index)) => result.set_long(index as i64),
        None => (),
    }
    output.write(result);
}

unsafe extern "C" {
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
}

// Null tells the caller to use PHP. Only skip the recursive object
// conversion when every retained value is known to be plain.
fn filter_query(extra: &Zval, defaults: &ZendHashTable, empty: &Zval) -> Option<Zval> {
    let source = extra.array()?;
    let mut filtered = None;
    let mut entries = source.iter();
    for _ in 0..source.len() {
        let (key, value) = entries.next_zval()?;
        let default = if defaults.is_empty() {
            None
        } else {
            defaults.get(super::key(&key)?)
        };
        if let Some(default) = default {
            if !(value.is_scalar() || value.is_null())
                || !(default.is_scalar() || default.is_null())
            {
                return None;
            }
            // SAFETY: Both operands are live, direct PHP scalars or null.
            // Zend implements loose equality without invoking user code here.
            if unsafe { symfony_zend_compare(value, default) == 0 } {
                if source.len() == 1 {
                    return Some(empty.shallow_clone());
                }
                // Copy only on the first removal. An immutable OPcache
                // array needs a fresh zval with refcounting enabled.
                filtered
                    .get_or_insert_with(|| source.to_owned())
                    .remove(super::key(&key)?)?;
            }
        } else if !(value.is_scalar()
            || value.is_null()
            || (value.is_array() && super::symfony_route_scalar_parameters(value.array()?)))
        {
            return None;
        }
    }
    let Some(table) = filtered else {
        return Some(extra.shallow_clone());
    };
    let mut result = Zval::null();
    result.set_hashtable(table);
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_filter_query(
    output: &mut MaybeUninit<Zval>,
    extra: &Zval,
    defaults: &ZendHashTable,
    empty: &Zval,
) {
    output.write(filter_query(extra, defaults, empty).unwrap_or_else(Zval::null));
}

// Return a borrow only when the token is a plain pair of strings. PHP
// callbacks must see reference changes before the first byte is copied.
fn static_url(tokens: &ZendHashTable) -> Option<&Zval> {
    let [token] = packed(tokens)? else {
        return None;
    };
    if token.is_reference() {
        return None;
    }
    let [kind, path] = packed(token.array()?)? else {
        return None;
    };
    if kind.is_reference() || path.is_reference() {
        return None;
    }
    (kind.zend_str()?.as_bytes() == b"text" && path.is_string()).then_some(path)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_static_url(tokens: &ZendHashTable) -> *const Zval {
    static_url(tokens).map_or(std::ptr::null(), std::ptr::from_ref)
}

#[cfg(test)]
mod tests {
    use super::{Coverage, coverage};

    #[test]
    fn exact_keys_in_any_order() {
        assert_eq!(
            coverage(&[1, 0, 2], 3, |&i| Some(Some(i))),
            Some(Coverage::Complete)
        );
        assert_eq!(coverage(&[1, 1, 2], 3, |&i| Some(Some(i))), None);
        assert_eq!(coverage(&[1, 2], 2, |&i| (i != 1).then_some(Some(i))), None);
    }

    #[test]
    fn one_missing_slot_and_no_extras() {
        let find = |&i: &usize| Some((i != 1).then_some(i));
        assert_eq!(coverage(&[1, 2], 1, find), Some(Coverage::Missing(0)));
        assert_eq!(coverage(&[2, 1], 1, find), Some(Coverage::Missing(1)));
        assert_eq!(coverage(&[1], 0, find), Some(Coverage::Missing(0)));
        assert_eq!(coverage(&[1, 2], 2, find), None);
        assert_eq!(coverage(&[1, 1], 1, find), None);
        assert_eq!(coverage(&[2, 3], 3, find), None);
    }

    #[test]
    fn bounded_scratch_space() {
        let names: [usize; 17] = std::array::from_fn(|i| i);
        assert_eq!(
            coverage(&names[..16], 16, |&i| Some(Some(i))),
            Some(Coverage::Complete)
        );
        assert_eq!(coverage(&names, 17, |&i| Some(Some(i))), None);
        assert_eq!(coverage(&names[..0], 0, |&i| Some(Some(i))), None);
    }
}
