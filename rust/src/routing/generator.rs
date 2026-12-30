//! Generate the usual URLs of a compiled route in one call. Every other case,
//! including each error, is left to PHP before anything runs. doGenerate() then
//! asks the renderer, which also knows the errors and the objects.
use super::encoding::traits::{DOT, ENCODED, PERCENT, SLASH};
use super::localized::lookup;
use super::pattern::check;
use super::recognition::class_name;
use super::{authority, encoding, export, validation};
use crate::relative_path::RelativePath;
use crate::values::{
    Entry, Functions, Known, Layout, find_dotted, functions, packed, slot, string_slot, visit,
};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    IS_FALSE, IS_NULL, IS_STRING, ZEND_ACC_STATIC, ext_php_rs_executor_globals, zend_class_entry,
    zend_execute_data, zend_function, zend_hash_find, zend_hash_str_find, zend_property_info,
};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::borrow::Cow;
use std::cell::Cell;

const GENERATOR: &[u8] = br"Symfony\Component\Routing\Generator\CompiledUrlGenerator";
const PARENT: &[u8] = br"Symfony\Component\Routing\Generator\UrlGenerator";
pub(super) const CONTEXT: &[u8] = br"Symfony\Component\Routing\RequestContext";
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
pub(super) static QUERY: Known = Known::new("_query");
pub(super) static FRAGMENT: Known = Known::new("_fragment");

// The values of UrlGeneratorInterface.
pub(super) const ABSOLUTE_URL: i64 = 0;
const ABSOLUTE_PATH: i64 = 1;
pub(super) const RELATIVE_PATH: i64 = 2;
pub(super) const NETWORK_PATH: i64 = 3;

/// What stays true until the end of the request. One variable of the thread
/// costs less than one for each field.
struct State {
    generator: Cell<Generator>,
    context: Cell<Layout<7>>,
    path_table: Cell<*const ZendHashTable>,
    functions: Cell<u32>,
    searched: Cell<u32>,
    started: Cell<bool>,
    compiled: Cell<bool>,
    /// The class of the router, with the offset of its generator.
    router: Cell<(*const zend_class_entry, usize)>,
    /// The router already asked for the URL that PHP is about to generate.
    refused: Cell<bool>,
    /// What the router already knows about the next call of its generator.
    next: Cell<Next>,
    /// What is known about the URL that PHP is about to generate.
    hint: Cell<Hint>,
}

impl State {
    const fn new() -> Self {
        Self {
            generator: Cell::new(Generator::EMPTY),
            context: Cell::new(Layout::EMPTY),
            path_table: Cell::new(std::ptr::null()),
            functions: Cell::new(0),
            searched: Cell::new(0),
            started: Cell::new(false),
            compiled: Cell::new(false),
            router: Cell::new((std::ptr::null(), 0)),
            refused: Cell::new(false),
            next: Cell::new(Next::Unknown),
            hint: Cell::new(Hint::Unknown),
        }
    }

    fn reset(&self) {
        let new = Self::new();
        self.generator.swap(&new.generator);
        self.context.swap(&new.context);
        self.path_table.swap(&new.path_table);
        self.functions.swap(&new.functions);
        self.searched.swap(&new.searched);
        self.started.swap(&new.started);
        self.compiled.swap(&new.compiled);
        self.router.swap(&new.router);
        self.refused.swap(&new.refused);
        self.next.swap(&new.next);
        self.hint.swap(&new.hint);
    }
}

thread_local! {
    static STATE: State = const { State::new() };
    static INTERNAL: Cell<bool> = const { Cell::new(false) };
}

/// The functions of PHP. The guard of ExecutorGlobals costs more than the rest
/// of a call.
pub(super) fn function_table<'a>() -> Option<&'a ZendHashTable> {
    // SAFETY: The table lives as long as the engine. No reference survives a
    // call to PHP code, which could add a function.
    unsafe {
        ext_php_rs_executor_globals()
            .as_ref()?
            .function_table
            .as_ref()
    }
}

/// This only saves time: the renderer finds out by itself.
#[derive(Clone, Copy, PartialEq)]
pub(super) enum Hint {
    Unknown,
    /// It is not one of the usual URLs.
    Unusual,
    /// A subclass of the context has its own methods, so PHP has to do it.
    Foreign,
}

pub(super) fn take_hint() -> Hint {
    STATE.with(|state| state.hint.replace(Hint::Unknown))
}

