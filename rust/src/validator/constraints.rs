//! What each standard constraint certainly accepts or refuses.
use super::text::{EMAIL, Number, email};
use super::violations::option;
use super::{
    FOR_BYTES, FOR_CHOICES, FOR_EMAIL, FOR_KIND, FOR_LENGTH, FOR_LIST, FOR_NUMBER, FOR_RANGE,
    FOR_RANGE_TEXT, FOR_REGEX, FOR_TYPE, FOR_TYPES, LONG, Proof, STARTED, forget_pattern_error,
    standard_casts,
};
use crate::values::{Layout, packed, slot, visit};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;
use std::cmp::Ordering;

unsafe extern "C" {
    /// Apply a pattern that PHP already compiled. False if there is none.
    fn symfony_zend_match_cached(
        pattern: *const Zval,
        subject: *const Zval,
        result: *mut Zval,
    ) -> bool;
}

// IS_STR_INTERNED and IS_STR_VALID_UTF8
const INTERNED: u32 = 1 << 6;
const VALID_UTF8: u32 = 1 << 9;

/// Why PHP adds a violation, with what the message needs.
#[derive(Clone, Copy)]
pub(super) enum Reason {
    Blank,
    Null,
    Charset,
    Long(usize),
    Short(usize),
    Email,
    /// The code of the violation.
    Comparison(&'static str),
    Outside,
    Low,
    High,
    /// The wrong item of a multiple choice, or null for the value itself.
    Choice(*const Zval),
    FewChoices,
    ManyChoices,
    Few(usize),
    Many(usize),
    Type,
    Pattern,
}

impl Reason {
    /// The functions that PHP calls to describe the violation.
    pub(super) fn functions(self, value: &Zval, constraint: &ZendObject) -> Option<u32> {
        let number = |value: &Zval| {
            if value.is_long() || value.is_double() {
                FOR_NUMBER
            } else {
                0
            }
        };
        Some(match self {
            // Their limits are numbers.
            Self::Comparison(_) => FOR_NUMBER | FOR_KIND,
            Self::Outside | Self::Low | Self::High => FOR_NUMBER,
            Self::Type => number(value) | FOR_TYPES,
            Self::Choice(item) => {
                // SAFETY: The item belongs to the value.
                let item = unsafe { item.as_ref() }.unwrap_or(value);
                let choices = option(constraint, "choices")?.array()?;
                // PHP writes the text of each choice through a reference.
                if !visit(choices, |choice| !choice.value.is_reference()) {
                    return None;
                }
                let mut functions = number(item) | FOR_CHOICES;
                visit(choices, |choice| {
                    functions |= number(choice.value.dereference());
                    functions & FOR_NUMBER == 0
                });
                functions
            }
            _ => 0,
        })
    }
}

pub(super) enum Check {
    Valid,
    Failed(Reason),
}

impl Check {
    fn new(valid: bool, reason: Reason) -> Self {
        if valid {
            Self::Valid
        } else {
            Self::Failed(reason)
        }
    }
}

#[derive(Clone, Copy)]
enum Kind {
    NotBlank,
    NotNull,
    Length,
    Email,
    /// Whether the constraint accepts each order of the value and its limit.
    Comparison(Validator, Ordering, bool, &'static str),
    Range,
    Choice,
    Count,
    Type,
    Regex,
}

/// The class of the validator of a constraint.
#[derive(Clone, Copy)]
pub(super) enum Validator {
    NotBlank,
    NotNull,
    Length,
    Email,
    GreaterThan,
    GreaterThanOrEqual,
    LessThan,
    LessThanOrEqual,
    Range,
    Choice,
    Count,
    Type,
    Regex,
}

impl Validator {
    pub(super) fn bit(self) -> u32 {
        1 << self as u32
    }

