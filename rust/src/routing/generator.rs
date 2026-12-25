//! Generate the usual URLs of a compiled route in one call. Every other case,
//! including each error, is left to PHP before anything runs.
use super::localized::{lookup, matches_default};
use super::pattern::accepts;
use super::{authority, encoding, export};
use crate::values::{Entry, builtin_function, lookup_string, packed, visit};
use ext_php_rs::ffi::{zend_hash_str_find, zend_property_info};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals};
use std::cell::Cell;

const GENERATOR: &[u8] = br"Symfony\Component\Routing\Generator\CompiledUrlGenerator";
const CONTEXT: &[u8] = br"Symfony\Component\Routing\RequestContext";
const ACC_STATIC: u32 = 1 << 4;

// The values of UrlGeneratorInterface.
const ABSOLUTE_URL: i64 = 0;
const ABSOLUTE_PATH: i64 = 1;
const NETWORK_PATH: i64 = 3;

/// The slots of one class, valid until the end of the request.
#[derive(Clone, Copy)]
struct Layout<const N: usize> {
    class: *const ClassEntry,
    offsets: [usize; N],
}

impl<const N: usize> Layout<N> {
    const EMPTY: Self = Self {
        class: std::ptr::null(),
        offsets: [0; N],
    };

    /// Borrow the declared properties of an object of exactly this class.
    #[inline]
    fn read<'a>(
        cache: &Cell<Self>,
        object: &'a Zval,
        class_name: &[u8],
        names: [&str; N],
    ) -> Option<[&'a Zval; N]> {
        let object = object.dereference().object()?;
        let mut layout = cache.get();
        if !std::ptr::eq(object.ce, layout.class) {
            layout = Self::resolve(object.ce, class_name, names)?;
            cache.set(layout);
        }
        Some(layout.offsets.map(|offset| {
            // SAFETY: The offset belongs to this exact class. The object owns
            // the slot, and no PHP code runs while it is borrowed. A lazy or
            // uninitialized object has undefined slots, which no reader accepts.
            let slot = unsafe { &*std::ptr::from_ref(object).byte_add(offset).cast::<Zval>() };
            slot.dereference()
        }))
    }

    #[cold]
    fn resolve(class: *mut ClassEntry, class_name: &[u8], names: [&str; N]) -> Option<Self> {
        // SAFETY: A live object keeps its class, and the class its name and
        // its property descriptors.
        unsafe {
            let entry = class.as_ref()?;
            if entry.name.as_ref()?.as_bytes() != class_name {
                return None;
            }
            let mut offsets = [0; N];
            for (offset, name) in offsets.iter_mut().zip(names) {
                let info =
                    zend_hash_str_find(&entry.properties_info, name.as_ptr().cast(), name.len())
                        .as_ref()?
                        .value
                        .ptr
                        .cast::<zend_property_info>()
                        .as_ref()?;
                if info.flags & ACC_STATIC != 0 || !info.hooks.is_null() {
                    return None;
                }
                *offset = info.offset as usize;
            }
            Some(Self { class, offsets })
        }
    }
}