#[derive(Clone, Copy)]
enum Next {
    Unknown,
    Refused,
    Absent,
}

/// How much of the work the caller expects from Rust.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(super) enum Level {
    /// No nested query, host, scheme or fragment.
    Basic,
    /// No number with decimals and no relative path.
    Url,
    Complete,
}

enum Outcome {
    Url(Zval),
    /// No route has this name.
    Absent,
    /// PHP has to do it.
    Refused,
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_generator_reset() {
    let _ = STATE.try_with(State::reset);
    super::rendering::reset();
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
    pub(super) fn symfony_zend_pcre_success() -> bool;
    fn zend_double_to_str(value: f64) -> *mut ZendStr;
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
}

/// PHP generates the first URL of a request, so it binds the functions that it
/// calls. A replacement declared later then has the same effect as before.
/// Tells whether PHP had already started.
pub(super) fn start() -> bool {
    STATE.with(|state| state.started.replace(true))
}

/// A function of the namespace would replace the one that PHP calls. A new
/// declaration makes the table grow, so check again only then.
fn compiled_functions(state: &State) -> bool {
    if state.compiled.get()
        && function_table().is_some_and(|table| state.functions.get() == table.nNumUsed)
    {
        return true;
    }
    // The compiled generator calls some functions itself, so it also needs a
    // first URL when PHP has already generated one with the other generator.
    state.compiled.replace(true) && state.started.get() && standard_functions()
}

pub(super) fn standard_functions() -> bool {
    let Some(table) = function_table() else {
        return false;
    };
    let count = table.nNumUsed;
    STATE.with(|state| {
        if state.functions.get() == count {
            return true;
        }
        let standard = INTERNAL.with(|internal| STANDARD.standard(table, internal));
        if standard {
            state.functions.set(count);
        }
        standard
    })
}

/// The class constant with the default characters lives as long as the class,
/// so its address identifies it after the first comparison.
pub(super) fn standard_path_table(table: &ZendHashTable) -> bool {
    STATE.with(|state| is_path_table(state, table))
}

#[inline(always)]
fn is_path_table(state: &State, table: &ZendHashTable) -> bool {
    std::ptr::eq(state.path_table.get(), table) || has_path_pairs(state, table)
}

#[cold]
fn has_path_pairs(state: &State, table: &ZendHashTable) -> bool {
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
    let is = |value: &Zval, text: &[u8]| value.zend_str().is_some_and(|v| v.as_bytes() == text);
    let mut pairs = PAIRS.iter();
    // The class declares them in this order.
    let standard = table.len() == PAIRS.len()
        && (visit(table, |entry| {
            pairs.next().is_some_and(|(code, text)| {
                entry
                    .key
                    .is_some_and(|key| key.as_bytes() == code.as_bytes())
                    && is(entry.value, text)
            })
        }) || PAIRS
            .iter()
            .all(|(code, text)| table.get(*code).is_some_and(|value| is(value, text))));
    if standard && table.is_immutable() {
        state.path_table.set(table);
    }
    standard
}

/// The text of a scalar or null.
pub(super) enum Text<'a> {
    Borrowed(&'a [u8]),
    Number([u8; 20], usize),
    /// A number with decimals. PHP writes at most 24 bytes by default.
    Decimal([u8; 24], u8),
}

impl<'a> Text<'a> {
    /// `(string) $value`. PHP warns about NAN itself.
    #[inline]
    pub(super) fn new(value: &'a Zval) -> Option<Self> {
        if let Some(text) = value.zend_str() {
            return Some(Self::Borrowed(text.as_bytes()));
        }
        let Some(number) = value.long() else {
            return Self::other(value);
        };
        let mut digits = [0; 20];
        let length = export::decimal(number, &mut digits).len();
        if number == i64::MIN {
            return Some(Self::Borrowed(b"-9223372036854775808"));
        }
        Some(Self::Number(digits, length))
    }

    #[cold]
    fn other(value: &Zval) -> Option<Self> {
        Some(match value.get_type() {
            DataType::Null | DataType::False => Self::Borrowed(b""),
            DataType::True => Self::Borrowed(b"1"),
            _ => {
                let number = value.double().filter(|number| !number.is_nan())?;
                // SAFETY: Zend returns a new string owned by the caller.
                let text = unsafe { ZBox::from_raw(zend_double_to_str(number)) };
                let mut digits = [0; 24];
                digits
                    .get_mut(..text.len())?
                    .copy_from_slice(text.as_bytes());
                Self::Decimal(digits, text.len() as u8)
            }
        })
    }

