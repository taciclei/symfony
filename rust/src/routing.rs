mod acceptance;
mod alias;
mod authority;
mod class_name;
mod common_prefix;
mod compiled;
mod conflict;
mod defaults;
mod encoding;
mod entry;
mod export;
mod expression;
mod generation;
pub(crate) mod generator;
mod groups;
mod imports;
mod localized;
mod matcher;
mod pattern;
mod prefix_order;
mod program;
pub(crate) mod recognition;
mod rendering;
mod requirement;
mod rules;
mod separator;
mod static_prefix;
mod validation;
mod values;

use crate::relative_path::RelativePath;
use crate::values::builtin_function;
use ext_php_rs::prelude::*;
use ext_php_rs::types::PhpRef;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};
use std::cmp::Reverse;
use std::mem::MaybeUninit;

#[php_function]
pub fn symfony_rust_route_sort_builtin() -> bool {
    builtin_function(r"symfony\component\routing\uksort", "uksort")
}

// Keep the original key type and bytes, even for numeric-looking and
// non-UTF-8 route names.
fn key(name: &Zval) -> Option<ArrayKey<'_>> {
    if let Some(index) = name.long() {
        Some(ArrayKey::Long(index))
    } else {
        name.zend_str().map(ArrayKey::ZendString)
    }
}

fn order<T>(entries: &mut [(i64, T)]) {
    // Stable ties are part of the routing contract. Negating the priority
    // would overflow for PHP_INT_MIN.
    entries.sort_by_key(|(priority, _)| Reverse(*priority));
}

fn sorted_routes(routes: &Zval, priorities: &ZendHashTable) -> Option<Zval> {
    let source = routes.array()?;
    let size = source.nNumOfElements as usize;
    let mut iter = source.iter();
    let mut next = || {
        let (name, route) = iter.next_zval()?;
        // A nonstandard map restored by user code can require PHP reference
        // or comparison semantics. Do not publish a partial ordering.
        if !route.is_object() || route.is_reference() {
            return None;
        }
        let priority = match priorities.get(key(&name)?) {
            Some(value) => value.dereference().long()?,
            None => 0,
        };
        Some((priority, (name, route)))
    };
    // Small collections are common during imports. Avoid allocating a
    // sorting buffer when there is only one possible comparison.
    if size == 2 {
        let mut pair = [next()?, next()?];
        if pair[0].0 < pair[1].0 {
            pair.swap(0, 1);
        } else if source.nInternalPointer == 0 {
            return Some(routes.shallow_clone());
        }
        return publish(source, pair);
    }
    if size <= 1 && source.nInternalPointer == 0 {
        if size == 1 {
            next()?;
        }
        return Some(routes.shallow_clone());
    }
    let mut entries = Vec::with_capacity(size);
    for _ in 0..size {
        entries.push(next()?);
    }
    if source.nInternalPointer == 0 && entries.is_sorted_by_key(|(p, _)| Reverse(*p)) {
        return Some(routes.shallow_clone());
    }
    order(&mut entries);
    publish(source, entries)
}

fn publish<'a>(
    source: &ZendHashTable,
    entries: impl IntoIterator<Item = (i64, (Zval, &'a Zval))>,
) -> Option<Zval> {
    let mut sorted = ZendHashTable::with_capacity(source.nNumOfElements);
    for (_, (name, route)) in entries {
        let index = key(&name)?;
        sorted.insert(index, route.shallow_clone()).ok()?;
    }
    // A previous removal can leave the next append index above every live key.
    sorted.nNextFreeElement = source.nNextFreeElement;
    let mut result = Zval::null();
    result.set_hashtable(sorted);
    Some(result)
}

// Zend owns both inputs for this call. The sorted array holds the same PHP
// objects and is published only after every key and value has been checked.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_order(
    result: &mut MaybeUninit<Zval>,
    routes: &Zval,
    priorities: &ZendHashTable,
) {
    result.write(sorted_routes(routes, priorities).unwrap_or_else(Zval::null));
}

fn standard_path_functions() -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\routing\generator\", $name),
                $name,
            )
        };
    }
    standard!("substr")
        && standard!("explode")
        && standard!("array_pop")
        && standard!("str_repeat")
        && standard!("implode")
        && standard!("strpos")
}

