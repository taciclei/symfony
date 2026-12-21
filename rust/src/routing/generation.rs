//! Verify route parameter coverage and trim optional URL suffixes.
use crate::values::packed;
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendStr, Zval};
use std::mem::MaybeUninit;

#[derive(Debug, PartialEq)]
enum Coverage {
    Complete,
    Missing(usize),
    Defaults,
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
    if names.is_empty() || names.len() > seen.len() {
        return None;
    }
    let mut matched = 0;
    let mut result = Coverage::Complete;
    for (index, name) in names.iter().enumerate() {
        let Some(slot) = find(name)? else {
            result = match absent {
                0 => return None,
                1 => Coverage::Missing(index),
                _ => Coverage::Defaults,
            };
            continue;
        };
        if seen[..matched].contains(&Some(slot)) {
            return None;
        }
        seen[matched] = Some(slot);
        matched += 1;
    }
    (matched == supplied).then_some(result)
}

fn parameter_slot(
    variables: &ZendHashTable,
    parameters: &ZendHashTable,
    defaults: Option<&ZendHashTable>,
) -> Option<Coverage> {
    let names = packed(variables)?;
    if let [name] = names
        && parameters.is_empty()
    {
        return name.is_string().then_some(Coverage::Missing(0));
    }
    let absent = names.len().checked_sub(parameters.len())?;
    if absent > 1 && defaults?.len() < absent {
        return None;
    }
    coverage(names, parameters.len(), |name| {
        if !name.is_string() {
            return None;
        }
        let key = name.zend_str()?;
        if !parameters.is_empty()
            && let Some(value) = parameters.get(ArrayKey::ZendString(key))
        {
            // A context callback can change the target of a PHP reference.
            return (value.is_scalar() || value.is_null())
                .then_some(Some(std::ptr::from_ref(value)));
        }
        // PHP can resolve one name after reading the context. For several
        // missing names we need defaults for all of them before skipping
        // the original missing-parameter check.
        if absent > 1 {
            defaults?.get(ArrayKey::ZendString(key))?;
        }
        Some(None)
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_parameter_slot(
    output: &mut MaybeUninit<Zval>,
    variables: &ZendHashTable,
    parameters: &ZendHashTable,
    defaults: Option<&ZendHashTable>,
) {
    let mut result = Zval::null();
    match parameter_slot(variables, parameters, defaults) {
        Some(Coverage::Complete) => result.set_bool(true),
        Some(Coverage::Missing(index)) => result.set_long(index as i64),
        Some(Coverage::Defaults) => result.set_bool(false),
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

// Tokens arrive in reverse order. Stop at the first segment which could
// render text, invoke PHP or produce a diagnostic. In particular, keep
// custom token metadata alive until the original foreach has finished.
fn variable(token: &Zval) -> Option<(&ZendStr, bool)> {
    if !token.is_array() {
        return None;
    }
    let parts = packed(token.array()?)?;
    let [kind, separator, requirement, name, flags @ ..] = parts else {
        return None;
    };
    if !kind.is_string()
        || kind.zend_str()?.as_bytes() != b"variable"
        || !separator.is_string()
        || !requirement.is_string()
        || !name.is_string()
        || flags.len() > 2
        || flags.first().is_some_and(|flag| !flag.is_bool())
        || flags.get(1).is_some_and(|flag| !flag.is_bool())
    {
        return None;
    }
    let key = name.zend_str()?;
    Some((key, flags.get(1).is_some_and(Zval::is_true)))
}

fn unchanged(value: &Zval, default: &Zval) -> bool {
    // Symfony skips null before string conversion. For other values
    // identical strings, integers or booleans guarantee the same cast.
    value.is_null()
        || ((value.is_string() || value.is_long() || value.is_bool())
            && default.is_scalar()
            && value.is_identical(default))
}

fn omitted(token: &Zval, defaults: &ZendHashTable, parameters: &ZendHashTable) -> Option<()> {
    let (key, important) = variable(token)?;
    if important {
        return None;
    }
    let default = defaults.get(ArrayKey::ZendString(key))?;
    let value = parameters.get(ArrayKey::ZendString(key))?;
    unchanged(value, default).then_some(())
}

// A route compares the bytes of PHP's string casts. Numeric equality
// would also omit "01", "+1" or "1e0". The minimum integer has special
// syntax in cache exports, so leave that cast in PHP.
fn same_decimal(number: &Zval, text: &Zval) -> bool {
    if !number.is_long() || !text.is_string() {
        return false;
    }
    let (Some(value), Some(bytes)) = (number.long(), text.zend_str()) else {
        return false;
    };
    value != i64::MIN && super::export::decimal(value, &mut [0; 20]) == bytes.as_bytes()
}

// With one variable the renderer needs at most one map. Keep the
// priority explicit > context > default, including null overrides.
// Only skip PHP conversions when they cannot invoke user code.
fn context_path<'a>(
    tokens: &'a ZendHashTable,
    defaults: &'a Zval,
    context: &'a Zval,
    parameters: &'a Zval,
    empty: &'a Zval,
) -> Option<&'a Zval> {
    let (token, prefix) = match packed(tokens)? {
        [token] => (token, empty),
        [token, text] => (token, literal(text)?),
        _ => return None,
    };
    let (key, important) = variable(token)?;
    let default = defaults.array()?.get(ArrayKey::ZendString(key))?;
    let inherited = context.array()?.get(ArrayKey::ZendString(key));
    let supplied = parameters.array()?;
    let explicit = if supplied.is_empty() {
        None
    } else {
        // Declared variables and tokens can disagree in custom generators.
        Some(supplied.get(ArrayKey::ZendString(key))?)
    };
    // A shadowed temporary must be destroyed at the original array_replace.
    if explicit.is_some() && inherited.is_some_and(|v| !(v.is_scalar() || v.is_null())) {
        return None;
    }
    let (value, source) = match (explicit, inherited) {
        (Some(value), _) => (value, parameters),
        (None, Some(value)) => (value, context),
        (None, None) => (default, defaults),
    };
    if !important
        && (unchanged(value, default)
            || same_decimal(default, value)
            || same_decimal(value, default))
    {
        return Some(prefix);
    }
    ((default.is_scalar() || default.is_null()) && (value.is_scalar() || value.is_null()))
        .then_some(source)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_context_path(
    output: &mut MaybeUninit<Zval>,
    tokens: &ZendHashTable,
    defaults: &Zval,
    context: &Zval,
    parameters: &Zval,
    empty: &Zval,
) {
    output.write(
        context_path(tokens, defaults, context, parameters, empty)
            .map_or_else(Zval::null, Zval::shallow_clone),
    );
}

fn optional_path(
    tokens: &ZendHashTable,
    defaults: &ZendHashTable,
    parameters: &ZendHashTable,
    empty: &Zval,
) -> Option<Zval> {
    let path = packed(tokens)?;
    let skip = path
        .iter()
        .take_while(|token| omitted(token, defaults, parameters).is_some())
        .count();
    if skip < 2 {
        return None;
    }
    let rest = &path[skip..];
    if rest.is_empty() {
        return Some(empty.shallow_clone());
    }
    if let [token] = rest
        && let Some(text) = literal(token)
    {
        return Some(text.shallow_clone());
    }
    // Avoid copying a long prefix to save work on a short suffix.
    if rest.len() > skip + 1 {
        return None;
    }
    let mut remaining = ZendHashTable::with_capacity(u32::try_from(rest.len()).ok()?);
    for token in rest {
        remaining.push(token.shallow_clone()).ok()?;
    }
    let mut result = Zval::null();
    result.set_hashtable(remaining);
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_optional_path(
    output: &mut MaybeUninit<Zval>,
    tokens: &ZendHashTable,
    defaults: &ZendHashTable,
    parameters: &ZendHashTable,
    empty: &Zval,
) {
    output.write(optional_path(tokens, defaults, parameters, empty).unwrap_or_else(Zval::null));
}

// Return a borrow only when the token is a plain pair of strings. PHP
// callbacks must see reference changes before the first byte is copied.
fn static_url(tokens: &ZendHashTable) -> Option<&Zval> {
    let [token] = packed(tokens)? else {
        return None;
    };
    literal(token)
}

fn literal(token: &Zval) -> Option<&Zval> {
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

#[cfg(test)]
mod default_tests {
    use super::{Coverage, coverage};

    #[test]
    fn supplied_and_defaulted_names() {
        let lookup = |&key: &u8| Some((key < 2).then_some(key));
        assert_eq!(coverage(&[1, 2, 0, 3], 2, lookup), Some(Coverage::Defaults));
        assert_eq!(coverage(&[2, 3, 4], 0, lookup), Some(Coverage::Defaults));
        assert_eq!(coverage(&[1, 2, 3, 4], 2, lookup), None);
        assert_eq!(coverage(&[1, 1, 2, 3], 2, lookup), None);
    }

    #[test]
    fn unknown_default_aborts_selection() {
        let lookup = |&key: &u8| (key != 4).then_some((key < 2).then_some(key));
        assert_eq!(coverage(&[2, 3, 4], 0, lookup), None);
        assert_eq!(coverage(&[1, 2, 3, 4], 1, lookup), None);
    }
}
