//! Do the work of UrlGenerator::doGenerate(), with its errors and the objects
//! among its parameters.
//!
//! The usual URLs come from the generator. The other ones follow the order of
//! the PHP code, because an object runs code when it becomes a string. Every
//! reason to leave the URL to PHP is therefore looked for before that.
use super::generator::{
    self, ABSOLUTE_URL, Context, FRAGMENT, Generator, Hint, Level, NETWORK_PATH, Parameters, QUERY,
    RELATIVE_PATH, Rules, Text, contains, decimal_text, differs, find, forbidden, is_plain,
    is_strict, parts, query_text, standard_functions, standard_path_table,
    symfony_zend_pcre_success,
};
use super::{authority, compiled::string_key, encoding, export, validation};
use crate::registry::{assign, pending_exception};
use crate::relative_path::RelativePath;
use crate::values::{Functions, Known, functions, packed, visit};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::exception::PhpException;
use ext_php_rs::ffi::{MAY_BE_ANY, zend_execute_data};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::{ExecutorGlobals, ce};
use std::cell::Cell;

/// The functions that only the unusual URLs call.
static UNUSUAL: Functions<3> = functions!(
    r"symfony\component\routing\generator\",
    "get_debug_type",
    "get_object_vars",
    "spl_object_id",
);
static GET_DEBUG_TYPE: Known = Known::new("get_debug_type");
static GET_OBJECT_VARS: Known = Known::new("get_object_vars");
static PREG_MATCH: Known = Known::new("preg_match");
static PREG_REPLACE: Known = Known::new("preg_replace");
static RAWURLENCODE: Known = Known::new("rawurlencode");
static STRTR: Known = Known::new("strtr");
/// Stop before a cycle of references.
const DEPTH: usize = 64;
/// A fiber still has enough stack for this many levels.
const DEEPEST: usize = 4_000;

const INVALID: &str = "Parameter \"{parameter}\" for route \"{route}\" must match \"{expected}\" (\"{given}\" given) to generate a corresponding URL.";
const SEGMENTS: &str = "Parameter \"{parameter}\" for route \"{route}\" must not add \".\" or \"..\" segments to the path (\"{given}\" given) to generate a corresponding URL.";
const HOST: &str = "Parameter \"{parameter}\" for route \"{route}\" must not contain characters that are forbidden in a host (\"{given}\" given) to generate a corresponding URL.";
const ASSERTIONS: &[u8] = br"/\(\?(?:=|<=|!|<!)((?:[^()\\]+|\\.|\((?1)\))*)\)/";
const DOTS: &[u8] = br"#(?:^|/)\.\.?(?:/|$)#D";
const FORBIDDEN: &[u8] =
    br"/[\x00-\x20#%\/:<>?@\[\\\]^|\x7F]|\xE3\x80\x82|\xEF\xBC\x8E|\xEF\xBD\xA1/";

thread_local! {
    /// The parts of doGenerate() whose functions PHP has already found.
    static BOUND: Cell<u16> = const { Cell::new(0) };
    static INTERNAL: Cell<bool> = const { Cell::new(false) };
}

pub(super) fn reset() {
    BOUND.set(0);
}

unsafe extern "C" {
    fn zval_try_get_string_func(value: *const Zval) -> *mut ZendStr;
}

/// Why there is no URL.
enum Stop {
    /// PHP has to do everything. Nothing ran yet.
    Refused,
    /// An exception is pending.
    Thrown,
    /// The error that PHP has to report.
    Failed(Zval),
}

type Step<T> = Result<T, Stop>;

/// Leave the URL to PHP before any effect.
fn known<T>(value: Option<T>) -> Step<T> {
    value.ok_or(Stop::Refused)
}

fn call<const N: usize>(name: &Known, arguments: [&Zval; N]) -> Step<Zval> {
    super::recognition::call(name, arguments).ok_or(Stop::Thrown)
}

fn string(text: &[u8]) -> Zval {
    let mut value = Zval::new();
    value.set_zend_string(ZendStr::new(text, false));
    value
}

fn map(table: ZBox<ZendHashTable>) -> Zval {
    let mut value = Zval::new();
    value.set_hashtable(table);
    value
}

fn decimal(number: i64) -> Vec<u8> {
    number.to_string().into_bytes()
}

