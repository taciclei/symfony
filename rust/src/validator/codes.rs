//! The codes of countries, currencies, languages, locales and time zones. The
//! data stays in PHP: Rust only remembers the answers of Symfony.
use super::loaded_class;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::ffi::{
    zend_call_known_function, zend_function, zend_hash_str_find, zend_read_static_property,
};
use ext_php_rs::types::Zval;
use ext_php_rs::zend::{ExecutorGlobals, Function};
use std::cell::{Cell, RefCell};
use std::collections::{HashMap, HashSet};

const COUNTRIES: &str = r"Symfony\Component\Intl\Countries";
const CURRENCIES: &str = r"Symfony\Component\Intl\Currencies";
const LANGUAGES: &str = r"Symfony\Component\Intl\Languages";
const LOCALES: &str = r"Symfony\Component\Intl\Locales";
const ZONES: &str = r"Symfony\Component\Validator\Constraints\TimezoneValidator";
/// The type of a class that PHP or an extension defines.
const ZEND_INTERNAL_CLASS: u32 = 1;
/// The answers that Rust remembers.
const ANSWERS: usize = 1024;

/// A list that answers as the method `exists()` of its class.
#[derive(Clone, PartialEq, Eq, Hash)]
pub(super) enum List {
    /// Whether the codes have three letters, and the ones that users assign.
    Countries(bool, bool),
    Currencies,
    /// The groups of DateTimeZone, and a country.
    Zones(i64, Option<String>),
}

/// The lists of these classes differ from their method `exists()`.
#[derive(Clone, Copy, PartialEq, Eq, Hash)]
pub(super) enum Names {
    Languages,
    /// The codes with three letters.
    LongLanguages,
    Locales,
}

/// The default locale chooses the files that PHP reads.
type Question = (Names, Vec<u8>, Vec<u8>);

/// The codes of a list, or None for a list that PHP cannot give.
type Codes = Option<HashSet<Vec<u8>>>;

/// None for a question that PHP cannot answer.
type Answers = HashMap<Question, Option<bool>>;

enum Wanted {
    List(List),
    Name(Question),
}

thread_local! {
    static LISTS: RefCell<HashMap<List, Codes>> = RefCell::new(HashMap::new());
    static NAMES: RefCell<Answers> = RefCell::new(HashMap::new());
    static WANTED: RefCell<Vec<Wanted>> = const { RefCell::new(Vec::new()) };
    /// A request that only checks one code does not need any list.
    static MISSED: Cell<bool> = const { Cell::new(false) };
}

pub(super) fn reset() {
    LISTS.take();
    NAMES.take();
    WANTED.take();
    MISSED.set(false);
}

fn want(wanted: Wanted) {
    if MISSED.replace(true) {
        WANTED.with_borrow_mut(|all| {
            if all.len() < ANSWERS {
                all.push(wanted);
            }
        });
    }
}

/// Whether `Countries` also accepts the codes that users assign. None before
/// PHP has read this option.
pub(super) fn user_assigned() -> Option<bool> {
    let class = loaded_class(r"symfony\component\intl\countries")?;
    // SAFETY: The class is loaded, and owns this property without any code.
    unsafe {
        zend_read_static_property(
            std::ptr::from_ref(class).cast_mut(),
            c"withUserAssigned".as_ptr(),
            16,
            true,
        )
        .as_ref()?
    }
    .dereference()
    .bool()
}

/// Whether the list has this code. None leaves the value to PHP.
pub(super) fn listed(list: List, text: &[u8]) -> Option<bool> {
    let known = LISTS.with_borrow(|lists| {
        lists
            .get(&list)
            .map(|codes| codes.as_ref().map(|codes| codes.contains(text)))
    });
    known.unwrap_or_else(|| {
        want(Wanted::List(list));
        None
    })
}

/// Whether the class `Locale` comes from PHP, and not from a polyfill.
fn has_locale() -> bool {
    loaded_class("locale")
        .is_some_and(|class| u32::from(class.type_.cast_unsigned()) == ZEND_INTERNAL_CLASS)
}

