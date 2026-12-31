//! Match a path with the tables of CompiledUrlMatcher in one call.
//!
//! Nothing here calls PHP code, except preg_match() for the expressions that
//! the native matcher refuses. A refusal is therefore always free of effects.
use super::compiled::{permits, string_key, symfony_zend_route_named_capture};
use super::generator;
use super::program::{Found, Program};
use crate::frameless::Function as Entry;
use crate::values::{Functions, Known, Layout as Slots, functions, packed, visit};
use ext_php_rs::ffi::{
    IS_PTR, MAY_BE_ANY, ZEND_ACC_STATIC, zend_call_known_function, zend_class_entry,
    zend_execute_data, zend_function, zend_hash_str_find, zend_property_info,
};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::ExecutorGlobals;
use std::borrow::Cow;
use std::cell::{Cell, OnceCell, RefCell};
use std::mem::{ManuallyDrop, MaybeUninit};
use std::rc::Rc;

const MATCHER: &[u8] = br"Symfony\Component\Routing\Matcher\CompiledUrlMatcher";
const PARENT: &[u8] = br"Symfony\Component\Routing\Matcher\UrlMatcher";
const REDIRECTABLE: &[u8] = br"Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface";

static STANDARD: Functions<9> = functions!(
    r"symfony\component\routing\matcher\dumper\",
    "array_keys",
    "key",
    "preg_match",
    "rawurldecode",
    "rtrim",
    "str_contains",
    "str_ends_with",
    "strtolower",
    "substr_replace",
);
static ROUTE: Known = Known::new("_route");
static GET: Known = Known::new("GET");
static MARK: Known = Known::new("MARK");

// Bound the memory that a worker keeps for its expressions.
const EXPRESSIONS: usize = 256;
const ANSWERS: usize = 256;
/// PHP keeps this expression.
const REFUSED: usize = usize::MAX;
const EXPRESSION_BYTES: usize = 1 << 15;
const TOTAL_BYTES: usize = 1 << 18;
/// The flag that zend_string.h gives to interned strings.
const IS_STR_INTERNED: u32 = 1 << 6;

struct Compiled {
    text: Box<[u8]>,
    program: Option<Rc<Program>>,
}

thread_local! {
    static CONTEXT: Cell<Slots<3>> = const { Cell::new(Slots::EMPTY) };
    static LAYOUT: Cell<Layout> = const { Cell::new(Layout::EMPTY) };
    static BOUND: Cell<bool> = const { Cell::new(false) };
    static INTERNAL: Cell<bool> = const { Cell::new(false) };
    /// The answers for the last interned strings of this request, found by their
    /// address. A worker can use more expressions than it keeps.
    static SEEN: Answers =
        const { [const { Cell::new((std::ptr::null(), REFUSED)) }; ANSWERS] };
    /// Whether this request wrote in the table above.
    static ANSWERED: Cell<bool> = const { Cell::new(false) };
    /// Where the last strings that are not interned were found. Their address is
    /// only a hint, because PHP can free them.
    static HINTS: [Cell<usize>; ANSWERS] = const { [const { Cell::new(REFUSED) }; ANSWERS] };
    /// Compiled from their text alone, so they outlive the request.
    static PROGRAMS: RefCell<Vec<Compiled>> = const { RefCell::new(Vec::new()) };
}

/// Forget the classes and the functions of the request that ends.
pub(super) fn reset() {
    CONTEXT.set(Slots::EMPTY);
    LAYOUT.set(Layout::EMPTY);
    BOUND.set(false);
    if !ANSWERED.replace(false) {
        return;
    }
    // OPcache can free its strings between two requests.
    let _ = SEEN.try_with(|seen| {
        for answer in seen {
            answer.set((std::ptr::null(), REFUSED));
        }
    });
}

unsafe extern "C" {
    fn symfony_zend_route_map_observed() -> bool;
    fn symfony_zend_pcre_success() -> bool;
    fn symfony_zend_reference(value: *mut Zval, result: *mut Zval);
}

/// The properties of a class that inherits the standard doMatch().
#[derive(Clone, Copy)]
struct Layout {
    class: *const zend_class_entry,
    /// matchHost, staticRoutes, regexpList, dynamicRoutes, checkCondition and
    /// context.
    offsets: [usize; 6],
    redirectable: bool,
    /// mergeDefaults() is not overridden.
    merges: bool,
}

impl Layout {
    const EMPTY: Self = Self {
        class: std::ptr::null(),
        offsets: [0; 6],
        redirectable: false,
        merges: false,
    };