/// `(string) $value`
enum Held<'a> {
    Scalar(Text<'a>),
    Object(ZBox<ZendStr>),
}

impl Held<'_> {
    fn bytes(&self) -> &[u8] {
        match self {
            Self::Scalar(text) => text.bytes(),
            Self::Object(text) => text.as_bytes(),
        }
    }
}

fn text(value: &Zval) -> Step<Held<'_>> {
    if let Some(number) = value.double() {
        let text = decimal_text(number);
        // The handler of a warning about NAN can throw.
        pending_exception().map_err(|_| Stop::Thrown)?;
        return Ok(Held::Object(text));
    }
    if !value.is_object() {
        return known(Text::new(value).map(Held::Scalar));
    }
    // SAFETY: The value is alive. Zend returns a string owned by the caller, or
    // null with an exception.
    let text = unsafe { zval_try_get_string_func(value) };
    if text.is_null() {
        return Err(Stop::Thrown);
    }
    // SAFETY: Zend gave this reference to the caller.
    let text = unsafe { ZBox::from_raw(text) };
    pending_exception().map_err(|_| Stop::Thrown)?;
    Ok(Held::Object(text))
}

/// Clear the last error of PCRE, as the expression would. PHP runs it when its
/// limits are so low that it can fail.
fn settled(result: bool, expression: impl FnOnce() -> Zval, subject: &[u8]) -> Step<bool> {
    // SAFETY: This only reads the limits of PCRE and clears its last error.
    if unsafe { symfony_zend_pcre_success() } {
        return Ok(result);
    }
    matches(expression(), subject)
}

fn matches(expression: Zval, subject: &[u8]) -> Step<bool> {
    call(&PREG_MATCH, [&expression, &string(subject)]).map(|result| result.long() == Some(1))
}

/// A part of the path or of the host, from the last one to the first one.
struct Token<'a> {
    prefix: &'a [u8],
    variable: Option<Variable<'a>>,
}

struct Variable<'a> {
    name: &'a Zval,
    requirement: &'a Zval,
    unicode: bool,
    important: bool,
}

impl<'a> Token<'a> {
    fn new(token: &'a Zval) -> Option<Self> {
        let token = packed(token.dereference().array()?)?;
        let text = |index: usize| {
            token
                .get(index)
                .map(Zval::dereference)
                .filter(|v| v.is_string())
        };
        let flag = |index: usize| match token.get(index).map(Zval::dereference) {
            Some(value) => value.bool(),
            None => Some(false),
        };
        let bytes = |value: &'a Zval| value.zend_str().map(ZendStr::as_bytes);
        Some(Self {
            prefix: bytes(text(1)?)?,
            variable: if bytes(text(0)?)? == b"variable" {
                Some(Variable {
                    name: text(3)?,
                    requirement: text(2)?,
                    unicode: flag(4)?,
                    important: flag(5)?,
                })
            } else {
                None
            },
        })
    }
}

impl Variable<'_> {
    /// The generator ignores the assertions of a requirement.
    fn accepts(&self, subject: &[u8]) -> Step<bool> {
        match generator::valid(self.requirement, subject) {
            Some(accepted) => {
                let expression = || self.expression().unwrap_or_else(|_| string(b""));
                settled(accepted, expression, subject)
            }
            None => matches(self.expression()?, subject),
        }
    }

    #[cold]
    fn expression(&self) -> Step<Zval> {
        let raw = known(self.requirement.zend_str())?.as_bytes();
        let mut buffer = vec![0; raw.len() + 16];
        if let Some(expression) = validation::pattern(raw, self.unicode, &mut buffer) {
            return Ok(string(expression));
        }
        let stripped = call(
            &PREG_REPLACE,
            [&string(ASSERTIONS), &string(b""), self.requirement],
        )?;
        let end: &[u8] = if self.unicode { b")$#iu" } else { b")$#i" };
        Ok(string(&[b"#^(?:", text(&stripped)?.bytes(), end].concat()))
    }
}

/// Whether PHP can turn this value into a string without an error of its own.
fn is_text(value: &Zval) -> bool {
    match value.object() {
        // SAFETY: A live object keeps its class.
        Some(object) => unsafe { !(*object.ce).__tostring.is_null() },
        None => !value.is_array() && Text::new(value).is_some(),
    }
}