/// `Locale::canonicalize()`, which runs no PHP code.
pub(super) fn canonicalize(text: &str) -> Option<Zval> {
    if !has_locale() {
        return None;
    }
    Function::try_from_method("Locale", "canonicalize")?
        .try_call(vec![&text])
        .ok()
}

pub(super) fn named(names: Names, text: &[u8]) -> Option<bool> {
    if !has_locale() {
        return None;
    }
    let locale = Function::try_from_method("Locale", "getDefault")?
        .try_call(vec![])
        .ok()?;
    let question = (names, locale.zend_str()?.as_bytes().to_vec(), text.to_vec());
    let known = NAMES.with_borrow(|answers| answers.get(&question).copied());
    known.unwrap_or_else(|| {
        want(Wanted::Name(question));
        None
    })
}

/// Call a static method of a loaded class. None if it throws.
fn ask(class: &str, method: &str, mut arguments: Vec<Zval>) -> Option<Zval> {
    let class = loaded_class(&class.to_ascii_lowercase())?;
    let method = method.to_ascii_lowercase();
    let count = u32::try_from(arguments.len()).ok()?;
    let mut result = Zval::new();
    // SAFETY: The class owns the method, and the arguments live during the call.
    unsafe {
        let function =
            zend_hash_str_find(&class.function_table, method.as_ptr().cast(), method.len())
                .as_ref()?
                .value
                .ptr
                .cast::<zend_function>();
        zend_call_known_function(
            function,
            std::ptr::null_mut(),
            std::ptr::from_ref(class).cast_mut(),
            &raw mut result,
            count,
            arguments.as_mut_ptr(),
            std::ptr::null_mut(),
        );
    }
    let failed = ExecutorGlobals::take_exception().is_some();
    (!failed).then_some(result)
}

fn read(codes: &Zval, all: &mut HashSet<Vec<u8>>) -> Option<()> {
    for code in codes.array()?.values() {
        all.insert(code.dereference().zend_str()?.as_bytes().to_vec());
    }
    Some(())
}

impl List {
    fn load(&self) -> Codes {
        let mut all = HashSet::new();
        match self {
            Self::Countries(long, assigned) => {
                let method = if *long {
                    "getAlpha3Codes"
                } else {
                    "getCountryCodes"
                };
                read(&ask(COUNTRIES, method, vec![])?, &mut all)?;
                // The option is still the one of this list.
                if user_assigned()? != *assigned {
                    return None;
                }
            }
            Self::Currencies => read(&ask(CURRENCIES, "getCurrencyCodes", vec![])?, &mut all)?,
            Self::Zones(zone, country) => {
                for method in ["getPhpTimezones", "getIntlTimezones"] {
                    let country = country.clone().into_zval(false).ok()?;
                    let arguments = vec![zone.into_zval(false).ok()?, country];
                    read(&ask(ZONES, method, arguments)?, &mut all)?;
                }
            }
        }
        Some(all)
    }
}

/// Ask PHP for what the last values needed. Nothing may be borrowed here.
#[inline]
pub(super) fn load() {
    if MISSED.get() {
        load_wanted();
    }
}

#[cold]
fn load_wanted() {
    for wanted in WANTED.take() {
        match wanted {
            Wanted::List(list) => {
                if !LISTS.with_borrow(|lists| lists.contains_key(&list)) {
                    let codes = list.load();
                    LISTS.with_borrow_mut(|lists| lists.insert(list, codes));
                }
            }
            Wanted::Name(question) => {
                if NAMES.with_borrow(|answers| answers.contains_key(&question)) {
                    continue;
                }
                let (class, method) = match question.0 {
                    Names::Languages => (LANGUAGES, "exists"),
                    Names::LongLanguages => (LANGUAGES, "alpha3CodeExists"),
                    Names::Locales => (LOCALES, "exists"),
                };
                // PHP keeps the values that are not valid as text.
                let answer = std::str::from_utf8(&question.2)
                    .ok()
                    .and_then(|text| ask(class, method, vec![text.into_zval(false).ok()?])?.bool());
                NAMES.with_borrow_mut(|answers| {
                    if answers.len() >= ANSWERS {
                        answers.clear();
                    }
                    answers.insert(question, answer);
                });
            }
        }
    }
}