    pub(super) fn name(self) -> &'static str {
        macro_rules! names {
            ($($name:ident),+) => {
                match self {
                    $(Self::$name => concat!(
                        r"Symfony\Component\Validator\Constraints\",
                        stringify!($name),
                        "Validator"
                    )),+
                }
            };
        }
        names!(
            NotBlank,
            NotNull,
            Length,
            Email,
            GreaterThan,
            GreaterThanOrEqual,
            LessThan,
            LessThanOrEqual,
            Range,
            Choice,
            Count,
            Type,
            Regex
        )
    }
}

const FIELDS: usize = 7;

/// A constraint class with its slots, valid until the end of the request.
#[derive(Clone, Copy)]
pub(super) struct Known {
    class: *const ClassEntry,
    kind: Kind,
    offsets: [usize; FIELDS],
}

impl Known {
    #[inline]
    pub(super) fn is(&self, class: *const ClassEntry) -> bool {
        std::ptr::eq(self.class, class)
    }

    #[cold]
    pub(super) fn resolve(class: *mut ClassEntry) -> Option<Self> {
        // SAFETY: A live object keeps its class, and a class its name.
        let name = unsafe { class.as_ref()?.name.as_ref()? }.as_bytes();
        let (kind, fields): (_, &[&str]) =
            match name.strip_prefix(br"Symfony\Component\Validator\Constraints\")? {
                b"NotBlank" => (Kind::NotBlank, &["allowNull", "normalizer"]),
                b"NotNull" => (Kind::NotNull, &[]),
                b"Length" => (
                    Kind::Length,
                    &["min", "max", "charset", "normalizer", "countUnit"],
                ),
                b"Email" => (Kind::Email, &["mode", "normalizer"]),
                b"GreaterThan" | b"Positive" => (
                    Kind::Comparison(
                        Validator::GreaterThan,
                        Ordering::Greater,
                        false,
                        "778b7ae0-84d3-481a-9dec-35fdb64b1d78",
                    ),
                    &["value", "propertyPath"],
                ),
                b"GreaterThanOrEqual" | b"PositiveOrZero" => (
                    Kind::Comparison(
                        Validator::GreaterThanOrEqual,
                        Ordering::Greater,
                        true,
                        "ea4e51d1-3342-48bd-87f1-9e672cd90cad",
                    ),
                    &["value", "propertyPath"],
                ),
                b"LessThan" | b"Negative" => (
                    Kind::Comparison(
                        Validator::LessThan,
                        Ordering::Less,
                        false,
                        "079d7420-2d13-460c-8756-de810eeb37d2",
                    ),
                    &["value", "propertyPath"],
                ),
                b"LessThanOrEqual" | b"NegativeOrZero" => (
                    Kind::Comparison(
                        Validator::LessThanOrEqual,
                        Ordering::Less,
                        true,
                        "30fbb013-d015-4232-8b3b-8f3be97a7e14",
                    ),
                    &["value", "propertyPath"],
                ),
                b"Range" => (
                    Kind::Range,
                    &["min", "max", "minPropertyPath", "maxPropertyPath"],
                ),
                b"Choice" => (
                    Kind::Choice,
                    &[
                        "choices", "callback", "strict", "multiple", "match", "min", "max",
                    ],
                ),
                b"Count" => (Kind::Count, &["min", "max", "divisibleBy"]),
                b"Type" => (Kind::Type, &["type"]),
                b"Regex" => (Kind::Regex, &["pattern", "normalizer", "match"]),
                _ => return None,
            };
        let mut offsets = [0; FIELDS];
        for (offset, field) in offsets.iter_mut().zip(fields) {
            *offset = Layout::resolve(class, name, [field])?.offsets()[0];
        }
        Some(Self {
            class,
            kind,
            offsets,
        })
    }