/// Whether this value has an object. None refuses it.
fn has_object(value: &Zval, depth: usize) -> Option<bool> {
    let inner = value.dereference();
    let found = match inner.get_type() {
        DataType::Object(_) => true,
        DataType::Array => {
            let mut found = Some(false);
            visit(inner.array()?, |entry| {
                let next = (depth < DEPTH)
                    .then(|| has_object(entry.value, depth + 1))
                    .flatten();
                found = found.zip(next).map(|(found, next)| found | next);
                found.is_some()
            });
            found?
        }
        _ if is_plain(inner) => false,
        _ => return None,
    };
    // PHP writes the new value through the reference.
    (!found || !value.is_reference()).then_some(found)
}

/// Whether nothing else shares this value through a reference. The renderer
/// reads the objects themselves only when PHP does.
fn is_owned(value: &Zval, depth: usize) -> bool {
    !value.is_reference()
        && value
            .array()
            .is_none_or(|values| depth < DEPTH && are_owned(values, depth + 1))
}

fn are_owned(values: &ZendHashTable, depth: usize) -> bool {
    visit(values, |entry| is_owned(entry.value, depth))
}

fn insert(table: &mut ZendHashTable, key: Option<&ZendStr>, index: u64, value: Zval) {
    let key = key.map_or(ArrayKey::Long(index as i64), ArrayKey::ZendString);
    // A zval always converts to itself.
    let _ = table.insert(key, value);
}

/// Copy the entries that KEPT accepts. None refuses them all.
fn merge(
    target: &mut ZendHashTable,
    source: &ZendHashTable,
    kept: impl Fn(Result<&ZendStr, i64>, &Zval) -> Option<bool>,
) -> Option<()> {
    visit(source, |entry| {
        let kept = kept(entry.key.ok_or(entry.index as i64), entry.value);
        if kept == Some(true) {
            let value = entry.value.dereference().shallow_clone();
            insert(target, entry.key, entry.index, value);
        }
        kept.is_some()
    })
    .then_some(())
}

/// What contains the value that the renderer converts.
#[derive(Default)]
struct Parents {
    objects: Vec<u32>,
    /// The references to arrays.
    references: Vec<*const Zval>,
    depth: usize,
}

struct Renderer<'a> {
    generator: &'a Zval,
    class: Generator,
    name: &'a Zval,
    rules: &'a Rules<'a>,
    parameters: Parameters<'a>,
}

impl<'a> Renderer<'a> {
    fn failed(message: &[u8]) -> Stop {
        Self::error(string(message))
    }

    fn error(error: Zval) -> Stop {
        let mut result = ZendHashTable::with_capacity(1);
        let _ = result.push(error);
        Stop::Failed(map(result))
    }

    /// Report the first errors of PHP, which come before any other code, and
    /// refuse what only PHP can do. Nothing refuses after that.
    fn prepare(&self, plain: bool) -> Step<()> {
        let (given, defaults) = (self.parameters.given, self.parameters.defaults);
        // An object can write through a reference.
        if !plain
            && ![given, defaults, self.parameters.context]
                .iter()
                .all(|values| are_owned(values, 0))
        {
            return Err(Stop::Refused);
        }
        if QUERY.value(defaults).is_some_and(|query| !query.is_array()) {
            let name = known(self.name.zend_str())?.as_bytes();
            return Err(Self::failed(
                &[
                    b"Default \"_query\" must be an array of query parameters for route \"",
                    name,
                    b"\".",
                ]
                .concat(),
            ));
        }
        if QUERY.value(given).is_some_and(|query| !query.is_array()) {
            return Err(Self::failed(
                b"Parameter \"_query\" must be an array of query parameters.",
            ));
        }
        let mut missing: Option<ZBox<ZendHashTable>> = None;
        for name in self.rules.variables {
            let name = name.dereference();
            if self.parameters.get(name).is_some() {
                continue;
            }
            let missing = missing.get_or_insert_with(|| ZendHashTable::with_capacity(2));
            let text = name.zend_str().map(ZendStr::as_bytes);
            if visit(missing, |entry| {
                entry.value.zend_str().map(ZendStr::as_bytes) != text
            }) {
                let _ = missing.push(name.shallow_clone());
            }
        }
        if let Some(missing) = missing {
            return Err(Self::error(map(missing)));
        }

        for token in known(self.rules.tokens.array().and_then(packed))? {
            let Some(variable) = known(Token::new(token))?.variable else {
                continue;
            };
            let default = find(defaults, variable.name);
            if !is_text(known(self.parameters.get(variable.name))?)
                || default.is_some_and(|value| value.is_object() || !is_text(value))
            {
                return Err(Stop::Refused);
            }
        }
        for token in known(self.rules.hosts.array().and_then(packed))? {
            let Some(variable) = known(Token::new(token))?.variable else {
                continue;
            };
            let value = known(self.parameters.get(variable.name))?;
            // PHP warns about null, and reads an IPv6 address.
            if value.is_null()
                || value.is_object()
                || known(Text::new(value))?.bytes().starts_with(b"[")
            {
                return Err(Stop::Refused);
            }
        }
        if !known(self.rules.schemes.array().and_then(packed))?
            .iter()
            .all(|scheme| scheme.dereference().is_string())
        {
            return Err(Stop::Refused);
        }
        if !plain || !visit(defaults, |entry| is_plain(entry.value)) {
            known(self.extra())?;
        }
        Ok(())
    }