    pub(super) fn bytes(&self) -> &[u8] {
        match self {
            Self::Borrowed(text) => text,
            Self::Number(digits, length) => &digits[digits.len() - length..],
            Self::Decimal(digits, length) => &digits[..usize::from(*length)],
        }
    }
}

/// `(string) $value === (string) $default`
fn same_text(value: &Text, default: &Zval) -> Option<bool> {
    Some(value.bytes() == Text::new(default)?.bytes())
}

/// `$table[$name]`, behind the reference if there is one.
#[inline]
pub(super) fn find<'a>(table: &'a ZendHashTable, name: &Zval) -> Option<&'a Zval> {
    string_slot(table, name).map(Zval::dereference)
}

pub(super) fn contains(variables: &[Zval], name: &[u8]) -> bool {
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
fn plain(value: &Zval, depth: usize, level: Level) -> bool {
    match value.dereference().get_type() {
        DataType::Null | DataType::True | DataType::False | DataType::Long | DataType::String => {
            true
        }
        DataType::Array => plain_map(value, depth, level),
        DataType::Double => {
            level == Level::Complete && value.double().is_some_and(|number| !number.is_nan())
        }
        _ => false,
    }
}

fn plain_map(value: &Zval, depth: usize, level: Level) -> bool {
    depth < DEPTH
        && (depth == 0 || !value.is_reference())
        && value
            .array()
            .is_some_and(|values| visit(values, |entry| plain(entry.value, depth + 1, level)))
}

/// Whether PHP can read this value without calling any other code.
pub(super) fn is_plain(value: &Zval) -> bool {
    plain(value, 1, Level::Complete)
}

/// What the locale of a localized route does to the parameters.
enum Locale<'a> {
    Unchanged,
    Removed,
    Replaced(&'a Zval),
}

pub(super) struct Parameters<'a> {
    pub(super) given: &'a ZendHashTable,
    pub(super) context: &'a ZendHashTable,
    pub(super) defaults: &'a ZendHashTable,
    locale: Locale<'a>,
}

impl<'a> Parameters<'a> {
    pub(super) fn new(
        given: &'a ZendHashTable,
        context: &'a ZendHashTable,
        defaults: &'a ZendHashTable,
    ) -> Self {
        Self {
            given,
            context,
            defaults,
            locale: Locale::Unchanged,
        }
    }

    pub(super) fn get(&self, name: &Zval) -> Option<&'a Zval> {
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

/// Whether PHP refuses the segments that this value adds.
#[cold]
fn adds_dots(prefix: &[u8], value: &[u8], parts: &[Option<(&[u8], Text)>]) -> bool {
    let rest: Vec<u8> = parts
        .iter()
        .rev()
        .flatten()
        .flat_map(|(prefix, value)| [*prefix, value.bytes()])
        .flatten()
        .copied()
        .collect();
    encoding::adds_dots(prefix, value, &rest)
}

/// Whether the value respects the requirement. The generator ignores the
/// assertions of a requirement. None leaves the answer to PCRE.
pub(super) fn valid(requirement: &Zval, text: &[u8]) -> Option<bool> {
    let requirement = requirement.dereference().zend_str()?;
    let raw = requirement.as_bytes();
    // No short requirement needs a search, except a few.
    if raw.len() >= 32
        && !text.contains(&b'\n')
        && let Some(program) = super::recognition::known_requirement(requirement)
        && let Some(found) = program.find(text, &[])
    {
        return Some(found.is_some());
    }
    let first = check(raw, text);
    if first == Some(true) {
        return first;
    }
    if !raw.windows(2).any(|pair| pair == b"(?") {
        return first.or_else(|| searched(requirement, raw, text));
    }
    let mut buffer = [0; 256];
    let plain = validation::stripped(raw, &mut buffer)?;
    check(plain, text).or_else(|| searched(requirement, plain, text))
}

#[cold]
fn searched(requirement: &ZendStr, plain: &[u8], text: &[u8]) -> Option<bool> {
    // "$" ignores a final newline, and "." none of them.
    if text.contains(&b'\n') {
        return None;
    }
    super::recognition::requirement(requirement, plain)?
        .find(text, &[])
        .map(|found| found.is_some())
}

/// These bytes can select another host.
pub(super) fn forbidden(text: &[u8]) -> bool {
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
        let value = parameters.get(token.get(3)?.dereference())?;
        // PHP warns when it checks null.
        if strict && value.is_null() {
            return None;
        }
        let value = Text::new(value)?;
        let text = value.bytes();
        if forbidden(text) || (strict && !valid(token.get(2)?, text)?) {
            return None;
        }
        output.raw(text)?;
        matched = true;
    }
    Some(matched)
}