    pub(super) fn validator(&self) -> Validator {
        match self.kind {
            Kind::NotBlank => Validator::NotBlank,
            Kind::NotNull => Validator::NotNull,
            Kind::Length => Validator::Length,
            Kind::Email => Validator::Email,
            Kind::Comparison(validator, ..) => validator,
            Kind::Range => Validator::Range,
            Kind::Choice => Validator::Choice,
            Kind::Count => Validator::Count,
            Kind::Type => Validator::Type,
            Kind::Regex => Validator::Regex,
        }
    }
}

/// Compare a size with two optional integers. PHP reads the highest one first.
fn within(size: usize, min: &Zval, max: &Zval, few: Reason, many: Reason) -> Option<Check> {
    let size = i64::try_from(size).ok()?;
    let limit = |limit: &Zval| match limit.is_null() {
        true => Some(None),
        false => limit.long().map(Some),
    };
    let (min, max) = (limit(min)?, limit(max)?);
    Some(if max.is_some_and(|max| size > max) {
        Check::Failed(many)
    } else {
        Check::new(min.is_none_or(|min| size >= min), few)
    })
}

fn number(value: &Zval) -> Option<Number> {
    match value.get_type() {
        DataType::Long => value.long().map(Number::Integer),
        DataType::Double => value.double().map(Number::Float),
        DataType::String => Number::parse(value.zend_str()?.as_bytes()),
        _ => None,
    }
}

/// The type of a limit differs from the one of a text that contains it.
fn limit(value: &Zval) -> Option<Number> {
    number(value).filter(|_| !value.is_string())
}

/// `in_array($value, $choices, true)`
fn listed(value: &Zval, choices: &ZendHashTable) -> Option<bool> {
    let found = |same: &dyn Fn(&Zval) -> bool| {
        Some(!visit(choices, |entry| !same(entry.value.dereference())))
    };
    match value.get_type() {
        DataType::String => {
            let string = value.zend_str()?;
            let text = string.as_bytes();
            found(&|choice| {
                choice
                    .zend_str()
                    .is_some_and(|choice| std::ptr::eq(choice, string) || choice.as_bytes() == text)
            })
        }
        DataType::Null => found(&|choice| choice.is_null()),
        DataType::Double => {
            let number = value.double()?;
            found(&|choice| choice.double() == Some(number))
        }
        // PHP compares the content of two arrays.
        DataType::Array => (!found(&|choice| choice.is_array())?).then_some(false),
        DataType::Long => {
            let number = value.long()?;
            found(&|choice| choice.long() == Some(number))
        }
        DataType::True | DataType::False => {
            let flag = value.bool()?;
            found(&|choice| choice.bool() == Some(flag))
        }
        // The cases of an enumeration.
        DataType::Object(_) => {
            let object = value.object()?;
            found(&|choice| {
                choice
                    .object()
                    .is_some_and(|choice| std::ptr::eq(choice, object))
            })
        }
        _ => None,
    }
}

/// Check a text once, and remember it in the string as PHP does.
///
/// # Safety
///
/// The string must be live and contain this text.
unsafe fn is_utf8(string: *mut ZendStr, text: &[u8]) -> bool {
    // SAFETY: Only this thread uses a string that is not interned.
    unsafe {
        let info = &raw mut (*string).gc.u.type_info;
        if *info & VALID_UTF8 != 0 {
            return true;
        }
        if simdutf8::basic::from_utf8(text).is_err() {
            return false;
        }
        if *info & INTERNED == 0 {
            *info |= VALID_UTF8;
        }
    }
    true
}

/// Each character of a valid text has one byte that does not continue another.
fn characters(text: &[u8]) -> usize {
    // A sum of at most 255 bytes fits in one byte, which the processor adds faster.
    text.chunks(255)
        .map(|bytes| {
            let sum = bytes
                .iter()
                .fold(0u8, |sum, byte| sum + u8::from(byte & 0xC0 != 0x80));
            usize::from(sum)
        })
        .sum()
}

impl Proof<'_> {
    /// Whether PHP has already called these functions. If not, it also has to
    /// validate this value, so do not read a long text before.
    fn has_called(&mut self, functions: u32, text: &[u8]) -> bool {
        self.functions |= functions;
        text.len() < LONG || STARTED.get() & functions == functions
    }