thread_local! {
    static GENERATOR_LAYOUT: Cell<Layout<5>> = const { Cell::new(Layout::EMPTY) };
    static CONTEXT_LAYOUT: Cell<Layout<6>> = const { Cell::new(Layout::EMPTY) };
    static PATH_TABLE: Cell<*const ZendHashTable> = const { Cell::new(std::ptr::null()) };
    static FUNCTIONS: Cell<u32> = const { Cell::new(0) };
    static STARTED: Cell<bool> = const { Cell::new(false) };
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_generator_reset() {
    GENERATOR_LAYOUT.set(Layout::EMPTY);
    CONTEXT_LAYOUT.set(Layout::EMPTY);
    PATH_TABLE.set(std::ptr::null());
    FUNCTIONS.set(0);
    STARTED.set(false);
}

unsafe extern "C" {
    /// Forget the last PCRE error, as a successful match does. False if the
    /// limits are too low for a match to be certain.
    fn symfony_zend_pcre_success() -> bool;
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
}

/// A function of the namespace would replace the one that PHP calls. A new
/// declaration makes the table grow, so check again only then.
fn standard_functions() -> bool {
    let count = ExecutorGlobals::get()
        .function_table()
        .map_or(0, |table| table.nNumUsed);
    if count != 0 && FUNCTIONS.get() == count {
        return true;
    }
    macro_rules! standard {
        ($($name:literal),+) => {
            $(builtin_function(concat!(r"symfony\component\routing\generator\", $name), $name))&&+
        };
    }
    let standard = standard!(
        "array_diff_key",
        "array_flip",
        "array_replace",
        "array_udiff_assoc",
        "array_walk_recursive",
        "explode",
        "http_build_query",
        "implode",
        "preg_match",
        "preg_replace",
        "rawurlencode",
        "str_contains",
        "str_replace",
        "str_starts_with",
        "strpbrk",
        "strspn",
        "strstr",
        "strtr"
    );
    if standard {
        FUNCTIONS.set(count);
    }
    standard
}

/// The class constant with the default characters lives as long as the class,
/// so its address identifies it after the first comparison.
fn standard_path_table(table: &ZendHashTable) -> bool {
    const PAIRS: [(&str, &[u8]); 11] = [
        ("%2F", b"/"),
        ("%252F", b"%2F"),
        ("%40", b"@"),
        ("%3A", b":"),
        ("%3B", b";"),
        ("%2C", b","),
        ("%3D", b"="),
        ("%2B", b"+"),
        ("%21", b"!"),
        ("%2A", b"*"),
        ("%7C", b"|"),
    ];
    if std::ptr::eq(PATH_TABLE.get(), table) {
        return true;
    }
    let standard = table.len() == PAIRS.len()
        && PAIRS.iter().all(|(code, text)| {
            table
                .get(*code)
                .and_then(Zval::zend_str)
                .is_some_and(|value| value.as_bytes() == *text)
        });
    if standard && table.is_immutable() {
        PATH_TABLE.set(table);
    }
    standard
}

/// The text of a string or an integer.
enum Text<'a> {
    Borrowed(&'a [u8]),
    Number([u8; 20], usize),
}

impl<'a> Text<'a> {
    fn new(value: &'a Zval) -> Option<Self> {
        if let Some(text) = value.zend_str() {
            return Some(Self::Borrowed(text.as_bytes()));
        }
        let number = value.long().filter(|&number| number != i64::MIN)?;
        let mut digits = [0; 20];
        let length = export::decimal(number, &mut digits).len();
        Some(Self::Number(digits, length))
    }

    fn bytes(&self) -> &[u8] {
        match self {
            Self::Borrowed(text) => text,
            Self::Number(digits, length) => &digits[digits.len() - length..],
        }
    }
}

/// `(string) $value === (string) $default`
fn same_text(value: &Text, default: &Zval) -> Option<bool> {
    if default.is_null() {
        return Some(value.bytes().is_empty());
    }
    Some(value.bytes() == Text::new(default)?.bytes())
}

fn has(table: &ZendHashTable, name: &str) -> bool {
    !table.is_empty() && table.get(name).is_some_and(|v| !v.dereference().is_null())
}

/// What the locale of a localized route does to the parameters.
enum Locale<'a> {
    Unchanged,
    Removed,
    Replaced(&'a Zval),
}

struct Parameters<'a> {
    given: &'a ZendHashTable,
    context: &'a ZendHashTable,
    defaults: &'a ZendHashTable,
    locale: Locale<'a>,
}

impl<'a> Parameters<'a> {
    fn get(&self, name: &Zval) -> Option<&'a Zval> {
        if !matches!(self.locale, Locale::Unchanged) && name.zend_str()?.as_bytes() == b"_locale" {
            if let Locale::Replaced(value) = self.locale {
                return Some(value);
            }
        } else if let Some(value) = lookup_string(self.given, name) {
            return Some(value);
        }
        lookup_string(self.context, name).or_else(|| lookup_string(self.defaults, name))
    }
}

/// Find the variant of the route for the current locale. The outer option
/// leaves the call to PHP.
fn localized<'a>(
    routes: &'a ZendHashTable,
    name: &[u8],
    given: &ZendHashTable,
    context: &ZendHashTable,
    default: &Zval,
) -> Option<Option<&'a Zval>> {
    let locale = given
        .get("_locale")
        .map(Zval::dereference)
        .filter(|value| !value.is_null())
        .or_else(|| context.get("_locale").map(Zval::dereference))
        .filter(|value| !value.is_null());
    let locale = match locale {
        Some(value) => Some(value.zend_str()?.as_bytes()).filter(|v| !matches!(*v, b"" | b"0")),
        None => None,
    };
    let mut locale = match locale {
        Some(locale) => locale,
        None if default.is_null() => return Some(None),
        None => default.zend_str()?.as_bytes(),
    };
    let mut buffer = [0; 128];
    let start = name.len() + 1;
    buffer.get_mut(..name.len())?.copy_from_slice(name);
    *buffer.get_mut(name.len())? = b'.';
    loop {
        let end = start + locale.len();
        buffer.get_mut(start..end)?.copy_from_slice(locale);
        if let Some(route) = lookup(routes, &buffer[..end]) {
            let route = route.dereference();
            let defaults = packed(route.array()?)?.get(1)?.dereference().array()?;
            if matches_default(defaults, "_canonical_route", name) {
                return Some(Some(route));
            }
        }
        match locale.iter().position(|&byte| byte == b'_') {
            Some(end) => locale = &locale[..end],
            None => return Some(None),
        }
    }
}