/// Tell whether PHP would have run a regular expression, and what the path has.
fn write_path(
    output: &mut export::Writer,
    tokens: &ZendHashTable,
    parameters: &Parameters,
    strict: bool,
) -> Option<(bool, u8)> {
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
        // The matcher decodes an encoded slash, so PHP reads it as a slash.
        let decoded = if written & PERCENT == 0 {
            Cow::Borrowed(text)
        } else {
            encoding::slashes(text)
        };
        if strict {
            if !valid(token.get(2)?, &decoded)? {
                return None;
            }
            matched = true;
        }
        if written & (DOT | SLASH) != 0 || decoded.len() != text.len() {
            if adds_dots(prefix, &decoded, &parts[..count]) {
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
    Some((matched, found))
}

/// `$value != $default`, when it cannot run any PHP code.
pub(super) fn differs(value: &Zval, default: &Zval) -> Option<bool> {
    if !is_plain(value) || !is_plain(default) {
        return None;
    }
    // SAFETY: Both operands are live, and they contain neither an object nor a
    // cycle, so the loose comparison of PHP only reads them.
    Some(unsafe { symfony_zend_compare(value, default) != 0 })
}

#[inline]
pub(super) fn query_text(value: &Zval) -> Option<Option<Text<'_>>> {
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
        if !default.is_none_or(|query| visit(query, |entry| is_plain(entry.value))) {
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
            if !fragment.is_string() || !text.bytes().is_empty() {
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
    pub(super) base: &'a Zval,
    pub(super) host: &'a Zval,
    pub(super) scheme: &'a Zval,
    pub(super) http: &'a Zval,
    pub(super) https: &'a Zval,
    pub(super) parameters: &'a Zval,
    pub(super) path: &'a Zval,
}

#[inline]
pub(super) fn context(context: &Zval) -> Option<Context<'_>> {
    STATE.with(|state| context_of(state, context))
}

#[inline(always)]
fn context_of<'a>(state: &State, context: &'a Zval) -> Option<Context<'a>> {
    let slots = Layout::read_inherited(
        &state.context,
        context,
        CONTEXT,
        [
            "baseUrl",
            "host",
            "scheme",
            "httpPort",
            "httpsPort",
            "parameters",
            "pathInfo",
        ],
        &[
            "getbaseurl",
            "gethost",
            "getscheme",
            "gethttpport",
            "gethttpsport",
            "getparameter",
            "getparameters",
            "getpathinfo",
        ],
    )?;
    Some(Context::new(slots))
}

impl<'a> Context<'a> {
    fn new([base, host, scheme, http, https, parameters, path]: [&'a Zval; 7]) -> Self {
        Self {
            base,
            host,
            scheme,
            http,
            https,
            parameters,
            path,
        }
    }
}

/// The slots of a class of generators, valid until the end of the request.
#[derive(Clone, Copy)]
pub(super) struct Generator {
    class: *const zend_class_entry,
    routes: usize,
    context: usize,
    strict: usize,
    decoded: usize,
    locale: usize,
    /// The class only has the routes of a table.
    pub(super) compiled: bool,
    /// It also inherits both methods that generate a URL.
    direct: bool,
    /// It is the class of Symfony itself.
    exact: bool,
}

impl Generator {
    const EMPTY: Self = Self {
        class: std::ptr::null(),
        routes: 0,
        context: 0,
        strict: 0,
        decoded: 0,
        locale: 0,
        compiled: false,
        direct: false,
        exact: false,
    };

    #[inline]
    pub(super) fn of(generator: &Zval) -> Option<Self> {
        STATE.with(|state| Self::known(state, generator))
    }

    #[inline(always)]
    fn known(state: &State, generator: &Zval) -> Option<Self> {
        let class = generator.object()?.ce;
        let mut layout = state.generator.get();
        if !std::ptr::eq(class, layout.class) {
            layout = Self::resolve(class).unwrap_or(Self {
                class,
                ..Self::EMPTY
            });
            state.generator.set(layout);
        }
        // No property starts where the object itself does.
        (layout.context != 0).then_some(layout)
    }

