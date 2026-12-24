use std::mem::MaybeUninit;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::types::{ZendHashTable, ZendLong, Zval};

use super::chain::{self, Step};
use crate::registry::copy;
use crate::values::{lookup_string, packed};

const STANDARD_CONTAINS: ZendLong = 1;
const STANDARD_FILTER: ZendLong = 2;

// These are the only modes passed by the Zend bridge.
const ATTRIBUTE: u8 = 0;
const VARIADIC: u8 = 1;
const REQUEST: u8 = 2;

#[repr(i32)]
enum Resolution {
    Scoped = -1,
    Missing = 0,
    Present = 1,
    Spread = 2,
    Request = 3,
    CheckSubclass = 4,
}

fn direct(value: &Zval, kind: &Zval, nullable: bool, sites: ZendLong) -> Option<Zval> {
    if kind.is_null() || (nullable && value.is_null()) {
        return Some(copy(value));
    }
    if sites & STANDARD_CONTAINS == 0 {
        return None;
    }
    match kind.zend_str()?.as_bytes() {
        b"string" if value.is_string() => Some(copy(value)),
        b"string" => {
            if let Some(number) = value.long() {
                return number.to_string().into_zval(false).ok();
            }
            if value.bool()? { "1" } else { "" }.into_zval(false).ok()
        }
        b"bool" if sites & STANDARD_FILTER == 0 => None,
        b"bool" => {
            if let Some(flag) = value.bool() {
                return flag.into_zval(false).ok();
            }
            let flag = if let Some(number) = value.long() {
                match number {
                    0 => false,
                    1 => true,
                    _ => return None,
                }
            } else {
                super::coercion::flag(value.zend_str()?.as_bytes())?
            };
            flag.into_zval(false).ok()
        }
        b"int" => {
            if value.long().is_some() {
                return Some(copy(value));
            }
            // Only lossless decimal strings. PHP retains its weak numeric
            // conversion for whitespace, exponents, rounding and diagnostics.
            let parsed = super::coercion::integer::<ZendLong>(value.zend_str()?.as_bytes())?;
            let mut out = Zval::null();
            out.set_long(parsed);
            Some(out)
        }
        b"float" if value.double().is_some() => Some(copy(value)),
        b"float" => {
            let number = if let Some(integer) = value.long() {
                integer as f64
            } else {
                super::coercion::decimal(value.zend_str()?.as_bytes())?
            };
            number.into_zval(false).ok()
        }
        name if name.contains(&b'|') || name.contains(&b'&') => Some(copy(value)),
        // A controller listener may replace an object of the wrong class.
        _ if value.is_object() => Some(copy(value)),
        _ => None,
    }
}

unsafe extern "C" {
    fn symfony_zend_argument_spec(
        meta: &Zval,
        name: &mut *const Zval,
        kind: &mut *const Zval,
        nullable: &mut bool,
        variadic: &mut bool,
    ) -> bool;
    fn symfony_zend_argument_has_attributes(meta: &Zval) -> bool;
}

fn resolve_one(
    attributes: &ZendHashTable,
    meta: &Zval,
    injectable: Option<&Zval>,
    sites: ZendLong,
    plain: bool,
) -> Option<Step<Zval>> {
    let mut name = std::ptr::null();
    let mut kind = std::ptr::null();
    let mut nullable = false;
    let mut variadic = false;
    // SAFETY: Each descriptor retains its own property slots. The bridge
    // rejects lazy, overridden and referenced fields. No callback can
    // mutate them before the arguments are copied.
    let (name, kind) = unsafe {
        if !symfony_zend_argument_spec(meta, &mut name, &mut kind, &mut nullable, &mut variadic) {
            return None;
        }
        if plain && symfony_zend_argument_has_attributes(meta) {
            return None;
        }
        (name.as_ref()?, kind.as_ref()?)
    };
    if plain && !super::leading::declined(kind.zend_str().map(|s| s.as_bytes())) {
        return None;
    }
    chain::resolve(
        variadic,
        || lookup_string(attributes, name),
        |value| direct(value, kind, nullable, sites),
        || {
            let request = injectable?;
            chain::request_type(kind.zend_str().map(|s| s.as_bytes())).then(|| copy(request))
        },
    )
}