/// Browsers resolve "." and ".." segments, so PHP refuses such values.
fn adds_dots(prefix: &[u8], value: &[u8], rest: &[(&[u8], Text)]) -> Option<bool> {
    let mut text = export::Writer::new();
    text.raw(prefix)?;
    text.raw(value)?;
    'rest: for (prefix, value) in rest.iter().rev() {
        for part in [prefix, value.bytes()] {
            if let Some(end) = part.iter().position(|&byte| byte == b'/') {
                text.raw(&part[..end])?;
                break 'rest;
            }
            text.raw(part)?;
        }
    }
    // PHP also reads "%2F" as "/" here.
    if text.bytes().contains(&b'%') {
        return None;
    }
    Some(
        text.bytes()
            .split(|&byte| byte == b'/')
            .any(|segment| matches!(segment, b"." | b"..")),
    )
}

/// Tell whether PHP would have run a regular expression.
fn write_path(
    output: &mut export::Writer,
    tokens: &ZendHashTable,
    parameters: &Parameters,
    strict: bool,
) -> Option<bool> {
    let tokens = packed(tokens)?;
    let mut parts: Vec<(&[u8], Text)> = Vec::with_capacity(tokens.len());
    let mut matched = false;
    for token in tokens {
        let token = packed(token.dereference().array()?)?;
        let kind = token.first()?.dereference().zend_str()?.as_bytes();
        let prefix = token.get(1)?.dereference().zend_str()?.as_bytes();
        if kind != b"variable" {
            parts.push((prefix, Text::Borrowed(b"")));
            continue;
        }
        let name = token.get(3)?.dereference();
        let value = parameters.get(name)?;
        let flag = |index: usize| match token.get(index) {
            Some(value) => value.dereference().bool(),
            None => Some(false),
        };
        if parts.is_empty()
            && !flag(5)?
            && let Some(default) = lookup_string(parameters.defaults, name)
            && (value.is_null() || same_text(&Text::new(value)?, default)?)
        {
            continue;
        }
        let value = Text::new(value)?;
        let text = value.bytes();
        // Each of these can change the meaning of the path.
        if text.contains(&b'%') || prefix.contains(&b'%') {
            return None;
        }
        if strict {
            if !accepts(token.get(2)?.dereference().zend_str()?.as_bytes(), text) {
                return None;
            }
            matched = true;
        }
        if text.iter().any(|byte| matches!(byte, b'.' | b'/')) {
            if adds_dots(prefix, text, &parts)? {
                return None;
            }
            matched = true;
        }
        parts.push((prefix, value));
    }
    let mut path = export::Writer::new();
    for (prefix, value) in parts.iter().rev() {
        path.raw(prefix)?;
        path.raw(value.bytes())?;
    }
    let path = if path.bytes().is_empty() {
        b"/"
    } else {
        path.bytes()
    };
    output.raw(&encoding::path(path, true, true)?)?;
    Some(matched)
}

/// Add the parameters that are not in the route, in their order.
fn write_query(
    output: &mut export::Writer,
    variables: &[Zval],
    parameters: &Parameters,
) -> Option<()> {
    let mut separator: &[u8] = b"?";
    let mut write = |entry: Entry| {
        // Any other kind of key is unusual here.
        let key = entry.key?.as_bytes();
        if variables.iter().any(|name| {
            name.dereference()
                .zend_str()
                .is_some_and(|name| name.as_bytes() == key)
        }) || (key == b"_locale" && matches!(parameters.locale, Locale::Removed))
        {
            return Some(());
        }
        // These names have a meaning.
        if matches!(key, b"_query" | b"_fragment") {
            return None;
        }
        let value = entry.value.dereference();
        if !parameters.defaults.is_empty()
            && let Some(default) = lookup(parameters.defaults, key)
        {
            let default = default.dereference();
            if !(value.is_scalar() || value.is_null())
                || !(default.is_scalar() || default.is_null())
            {
                return None;
            }
            // SAFETY: Both operands are live scalars or null, so the loose
            // comparison of PHP cannot run any PHP code.
            if unsafe { symfony_zend_compare(value, default) == 0 } {
                return Some(());
            }
        }
        let text = match value.get_type() {
            DataType::Null => return Some(()),
            DataType::True => Text::Borrowed(b"1"),
            DataType::False => Text::Borrowed(b"0"),
            _ => Text::new(value)?,
        };
        output.raw(separator)?;
        output.raw(&encoding::fragment(key)?)?;
        output.raw(b"=")?;
        output.raw(&encoding::fragment(text.bytes())?)?;
        separator = b"&";
        Some(())
    };
    visit(parameters.given, |entry| write(entry).is_some()).then_some(())
}