    #[cold]
    fn resolve(class: *const zend_class_entry) -> Option<Self> {
        // SAFETY: A live object keeps its class, and the class its name, its
        // methods and its property descriptors.
        unsafe {
            let entry = class.as_ref()?;
            let property = |name: &str| {
                zend_hash_str_find(&entry.properties_info, name.as_ptr().cast(), name.len())
                    .as_ref()?
                    .value
                    .ptr
                    .cast::<zend_property_info>()
                    .as_ref()
                    .filter(|info| info.flags & ZEND_ACC_STATIC == 0 && info.hooks.is_null())
            };
            let private = |name: &str| {
                property(name)
                    .filter(|info| class_name(info.ce) == Some(GENERATOR))
                    .map_or(0, |info| info.offset as usize)
            };
            let inherits = |name: &str, parent: &[u8]| {
                zend_hash_str_find(&entry.function_table, name.as_ptr().cast(), name.len())
                    .as_ref()
                    .and_then(|method| method.value.ptr.cast::<zend_function>().as_ref())
                    .is_some_and(|method| class_name(method.common.scope) == Some(parent))
            };
            let (routes, locale) = (private("compiledRoutes"), private("defaultLocale"));
            let compiled = routes != 0 && locale != 0;
            let exact = class_name(class) == Some(GENERATOR);
            Some(Self {
                class,
                routes,
                context: property("context")?.offset as usize,
                strict: property("strictRequirements")?.offset as usize,
                decoded: property("decodedChars")?.offset as usize,
                locale,
                compiled,
                direct: compiled
                    && (exact || inherits("generate", GENERATOR) && inherits("dogenerate", PARENT)),
                exact,
            })
        }
    }

    /// # Safety
    ///
    /// The offset must come from this layout, and the object have its class.
    #[inline(always)]
    unsafe fn slot(generator: &Zval, offset: usize) -> Option<&Zval> {
        // SAFETY: The caller guarantees it.
        generator
            .object()
            .map(|object| unsafe { slot(object, offset) })
    }

    pub(super) fn context<'a>(&self, generator: &'a Zval) -> Option<&'a Zval> {
        // SAFETY: The layout comes from the class of this object.
        unsafe { Self::slot(generator, self.context) }
    }

    pub(super) fn strict<'a>(&self, generator: &'a Zval) -> Option<&'a Zval> {
        // SAFETY: The layout comes from the class of this object.
        unsafe { Self::slot(generator, self.strict) }
    }

    pub(super) fn decoded<'a>(&self, generator: &'a Zval) -> Option<&'a Zval> {
        // SAFETY: The layout comes from the class of this object.
        unsafe { Self::slot(generator, self.decoded) }
    }
}

/// The context of a generator after PHP code has run. Every class keeps the
/// slots of its parent, so the ones of a standard context stay valid.
pub(super) fn current(context: &Zval) -> Option<Context<'_>> {
    self::context(context).or_else(|| {
        let object = context.object()?;
        let parent = parent_named(object.ce, CONTEXT)?;
        let layout = Layout::resolve(
            parent.cast_mut(),
            CONTEXT,
            [
                "baseUrl",
                "host",
                "scheme",
                "httpPort",
                "httpsPort",
                "parameters",
                "pathInfo",
            ],
        )?;
        // SAFETY: The offsets belong to a parent of the class of this object.
        Some(Context::new(
            layout
                .offsets()
                .map(|offset| unsafe { slot(object, offset) }),
        ))
    })
}

fn parent_named(
    mut class: *const zend_class_entry,
    name: &[u8],
) -> Option<*const zend_class_entry> {
    // SAFETY: A live object keeps its class and all the parents of it.
    unsafe {
        while class_name(class)? != name {
            class = class.as_ref()?.__bindgen_anon_1.parent;
        }
    }
    Some(class)
}