#[php_function]
#[php(sensitive(base_path, target_path))]
pub fn symfony_rust_route_relative(
    base_path: &Zval,
    target_path: &Zval,
    mut sites: PhpRef<'_>,
) -> Option<Zval> {
    let base = base_path.dereference().zend_str()?.as_bytes();
    let target = target_path.dereference().zend_str()?.as_bytes();
    let seen = sites.long()?;
    if seen < 0 {
        return None;
    }
    let path = RelativePath::between(base, target);
    // Each conditional substr and strpos has its own function binding.
    // Let PHP bind new call sites until the entire method is known to
    // use builtins. A later namespace override can then use the VM's
    // original cached calls, including any shared by OPcache.
    const SPLIT: i64 = 1;
    const BASE_SUBSTR: i64 = 2;
    const TARGET_SUBSTR: i64 = 4;
    const COLON: i64 = 8;
    const SLASH: i64 = 16;
    const ALL: i64 = SPLIT | BASE_SUBSTR | TARGET_SUBSTR | COLON | SLASH;
    if seen != ALL {
        let mut reached = SPLIT;
        if base.starts_with(b"/") {
            reached |= BASE_SUBSTR;
        }
        if target.starts_with(b"/") {
            reached |= TARGET_SUBSTR;
        }
        if !path.needs_prefix() {
            reached |= COLON;
            if seen & SLASH == 0 && path.contains_colon() {
                reached |= SLASH;
            }
        }
        if reached & !seen != 0 {
            if !standard_path_functions() {
                sites.set_long(-1);
                return None;
            }
            sites.set_long(reached | seen);
            if reached | seen != ALL {
                return None;
            }
        }
    }
    Some(path.value())
}

#[php_function]
pub fn symfony_rust_route_host_builtin() -> bool {
    builtin_function(
        r"symfony\component\routing\matcher\dumper\preg_match",
        "preg_match",
    )
}

#[php_function]
pub fn symfony_rust_route_path_builtin() -> bool {
    builtin_function(r"symfony\component\routing\trim", "trim")
        && builtin_function(r"symfony\component\routing\ltrim", "ltrim")
        && builtin_function(r"symfony\component\routing\strpbrk", "strpbrk")
}

fn has_inline(raw: &[u8]) -> bool {
    memchr::memchr3(b'?', b'<', b':', raw).is_some()
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_plain_host(pattern: &ext_php_rs::types::ZendStr) -> bool {
    !has_inline(pattern.as_bytes())
}

// PHP trim removes NUL and vertical tab, while form feed stays in the path.
// Only leading slashes are removed in the second pass.
fn path_segment(mut raw: &[u8]) -> &[u8] {
    fn trim(c: &u8) -> bool {
        matches!(c, b' ' | b'\t' | b'\n' | b'\r' | 0 | 11)
    }
    while raw.first().is_some_and(trim) {
        raw = &raw[1..];
    }
    while raw.last().is_some_and(trim) {
        raw = &raw[..raw.len() - 1];
    }
    while let Some(tail) = raw.strip_prefix(b"/") {
        raw = tail;
    }
    raw
}

// The return value points into the input Zend string until the bridge
// creates the result. No allocation or PHP callback intervenes.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_segment(
    pattern: &ext_php_rs::types::ZendStr,
    length: &mut usize,
) -> *const u8 {
    let raw = pattern.as_bytes();
    if has_inline(raw) {
        return std::ptr::null();
    }
    let tail = path_segment(raw);
    *length = tail.len();
    tail.as_ptr()
}

unsafe extern "C" {
    fn symfony_zend_prefix_join(
        output: &mut Zval,
        text: *const u8,
        length: usize,
        separator: *const u8,
        separator_length: usize,
    );
}