/// Whether the PHP chain visits every resolver up to the request attributes
/// for these parameters. Reading the list any earlier would create services
/// that this request does not use.
pub(super) fn reaches_attributes(parameters: &ZendHashTable) -> bool {
    for meta in packed(parameters).unwrap_or_default() {
        let mut name = std::ptr::null();
        let mut kind = std::ptr::null();
        let (mut nullable, mut variadic) = (false, false);
        // SAFETY: As in resolve_one(). Nothing is retained.
        let kind = unsafe {
            if !symfony_zend_argument_spec(meta, &mut name, &mut kind, &mut nullable, &mut variadic)
                || symfony_zend_argument_has_attributes(meta)
            {
                return false;
            }
            kind.as_ref().and_then(Zval::zend_str).map(|s| s.as_bytes())
        };
        // RequestValueResolver can end the chain before the attributes.
        if !chain::request_type(kind) {
            return super::leading::declined(kind);
        }
    }
    false
}

// A short prefix means that the very next parameter was checked and
// declined by RequestAttributeValueResolver. On an uncertain conversion
// discard the prefix and let PHP run the whole chain, including callbacks.
fn attribute_prefix(
    attributes: &ZendHashTable,
    parameters: &ZendHashTable,
    empty: &Zval,
    injectable: Option<&Zval>,
    sites: ZendLong,
    plain: bool,
) -> Option<Zval> {
    let (first, rest) = packed(parameters)?.split_first()?;
    let Step::Argument(first) = resolve_one(attributes, first, injectable, sites, plain)? else {
        return Some(copy(empty));
    };
    let mut args = ZendHashTable::with_capacity(parameters.nNumOfElements);
    args.push(first).ok()?;
    for meta in rest {
        match resolve_one(attributes, meta, injectable, sites, plain)? {
            Step::Argument(value) => args.push(value).ok()?,
            Step::NextResolver => break,
        }
    }
    let mut values = Zval::null();
    values.set_hashtable(args);
    Some(values)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_resolve_attributes(
    attributes: &ZendHashTable,
    parameters: &ZendHashTable,
    empty: &Zval,
    injectable: Option<&Zval>,
    sites: ZendLong,
    plain: bool,
    result: &mut MaybeUninit<Zval>,
) {
    if let Some(args) = attribute_prefix(attributes, parameters, empty, injectable, sites, plain) {
        result.write(args);
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_argument_attribute(
    attributes: &ZendHashTable,
    name: &Zval,
    kind: &Zval,
    source: u8,
    nullable: bool,
    sites: ZendLong,
    resolved: &mut MaybeUninit<Zval>,
) -> Resolution {
    let value = lookup_string(attributes, name);
    if source == REQUEST {
        // Even a null attribute shadows the request. Autoload and subclass
        // checks (including user-defined namespace functions) stay in PHP.
        return if value.is_some() {
            Resolution::Missing
        } else if chain::request_type(kind.zend_str().map(|s| s.as_bytes())) {
            Resolution::Request
        } else {
            Resolution::CheckSubclass
        };
    }
    let Some(value) = value else {
        return Resolution::Missing;
    };
    if source == VARIADIC {
        if !value.is_array() {
            return Resolution::Scoped;
        }
        // Keep string keys, holes, references and the original array cursor.
        resolved.write(copy(value));
        return Resolution::Spread;
    }
    debug_assert_eq!(source, ATTRIBUTE);
    let Some(value) = direct(value, kind, nullable, sites) else {
        return Resolution::Scoped;
    };
    resolved.write(value);
    Resolution::Present
}

#[unsafe(no_mangle)]
extern "C" fn symfony_argument_default(
    declared: &Zval,
    value: &Zval,
    kind: &Zval,
    nullable: &Zval,
    variadic: &Zval,
    resolved: &mut MaybeUninit<Zval>,
) -> Resolution {
    use super::defaults::{self, DefaultArgument};
    let (Some(declared), Some(nullable), Some(variadic)) =
        (declared.bool(), nullable.bool(), variadic.bool())
    else {
        return Resolution::Scoped;
    };
    let default = match defaults::select(declared, !kind.is_null(), nullable, variadic) {
        DefaultArgument::Declared => copy(value),
        DefaultArgument::Null => Zval::null(),
        DefaultArgument::Unresolved => return Resolution::Missing,
    };
    resolved.write(default);
    Resolution::Present
}

// Subclass checks in PHP can autoload a class and mutate the request.
// Read the live attributes only after that check. A null value shadows
// the session just like any other named attribute.
#[unsafe(no_mangle)]
extern "C" fn symfony_session_argument(
    attributes: &ZendHashTable,
    name: &Zval,
    session: Option<&Zval>,
    resolved: &mut MaybeUninit<Zval>,
) -> Resolution {
    if lookup_string(attributes, name).is_some() {
        return Resolution::Missing;
    }
    let Some(session) = session else {
        return Resolution::Scoped;
    };
    resolved.write(copy(session));
    Resolution::Present
}