    /// The parameters that are not in the route, before any conversion.
    fn extra(&self) -> Option<ZBox<ZendHashTable>> {
        let (variables, parameters) = (self.rules.variables, &self.parameters);
        let query = |table| QUERY.value(table).and_then(Zval::array);
        let (default, explicit) = (query(parameters.defaults), query(parameters.given));
        let defaults = parameters.defaults;
        let kept = |key: Result<&ZendStr, i64>, value: &Zval| {
            if let Ok(name) = key
                && (contains(variables, name.as_bytes())
                    || name.as_bytes() == b"_query" && value.dereference().is_array())
            {
                return Some(false);
            }
            let found = has_object(value, 0)?;
            let default = match key {
                Ok(name) => defaults.get(ArrayKey::ZendString(name)),
                Err(index) => defaults.get_index(index),
            };
            match default {
                Some(default) if !found => differs(value.dereference(), default.dereference()),
                Some(_) => None,
                None => Some(true),
            }
        };
        let any = |_: Result<&ZendStr, i64>, value: &Zval| has_object(value, 0).map(|_| true);
        let plain = |_: Result<&ZendStr, i64>, value: &Zval| is_plain(value).then_some(true);
        let mut extra = ZendHashTable::new();
        if let Some(default) = default {
            merge(&mut extra, default, plain)?;
        }
        merge(&mut extra, parameters.given, kept)?;
        if let Some(explicit) = explicit {
            merge(&mut extra, explicit, any)?;
        }
        Some(extra)
    }

    fn strict(&self) -> bool {
        self.class.strict(self.generator).and_then(is_strict) == Some(true)
    }

    /// PHP throws the message, or gives its parts to the logger.
    #[cold]
    fn rejected(&self, message: &str, variable: &Variable, given: &Zval, expected: bool) -> Stop {
        let values = [
            ("parameter", Some(variable.name)),
            ("route", Some(self.name)),
            ("expected", expected.then_some(variable.requirement)),
            ("given", Some(given)),
        ];
        if self.class.strict(self.generator).and_then(Zval::bool) != Some(true) {
            let mut context = ZendHashTable::with_capacity(4);
            for (name, value) in values {
                if let Some(value) = value {
                    let _ = context.insert(name, value.shallow_clone());
                }
            }
            let mut result = ZendHashTable::with_capacity(2);
            let _ = result.push(string(message.as_bytes()));
            let _ = result.push(map(context));
            return Stop::Failed(map(result));
        }
        // Each part starts with the name of a value, except the first one.
        let mut output = Vec::with_capacity(message.len() + 64);
        for part in message.split('{') {
            let Some((name, rest)) = part.split_once('}') else {
                output.extend_from_slice(part.as_bytes());
                continue;
            };
            let value = values.iter().find(|(known, _)| *known == name);
            if let Some((_, Some(value))) = value {
                match text(value) {
                    Ok(value) => output.extend_from_slice(value.bytes()),
                    Err(stop) => return stop,
                }
            }
            output.extend_from_slice(rest.as_bytes());
        }
        Self::failed(&output)
    }