    #[inline]
    fn read(object: &Zval) -> Option<(Self, [&Zval; 6])> {
        let object = object.dereference().object()?;
        let mut layout = LAYOUT.get();
        if !std::ptr::eq(object.ce, layout.class) {
            layout = Self::resolve(object.ce)?;
            LAYOUT.set(layout);
        }
        // SAFETY: The offsets belong to this class. The object owns its slots,
        // and no PHP code changes them while they are borrowed.
        let slots = layout
            .offsets
            .map(|offset| unsafe { crate::values::slot(object, offset) });
        Some((layout, slots))
    }

    #[cold]
    fn resolve(class: *const zend_class_entry) -> Option<Self> {
        static NAMES: [Known; 6] = [
            Known::new("matchHost"),
            Known::new("staticRoutes"),
            Known::new("regexpList"),
            Known::new("dynamicRoutes"),
            Known::new("checkCondition"),
            Known::new("context"),
        ];
        // SAFETY: A live object keeps its class, and the class its name, its
        // interfaces, its methods and its property descriptors.
        unsafe {
            let entry = class.as_ref()?;
            let mut offsets = [0; NAMES.len()];
            for (index, name) in NAMES.iter().enumerate() {
                let value = name.find(&entry.properties_info)?;
                if u32::from(value.u1.v.type_) != IS_PTR {
                    return None;
                }
                let info = value.value.ptr.cast::<zend_property_info>().as_ref()?;
                // A class that uses the trait again has tables of its own.
                if info.flags & ZEND_ACC_STATIC != 0
                    || !info.hooks.is_null()
                    || index < 5 && class_name(info.ce)? != MATCHER
                {
                    return None;
                }
                offsets[index] = info.offset as usize;
            }
            let interfaces = if entry.num_interfaces == 0 {
                &[][..]
            } else {
                std::slice::from_raw_parts(
                    entry.__bindgen_anon_3.interfaces,
                    entry.num_interfaces as usize,
                )
            };
            let merger = zend_hash_str_find(&entry.function_table, c"mergedefaults".as_ptr(), 13)
                .as_ref()?
                .value
                .ptr
                .cast::<zend_function>()
                .as_ref()?;
            Some(Self {
                class,
                offsets,
                redirectable: interfaces
                    .iter()
                    .any(|interface| class_name(*interface) == Some(REDIRECTABLE)),
                merges: class_name(merger.common.scope) == Some(PARENT),
            })
        }
    }
}

/// # Safety
///
/// The class must be null or alive.
pub(super) unsafe fn class_name<'a>(class: *const zend_class_entry) -> Option<&'a [u8]> {
    // SAFETY: The caller guarantees it, and a class owns its name.
    unsafe { Some(class.as_ref()?.name.as_ref()?.as_bytes()) }
}

fn text(value: &Zval) -> Option<&[u8]> {
    value.dereference().zend_str().map(|text| text.as_bytes())
}

fn lookup<'a>(table: &'a ZendHashTable, key: &[u8]) -> Option<&'a Zval> {
    if !string_key(key)
        && let Some(index) = std::str::from_utf8(key)
            .ok()
            .and_then(|key| key.parse().ok())
        && i64::to_string(&index).as_bytes() == key
        && index != i64::MIN
    {
        return table
            .get_index(index)
            .map(Zval::dereference)
            .filter(|value| !value.is_null());
    }
    // SAFETY: Zend reads the bytes of the key and borrows a value of the table.
    unsafe { zend_hash_str_find(table, key.as_ptr().cast(), key.len()).as_ref() }
        .map(Zval::dereference)
        .filter(|value| !value.is_null())
}

/// The restrictions of a row: null and an empty array have the same meaning.
/// The outer option refuses any other value.
fn restrictions(value: &Zval) -> Option<Option<&ZendHashTable>> {
    let value = value.dereference();
    if value.is_null() {
        return Some(None);
    }
    let table = value.array()?;
    Some((!table.is_empty()).then_some(table))
}

/// rawurldecode()
fn decode(path: &[u8]) -> Cow<'_, [u8]> {
    let hex = |byte: &u8| (*byte as char).to_digit(16);
    if !path.contains(&b'%') {
        return Cow::Borrowed(path);
    }
    let mut output = Vec::with_capacity(path.len());
    let mut rest = path;
    while let Some((&byte, after)) = rest.split_first() {
        rest = after;
        if byte == b'%'
            && let [high, low, after @ ..] = after
            && let (Some(high), Some(low)) = (hex(high), hex(low))
        {
            output.push((high << 4 | low) as u8);
            rest = after;
        } else {
            output.push(byte);
        }
    }
    Cow::Owned(output)
}

fn trimmed(path: &[u8]) -> &[u8] {
    let slashes = path.iter().rev().take_while(|byte| **byte == b'/').count();
    &path[..path.len() - slashes]
}

