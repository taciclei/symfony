//! Generate the usual URLs of a compiled route in one call. Every other case,
//! including each error, is left to PHP before anything runs.
use super::encoding::traits::{DOT, ENCODED, PERCENT, SLASH};
use super::localized::lookup;
use super::pattern::accepts;
use super::recognition::class_name;
use super::{authority, encoding, export, validation};
use crate::values::{
    Entry, Functions, Known, Layout, find_dotted, functions, packed, string_slot, visit,
};
use ext_php_rs::ffi::{
    IS_NULL, IS_STRING, zend_class_entry, zend_execute_data, zend_function, zend_hash_find,
    zend_hash_str_find,
};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::ExecutorGlobals;
use std::cell::Cell;

const GENERATOR: &[u8] = br"Symfony\Component\Routing\Generator\CompiledUrlGenerator";
const CONTEXT: &[u8] = br"Symfony\Component\Routing\RequestContext";
const ROUTER: &[u8] = br"Symfony\Component\Routing\Router";

static STANDARD: Functions<19> = functions!(
    r"symfony\component\routing\generator\",
    "array_diff_key",
    "array_flip",
    "array_replace",
    "array_udiff_assoc",
    "array_walk_recursive",
    "current",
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
    "strtr",
);
static LOCALE: Known = Known::new("_locale");
static CANONICAL: Known = Known::new("_canonical_route");
static QUERY: Known = Known::new("_query");
static FRAGMENT: Known = Known::new("_fragment");

// The values of UrlGeneratorInterface.
const ABSOLUTE_URL: i64 = 0;
const ABSOLUTE_PATH: i64 = 1;
const NETWORK_PATH: i64 = 3;

thread_local! {
    static GENERATOR_LAYOUT: Cell<Layout<5>> = const { Cell::new(Layout::EMPTY) };
    static CONTEXT_LAYOUT: Cell<Layout<7>> = const { Cell::new(Layout::EMPTY) };
    static PATH_TABLE: Cell<*const ZendHashTable> = const { Cell::new(std::ptr::null()) };
    static FUNCTIONS: Cell<u32> = const { Cell::new(0) };
    static STARTED: Cell<bool> = const { Cell::new(false) };
    static COMPILED: Cell<bool> = const { Cell::new(false) };
    static INTERNAL: Cell<bool> = const { Cell::new(false) };
    /// The class of the router, with the offset of its generator.
    static ROUTERS: Cell<(*const zend_class_entry, usize)> = const { Cell::new((std::ptr::null(), 0)) };
    /// The router already asked for the URL that PHP is about to generate.
    static REFUSED: Cell<bool> = const { Cell::new(false) };
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_generator_reset() {
    GENERATOR_LAYOUT.set(Layout::EMPTY);
    CONTEXT_LAYOUT.set(Layout::EMPTY);
    PATH_TABLE.set(std::ptr::null());
    FUNCTIONS.set(0);
    STARTED.set(false);
    COMPILED.set(false);
    ROUTERS.set((std::ptr::null(), 0));
    REFUSED.set(false);
    super::recognition::reset();
    crate::validator::reset();
    crate::serializer::reset();
    crate::property_access::reset();
    crate::json_streamer::reset();
    crate::dispatch::reset();
}

unsafe extern "C" {
    /// Forget the last PCRE error, as a successful match does. False if the
    /// limits are too low for a match to be certain.
    fn symfony_zend_pcre_success() -> bool;
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
}

/// PHP generates the first URL of a request, so it binds the functions that it
/// calls. A replacement declared later then has the same effect as before.
pub(super) fn start() {
    STARTED.set(true);
}

/// A function of the namespace would replace the one that PHP calls. A new
/// declaration makes the table grow, so check again only then.
fn standard_functions() -> bool {
    let globals = ExecutorGlobals::get();
    let Some(table) = globals.function_table() else {
        return false;
    };
    let count = table.nNumUsed;
    if FUNCTIONS.get() == count {
        return true;
    }
    // The compiled generator calls some functions itself, so it also needs a
    // first URL when PHP has already generated one with the other generator.
    if !COMPILED.replace(true) || !STARTED.get() {
        return false;
    }
    let standard = INTERNAL.with(|internal| STANDARD.standard(table, internal));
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

/// `$table[$name]`, behind the reference if there is one.
#[inline]
fn find<'a>(table: &'a ZendHashTable, name: &Zval) -> Option<&'a Zval> {
    string_slot(table, name).map(Zval::dereference)
}