    /// Each conversion of an object happens where PHP does it.
    fn path(&self) -> Step<Vec<u8>> {
        let mut path = Vec::new();
        let mut optional = true;
        for token in known(self.rules.tokens.array().and_then(packed))? {
            let token = known(Token::new(token))?;
            let Some(variable) = &token.variable else {
                path = [token.prefix, &path].concat();
                optional = false;
                continue;
            };
            let value = known(self.parameters.get(variable.name))?;
            if optional
                && !variable.important
                && let Some(default) = find(self.parameters.defaults, variable.name)
                && (value.is_null() || text(value)?.bytes() == text(default)?.bytes())
            {
                continue;
            }
            let subject = text(value)?;
            let decoded = encoding::slashes(subject.bytes());
            if self.strict() && !variable.accepts(&decoded)? {
                return Err(self.rejected(INVALID, variable, value, true));
            }
            let written = text(value)?;
            if decoded.iter().any(|byte| b"./".contains(byte))
                && settled(
                    encoding::adds_dots(token.prefix, &decoded, &path),
                    || string(DOTS),
                    &encoding::segment(token.prefix, &decoded, &path),
                )?
            {
                return Err(self.rejected(SEGMENTS, variable, value, false));
            }
            path = [token.prefix, written.bytes(), &path].concat();
            optional = false;
        }
        if path.is_empty() {
            path.push(b'/');
        }
        let decoded = self.class.decoded(self.generator);
        let Some(decoded) = decoded.filter(|table| !table.array().is_some_and(standard_path_table))
        else {
            return encoding::any_path(path).ok_or(Stop::Thrown);
        };
        // An object has changed the characters of the generator.
        let path = call(&RAWURLENCODE, [&string(&path)])?;
        let path = call(&STRTR, [&path, decoded])?;
        Ok(encoding::segments(text(&path)?.bytes()))
    }

    fn host(&self) -> Step<Vec<u8>> {
        let mut host = Vec::new();
        for token in known(self.rules.hosts.array().and_then(packed))? {
            let token = known(Token::new(token))?;
            let Some(variable) = &token.variable else {
                host = [token.prefix, &host].concat();
                continue;
            };
            let value = known(self.parameters.get(variable.name))?;
            let written = text(value)?;
            if self.strict() && !variable.accepts(written.bytes())? {
                return Err(self.rejected(INVALID, variable, value, true));
            }
            if settled(
                forbidden(written.bytes()),
                || string(FORBIDDEN),
                written.bytes(),
            )? {
                return Err(self.rejected(HOST, variable, value, false));
            }
            host = [token.prefix, written.bytes(), &host].concat();
        }
        Ok(host)
    }