fn generate(generator: &Zval, name: &Zval, given: &Zval, kind: &Zval) -> Option<Zval> {
    let kind = kind.dereference().long()?;
    let name = name.dereference();
    let given = given.dereference().array()?;
    let [routes, context, strict, decoded, default_locale] = GENERATOR_LAYOUT.with(|cache| {
        Layout::read(
            cache,
            generator,
            GENERATOR,
            [
                "compiledRoutes",
                "context",
                "strictRequirements",
                "decodedChars",
                "defaultLocale",
            ],
        )
    })?;
    if !standard_path_table(decoded.array()?) || !standard_functions() {
        return None;
    }
    let strict = if strict.is_null() {
        false
    } else {
        strict.bool()?;
        true
    };
    let [base, host, scheme, http, https, context] = CONTEXT_LAYOUT.with(|cache| {
        Layout::read(
            cache,
            context,
            CONTEXT,
            [
                "baseUrl",
                "host",
                "scheme",
                "httpPort",
                "httpsPort",
                "parameters",
            ],
        )
    })?;
    let context = context.array()?;
    let routes = routes.array()?;

    let localized = localized(
        routes,
        name.zend_str()?.as_bytes(),
        given,
        context,
        default_locale,
    )?;
    let route = match localized {
        Some(route) => route,
        None => lookup_string(routes, name)?,
    };
    let [
        variables,
        defaults,
        requirements,
        tokens,
        host_tokens,
        schemes,
        deprecations,
        ..,
    ] = packed(route.array()?)?
    else {
        return None;
    };
    let variables = packed(variables.dereference().array()?)?;
    let defaults = defaults.dereference().array()?;
    requirements.dereference().array()?;
    if !host_tokens.dereference().array()?.is_empty()
        || !deprecations.dereference().array()?.is_empty()
        || has(defaults, "_query")
        || has(defaults, "_fragment")
    {
        return None;
    }
    let scheme = scheme.zend_str()?.as_bytes();
    let host = host.zend_str()?.as_bytes();
    let schemes = schemes.dereference().array()?;
    if !schemes.is_empty()
        && !packed(schemes)?.iter().any(|allowed| {
            allowed
                .dereference()
                .zend_str()
                .is_some_and(|allowed| allowed.as_bytes() == scheme)
        })
    {
        return None;
    }

    let mut parameters = Parameters {
        given,
        context,
        defaults,
        locale: Locale::Unchanged,
    };
    if has(defaults, "_canonical_route")
        && let Some(locale) = defaults
            .get("_locale")
            .map(Zval::dereference)
            .filter(|locale| !locale.is_null())
    {
        if !variables.iter().any(|name| {
            name.dereference()
                .zend_str()
                .is_some_and(|name| name.as_bytes() == b"_locale")
        }) {
            parameters.locale = Locale::Removed;
        } else if !has(given, "_locale") {
            parameters.locale = Locale::Replaced(locale);
        }
    }
    for name in variables {
        parameters.get(name.dereference())?;
    }

    let mut url = export::Writer::new();
    let network = kind == NETWORK_PATH;
    if network || kind == ABSOLUTE_URL {
        authority::write(&mut url, scheme, host, network, http.long()?, https.long()?)?;
    } else if kind != ABSOLUTE_PATH {
        return None;
    }
    let relative = url.bytes().is_empty();
    url.raw(base.zend_str()?.as_bytes())?;
    let matched = write_path(&mut url, tokens.dereference().array()?, &parameters, strict)?;
    // Such a path would point to another host.
    if relative && url.bytes().starts_with(b"//") {
        return None;
    }
    if !given.is_empty() {
        write_query(&mut url, variables, &parameters)?;
    }
    // PHP generates the first URL of a request, so it binds the functions that it
    // calls. A replacement declared later then has the same effect as before.
    if !STARTED.replace(true) {
        return None;
    }
    // Do this last, because PHP can stop before its regular expressions.
    // SAFETY: This only reads the limits of PCRE and clears its last error.
    if matched && !unsafe { symfony_zend_pcre_success() } {
        return None;
    }
    let mut result = Zval::new();
    result.set_zend_string(ZendStr::new(url.bytes(), false));
    Some(result)
}

#[php_function]
pub fn symfony_rust_route_generate(
    generator: &Zval,
    name: &Zval,
    parameters: &Zval,
    kind: &Zval,
) -> Option<Zval> {
    generate(generator, name, parameters, kind)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_route_generate))
}