/// What the rest of a row decides once the path and the host match.
#[derive(Debug, PartialEq)]
enum Verdict {
    Accepted,
    /// The path with the other trailing slash is the right one.
    Redirected,
    /// Only the trailing slash is wrong, and this row cannot redirect.
    Skipped,
    Scheme,
    Method,
}

fn verdict(slash: bool, redirects: bool, scheme: bool, method: bool) -> Verdict {
    match (slash, scheme, method) {
        (true, _, _) if redirects => Verdict::Redirected,
        (true, _, _) => Verdict::Skipped,
        (_, false, _) => Verdict::Scheme,
        (_, _, false) => Verdict::Method,
        _ => Verdict::Accepted,
    }
}

/// The captures of an expression, with the subject of the native ones.
enum Matches<'s> {
    Native(Found, &'s [u8]),
    Php(Zval),
}

impl Matches<'_> {
    fn mark(&self) -> Option<u32> {
        match self {
            Self::Native(found, _) => found.mark,
            Self::Php(matches) => std::str::from_utf8(text(MARK.find(matches.array()?)?)?)
                .ok()?
                .parse()
                .ok(),
        }
    }

    /// `$matches[$index] ?? null`
    fn get(&self, index: usize) -> Option<Zval> {
        match self {
            Self::Native(found, subject) => found.capture(subject, index).map(|text| {
                let mut value = Zval::new();
                value.set_zend_string(ZendStr::new(text, false));
                value
            }),
            Self::Php(matches) => matches
                .array()?
                .get_index(index as i64)
                .filter(|value| !value.is_null())
                .map(Zval::shallow_clone),
        }
    }

    fn ends_with_slash(&self, index: usize) -> bool {
        match self {
            Self::Native(found, subject) => found
                .capture(subject, index)
                .is_some_and(|text| text.last().is_none_or(|byte| *byte == b'/')),
            Self::Php(_) => self
                .get(index)
                .and_then(|value| text(&value).map(|text| text.last().is_none_or(|b| *b == b'/')))
                .unwrap_or(false),
        }
    }
}

/// An expression of the table, with the routes that were already refused.
struct Expression<'a> {
    regex: &'a Zval,
    offset: u32,
    program: Option<Rc<Program>>,
    excluded: Vec<u32>,
}

/// Compare long texts that are almost always equal.
fn same(left: &[u8], right: &[u8]) -> bool {
    left.len() == right.len()
        && left
            .chunks(256)
            .zip(right.chunks(256))
            .all(|(left, right)| {
                left.iter()
                    .zip(right)
                    .fold(0, |difference, (left, right)| difference | (left ^ right))
                    == 0
            })
}

/// Find or compile an expression. Its program only depends on its text.
fn program(regex: &ZendStr) -> Option<Rc<Program>> {
    remembered(regex, regex.as_bytes())
}

/// The program of a requirement that this request already searched.
pub(super) fn known_requirement(requirement: &ZendStr) -> Option<Rc<Program>> {
    let (last, index) = SEEN.with(|seen| slot(seen, requirement).get());
    if !std::ptr::eq(last, requirement) {
        return None;
    }
    PROGRAMS.with(|programs| programs.try_borrow().ok()?.get(index)?.program.clone())
}

/// The program that checks a whole value. The generator ignores the case.
pub(super) fn requirement(requirement: &ZendStr, plain: &[u8]) -> Option<Rc<Program>> {
    // SAFETY: The flags of a string are always initialized.
    if unsafe { requirement.gc.u.type_info } & IS_STR_INTERNED == 0 {
        return None;
    }
    let known = SEEN.with(|seen| std::ptr::eq(slot(seen, requirement).get().0, requirement));
    if known {
        return remembered(requirement, b"");
    }
    // PHP delimits it with this byte.
    if plain.contains(&b'#') {
        return None;
    }
    remembered(requirement, &[b"{^(?:", plain, b")$}sDi"].concat())
}

type Answers = [Cell<(*const ZendStr, usize)>; ANSWERS];

fn slot<'a>(seen: &'a Answers, text: &ZendStr) -> &'a Cell<(*const ZendStr, usize)> {
    &seen[position(text)]
}

fn position(text: &ZendStr) -> usize {
    // Strings of one length are at regular distances, which this mixes.
    let mixed = (std::ptr::from_ref(text).addr() as u64 >> 3).wrapping_mul(0x9E37_79B9_7F4A_7C15);
    (mixed >> 32) as usize % ANSWERS
}