    /// The context, unless an object has replaced it with one that PHP has to
    /// ask.
    fn context(&self) -> Option<Context<'_>> {
        let context = self.class.context(self.generator)?;
        generator::context(context).filter(|context| context.host.is_string())
    }

    /// Ask the context itself, because it is not a standard one.
    #[cold]
    fn ask(&self, method: &str) -> Step<Zval> {
        let context = self.class.context(self.generator).and_then(Zval::object);
        let answer = context.ok_or(Stop::Thrown)?.try_call_method(method, vec![]);
        pending_exception().map_err(|_| Stop::Thrown)?;
        answer.map_err(|_| Stop::Thrown)
    }

    fn text_of(&self, known: Option<&Zval>, method: &str) -> Step<Vec<u8>> {
        let bytes = |value: &Zval| value.zend_str().map(|text| text.as_bytes().to_vec());
        match known {
            Some(value) => bytes(value),
            None => bytes(&self.ask(method)?),
        }
        .ok_or(Stop::Thrown)
    }

    /// PHP asks again for a port that it writes.
    fn port(&self, known: Option<&Zval>, method: &str, usual: i64) -> Step<i64> {
        let port = match known {
            Some(value) => value.long(),
            None => match self.ask(method)?.long() {
                Some(port) if port != usual => self.ask(method)?.long(),
                port => port,
            },
        };
        port.ok_or(Stop::Thrown)
    }

    /// Everything before the query.
    fn address(&self, mut kind: i64) -> Step<Vec<u8>> {
        let path = self.path()?;
        // No other code runs from here to the end, except the one of a context
        // that is not a standard one.
        let context = self.context();
        let context = context.as_ref();
        let mut host = self.text_of(context.map(|context| context.host), "getHost")?;
        let mut scheme = self.text_of(context.map(|context| context.scheme), "getScheme")?;
        let schemes = known(self.rules.schemes.array().and_then(packed))?;
        if let Some(first) = schemes.first()
            && !contains(schemes, &scheme)
        {
            kind = ABSOLUTE_URL;
            scheme = known(first.dereference().zend_str())?.as_bytes().to_vec();
        }
        if self
            .rules
            .hosts
            .array()
            .is_some_and(|hosts| !hosts.is_empty())
        {
            let own = self.host()?;
            if own != host {
                host = own;
                if kind != ABSOLUTE_URL {
                    kind = NETWORK_PATH;
                }
            }
        }
        let mut url = export::Writer::new();
        if kind == ABSOLUTE_URL || kind == NETWORK_PATH {
            let (http, https) = match scheme.as_slice() {
                b"http" if !host.is_empty() => (
                    self.port(context.map(|context| context.http), "getHttpPort", 80)?,
                    443,
                ),
                b"https" if !host.is_empty() => (
                    80,
                    self.port(context.map(|context| context.https), "getHttpsPort", 443)?,
                ),
                _ => (80, 443),
            };
            authority::write(&mut url, &scheme, &host, kind == NETWORK_PATH, http, https)
                .ok_or(Stop::Thrown)?;
        }
        if kind == RELATIVE_PATH {
            let base = self.text_of(context.map(|context| context.path), "getPathInfo")?;
            return Ok(if base == path {
                Vec::new()
            } else {
                RelativePath::between(&base, &path).render().into_owned()
            });
        }
        let base = self.text_of(context.map(|context| context.base), "getBaseUrl")?;
        let local = url.bytes().is_empty();
        let url = [url.bytes(), &base, &path].concat();
        // Without a host, such a path would point to another one.
        Ok(match url.strip_prefix(b"//") {
            Some(rest) if local => [b"/%2F", rest].concat(),
            _ => url,
        })
    }

    /// array_walk_recursive() with the conversion of the objects.
    fn converted(&self, value: &Zval, parents: &mut Parents) -> Step<Zval> {
        let inner = value.dereference();
        let result = if inner.is_array() {
            let shared = value.is_reference().then_some(value);
            if shared.is_some() {
                if parents.references.contains(&std::ptr::from_ref(inner)) {
                    return Err(Self::endless());
                }
                parents.references.push(inner);
            }
            let result = self.converted_map(inner, shared, parents)?;
            if shared.is_some() {
                parents.references.pop();
            }
            map(result)
        } else if let Some(object) = inner.object() {
            let identifier = object.get_id();
            if parents.objects.contains(&identifier) {
                return Err(self.circular(inner));
            }
            let fields = call(&GET_OBJECT_VARS, [inner])?;
            if fields.array().is_some_and(|fields| !fields.is_empty()) {
                parents.objects.push(identifier);
                let fields = self.converted_map(&fields, None, parents)?;
                parents.objects.pop();
                map(fields)
            } else if is_text(inner) {
                string(text(inner)?.bytes())
            } else {
                map(ZendHashTable::new())
            }
        } else {
            return Ok(inner.shallow_clone());
        };
        if value.is_reference() {
            // A property that holds a reference also receives the result.
            assign(&mut value.shallow_clone(), result.shallow_clone()).map_err(|_| Stop::Thrown)?;
        }
        Ok(result)
    }

    #[cold]
    #[inline(never)]
    fn circular(&self, object: &Zval) -> Stop {
        let class = match call(&GET_DEBUG_TYPE, [object]) {
            Ok(class) => class,
            Err(stop) => return stop,
        };
        let bytes = |value: &Zval| {
            value
                .zend_str()
                .map_or(vec![], |text| text.as_bytes().into())
        };
        Self::failed(
            &[
                b"Parameters for route \"".as_slice(),
                &bytes(self.name),
                b"\" cannot contain a circular reference (in object of class \"",
                &bytes(&class),
                b"\").",
            ]
            .concat(),
        )
    }

    #[cold]
    fn endless() -> Stop {
        PhpException::new("Recursion detected".into(), 0, ce::error()).throw();
        Stop::Thrown
    }

    /// SHARED is the reference to this table: PHP changes it entry by entry.
    fn converted_map(
        &self,
        value: &Zval,
        shared: Option<&Zval>,
        parents: &mut Parents,
    ) -> Step<ZBox<ZendHashTable>> {
        // The code of an object can change the original table.
        let source = value.shallow_clone();
        let mut entries = Vec::new();
        visit(source.array().ok_or(Stop::Thrown)?, |entry| {
            entries.push(entry);
            true
        });
        if parents.depth == DEEPEST {
            return Err(Self::endless());
        }
        parents.depth += 1;
        let mut result = ZendHashTable::with_capacity(entries.len() as u32);
        let mut stop = None;
        for entry in entries {
            let value = match &stop {
                None => match self.converted(entry.value, parents) {
                    // The other owners of this reference still share it.
                    Ok(_) if entry.value.is_reference() => entry.value.shallow_clone(),
                    Ok(value) => value,
                    Err(error) if shared.is_none() => return Err(error),
                    Err(error) => {
                        stop = Some(error);
                        entry.value.shallow_clone()
                    }
                },
                Some(_) => entry.value.shallow_clone(),
            };
            insert(&mut result, entry.key, entry.index, value);
        }
        parents.depth -= 1;
        let Some(stop) = stop else {
            return Ok(result);
        };
        if let Some(shared) = shared {
            let _ = assign(&mut shared.shallow_clone(), map(result));
        }
        Err(stop)
    }

    fn url(&self, kind: i64) -> Step<Zval> {
        let mut url = self.address(kind)?;
        let mut extra = known(self.extra())?;
        if !extra.is_empty() {
            extra = self.converted_map(&map(extra), None, &mut Parents::default())?;
        }
        let written = FRAGMENT.value(&extra).map(Zval::shallow_clone);
        if written.is_some() {
            extra.remove("_fragment");
        }
        let start = url.len();
        query(&mut url, start, None, &extra)?;
        let fragment = match &written {
            Some(value) => Some(value),
            None => FRAGMENT.value(self.parameters.defaults),
        };
        if let Some(value) = fragment
            && !value.zend_str().is_some_and(|text| text.is_empty())
        {
            if value.is_array() {
                // PHP throws its own error.
                call(&RAWURLENCODE, [value])?;
            }
            url.push(b'#');
            let text = text(value)?;
            url.extend_from_slice(&encoding::fragment(text.bytes()).ok_or(Stop::Thrown)?);
        }
        Ok(string(&url))
    }
}