fn export_value(value: &Zval, out: &mut export::Writer, depth: usize) -> Option<()> {
    if depth > 32 || value.is_reference() || value.is_indirect() {
        return None;
    }
    if value.is_null() {
        return out.raw(b"null");
    }
    if let Some(text) = value.zend_str() {
        return out.quoted(text.as_bytes());
    }
    if let Some(n) = value.long() {
        return out.integer(n);
    }
    if let Some(flag) = value.bool() {
        out.sites |= export::SCALAR;
        return out.raw(export::boolean(flag));
    }
    let table = value.array()?;
    if table.nNumOfElements == 0 {
        return out.raw(b"[]");
    }
    out.sites |= export::ARRAY;
    out.raw(b"[")?;
    if let Some(values) = crate::values::packed(table) {
        for (i, element) in values.iter().enumerate() {
            if i != 0 {
                out.raw(b", ")?;
            }
            export_value(element, out, depth + 1)?;
        }
    } else {
        let mut next = 0;
        let mut entries = table.iter();
        for i in 0..table.nNumOfElements {
            if i != 0 {
                out.raw(b", ")?;
            }
            let (key, element) = entries.next_zval()?;
            if let Some(index) = key.long() {
                out.index(index, &mut next)?;
            } else {
                out.quoted(key.zend_str()?.as_bytes())?;
                out.raw(b" => ")?;
            }
            export_value(element, out, depth + 1)?;
        }
    }
    out.raw(b"]")
}

fn export_builtins(missing: i64) -> bool {
    (missing & export::SCALAR == 0
        || (builtin_function(
            r"symfony\component\routing\matcher\dumper\str_replace",
            "str_replace",
        ) && builtin_function(
            r"symfony\component\routing\matcher\dumper\var_export",
            "var_export",
        )))
        && (missing & export::ARRAY == 0
            || builtin_function(
                r"symfony\component\routing\matcher\dumper\substr_replace",
                "substr_replace",
            ))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_cache_export(output: &mut MaybeUninit<Zval>, value: &Zval, seen: i64) {
    let mut result = Zval::null();
    if seen & export::SCALAR != 0 {
        let mut digits = [0; 20];
        let literal = if let Some(flag) = value.bool() {
            Some(export::boolean(flag))
        } else {
            value
                .long()
                .map(|number| export::decimal(number, &mut digits))
        };
        if let Some(bytes) = literal {
            result.set_zend_string(ext_php_rs::types::ZendStr::new(bytes, false));
            output.write(result);
            return;
        }
    }
    let mut out = export::Writer::new();
    if export_value(value, &mut out, 0).is_some() {
        let missing = out.sites & !seen;
        if missing == 0 {
            result.set_zend_string(ext_php_rs::types::ZendStr::new(out.bytes(), false));
        } else {
            result.set_long(if export_builtins(missing) {
                out.sites
            } else {
                -1
            });
        }
    }
    output.write(result);
}

// PHP has already checked the first expression. Skip only prefixes that
// cannot cover this URL. A possible match must keep its position for PCRE.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_static_conflict(groups: &Zval, url: &Zval) -> i64 {
    let (Some(entries), Some(url)) = (
        groups.array().and_then(crate::values::packed),
        url.zend_str(),
    ) else {
        return 1;
    };
    if entries.len() < 2
        || !builtin_function(
            r"symfony\component\routing\matcher\dumper\str_starts_with",
            "str_starts_with",
        )
    {
        return 1;
    }
    let prefixes = entries[1..].iter().map(|entry| {
        let [_, _, prefix] = entry.array().and_then(crate::values::packed)? else {
            return None;
        };
        Some(prefix.zend_str()?.as_bytes())
    });
    1 + conflict::first_candidate(url.as_bytes(), prefixes).unwrap_or(0) as i64
}

// No grouped route survives when the matcher has no host restrictions.
// Read only plain Route properties so overridden getters still run in PHP.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_hostless(entries: &Zval) -> bool {
    let Some(routes) = entries.array() else {
        return false;
    };
    let mut iter = routes.iter();
    (0..routes.nNumOfElements).all(|_| {
        iter.next_zval().is_some_and(|(_, route)| {
            !route.is_reference()
                && !route.is_indirect()
                && crate::values::declared_field(route, r"Symfony\Component\Routing\Route", "host")
                    .is_some_and(|host| {
                        !host.is_reference()
                            && host
                                .zend_str()
                                .is_some_and(|name| name.as_bytes().is_empty())
                    })
        })
    }) && prefix_builtins(common_prefix::BASE | common_prefix::GROUP)
        && builtin_function(
            r"symfony\component\routing\matcher\dumper\array_key_last",
            "array_key_last",
        )
}