/// The program of this text. The address of the first string stands for it
/// until the end of the request.
fn remembered(regex: &ZendStr, text: &[u8]) -> Option<Rc<Program>> {
    // A string that is not interned can be freed, and another one can then have
    // its address.
    // SAFETY: The flags of a string are always initialized.
    let interned = unsafe { regex.gc.u.type_info } & IS_STR_INTERNED != 0;
    if !interned {
        return PROGRAMS.with(|programs| {
            let mut programs = programs.try_borrow_mut().ok()?;
            HINTS.with(|hints| {
                let hint = &hints[position(regex)];
                if let Some(known) = programs.get(hint.get())
                    && same(&known.text, text)
                {
                    return known.program.clone();
                }
                let index = compile(&mut programs, text)?;
                hint.set(index);
                programs[index].program.clone()
            })
        });
    }
    SEEN.with(|seen| {
        let answer = slot(seen, regex);
        PROGRAMS.with(|programs| {
            let mut programs = programs.try_borrow_mut().ok()?;
            let (last, mut index) = answer.get();
            if !std::ptr::eq(last, regex) {
                index = compile(&mut programs, text).unwrap_or(REFUSED);
                ANSWERED.set(true);
                answer.set((regex, index));
            }
            programs.get(index)?.program.clone()
        })
    })
}

/// The index of this text, unless PHP has to keep it.
fn compile(programs: &mut Vec<Compiled>, text: &[u8]) -> Option<usize> {
    let known = programs
        .iter()
        .position(|compiled| same(&compiled.text, text));
    if known.is_some() {
        return known;
    }
    let used = programs
        .iter()
        .map(|compiled| compiled.text.len())
        .sum::<usize>();
    if programs.len() == EXPRESSIONS
        || text.len() > EXPRESSION_BYTES
        || used + text.len() > TOTAL_BYTES
    {
        return None;
    }
    programs.push(Compiled {
        text: text.into(),
        program: Program::new(text).map(Rc::new),
    });
    Some(programs.len() - 1)
}

impl<'a> Expression<'a> {
    fn new(regex: &'a Zval, offset: u32) -> Option<Self> {
        let program = program(regex.dereference().zend_str()?)
            .filter(|program| program.offset().is_none_or(|start| start == offset));
        Some(Self {
            regex,
            offset,
            program,
            excluded: Vec::new(),
        })
    }

    /// Replace the name of each refused route by a verb that never matches.
    fn text(&self) -> Option<Zval> {
        if self.excluded.is_empty() {
            return Some(self.regex.shallow_clone());
        }
        let mut regex = text(self.regex)?.to_vec();
        let mut offset = self.offset;
        for mark in &self.excluded {
            let length = mark.to_string().len();
            let start = mark.checked_sub(offset)? as usize;
            if start + length >= regex.len() {
                return None;
            }
            regex.splice(start..=start + length, *b"F");
            offset += length as u32;
        }
        let mut result = Zval::new();
        result.set_zend_string(ZendStr::new(regex, false));
        Some(result)
    }

    /// The outer option refuses the whole path.
    fn find<'s>(&self, subject: &'s [u8], matcher: &Matcher) -> Option<Option<Matches<'s>>> {
        // PHP counts on increasing names. Otherwise it damages the expression.
        if self.excluded.is_sorted()
            && let Some(program) = &self.program
            && let Some(found) = program.find(subject, &self.excluded)
        {
            // SAFETY: This reads the limits of PCRE and clears its last error,
            // like the call that it replaces.
            if !unsafe { symfony_zend_pcre_success() } {
                return None;
            }
            return Some(found.map(|found| Matches::Native(found, subject)));
        }
        // This call can cause a warning, so a redirection must not refuse later.
        if matcher.redirectable && matcher.reads && !matcher.sets_scheme() {
            return None;
        }
        // The handler of a warning can change the matcher and its context.
        matcher
            .kept
            .get_or_init(|| matcher.owned.map(Zval::shallow_clone));
        let matches = preg_match(self.text()?, subject)?;
        Some(matches.map(Matches::Php))
    }
}

/// Call the function of PHP with its cache, its limits and its warnings.
#[cold]
fn preg_match(regex: Zval, subject: &[u8]) -> Option<Option<Zval>> {
    let mut path = Zval::new();
    path.set_zend_string(ZendStr::new(subject, false));
    let mut empty = Zval::null();
    let mut matches = Zval::null();
    // SAFETY: Both values are alive, and the second one owns its reference.
    unsafe { symfony_zend_reference(&mut empty, &mut matches) };
    static MATCHES: Known = Known::new("preg_match");
    let result = call(&MATCHES, [&regex, &path, &matches])?;
    Some((result.long() == Some(1)).then(|| matches.dereference().shallow_clone()))
}