/// The generator of a router that inherits the standard getGenerator().
#[inline]
fn routed<'a>(state: &State, router: &'a Zval) -> Option<&'a Zval> {
    let object = router.object()?;
    let (class, mut offset) = state.router.get();
    if !std::ptr::eq(object.ce, class) {
        offset = generator_offset(object.ce).unwrap_or(0);
        state.router.set((object.ce, offset));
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
fn url(state: &State, target: &Zval, name: &Zval, parameters: &Zval, kind: &Zval) -> Option<Zval> {
    if state.refused.replace(false) {
        return None;
    }
    let exact =
        |generator: &Zval| Generator::known(state, generator).is_some_and(|class| class.exact);
    let generator = routed(state, target).unwrap_or(target);
    let url = if exact(generator) {
        match generate(state, generator, name, parameters, kind, Level::Url) {
            Outcome::Url(url) => Some(url),
            _ => None,
        }
    } else {
        None
    };
    state
        .refused
        .set(url.is_none() && !std::ptr::eq(generator, target) && exact(generator));
    url
}

/// The same for the PHP code that also reads false: no route has this name.
fn link(state: &State, target: &Zval, name: &Zval, parameters: &Zval, kind: &Zval) -> Zval {
    // PHP generates the first URL of a request, so do not read anything yet.
    if !state.started.get() {
        if target
            .object()
            // SAFETY: A live object keeps its class.
            .is_some_and(|target| unsafe { class_name(target.ce) } == Some(GENERATOR))
        {
            state.compiled.set(true);
        }
        return Zval::null();
    }
    let absent = || {
        let mut value = Zval::new();
        value.set_bool(false);
        value
    };
    match state.next.replace(Next::Unknown) {
        Next::Unknown => {}
        Next::Refused => return Zval::null(),
        Next::Absent => return absent(),
    }
    let Some(generator) = routed(state, target) else {
        return match generate(state, target, name, parameters, kind, Level::Complete) {
            Outcome::Url(url) => url,
            Outcome::Absent => absent(),
            Outcome::Refused => Zval::null(),
        };
    };
    let next = match generate(state, generator, name, parameters, kind, Level::Complete) {
        Outcome::Url(url) => return url,
        Outcome::Absent => Next::Absent,
        Outcome::Refused => Next::Refused,
    };
    // The next call certainly comes from this generator.
    if Generator::known(state, generator).is_some_and(|class| class.direct) {
        state.next.set(next);
    }
    Zval::null()
}

/// `strstr($locale, '_', true)` is the only function that PHP calls before it
/// misses a route.
fn standard_search(state: &State) -> bool {
    static SEARCH: Known = Known::new(r"symfony\component\routing\generator\strstr");
    function_table().is_some_and(|table| {
        // A namespaced function would make this table longer.
        if state.searched.get() == table.nNumUsed {
            return true;
        }
        let standard = SEARCH.find(table).is_none();
        if standard {
            state.searched.set(table.nNumUsed);
        }
        standard
    })
}

#[inline(always)]
fn generate(
    state: &State,
    generator: &Zval,
    name: &Zval,
    given: &Zval,
    kind: &Zval,
    level: Level,
) -> Outcome {
    let mut absent = false;
    match compiled(state, generator, name, given, kind, level, &mut absent) {
        Some(url) => Outcome::Url(url),
        None if absent => Outcome::Absent,
        None => Outcome::Refused,
    }
}

#[inline(always)]
fn compiled(
    state: &State,
    generator: &Zval,
    name: &Zval,
    given: &Zval,
    kind: &Zval,
    level: Level,
    absent: &mut bool,
) -> Option<Zval> {
    let kind = kind.dereference().long()?;
    let name = name.dereference();
    let given = given.dereference().array()?;
    let generator = generator.dereference();
    let class = Generator::known(state, generator)?;
    if !class.direct {
        return None;
    }
    let Some(context) = context_of(state, class.context(generator)?) else {
        state.hint.set(Hint::Foreign);
        return None;
    };
    let depth = if level == Level::Basic { DEPTH } else { 0 };
    let mut flat = true;
    if !visit(given, |entry| {
        plain(entry.value, DEPTH, level) || {
            flat = false;
            plain(entry.value, depth, level)
        }
    }) {
        return None;
    }
    // SAFETY: The offsets belong to the class of this object.
    let (routes, default_locale) = unsafe {
        (
            Generator::slot(generator, class.routes)?,
            Generator::slot(generator, class.locale)?,
        )
    };
    let inherited = context.parameters.array()?;
    let routes = routes.array()?;

    let localized = localized(routes, name.zend_str()?, given, inherited, default_locale)?;
    let route = match localized {
        Some(route) => route,
        None => match find(routes, name) {
            Some(route) if !route.is_null() => route,
            _ => {
                *absent = level == Level::Complete && standard_search(state);
                return None;
            }
        },
    };
    if !is_path_table(state, class.decoded(generator)?.array()?) || !compiled_functions(state) {
        return None;
    }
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
    if !deprecations.dereference().array()?.is_empty() {
        return None;
    }
    let mut parameters = Parameters::new(given, inherited, defaults);
    if CANONICAL.value(defaults).is_some()
        && let Some(locale) = LOCALE.value(defaults)
    {
        if !contains(variables, b"_locale") {
            parameters.locale = Locale::Removed;
        } else if LOCALE.value(given).is_none() {
            parameters.locale = Locale::Replaced(locale);
        }
    }
    let url = build::<false>(
        &Rules {
            variables,
            tokens: tokens.dereference(),
            hosts: host_tokens.dereference(),
            schemes: schemes.dereference(),
            strict: is_strict(class.strict(generator)?)?,
        },
        &parameters,
        &context,
        kind,
        level,
        flat,
    );
    if url.is_none() {
        state.hint.set(Hint::Unusual);
    }
    Some(url?.0)
}

/// `null !== $this->strictRequirements`
pub(super) fn is_strict(strict: &Zval) -> Option<bool> {
    if strict.is_null() {
        return Some(false);
    }
    strict.bool().map(|_| true)
}

pub(super) struct Rules<'a> {
    pub(super) variables: &'a [Zval],
    pub(super) tokens: &'a Zval,
    pub(super) hosts: &'a Zval,
    pub(super) schemes: &'a Zval,
    pub(super) strict: bool,
}