fn prefix_builtins(missing: i64) -> bool {
    use common_prefix::{BASE, GROUP, POSSESSIVE, UTF8};
    (missing & BASE == 0
        || (builtin_function(r"symfony\component\routing\matcher\dumper\min", "min")
            && builtin_function(
                r"symfony\component\routing\matcher\dumper\set_error_handler",
                "set_error_handler",
            )
            && builtin_function(
                r"symfony\component\routing\matcher\dumper\restore_error_handler",
                "restore_error_handler",
            )))
        && (missing & (BASE | GROUP) == 0
            || builtin_function(r"symfony\component\routing\matcher\dumper\substr", "substr"))
        && (missing & (POSSESSIVE | UTF8) == 0
            || builtin_function(
                r"symfony\component\routing\matcher\dumper\preg_match",
                "preg_match",
            ))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_common_prefix(
    left: &Zval,
    right: &Zval,
    base: usize,
    pcre_defaults: bool,
    seen: &mut i64,
    lengths: &mut [usize; 2],
) -> bool {
    let (Some(a), Some(b)) = (left.zend_str(), right.zend_str()) else {
        return false;
    };
    let Some(bounds) = common_prefix::scan(a.as_bytes(), b.as_bytes(), base) else {
        return false;
    };
    // A previous width probe can leave a PCRE error. Comparing plain
    // literal bytes preserves it, but skipping a match could hide it.
    if !pcre_defaults && bounds.sites & (common_prefix::POSSESSIVE | common_prefix::UTF8) != 0 {
        return false;
    }
    let missing = bounds.sites & !*seen;
    if missing != 0 {
        *seen = if prefix_builtins(missing) {
            *seen | bounds.sites
        } else {
            -1
        };
        return false;
    }
    *lengths = [bounds.full, bounds.literal];
    true
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_prefix_candidate(
    prefix: &Zval,
    literal: &Zval,
    parent: &Zval,
    prefixes: &Zval,
    literals: &Zval,
    items: &Zval,
) -> i64 {
    use crate::values::packed;
    let remaining = || {
        let prefixes = packed(prefixes.array()?)?;
        let literals = packed(literals.array()?)?;
        let items = packed(items.array()?)?;
        if prefixes.len() != items.len()
            || literals.len() != items.len()
            || !prefix_builtins(common_prefix::BASE)
        {
            return None;
        }
        let siblings = prefixes
            .iter()
            .zip(literals)
            .map(|(full, text)| Some((full.zend_str()?.as_bytes(), text.zend_str()?.as_bytes())));
        prefix_order::remaining(
            parent.zend_str()?.as_bytes(),
            prefix.zend_str()?.as_bytes(),
            literal.zend_str()?.as_bytes(),
            siblings,
        )
    };
    // Zend arrays have at most u32::MAX slots. A negative count asks the
    // bridge to keep the original PHP starting point.
    remaining().map_or(-1, |count| count as i64)
}

fn static_prefix_value(route: &Zval, tokens: &Zval) -> Option<Zval> {
    use crate::values::{declared_field, lookup_string, packed};
    use static_prefix::Prefix;
    let list = packed(tokens.array()?)?;
    let first = packed(list.first()?.array()?)?;
    let (text, variable) = match first {
        [kind, value] if kind.zend_str()?.as_bytes() == b"text" => {
            (Some(value), packed(list.get(1)?.array()?)?)
        }
        _ => (None, first),
    };
    let [kind, separator, _, name, ..] = variable else {
        return None;
    };
    if kind.zend_str()?.as_bytes() != b"variable" {
        return None;
    }
    let start = match text {
        Some(value) => Some(value.zend_str()?.as_bytes()),
        None => None,
    };
    let suffix = separator.zend_str()?.as_bytes();
    let action = static_prefix::select(start.is_some(), suffix, || {
        name.zend_str()?;
        let defaults = declared_field(route, r"Symfony\Component\Routing\Route", "defaults")?;
        Some(lookup_string(defaults.array()?, name).is_some())
    })?;
    let mut result = Zval::null();
    match action {
        Prefix::Text => result = text?.shallow_clone(),
        Prefix::Separator => result = separator.shallow_clone(),
        Prefix::Empty => result.set_zend_string(ext_php_rs::types::ZendStr::new(b"", false)),
        Prefix::Joined => {
            let prefix = start?;
            // SAFETY: Both slices borrow live strings from the input tokens.
            // Zend copies their bytes into a single string owned by the new result.
            unsafe {
                symfony_zend_prefix_join(
                    &mut result,
                    prefix.as_ptr(),
                    prefix.len(),
                    suffix.as_ptr(),
                    suffix.len(),
                )
            };
        }
    }
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_static_prefix(
    output: &mut MaybeUninit<Zval>,
    route: &Zval,
    tokens: &Zval,
) {
    output.write(static_prefix_value(route, tokens).unwrap_or_else(Zval::null));
}

fn expression_token(value: &Zval) -> Option<expression::Token<'_>> {
    let parts = crate::values::packed(value.array()?)?;
    match parts {
        [kind, text] if kind.zend_str()?.as_bytes() == b"text" => {
            Some(expression::Token::Text(text.zend_str()?.as_bytes()))
        }
        [kind, separator, rule, name, ..] if kind.zend_str()?.as_bytes() == b"variable" => {
            Some(expression::Token::Variable {
                separator: separator.zend_str()?.as_bytes(),
                rule: rule.zend_str()?.as_bytes(),
                name: name.zend_str()?.as_bytes(),
            })
        }
        _ => None,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_expression(
    output: &mut MaybeUninit<Zval>,
    tokens: &Zval,
    first: usize,
    host: bool,
    seen: i64,
) {
    use expression::{CLOSE, FIRST, TEXT, VARIABLE};
    let mut result = Zval::null();
    let rendered = tokens
        .array()
        .and_then(crate::values::packed)
        .and_then(|list| expression::render(list.iter().map(expression_token), first, host));
    if let Some((pattern, sites)) = rendered {
        let missing = sites & !seen;
        if missing == 0 {
            result.set_zend_string(ext_php_rs::types::ZendStr::new(&pattern, false));
        } else if (missing & (TEXT | FIRST | VARIABLE) == 0
            || builtin_function(r"symfony\component\routing\preg_quote", "preg_quote"))
            && (missing & CLOSE == 0
                || builtin_function(r"symfony\component\routing\str_repeat", "str_repeat"))
        {
            result.set_long(sites | seen);
        } else {
            result.set_long(-1);
        }
    } else {
        result.set_long(seen);
    }
    output.write(result);
}

// An override installed after one call site has been bound can still
// affect the other use of preg_match or preg_quote.
fn default_pattern_builtins(missing: i64) -> bool {
    use separator::{ADJACENT, CONTAINS, FIRST, QUOTE_DEFAULT, QUOTE_NEXT, REPLACE};

    (missing & (QUOTE_DEFAULT | QUOTE_NEXT) == 0
        || builtin_function(r"symfony\component\routing\preg_quote", "preg_quote"))
        && (missing & REPLACE == 0
            || builtin_function(r"symfony\component\routing\preg_replace", "preg_replace"))
        && (missing & (FIRST | ADJACENT) == 0
            || builtin_function(r"symfony\component\routing\preg_match", "preg_match"))
        && (missing & CONTAINS == 0
            || builtin_function(r"symfony\component\routing\str_contains", "str_contains"))
}

// Populate the two immutable terminal rules at module startup, using
// the same renderer as the remaining suffixes.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_terminal_pattern(output: &mut [u8; 9], host: bool) -> usize {
    separator::pattern(b"", host, true, output).map_or(0, |(rule, _)| rule.len())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_default_pattern(
    output: &mut MaybeUninit<Zval>,
    following: &Zval,
    host: bool,
    utf8: bool,
    seen: i64,
) {
    let mut result = Zval::null();
    let mut buffer = [0; 9];
    match following
        .zend_str()
        .and_then(|s| separator::pattern(s.as_bytes(), host, utf8, &mut buffer))
    {
        Some((pattern, sites)) if sites & !seen == 0 => {
            result.set_zend_string(ext_php_rs::types::ZendStr::new(pattern, false));
        }
        Some((_, sites)) if default_pattern_builtins(sites & !seen) => {
            result.set_long(sites | seen)
        }
        Some(_) => result.set_long(-1),
        None => result.set_long(seen),
    }
    output.write(result);
}

// Let PHP bind each conditional call before replacing it. The two
// substr_replace calls have independent function caches in the VM.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_capture_groups(
    output: &mut MaybeUninit<Zval>,
    regex: &Zval,
    seen: i64,
) {
    let mut result = Zval::null();
    let Some(input) = regex.zend_str() else {
        result.set_long(-1);
        output.write(result);
        return;
    };
    let (converted, sites) = groups::convert(input.as_bytes());
    let missing = sites & !seen;
    if missing == 0 {
        match converted {
            std::borrow::Cow::Borrowed(_) => result = regex.shallow_clone(),
            std::borrow::Cow::Owned(bytes) => {
                result.set_zend_string(ext_php_rs::types::ZendStr::new(&bytes, false));
            }
        }
    } else if (missing & groups::MATCH == 0
        || builtin_function(r"symfony\component\routing\preg_match", "preg_match"))
        && (missing & (groups::PLAIN | groups::NAMED) == 0
            || builtin_function(
                r"symfony\component\routing\substr_replace",
                "substr_replace",
            ))
    {
        result.set_long(sites | seen);
    } else {
        result.set_long(-1);
    }
    output.write(result);
}

#[php_function]
pub fn symfony_rust_route_parameter_builtins() -> bool {
    // PHP has just generated the first URL, so it has bound its functions.
    generator::start();
    builtin_function(
        r"symfony\component\routing\generator\array_flip",
        "array_flip",
    ) && builtin_function(
        r"symfony\component\routing\generator\array_replace",
        "array_replace",
    ) && builtin_function(
        r"symfony\component\routing\generator\array_diff_key",
        "array_diff_key",
    )
}

#[php_function]
pub fn symfony_rust_route_validation_builtin() -> bool {
    builtin_function(
        r"symfony\component\routing\generator\preg_replace",
        "preg_replace",
    )
}

fn validation_pattern(token: &ZendHashTable) -> Option<Zval> {
    let [_, _, requirement, flags @ ..] = crate::values::packed(token)? else {
        return None;
    };
    if !requirement.is_string() {
        return None;
    }
    let utf8 = match flags.get(1) {
        Some(flag) if flag.is_bool() => flag.is_true(),
        Some(_) => return None,
        None => false,
    };
    let mut buffer = [0; 256];
    let bytes = validation::pattern(requirement.zend_str()?.as_bytes(), utf8, &mut buffer)?;
    let mut result = Zval::null();
    result.set_zend_string(ext_php_rs::types::ZendStr::new(bytes, false));
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_validation_pattern(
    output: &mut MaybeUninit<Zval>,
    token: &ZendHashTable,
) {
    output.write(validation_pattern(token).unwrap_or_else(Zval::null));
}

#[php_function]
pub fn symfony_rust_route_query_defaults_builtin() -> bool {
    builtin_function(
        r"symfony\component\routing\generator\array_udiff_assoc",
        "array_udiff_assoc",
    )
}

#[php_function]
pub fn symfony_rust_route_walk_builtin() -> bool {
    builtin_function(
        r"symfony\component\routing\generator\array_walk_recursive",
        "array_walk_recursive",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_scalar_parameters(entries: &ZendHashTable) -> bool {
    // No object conversion is needed for a flat scalar list. Avoid allocating
    // owned strings for its keys, including arbitrary binary PHP keys.
    let mut values = entries.iter();
    for _ in 0..entries.len() {
        let Some((_, value)) = values.next_zval() else {
            return false;
        };
        if !value.is_null() && !value.is_scalar() {
            return false;
        }
    }
    true
}

#[php_function]
pub fn symfony_rust_route_encoding_builtin(fragment: bool) -> bool {
    builtin_function(r"symfony\component\routing\generator\strtr", "strtr")
        && (!fragment
            || builtin_function(
                r"symfony\component\routing\generator\rawurlencode",
                "rawurlencode",
            ))
}

const PATH_BASE: i64 = 1;
const PATH_ESCAPES: i64 = 2;
const PATH_DOTS: i64 = 4;

// Each conditional call must run in PHP before it can be skipped. This
// preserves the binding of namespaced functions defined between calls.
#[php_function]
pub fn symfony_rust_route_path_sites(mut sites: i64, escapes: bool, dots: bool) -> i64 {
    if sites == 0 {
        if !builtin_function(r"symfony\component\routing\generator\strspn", "strspn")
            || !builtin_function(
                r"symfony\component\routing\generator\str_contains",
                "str_contains",
            )
        {
            return -1;
        }
        sites = PATH_BASE;
    }
    if escapes && sites & PATH_ESCAPES == 0 {
        if !symfony_rust_route_encoding_builtin(true) {
            return -1;
        }
        sites |= PATH_ESCAPES;
    }
    if dots && sites & PATH_DOTS == 0 {
        if !builtin_function(r"symfony\component\routing\generator\explode", "explode")
            || !builtin_function(r"symfony\component\routing\generator\implode", "implode")
        {
            return -1;
        }
        sites |= PATH_DOTS;
    }
    sites
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_authority(
    output: &mut MaybeUninit<Zval>,
    scheme: &ext_php_rs::types::ZendStr,
    host: &ext_php_rs::types::ZendStr,
    network: bool,
    http: i64,
    https: i64,
) {
    let mut buffer = export::Writer::new();
    let mut result = Zval::null();
    if authority::write(
        &mut buffer,
        scheme.as_bytes(),
        host.as_bytes(),
        network,
        http,
        https,
    )
    .is_some()
    {
        result.set_zend_string(ext_php_rs::types::ZendStr::new(buffer.bytes(), false));
    }
    output.write(result);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_encode_path(output: &mut MaybeUninit<Zval>, value: &Zval, sites: i64) {
    let encoded = value.zend_str().and_then(|input| {
        encoding::path(
            input.as_bytes(),
            sites & PATH_ESCAPES != 0,
            sites & PATH_DOTS != 0,
        )
    });
    write_encoding(output, value, encoded);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_encode(output: &mut MaybeUninit<Zval>, value: &Zval, fragment: bool) {
    let encoded = value.zend_str().and_then(|input| {
        if fragment {
            encoding::fragment(input.as_bytes())
        } else {
            encoding::query(input.as_bytes())
        }
    });
    write_encoding(output, value, encoded);
}

fn write_encoding(
    output: &mut MaybeUninit<Zval>,
    value: &Zval,
    encoded: Option<std::borrow::Cow<'_, [u8]>>,
) {
    let mut result = Zval::null();
    match encoded {
        Some(std::borrow::Cow::Borrowed(_)) => result = value.shallow_clone(),
        Some(std::borrow::Cow::Owned(bytes)) => {
            result.set_zend_string(ext_php_rs::types::ZendStr::new(&bytes, false));
        }
        None => {}
    }
    output.write(result);
}

pub(crate) fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = alias::register(module);
    let module = rules::register(module);
    let module = class_name::register(module);
    let module = generator::register(module);
    matcher::register(module)
        .function(wrap_function!(symfony_rust_route_sort_builtin))
        .function(wrap_function!(symfony_rust_route_relative))
        .function(wrap_function!(symfony_rust_route_encoding_builtin))
        .function(wrap_function!(symfony_rust_route_path_sites))
        .function(wrap_function!(symfony_rust_route_parameter_builtins))
        .function(wrap_function!(symfony_rust_route_validation_builtin))
        .function(wrap_function!(symfony_rust_route_query_defaults_builtin))
        .function(wrap_function!(symfony_rust_route_walk_builtin))
        .function(wrap_function!(symfony_rust_route_host_builtin))
        .function(wrap_function!(symfony_rust_route_path_builtin))
}

#[cfg(test)]
mod tests {
    use super::{has_inline, order, path_segment};

    #[test]
    fn path_trimming_precedes_slash_removal() {
        assert_eq!(path_segment(b" \t\r\n\x0b\0/// x//y/ \0"), b" x//y/");
        assert_eq!(path_segment(b"\x0c/one\x0c"), b"\x0c/one\x0c");
        assert_eq!(path_segment(b"///"), b"");
        assert_eq!(path_segment(b"/\xff\0/"), b"\xff\0/");
        assert_eq!(path_segment(b""), b"");
    }

    #[test]
    fn inline_markers_are_byte_oriented() {
        let mut pattern = [0xff; 129];
        for byte in 0..=u8::MAX {
            pattern[128] = byte;
            assert_eq!(has_inline(&pattern), matches!(byte, b'?' | b'<' | b':'));
        }
        assert!(!has_inline(b""));
        assert!(has_inline(b"?:"));
    }

    #[test]
    fn priorities_are_descending_and_stable_across_the_full_range() {
        let mut routes = [
            (0, 'a'),
            (i64::MIN, 'b'),
            (3, 'c'),
            (i64::MAX, 'd'),
            (0, 'e'),
            (3, 'f'),
        ];
        order(&mut routes);
        assert_eq!(routes.map(|(_, id)| id), ['d', 'c', 'f', 'a', 'e', 'b']);
    }
}