/// Call a function of PHP. The result is missing after an exception.
pub(super) fn call<const N: usize>(name: &Known, arguments: [&Zval; N]) -> Option<Zval> {
    let function = name.find(generator::function_table()?)?;
    // SAFETY: The table owns this function. Zend copies the arguments before it
    // calls the function, and only then writes the result.
    unsafe {
        if u32::from(function.u1.v.type_) != IS_PTR {
            return None;
        }
        let mut arguments = arguments.map(|value| ManuallyDrop::new(std::ptr::read(value)));
        let mut result = Zval::null();
        zend_call_known_function(
            function.value.ptr.cast(),
            std::ptr::null_mut(),
            std::ptr::null_mut(),
            &raw mut result,
            N as u32,
            arguments.as_mut_ptr().cast(),
            std::ptr::null_mut(),
        );
        crate::registry::pending_exception().ok()?;
        Some(result)
    }
}

/// The result of doMatch().
#[derive(Default)]
struct Pass<'a> {
    found: Option<Zval>,
    unconfigured: bool,
    allow: Vec<&'a ZendHashTable>,
    schemes: Vec<&'a ZendHashTable>,
    trailing: Vec<&'a ZendHashTable>,
}

struct Matcher<'a> {
    hosts: bool,
    fixed: &'a ZendHashTable,
    expressions: &'a ZendHashTable,
    routes: &'a ZendHashTable,
    host: Cow<'a, [u8]>,
    method: &'a ZendStr,
    /// The method is GET or HEAD.
    reads: bool,
    redirectable: bool,
    context: &'a Zval,
    /// The values that own everything above, and a copy of them for the time
    /// when PHP code can run.
    owned: [&'a Zval; 6],
    kept: OnceCell<[Zval; 6]>,
}

impl<'a> Matcher<'a> {
    fn settle(
        &self,
        methods: &'a Zval,
        schemes: &'a Zval,
        scheme: &[u8],
        slash: bool,
        redirects: bool,
        pass: &mut Pass<'a>,
    ) -> Option<Verdict> {
        let (methods, schemes) = (methods.dereference(), restrictions(schemes)?);
        let allowed = restrictions(methods)?;
        let verdict = verdict(
            slash,
            redirects
                && self.reads
                && self.redirectable
                && allowed.is_none_or(|methods| GET.value(methods).is_some()),
            match schemes {
                Some(schemes) => lookup(schemes, scheme).is_some(),
                None => true,
            },
            permits(methods, self.method)?,
        );
        match verdict {
            Verdict::Redirected => {
                pass.trailing = std::mem::take(&mut pass.schemes);
                pass.allow.clear();
            }
            Verdict::Scheme => pass.schemes.extend(schemes),
            Verdict::Method => pass.allow.extend(allowed),
            Verdict::Accepted | Verdict::Skipped => {}
        }
        Some(verdict)
    }

    /// Merge the named captures of a host. None inside means no match.
    fn host(&self, pattern: &Zval, defaults: &Zval) -> Option<Option<Zval>> {
        if !defaults.is_array() {
            return None;
        }
        let expression = Expression {
            regex: pattern,
            offset: 0,
            program: program(pattern.dereference().zend_str()?),
            excluded: Vec::new(),
        };
        let Some(matches) = expression.find(&self.host, self)? else {
            return Some(None);
        };
        let mut output = MaybeUninit::new(undefined());
        let mut write = |name: &ZendStr, value: &Zval| {
            // The name of the route comes last, so it stays the same.
            name.as_bytes() == b"_route"
                || string_key(name.as_bytes())
                    // SAFETY: The output is undefined or a private copy of the
                    // defaults. Zend refuses to write through a reference.
                    && unsafe { symfony_zend_route_named_capture(&mut output, defaults, name, value) }
        };
        let complete = match &matches {
            Matches::Native(..) => expression.program.as_ref()?.names().all(|(index, name)| {
                matches
                    .get(index)
                    .is_none_or(|value| write(&ZendStr::new(name, false), &value))
            }),
            Matches::Php(values) => visit(values.array()?, |entry| {
                entry.key.is_none_or(|name| write(name, entry.value))
            }),
        };
        // SAFETY: The callback left a valid value here. This takes it back.
        let output = unsafe { output.assume_init() };
        if !complete {
            return None;
        }
        Some(Some(if output.is_array() {
            output
        } else {
            defaults.shallow_clone()
        }))
    }

    fn pass(&self, path: &[u8], scheme: &[u8]) -> Option<Pass<'a>> {
        let mut pass = Pass::default();
        let decoded = decode(path);
        let path: &[u8] = if decoded.is_empty() { b"/" } else { &decoded };
        if path.windows(2).any(|pair| pair == b"/.") {
            // SAFETY: PHP runs an expression for such a path.
            if !unsafe { symfony_zend_pcre_success() } {
                return None;
            }
            if path
                .split(|byte| *byte == b'/')
                .skip(1)
                .any(|segment| matches!(segment, b"." | b".."))
            {
                return Some(pass);
            }
        }
        let trimmed = match trimmed(path) {
            b"" => b"/",
            trimmed => trimmed,
        };
        let exact = trimmed.len() == path.len();
        let doubled = path.ends_with(b"//");
        if !string_key(trimmed) {
            return None;
        }