/// The parts of doGenerate() that only some URLs reach.
pub(super) mod parts {
    pub const PATH: u16 = 1;
    pub const VALUE: u16 = 1 << 1;
    pub const DEFAULT: u16 = 1 << 2;
    pub const ENCODED: u16 = 1 << 3;
    pub const DOT: u16 = 1 << 4;
    pub const SEGMENTS: u16 = 1 << 5;
    pub const SCHEME: u16 = 1 << 6;
    pub const HOST: u16 = 1 << 7;
    pub const RELATIVE: u16 = 1 << 8;
    pub const EXTRA: u16 = 1 << 9;
    pub const MERGE: u16 = 1 << 10;
    pub const FRAGMENT: u16 = 1 << 11;
    /// What the renderer does itself.
    pub const OTHER: u16 = 1 << 12;
}

/// The parts that PHP runs for this path and these parameters.
fn reached(
    path: &[u8],
    found: u8,
    matched: bool,
    parameters: &Parameters,
    variables: &[Zval],
) -> u16 {
    let when = |condition: bool, part: u16| if condition { part } else { 0 };
    let extra = |table: &ZendHashTable| {
        !visit(table, |entry| {
            entry
                .key
                .is_some_and(|key| contains(variables, key.as_bytes()))
        })
    };
    when(matched, parts::VALUE)
        | when(!matched && !variables.is_empty(), parts::DEFAULT)
        | when(
            found & encoding::traits::ENCODED != 0 || path.iter().any(|&b| encoding::literal(b)),
            parts::ENCODED,
        )
        | when(found & encoding::traits::DOT != 0, parts::DOT)
        | when(
            path.windows(2).any(|pair| pair == b"/.")
                || path.windows(4).any(|text| text == b"/%2E"),
            parts::SEGMENTS,
        )
        | when(extra(parameters.given), parts::EXTRA)
        | when(
            QUERY.value(parameters.given).is_some() || QUERY.value(parameters.defaults).is_some(),
            parts::MERGE,
        )
}