fn contains(variables: &[Zval], name: &[u8]) -> bool {
    variables.iter().any(|variable| {
        variable
            .dereference()
            .zend_str()
            .is_some_and(|variable| variable.as_bytes() == name)
    })
}

const DEPTH: usize = 16;

/// Look for an object or a number with decimals before doing any work. Only a
/// reference can build a cycle.
#[inline]
fn plain(value: &Zval, depth: usize) -> bool {
    match value.dereference().get_type() {
        DataType::Null | DataType::True | DataType::False | DataType::Long | DataType::String => {
            true
        }
        DataType::Array => plain_map(value, depth),
        _ => false,
    }
}

fn plain_map(value: &Zval, depth: usize) -> bool {
    depth < DEPTH
        && (depth == 0 || !value.is_reference())
        && value
            .array()
            .is_some_and(|values| visit(values, |entry| plain(entry.value, depth + 1)))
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
        } else if let Some(value) = find(self.given, name) {
            return Some(value);
        }
        find(self.context, name).or_else(|| find(self.defaults, name))
    }
}

/// Find the variant of the route for the current locale. The outer option
/// leaves the call to PHP.
fn localized<'a>(
    routes: &'a ZendHashTable,
    name: &ZendStr,
    given: &ZendHashTable,
    context: &ZendHashTable,
    default: &Zval,
) -> Option<Option<&'a Zval>> {
    let locale = LOCALE.value(given).or_else(|| LOCALE.value(context));
    let locale = match locale {
        Some(value) => Some(value.zend_str()?.as_bytes()).filter(|v| !matches!(*v, b"" | b"0")),
        None => None,
    };
    let mut locale = match locale {
        Some(locale) => locale,
        None if default.is_null() => return Some(None),
        None => default.zend_str()?.as_bytes(),
    };
    loop {
        if let Some(route) = find_dotted(routes, name, locale) {
            let defaults = packed(route.array()?)?.get(1)?.dereference().array()?;
            if CANONICAL
                .find(defaults)
                .and_then(Zval::zend_str)
                .is_some_and(|route| route.as_bytes() == name.as_bytes())
            {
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
fn adds_dots(prefix: &[u8], value: &[u8], rest: &[Option<(&[u8], Text)>]) -> Option<bool> {
    let mut text = export::Writer::new();
    text.raw(prefix)?;
    text.raw(value)?;
    'rest: for (prefix, value) in rest.iter().rev().flatten() {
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

/// The generator ignores the assertions of a requirement.
fn valid(requirement: &Zval, text: &[u8]) -> Option<bool> {
    let requirement = requirement.dereference().zend_str()?.as_bytes();
    if accepts(requirement, text) {
        return Some(true);
    }
    if !requirement.windows(2).any(|pair| pair == b"(?") {
        return Some(false);
    }
    let mut buffer = [0; 256];
    Some(accepts(
        validation::stripped(requirement, &mut buffer)?,
        text,
    ))
}

/// These bytes can select another host.
fn forbidden(text: &[u8]) -> bool {
    text.iter()
        .any(|&byte| byte <= b' ' || br"#%/:<>?@[\]^|".contains(&byte) || byte == 0x7f)
        || text
            .windows(3)
            .any(|bytes| matches!(bytes, b"\xE3\x80\x82" | b"\xEF\xBC\x8E" | b"\xEF\xBD\xA1"))
}

fn write_host(
    output: &mut export::Writer,
    tokens: &[Zval],
    parameters: &Parameters,
    strict: bool,
) -> Option<bool> {
    let mut matched = false;
    for token in tokens.iter().rev() {
        let token = packed(token.dereference().array()?)?;
        output.raw(token.get(1)?.dereference().zend_str()?.as_bytes())?;
        if token.first()?.dereference().zend_str()?.as_bytes() != b"variable" {
            continue;
        }
        let value = Text::new(parameters.get(token.get(3)?.dereference())?)?;
        let text = value.bytes();
        if forbidden(text) || (strict && !valid(token.get(2)?, text)?) {
            return None;
        }
        output.raw(text)?;
        matched = true;
    }
    Some(matched)
}

/// Tell whether PHP would have run a regular expression.
fn write_path(
    output: &mut export::Writer,
    tokens: &ZendHashTable,
    parameters: &Parameters,
    strict: bool,
) -> Option<bool> {
    const USUAL: usize = 8;
    let tokens = packed(tokens)?;
    let mut local = [const { None }; USUAL];
    let mut heap = vec![];
    let parts: &mut [Option<(&[u8], Text)>] = if let Some(parts) = local.get_mut(..tokens.len()) {
        parts
    } else {
        heap.resize_with(tokens.len(), || None);
        &mut heap
    };
    let mut count = 0;
    let mut matched = false;
    let mut found = 0;
    for token in tokens {
        let token = packed(token.dereference().array()?)?;
        let kind = token.first()?.dereference().zend_str()?.as_bytes();
        let prefix = token.get(1)?.dereference().zend_str()?.as_bytes();
        let traits = encoding::traits(prefix);
        if kind.len() != 8 || kind != b"variable" {
            found |= traits;
            parts[count] = Some((prefix, Text::Borrowed(b"")));
            count += 1;
            continue;
        }
        let name = token.get(3)?.dereference();
        let value = parameters.get(name)?;
        let flag = |index: usize| match token.get(index) {
            Some(value) => value.dereference().bool(),
            None => Some(false),
        };
        if count == 0
            && !flag(5)?
            && let Some(default) = find(parameters.defaults, name)
            && (value.is_null() || same_text(&Text::new(value)?, default)?)
        {
            continue;
        }
        let value = Text::new(value)?;
        let text = value.bytes();
        let written = encoding::traits(text);
        // Each of these can change the meaning of the path.
        if (written | traits) & PERCENT != 0 {
            return None;
        }
        if strict {
            if !valid(token.get(2)?, text)? {
                return None;
            }
            matched = true;
        }
        if written & (DOT | SLASH) != 0 {
            if adds_dots(prefix, text, &parts[..count])? {
                return None;
            }
            matched = true;
        }
        found |= written | traits;
        parts[count] = Some((prefix, value));
        count += 1;
    }
    let start = output.bytes().len();
    for (prefix, value) in parts[..count].iter().rev().flatten() {
        output.raw(prefix)?;
        output.raw(value.bytes())?;
    }
    let path = &output.bytes()[start..];
    if path.is_empty() {
        output.raw(b"/")?;
    } else if found & (ENCODED | DOT) != 0 {
        let path = path.to_vec();
        output.truncate(start);
        output.raw(&encoding::path(&path, true, true)?)?;
    } else if path[0] != b'/' {
        return None;
    }
    Some(matched)
}

fn differs(value: &Zval, default: &Zval) -> Option<bool> {
    let scalar = |value: &Zval| value.is_scalar() || value.is_null();
    if !scalar(value) || !scalar(default) {
        return None;
    }
    // SAFETY: Both operands are live scalars or null, so the loose comparison
    // of PHP cannot run any PHP code.
    Some(unsafe { symfony_zend_compare(value, default) != 0 })
}

#[inline]
fn query_text(value: &Zval) -> Option<Option<Text<'_>>> {
    Some(match value.get_type() {
        DataType::Null => None,
        DataType::True => Some(Text::Borrowed(b"1")),
        DataType::False => Some(Text::Borrowed(b"0")),
        _ => Some(Text::new(value)?),
    })
}

/// Add the parameters that are not in the route, in their order. Returns false
/// when one of them needs a complete merge.
fn write_flat(
    output: &mut export::Writer,
    variables: &[Zval],
    parameters: &Parameters,
) -> Option<bool> {
    let mut separator: &[u8] = b"?";
    let mut complete = true;
    let mut write = |entry: Entry| {
        let (name, key) = match entry.key {
            Some(key) if !matches!(key.as_bytes(), b"_query" | b"_fragment") => {
                (key, key.as_bytes())
            }
            _ => {
                complete = false;
                return None;
            }
        };
        if contains(variables, key)
            || (key == b"_locale" && matches!(parameters.locale, Locale::Removed))
        {
            return Some(());
        }
        let value = entry.value.dereference();
        if !parameters.defaults.is_empty()
            // SAFETY: Zend only reads both tables, and computes the hash of the
            // key if it is missing.
            && let Some(default) = unsafe {
                zend_hash_find(parameters.defaults, std::ptr::from_ref(name).cast_mut()).as_ref()
            }
            && !differs(value, default.dereference())?
        {
            return Some(());
        }
        let Some(text) = query_text(value)? else {
            return Some(());
        };
        output.raw(separator)?;
        output.raw(&encoding::fragment(key)?)?;
        output.raw(b"=")?;
        output.raw(&encoding::fragment(text.bytes())?)?;
        separator = b"&";
        Some(())
    };
    let done = visit(parameters.given, |entry| write(entry).is_some());
    (done || !complete).then_some(done)
}

/// The key of a query parameter.
#[derive(Clone, Copy)]
enum Key<'a> {
    Text(&'a [u8]),
    Index(i64),
}

impl<'a> Key<'a> {
    fn new(entry: &Entry<'a>) -> Option<Self> {
        Some(match entry.key {
            Some(key) => Self::Text(key.as_bytes()),
            None => Self::Index(Some(entry.index as i64).filter(|&index| index != i64::MIN)?),
        })
    }

    fn find(self, table: &'a ZendHashTable) -> Option<&'a Zval> {
        match self {
            Self::Text(key) => lookup(table, key),
            Self::Index(index) => table.get_index(index),
        }
        .map(Zval::dereference)
    }

    fn write(self, output: &mut export::Writer) -> Option<()> {
        match self {
            Self::Text(key) => output.raw(&encoding::fragment(key)?),
            Self::Index(index) => output.raw(export::decimal(index, &mut [0; 20])),
        }
    }
}

/// Everything that follows the path. PHP merges the default query, the
/// parameters that are not in the route and the explicit query, in this order.
struct Query<'a> {
    variables: &'a [Zval],
    parameters: &'a Parameters<'a>,
    default: Option<&'a ZendHashTable>,
    explicit: Option<&'a ZendHashTable>,
    fragment: Option<&'a Zval>,
    separator: &'static [u8],
}

impl<'a> Query<'a> {
    fn new(variables: &'a [Zval], parameters: &'a Parameters<'a>) -> Option<Self> {
        let defaults = parameters.defaults;
        let map = |query: Option<&'a Zval>| match query {
            Some(query) => query.array().map(Some),
            None => Some(None),
        };
        let (default, explicit) = (
            map(QUERY.value(defaults))?,
            map(QUERY.value(parameters.given))?,
        );
        if !default.is_none_or(|query| visit(query, |entry| plain(entry.value, 1))) {
            return None;
        }
        Some(Self {
            variables,
            parameters,
            default: default.filter(|query| !query.is_empty()),
            explicit: explicit.filter(|query| !query.is_empty()),
            fragment: FRAGMENT.value(defaults),
            separator: b"?",
        })
    }

    /// Whether PHP keeps this parameter. The outer option leaves it to PHP.
    fn extra(&self, key: Key, value: &Zval) -> Option<bool> {
        if let Key::Text(name) = key
            && (contains(self.variables, name)
                || (name == b"_locale" && matches!(self.parameters.locale, Locale::Removed))
                || (name == b"_query" && value.is_array()))
        {
            return Some(false);
        }
        let default = key.find(self.parameters.defaults);
        default.map_or(Some(true), |default| differs(value, default))
    }

    #[inline(never)]
    fn write(&mut self, output: &mut export::Writer) -> Option<()> {
        let given = self.parameters.given;
        let (default, explicit) = (self.default, self.explicit);
        if let Some(default) = default {
            each(default, |key, value| {
                let kept = match key.find(given) {
                    Some(value) if self.extra(key, value)? => Some(value),
                    _ => None,
                };
                let last = explicit.and_then(|query| key.find(query)).or(kept);
                self.add(output, key, last.unwrap_or(value))
            })?;
        }
        each(given, |key, value| {
            if !self.extra(key, value)? || default.is_some_and(|query| key.find(query).is_some()) {
                return Some(());
            }
            let last = explicit.and_then(|query| key.find(query));
            self.add(output, key, last.unwrap_or(value))
        })?;
        if let Some(explicit) = explicit {
            each(explicit, |key, value| {
                if default.is_some_and(|query| key.find(query).is_some()) {
                    return Some(());
                }
                if let Some(value) = key.find(given)
                    && self.extra(key, value)?
                {
                    return Some(());
                }
                self.add(output, key, value)
            })?;
        }
        if let Some(fragment) = self.fragment {
            let text = Text::new(fragment)?;
            if fragment.is_long() || !text.bytes().is_empty() {
                output.raw(b"#")?;
                output.raw(&encoding::fragment(text.bytes())?)?;
            }
        }
        Some(())
    }

    fn add(&mut self, output: &mut export::Writer, key: Key<'a>, value: &'a Zval) -> Option<()> {
        if let Key::Text(b"_fragment") = key {
            if !value.is_null() {
                self.fragment = Some(value);
            }
            return Some(());
        }
        if value.is_array() {
            let mut prefix = export::Writer::new();
            key.write(&mut prefix)?;
            return self.map(output, prefix.bytes(), value);
        }
        self.pair(output, value, |output| key.write(output))
    }

    /// http_build_query() skips null and empty arrays.
    fn map(&mut self, output: &mut export::Writer, prefix: &[u8], value: &Zval) -> Option<()> {
        each(value.array()?, |key, value| {
            let nested = |output: &mut export::Writer| {
                output.raw(prefix)?;
                output.raw(b"%5B")?;
                key.write(output)?;
                output.raw(b"%5D")
            };
            if !value.is_array() {
                return self.pair(output, value, nested);
            }
            let mut prefix = export::Writer::new();
            nested(&mut prefix)?;
            self.map(output, prefix.bytes(), value)
        })
    }

    #[inline]
    fn pair(
        &mut self,
        output: &mut export::Writer,
        value: &Zval,
        key: impl FnOnce(&mut export::Writer) -> Option<()>,
    ) -> Option<()> {
        let Some(text) = query_text(value)? else {
            return Some(());
        };
        output.raw(self.separator)?;
        key(output)?;
        output.raw(b"=")?;
        output.raw(&encoding::fragment(text.bytes())?)?;
        self.separator = b"&";
        Some(())
    }
}

#[inline]
fn each<'a>(
    table: &'a ZendHashTable,
    mut write: impl FnMut(Key<'a>, &'a Zval) -> Option<()>,
) -> Option<()> {
    visit(table, |entry| {
        Key::new(&entry)
            .and_then(|key| write(key, entry.value.dereference()))
            .is_some()
    })
    .then_some(())
}

/// The values of a RequestContext that inherits all the standard getters and setScheme().
pub(super) struct Context<'a> {
    base: &'a Zval,
    pub(super) host: &'a Zval,
    pub(super) scheme: &'a Zval,
    http: &'a Zval,
    https: &'a Zval,
    parameters: &'a Zval,
    pub(super) method: &'a Zval,
}