        if let Some(rows) = lookup(self.fixed, trimmed) {
            for row in packed(rows.array()?)? {
                let [defaults, host, methods, schemes, slash, _, condition] =
                    packed(row.dereference().array()?)?
                else {
                    return None;
                };
                if !exact && doubled {
                    break;
                }
                let defaults = defaults.dereference();
                let mut merged = None;
                let host = host.dereference();
                if !host.is_null() {
                    match host.zend_str()?.as_bytes() {
                        b"" | b"0" => {}
                        [b'{', ..] if self.hosts => match self.host(host, defaults)? {
                            Some(values) => merged = Some(values),
                            None => continue,
                        },
                        name if self.hosts => {
                            if name != &*self.host {
                                continue;
                            }
                        }
                        _ => return None,
                    }
                }
                if !condition.dereference().is_null() {
                    return None;
                }
                let slash = path != b"/" && slash.dereference().bool()? == exact;
                match self.settle(methods, schemes, scheme, slash, true, &mut pass)? {
                    Verdict::Redirected => return Some(pass),
                    Verdict::Accepted => {
                        pass.found = Some(merged.unwrap_or_else(|| defaults.shallow_clone()));
                        return Some(pass);
                    }
                    _ => {}
                }
            }
        }

        if !self.expressions.is_empty() {
            let subject = if self.hosts {
                Cow::Owned([&self.host, b".".as_slice(), path].concat())
            } else {
                Cow::Borrowed(path)
            };
            let mut complete = Some(false);
            let whole = visit(self.expressions, |entry| {
                complete = (|| {
                    if entry.key.is_some() {
                        return None;
                    }
                    let mut expression = Expression::new(
                        entry.value.dereference(),
                        u32::try_from(entry.index).ok()?,
                    )?;
                    self.dynamic(&mut expression, path, trimmed, &subject, scheme, &mut pass)
                })();
                complete == Some(false)
            });
            if !whole {
                complete?;
                return Some(pass);
            }
        }
        pass.unconfigured = path == b"/" && pass.allow.is_empty() && pass.schemes.is_empty();
        Some(pass)
    }

    /// Whether this expression ends the search.
    #[allow(clippy::too_many_arguments)]
    fn dynamic(
        &self,
        expression: &mut Expression,
        path: &[u8],
        trimmed: &[u8],
        subject: &[u8],
        scheme: &[u8],
        pass: &mut Pass<'a>,
    ) -> Option<bool> {
        let exact = trimmed.len() == path.len();
        while let Some(mut matches) = expression.find(subject, self)? {
            let mark = matches.mark()?;
            for row in packed(
                self.routes
                    .get_index(i64::from(mark))?
                    .dereference()
                    .array()?,
            )? {
                let [
                    defaults,
                    names,
                    methods,
                    schemes,
                    slash,
                    variable,
                    condition,
                ] = packed(row.dereference().array()?)?
                else {
                    return None;
                };
                let condition = condition.dereference();
                // This marks the last route of the expression.
                if condition.long() == Some(0) {
                    return Some(false);
                }
                if !condition.is_null() {
                    return None;
                }
                let names = packed(names.dereference().array()?)?;
                let slash = slash.dereference().bool()?;
                let mut variable = !exact && variable.dereference().bool()?;
                // The slash of the route stands for one slash only: with more,
                // the variable keeps them all.
                if variable
                    && !path.ends_with(b"//")
                    && (slash || !matches.ends_with_slash(names.len()))
                    && let Some(shorter) = expression.find(
                        &subject[..subject.len() - (path.len() - trimmed.len())],
                        self,
                    )?
                    && shorter.mark()? == mark
                {
                    if slash {
                        matches = shorter;
                    } else {
                        variable = false;
                    }
                }
                let wrong = path != b"/" && !variable && slash == exact;
                match self.settle(methods, schemes, scheme, wrong, trimmed != b"/", pass)? {
                    Verdict::Redirected => return Some(true),
                    Verdict::Accepted => {
                        pass.found = Some(project(defaults.dereference(), names, &matches)?);
                        return Some(true);
                    }
                    _ => {}
                }
            }
            // The same route again would never end.
            if expression.excluded.contains(&mark) {
                return None;
            }
            expression.excluded.push(mark);
        }
        Some(false)
    }

    /// PHP changes the scheme of the context when it looks for a redirection.
    fn sets_scheme(&self) -> bool {
        static SETTER: Known = Known::new("setscheme");
        inherits(self.context, &SETTER)
    }

    fn redirect(&self, path: &[u8], scheme: &[u8]) -> Option<Zval> {
        if !self.sets_scheme() {
            return None;
        }
        let lower = scheme.to_ascii_lowercase();
        let pass = self.pass(path, &lower)?;
        if pass.unconfigured {
            return Some(unconfigured());
        }
        let Some(found) = pass.found else {
            return Some(string(path));
        };
        list([string(path), routed(found)?, string(scheme)])
    }

    fn recognize(&self, path: &[u8], scheme: &[u8]) -> Option<Zval> {
        let first = self.pass(path, scheme)?;
        if let Some(found) = first.found {
            return routed(found);
        }
        if first.unconfigured {
            return Some(unconfigured());
        }
        if !first.allow.is_empty() {
            let mut names = ZendHashTable::new();
            for name in keys(&first.allow) {
                if !(0..names.len())
                    .any(|index| names.get_index(index as i64).and_then(text) == Some(&*name))
                {
                    names.push(string(&name)).ok()?;
                }
            }
            let mut result = Zval::new();
            result.set_hashtable(names);
            return Some(result);
        }
        if !self.redirectable || !self.reads {
            return Some(string(path));
        }
        if let Some(scheme) = first_scheme(&first.schemes) {
            return self.redirect(path, &scheme);
        }
        let trimmed = trimmed(path);
        if trimmed.is_empty() {
            return Some(string(path));
        }
        let other = if trimmed.len() == path.len() {
            Cow::Owned([path, b"/"].concat())
        } else {
            Cow::Borrowed(trimmed)
        };
        let second = self.pass(&other, scheme)?;
        if let Some(found) = second.found {
            return list([string(&other), routed(found)?, Zval::null()]);
        }
        if second.unconfigured {
            return Some(unconfigured());
        }
        let next = if second.schemes.is_empty() {
            &second.trailing
        } else {
            &second.schemes
        };
        if let Some(scheme) = first_scheme(next) {
            return self.redirect(&other, &scheme);
        }
        if let Some(scheme) = first_scheme(&first.trailing) {
            return self.redirect(path, &scheme);
        }
        Some(string(&other))
    }
}