/// The URL of a route with plain parameters, and the parts that PHP would have
/// run if the caller asks for them. Nothing here calls PHP code.
#[inline(always)]
pub(super) fn build<const PARTS: bool>(
    rules: &Rules,
    parameters: &Parameters,
    context: &Context,
    mut kind: i64,
    level: Level,
    flat: bool,
) -> Option<(Zval, u16)> {
    let &Rules {
        variables, strict, ..
    } = rules;
    let (given, defaults) = (parameters.given, parameters.defaults);
    let mut seen = parts::PATH;
    let hosts = packed(rules.hosts.array()?)?;
    let complete = level != Level::Basic;
    if !complete
        && (!hosts.is_empty()
            || QUERY.value(defaults).is_some()
            || FRAGMENT.value(defaults).is_some()
            || FRAGMENT.value(given).is_some())
    {
        return None;
    }
    let mut scheme = context.scheme.zend_str()?.as_bytes();
    let mut host = context.host.zend_str()?.as_bytes();
    let schemes = rules.schemes.array()?;
    if !schemes.is_empty() {
        let schemes = packed(schemes)?;
        if !contains(schemes, scheme) {
            if !complete {
                return None;
            }
            scheme = schemes.first()?.dereference().zend_str()?.as_bytes();
            kind = ABSOLUTE_URL;
            seen |= parts::SCHEME;
        }
    }

    for name in variables {
        parameters.get(name.dereference())?;
    }

    let mut host_matched = false;
    let mut route_host;
    if !hosts.is_empty() {
        route_host = export::Writer::new();
        host_matched = write_host(&mut route_host, hosts, parameters, strict)?;
        seen |= parts::HOST;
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
        authority::write(
            &mut url,
            scheme,
            host,
            network,
            context.http.long()?,
            context.https.long()?,
        )?;
    } else if kind != ABSOLUTE_PATH && level != Level::Complete {
        return None;
    }
    let local = url.bytes().is_empty();
    let relative = kind == RELATIVE_PATH;
    if !relative {
        url.raw(context.base.zend_str()?.as_bytes())?;
    }
    let start = url.bytes().len();
    let (matched, found) = write_path(&mut url, rules.tokens.array()?, parameters, strict)?;
    if PARTS {
        seen |= reached(&url.bytes()[start..], found, matched, parameters, variables);
    }
    if relative {
        let base = context.path.zend_str()?.as_bytes();
        let path = url.bytes().to_vec();
        url.truncate(0);
        if base != path {
            url.raw(&RelativePath::between(base, &path).render())?;
        }
        seen |= parts::RELATIVE;
    } else if local && url.bytes().starts_with(b"//") {
        // Such a path would point to another host.
        if level != Level::Complete {
            return None;
        }
        let path = url.bytes()[2..].to_vec();
        url.truncate(0);
        url.raw(b"/%2F")?;
        url.raw(&path)?;
    }
    let length = url.bytes().len();
    if !(flat
        && (defaults.is_empty()
            || QUERY.value(defaults).is_none() && FRAGMENT.value(defaults).is_none())
        && write_flat(&mut url, variables, parameters)?)
    {
        url.truncate(length);
        Query::new(variables, parameters)?.write(&mut url)?;
        if PARTS && url.bytes()[length..].contains(&b'#') {
            seen |= parts::FRAGMENT;
        }
    }
    // Do this last, because PHP can stop before its regular expressions.
    // SAFETY: This only reads the limits of PCRE and clears its last error.
    if (matched || host_matched) && !unsafe { symfony_zend_pcre_success() } {
        return None;
    }
    let mut result = Zval::new();
    result.set_zend_string(ZendStr::new(url.bytes(), false));
    Some((result, seen))
}

#[php_function]
pub fn symfony_rust_route_generate(
    generator: &Zval,
    name: &Zval,
    parameters: &Zval,
    kind: &Zval,
) -> Option<Zval> {
    if !Generator::of(generator.dereference())?.exact {
        return None;
    }
    match STATE.with(|state| generate(state, generator, name, parameters, kind, Level::Basic)) {
        Outcome::Url(url) => Some(url),
        _ => None,
    }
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
            result.write(
                STATE
                    .with(|state| url(state, generator, name, parameters, kind))
                    .unwrap_or_else(Zval::null),
            );
        }
    }
}

/// Also accept a number with decimals and a relative path, and tell when no
/// route has this name.
static LINK: crate::frameless::Function<5> = crate::frameless::Function::new(
    c"symfony_rust_route_link",
    1 << IS_STRING | 1 << IS_FALSE | 1 << IS_NULL,
    [c"", c"generator", c"name", c"parameters", c"kind"],
    route_link,
    std::ptr::null_mut(),
);

unsafe extern "C" fn route_link(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend supplies the frame of this call and an empty result.
    unsafe {
        if let Some([generator, name, parameters, kind]) = crate::frameless::arguments(call) {
            result.write(STATE.with(|state| link(state, generator, name, parameters, kind)));
        }
    }
}

pub(crate) fn register_direct() -> i32 {
    [
        URL.register(),
        LINK.register(),
        super::rendering::register(),
    ]
    .into_iter()
    .find(|result| *result != 0)
    .unwrap_or(0)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_route_generate))
}