    /// None leaves the value to PHP, also when it is only unusual.
    pub(super) fn check(
        &mut self,
        known: &Known,
        constraint: &ZendObject,
        value: &Zval,
    ) -> Option<Check> {
        // SAFETY: The class of the constraint is the one that has these slots.
        // Each reader below only uses the fields that its kind has resolved.
        let field = |index: usize| unsafe { slot(constraint, known.offsets[index]) };
        // Without any value, most constraints have nothing to check.
        let absent = value.is_null();
        Some(match known.kind {
            Kind::NotBlank => {
                if !field(1).is_null() {
                    return None;
                }
                Check::new(
                    match value.get_type() {
                        DataType::Null => field(0).bool()?,
                        DataType::True | DataType::Long => true,
                        DataType::False => false,
                        // PHP 8.5 warns about the conversion of NAN.
                        DataType::Double if !value.double()?.is_nan() => true,
                        DataType::String => !value.zend_str()?.as_bytes().is_empty(),
                        DataType::Array => !value.array()?.is_empty(),
                        DataType::Object(_) if standard_casts(value.object()?) => true,
                        _ => return None,
                    },
                    Reason::Blank,
                )
            }
            Kind::NotNull => Check::new(!absent, Reason::Null),
            _ if absent && !matches!(known.kind, Kind::Choice) => Check::Valid,
            Kind::Length => {
                let text = value.zend_str()?.as_bytes();
                if !field(3).is_null() || field(2).zend_str()?.as_bytes() != b"UTF-8" {
                    return None;
                }
                let bytes = match field(4).zend_str()?.as_bytes() {
                    b"bytes" => true,
                    b"codepoints" => false,
                    _ => return None,
                };
                if !self.has_called(FOR_BYTES, text) {
                    return Some(Check::Valid);
                }
                // SAFETY: The value is a string, as checked above.
                if !unsafe { is_utf8(value.value.str_, text) } {
                    return Some(Check::Failed(Reason::Charset));
                }
                // PHP does not count the characters of another text.
                if !bytes && !self.has_called(FOR_LENGTH, text) {
                    return Some(Check::Valid);
                }
                let size = if bytes { text.len() } else { characters(text) };
                let (few, many) = (Reason::Short(size), Reason::Long(size));
                within(size, field(0), field(1), few, many)?
            }
            Kind::Email => {
                let text = value.zend_str()?.as_bytes();
                if text.is_empty() {
                    return Some(Check::Valid);
                }
                // PHP assigns the default mode to the constraint.
                let without_domain = match field(0).zend_str()?.as_bytes() {
                    b"html5" => false,
                    b"html5-allow-no-tld" => true,
                    _ => return None,
                };
                if !field(1).is_null() || text.len() > EMAIL {
                    return None;
                }
                self.functions |= FOR_EMAIL;
                if !forget_pattern_error() {
                    return None;
                }
                Check::new(email(text, without_domain), Reason::Email)
            }
            Kind::Comparison(_, order, equal, code) => {
                if !field(1).is_null() {
                    return None;
                }
                let found = number(value)?.compare(limit(field(0))?)?;
                Check::new(
                    found == order || (equal && found == Ordering::Equal),
                    Reason::Comparison(code),
                )
            }
            Kind::Range => {
                if !field(2).is_null() || !field(3).is_null() {
                    return None;
                }
                let number = number(value)?;
                self.functions |= FOR_RANGE;
                if value.is_string() {
                    // PHP compares the digits of a float.
                    if matches!(number, Number::Float(_)) {
                        return None;
                    }
                    self.functions |= FOR_RANGE_TEXT;
                }
                let (min, max) = (field(0), field(1));
                let beyond = |bound: &Zval, wrong| {
                    Some(!bound.is_null() && number.compare(limit(bound)?)? == wrong)
                };
                let low = beyond(min, Ordering::Less)?;
                let high = beyond(max, Ordering::Greater)?;
                Check::new(
                    !low && !high,
                    match (min.is_null() || max.is_null(), low) {
                        (false, _) => Reason::Outside,
                        (_, true) => Reason::Low,
                        _ => Reason::High,
                    },
                )
            }
            Kind::Choice => {
                let choices = field(0).array()?;
                if !field(1).is_null() || !field(2).bool()? {
                    return None;
                }
                let matches = field(4).bool()?;
                if absent {
                    return Some(Check::Valid);
                }
                if !field(3).bool()? {
                    return Some(Check::new(
                        listed(value, choices)? == matches,
                        Reason::Choice(std::ptr::null()),
                    ));
                }
                let values = value.array()?;
                let mut wrong = Some(Check::Valid);
                if visit(values, |entry| {
                    let item = entry.value.dereference();
                    match listed(item, choices) {
                        Some(found) if found == matches => return true,
                        Some(_) => wrong = Some(Check::Failed(Reason::Choice(item))),
                        None => wrong = None,
                    }
                    false
                }) {
                    // PHP reads the lowest limit first here.
                    let (few, many) = (Reason::FewChoices, Reason::ManyChoices);
                    let none = Zval::new();
                    match within(values.len(), field(5), &none, few, many)? {
                        Check::Valid => within(values.len(), &none, field(6), few, many)?,
                        failed => failed,
                    }
                } else {
                    wrong?
                }
            }
            Kind::Count => {
                if !field(2).is_null() {
                    return None;
                }
                let size = value.array()?.len();
                let (few, many) = (Reason::Few(size), Reason::Many(size));
                within(size, field(0), field(1), few, many)?
            }
            Kind::Type => {
                self.functions |= FOR_TYPE;
                let types = field(0);
                let valid = if types.is_string() {
                    self.is_type(value, types)?
                } else {
                    let mut valid = false;
                    for kind in packed(types.array()?)? {
                        valid = self.is_type(value, kind.dereference())?;
                        if valid {
                            break;
                        }
                    }
                    valid
                };
                Check::new(valid, Reason::Type)
            }
            Kind::Regex => {
                if !value.is_string() || !field(1).is_null() {
                    return None;
                }
                let text = value.zend_str()?.as_bytes();
                if text.is_empty() {
                    return Some(Check::Valid);
                }
                let expected = i64::from(field(2).bool()?);
                if !self.has_called(FOR_REGEX, text) {
                    return Some(Check::Valid);
                }
                let mut result = Zval::new();
                // SAFETY: Both strings outlive this call, which runs no PHP code.
                let applied = unsafe { symfony_zend_match_cached(field(0), value, &mut result) };
                if !applied {
                    return None;
                }
                // The result is false after an error, which PCRE remembers.
                Check::new(result.long() == Some(expected), Reason::Pattern)
            }
        })
    }