#[inline]
pub(super) fn context(context: &Zval) -> Option<Context<'_>> {
    let [base, host, scheme, http, https, parameters, method] = CONTEXT_LAYOUT.with(|cache| {
        Layout::read_inherited(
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
                "method",
            ],
            &[
                "getbaseurl",
                "gethost",
                "getscheme",
                "gethttpport",
                "gethttpsport",
                "getparameter",
                "getparameters",
                "getmethod",
                // A redirection changes the scheme for a while.
                "setscheme",
            ],
        )
    })?;
    Some(Context {
        base,
        host,
        scheme,
        http,
        https,
        parameters,
        method,
    })
}

/// The generator of a router that inherits the standard getGenerator().
#[inline]
fn routed(router: &Zval) -> Option<&Zval> {
    let object = router.object()?;
    let (class, mut offset) = ROUTERS.get();
    if !std::ptr::eq(object.ce, class) {
        offset = generator_offset(object.ce).unwrap_or(0);
        ROUTERS.set((object.ce, offset));
    }
    if offset == 0 {
        return None;
    }
    // SAFETY: The offset belongs to this class, and the object owns its slots.
    let generator = unsafe { crate::values::slot(object, offset) };
    generator.is_object().then_some(generator)
}

#[cold]
fn generator_offset(class: *const zend_class_entry) -> Option<usize> {
    // SAFETY: A live object keeps its class, and the class its methods.
    let standard = unsafe {
        let method = zend_hash_str_find(
            &class.as_ref()?.function_table,
            c"getgenerator".as_ptr(),
            12,
        )
        .as_ref()?
        .value
        .ptr
        .cast::<zend_function>()
        .as_ref()?;
        class_name(method.common.scope) == Some(ROUTER)
    };
    if !standard {
        return None;
    }
    // SAFETY: The class is alive, and its own name accepts it.
    let layout = unsafe { Layout::resolve(class.cast_mut(), class_name(class)?, ["generator"]) }?;
    Some(layout.offsets()[0])
}