/// The names of the methods or of the schemes. PHP turns "5" into an integer.
fn keys<'a>(tables: &[&'a ZendHashTable]) -> Vec<Cow<'a, [u8]>> {
    let mut keys = Vec::new();
    for table in tables {
        visit(table, |entry| {
            keys.push(match entry.key {
                Some(key) => Cow::Borrowed(key.as_bytes()),
                None => Cow::Owned((entry.index as i64).to_string().into_bytes()),
            });
            true
        });
    }
    keys
}

fn first_scheme<'a>(tables: &[&'a ZendHashTable]) -> Option<Cow<'a, [u8]>> {
    keys(tables.get(..1)?).into_iter().next()
}

/// Copy the captures into the defaults, in the order of the variables.
fn project(defaults: &Zval, names: &[Zval], matches: &Matches) -> Option<Zval> {
    if !defaults.is_array() {
        return None;
    }
    let mut output = MaybeUninit::new(undefined());
    let mut complete = true;
    for (index, name) in names.iter().enumerate() {
        let Some(value) = matches.get(1 + index) else {
            continue;
        };
        let name = name
            .dereference()
            .zend_str()
            .filter(|name| string_key(name.as_bytes()));
        complete = name.is_some_and(|name| {
            name.as_bytes() == b"_route"
                // SAFETY: The output is undefined or a private copy of the
                // defaults. Zend refuses to write through a reference.
                || unsafe { symfony_zend_route_named_capture(&mut output, defaults, name, &value) }
        });
        if !complete {
            break;
        }
    }
    // SAFETY: Each call left a valid value here. This takes it back.
    let output = unsafe { output.assume_init() };
    complete.then(|| {
        if output.is_array() {
            output
        } else {
            defaults.shallow_clone()
        }
    })
}

fn undefined() -> Zval {
    let mut value = Zval::null();
    value.u1.type_info = 0;
    value
}

fn string(text: &[u8]) -> Zval {
    let mut value = Zval::new();
    value.set_zend_string(ZendStr::new(text, false));
    value
}

fn unconfigured() -> Zval {
    let mut value = Zval::new();
    value.set_bool(false);
    value
}

fn list(values: [Zval; 3]) -> Option<Zval> {
    let mut list = ZendHashTable::with_capacity(3);
    for value in values {
        list.push(value).ok()?;
    }
    let mut result = Zval::new();
    result.set_hashtable(list);
    Some(result)
}