/// http_build_query(), with the characters that the generator keeps.
fn query(
    url: &mut Vec<u8>,
    start: usize,
    prefix: Option<&[u8]>,
    values: &ZendHashTable,
) -> Step<()> {
    let mut result = Ok(());
    visit(values, |entry| {
        result = (|| {
            let key = match entry.key {
                Some(key) => encoding::fragment(key.as_bytes())
                    .ok_or(Stop::Thrown)?
                    .into_owned(),
                None => decimal(entry.index as i64),
            };
            let key = match prefix {
                Some(prefix) => [prefix, b"%5B", &key, b"%5D"].concat(),
                None => key,
            };
            let value = entry.value.dereference();
            if let Some(values) = value.array() {
                return query(url, start, Some(&key), values);
            }
            // PHP skips the resources.
            let text = match value.get_type() {
                DataType::Resource => None,
                DataType::Double => Some(text(value)?),
                _ => query_text(value).ok_or(Stop::Thrown)?.map(Held::Scalar),
            };
            if let Some(text) = text {
                url.push(if url.len() == start { b'?' } else { b'&' });
                url.extend_from_slice(&key);
                url.push(b'=');
                url.extend_from_slice(&encoding::fragment(text.bytes()).ok_or(Stop::Thrown)?);
            }
            Ok(())
        })();
        result.is_ok()
    });
    result
}