/// The generator itself, or the router that would call it.
fn url(target: &Zval, name: &Zval, parameters: &Zval, kind: &Zval) -> Option<Zval> {
    if REFUSED.replace(false) {
        return None;
    }
    let Some(generator) = routed(target) else {
        return generate(target, name, parameters, kind, true);
    };
    let url = generate(generator, name, parameters, kind, true);
    REFUSED.set(url.is_none() && generator_reached(generator));
    url
}

/// Whether the next call certainly comes from this generator.
fn generator_reached(generator: &Zval) -> bool {
    let class = generator.object().map(|object| object.ce);
    // SAFETY: The object keeps its class.
    class.and_then(|class| unsafe { class_name(class) }) == Some(GENERATOR)
}

fn generate(
    generator: &Zval,
    name: &Zval,
    given: &Zval,
    kind: &Zval,
    complete: bool,
) -> Option<Zval> {
    let mut kind = kind.dereference().long()?;
    let name = name.dereference();
    let given = given.dereference().array()?;
    let depth = if complete { 0 } else { DEPTH };
    let mut flat = true;
    if !visit(given, |entry| {
        plain(entry.value, DEPTH) || {
            flat = false;
            plain(entry.value, depth)
        }
    }) {
        return None;
    }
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
    let Context {
        base,
        host,
        scheme,
        http,
        https,
        parameters: context,
        ..
    } = self::context(context)?;
    let context = context.array()?;
    let routes = routes.array()?;

    let localized = localized(routes, name.zend_str()?, given, context, default_locale)?;
    let route = match localized {
        Some(route) => route,
        None => find(routes, name)?,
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
    let host_tokens = packed(host_tokens.dereference().array()?)?;
    if !deprecations.dereference().array()?.is_empty()
        || !complete
            && (!host_tokens.is_empty()
                || QUERY.value(defaults).is_some()
                || FRAGMENT.value(defaults).is_some()
                || FRAGMENT.value(given).is_some())
    {
        return None;
    }
    let mut scheme = scheme.zend_str()?.as_bytes();
    let mut host = host.zend_str()?.as_bytes();
    let schemes = schemes.dereference().array()?;
    if !schemes.is_empty() {
        let schemes = packed(schemes)?;
        if !contains(schemes, scheme) {
            if !complete {
                return None;
            }
            scheme = schemes.first()?.dereference().zend_str()?.as_bytes();
            kind = ABSOLUTE_URL;
        }
    }

    let mut parameters = Parameters {
        given,
        context,
        defaults,
        locale: Locale::Unchanged,
    };
    if CANONICAL.value(defaults).is_some()
        && let Some(locale) = LOCALE.value(defaults)
    {
        if !contains(variables, b"_locale") {
            parameters.locale = Locale::Removed;
        } else if LOCALE.value(given).is_none() {
            parameters.locale = Locale::Replaced(locale);
        }
    }
    for name in variables {
        parameters.get(name.dereference())?;
    }

    let mut host_matched = false;
    let mut route_host;
    if !host_tokens.is_empty() {
        route_host = export::Writer::new();
        host_matched = write_host(&mut route_host, host_tokens, &parameters, strict)?;
        if route_host.bytes() != host {
            host = route_host.bytes();
            if kind != ABSOLUTE_URL {
                kind = NETWORK_PATH;
            }
        }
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
    let length = url.bytes().len();
    if !(flat
        && (defaults.is_empty()
            || QUERY.value(defaults).is_none() && FRAGMENT.value(defaults).is_none())
        && write_flat(&mut url, variables, &parameters)?)
    {
        url.truncate(length);
        Query::new(variables, &parameters)?.write(&mut url)?;
    }
    // Do this last, because PHP can stop before its regular expressions.
    // SAFETY: This only reads the limits of PCRE and clears its last error.
    if (matched || host_matched) && !unsafe { symfony_zend_pcre_success() } {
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
    generate(generator, name, parameters, kind, false)
}

/// Also accept a host, another scheme, a fragment and nested query parameters.
static URL: crate::frameless::Function<5> = crate::frameless::Function::new(
    c"symfony_rust_route_url",
    1 << IS_STRING | 1 << IS_NULL,
    [c"", c"generator", c"name", c"parameters", c"kind"],
    route_url,
    std::ptr::null_mut(),
);

unsafe extern "C" fn route_url(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend supplies the frame of this call and an empty result.
    unsafe {
        if let Some([generator, name, parameters, kind]) = crate::frameless::arguments(call) {
            result.write(url(generator, name, parameters, kind).unwrap_or_else(Zval::null));
        }
    }
}

pub(crate) fn register_direct() -> i32 {
    URL.register()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_route_generate))
}