    /// None if the answer needs a call to PHP or can load a class.
    fn is_type(&mut self, value: &Zval, name: &Zval) -> Option<bool> {
        let kind = value.get_type();
        let integer = kind == DataType::Long;
        let float = kind == DataType::Double;
        let text = kind == DataType::String;
        let flag = matches!(kind, DataType::True | DataType::False);
        let array = kind == DataType::Array;
        let object = matches!(kind, DataType::Object(_));
        Some(match name.zend_str()?.as_bytes() {
            // An object can have a class with one of these names.
            b"boolean" | b"integer" | b"long" | b"double" | b"real" | b"scalar" | b"number"
            | b"finite-number" | b"numeric" | b"list"
                if object =>
            {
                return None;
            }
            b"bool" | b"boolean" => flag,
            b"int" | b"integer" | b"long" => integer,
            b"float" | b"double" | b"real" => float,
            b"string" => text,
            b"scalar" => integer || float || text || flag,
            b"array" => array,
            b"null" => false,
            b"object" => object,
            // The other values need more than their type.
            b"numeric" if !text => integer || float,
            b"number" | b"finite-number" if !float => integer,
            b"iterable" | b"countable" if !object => array,
            b"list" if !array => false,
            b"list" => {
                self.functions |= FOR_LIST;
                packed(value.array()?).map(|_| true)?
            }
            _ => return None,
        })
    }
}