/// PHP finds its functions in the namespace when it runs a part for the first
/// time. Let it do so, then answer even if one of them is declared later.
fn bound(parts: u16, standard: bool) -> bool {
    if parts & !BOUND.get() == 0 {
        return true;
    }
    if standard {
        BOUND.set(BOUND.get() | parts);
    }
    false
}

fn render(
    [
        generator,
        variables,
        defaults,
        tokens,
        given,
        name,
        kind,
        hosts,
        schemes,
    ]: [&Zval; 9],
) -> Step<Zval> {
    let hint = generator::take_hint();
    if !generator::start() || hint == Hint::Foreign {
        return Err(Stop::Refused);
    }
    let class = known(Generator::of(generator))?;
    if !class
        .decoded(generator)
        .and_then(Zval::array)
        .is_some_and(standard_path_table)
    {
        return Err(Stop::Refused);
    }
    let standard = standard_functions();
    if class.compiled && !standard {
        return Err(Stop::Refused);
    }
    let context = known(class.context(generator).and_then(generator::context))?;
    // The caller keeps the arguments. An object could replace this array.
    let inherited = context.parameters.shallow_clone();
    let parameters = Parameters::new(
        known(given.array())?,
        known(inherited.array())?,
        known(defaults.array())?,
    );
    let rules = Rules {
        variables: known(variables.array().and_then(packed))?,
        tokens,
        hosts,
        schemes,
        strict: known(class.strict(generator).and_then(is_strict))?,
    };
    let kind = known(kind.long())?;

    // PHP turns such a name into an integer, or removes this parameter before it
    // looks for the variables.
    for name in rules.variables {
        let name = known(name.dereference().zend_str())?.as_bytes();
        if !string_key(name) || name == b"_query" {
            return Err(Stop::Refused);
        }
    }

    let mut flat = true;
    let plain = visit(parameters.given, |entry| {
        flat &= !entry.value.dereference().is_array();
        is_plain(entry.value)
    });
    if plain && class.compiled && hint != Hint::Unusual {
        if let Some((url, _)) =
            generator::build::<false>(&rules, &parameters, &context, kind, Level::Complete, flat)
        {
            return Ok(url);
        }
    } else if plain
        && !class.compiled
        && let Some((url, parts)) =
            generator::build::<true>(&rules, &parameters, &context, kind, Level::Complete, flat)
    {
        return if bound(parts, standard) {
            Ok(url)
        } else {
            Err(Stop::Refused)
        };
    }
    if !standard
        || !class.compiled && !bound(parts::OTHER, standard)
        || !plain
            && !ExecutorGlobals::get()
                .function_table()
                .is_some_and(|table| INTERNAL.with(|internal| UNUSUAL.standard(table, internal)))
    {
        return Err(Stop::Refused);
    }
    let renderer = Renderer {
        generator,
        class,
        name,
        rules: &rules,
        parameters,
    };
    renderer.prepare(plain)?;
    renderer.url(kind)
}

static RENDER: crate::frameless::Function<10> = crate::frameless::Function::new(
    c"symfony_rust_route_render",
    MAY_BE_ANY,
    [
        c"",
        c"generator",
        c"variables",
        c"defaults",
        c"tokens",
        c"parameters",
        c"name",
        c"kind",
        c"hostTokens",
        c"schemes",
    ],
    route_render,
    std::ptr::null_mut(),
);

unsafe extern "C" fn route_render(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend supplies the frame of this call and an empty result.
    unsafe {
        if let Some(arguments) = crate::frameless::arguments(call) {
            result.write(match render(arguments) {
                Ok(answer) | Err(Stop::Failed(answer)) => answer,
                Err(Stop::Refused | Stop::Thrown) => Zval::null(),
            });
        }
    }
}

pub(super) fn register() -> i32 {
    RENDER.register()
}

#[cfg(test)]
mod tests {
    use super::{BOUND, bound, parts, reset};

    #[test]
    fn php_runs_each_part_first() {
        reset();
        assert!(!bound(parts::PATH, false));
        assert!(!bound(parts::PATH, true));
        assert!(bound(parts::PATH, false));
        assert!(!bound(parts::PATH | parts::EXTRA, false));
        assert!(bound(parts::PATH, false));
        assert_eq!(BOUND.get(), parts::PATH);
        reset();
        assert_eq!(BOUND.get(), 0);
    }
}