/// PHP tells the results apart by this name, and it is always there.
fn routed(found: Zval) -> Option<Zval> {
    ROUTE.value(found.array()?)?.is_string().then_some(found)
}

/// Whether the context has this method of RequestContext itself.
fn inherits(context: &Zval, method: &Known) -> bool {
    // SAFETY: A live object keeps its class, and the class its methods.
    unsafe {
        context
            .object()
            .and_then(|context| method.find(&context.ce.as_ref()?.function_table))
            .and_then(|method| method.value.ptr.cast::<zend_function>().as_ref())
            .is_some_and(|method| class_name(method.common.scope) == Some(generator::CONTEXT))
    }
}

fn recognize(matcher: &Zval, path: &Zval) -> Option<Zval> {
    let (layout, [hosts, fixed, expressions, routes, condition, context]) = Layout::read(matcher)?;
    // The caller has to evaluate the conditions.
    if !condition.is_null() {
        return None;
    }
    if !BOUND.get() {
        // SAFETY: This only reads the state of the engine.
        if unsafe { symfony_zend_route_map_observed() }
            || !INTERNAL.with(|internal| {
                ExecutorGlobals::get()
                    .function_table()
                    .is_some_and(|table| STANDARD.standard(table, internal))
            })
        {
            return None;
        }
        // PHP also keeps the functions that it found on its first call.
        BOUND.set(true);
    }
    let object = context;
    // PHP does not call the other methods.
    let [host, scheme_slot, method_slot] = CONTEXT.with(|slots| {
        Slots::read_inherited(
            slots,
            object,
            generator::CONTEXT,
            ["host", "scheme", "method"],
            &["getmethod", "getscheme"],
        )
    })?;
    let hosts = hosts.bool()?;
    if hosts {
        static GETTER: Known = Known::new("gethost");
        if !inherits(object, &GETTER) {
            return None;
        }
    }
    let method = method_slot.zend_str()?;
    let scheme = text(scheme_slot)?;
    // Refuse these before any expression, because it can cause a warning.
    if hosts && !layout.merges || !string_key(method.as_bytes()) || !string_key(scheme) {
        return None;
    }
    let name = if hosts {
        let host = text(host)?;
        if host.iter().any(u8::is_ascii_uppercase) {
            Cow::Owned(host.to_ascii_lowercase())
        } else {
            Cow::Borrowed(host)
        }
    } else {
        Cow::Borrowed(b"".as_slice())
    };
    Matcher {
        hosts,
        fixed: fixed.array()?,
        expressions: expressions.array()?,
        routes: routes.array()?,
        host: name,
        method,
        reads: matches!(method.as_bytes(), b"GET" | b"HEAD"),
        redirectable: layout.redirectable,
        context: object,
        owned: [fixed, expressions, routes, host, method_slot, scheme_slot],
        kept: OnceCell::new(),
    }
    .recognize(text(path)?, scheme)
}

static MATCH: Entry<3> = Entry::new(
    c"symfony_rust_route_match",
    MAY_BE_ANY,
    [c"", c"matcher", c"path"],
    route_match,
    std::ptr::null_mut(),
);

unsafe extern "C" fn route_match(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: Zend supplies the frame of this call and an empty result.
    unsafe {
        if let Some([matcher, path]) = crate::frameless::arguments(call) {
            result.write(recognize(matcher, path).unwrap_or_else(Zval::null));
        }
    }
}

pub(crate) fn register_direct() -> i32 {
    MATCH.register()
}

#[cfg(test)]
mod tests {
    use super::{Verdict, decode, trimmed, verdict};

    #[test]
    fn only_complete_escapes_are_decoded() {
        for (path, expected) in [
            ("/a", "/a"),
            ("/%61%2F%2f", "/a//"),
            ("/%", "/%"),
            ("/%4", "/%4"),
            ("/%4g+", "/%4g+"),
            ("/%2541", "/%41"),
        ] {
            assert_eq!(decode(path.as_bytes()).as_ref(), expected.as_bytes());
        }
    }

    #[test]
    fn every_final_slash_is_removed() {
        assert_eq!(trimmed(b"/a//"), b"/a");
        assert_eq!(trimmed(b"//"), b"");
        assert_eq!(trimmed(b"/a"), b"/a");
    }

    #[test]
    fn the_slash_comes_before_the_scheme_and_the_method() {
        assert_eq!(verdict(true, true, false, false), Verdict::Redirected);
        assert_eq!(verdict(true, false, true, true), Verdict::Skipped);
        assert_eq!(verdict(false, true, false, false), Verdict::Scheme);
        assert_eq!(verdict(false, true, true, false), Verdict::Method);
        assert_eq!(verdict(false, true, true, true), Verdict::Accepted);
    }
}
