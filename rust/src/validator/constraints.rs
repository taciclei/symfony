//! The values that each standard constraint certainly accepts.
use super::text::{Number, email};
use super::{
    FOR_BYTES, FOR_EMAIL, FOR_LENGTH, FOR_LIST, FOR_RANGE, FOR_RANGE_TEXT, FOR_REGEX, FOR_TYPE,
    Proof, standard_casts,
};
use crate::values::{Layout, packed, slot, visit};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};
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

#[derive(Clone, Copy)]
enum Kind {
    NotBlank,
    NotNull,
    Length,
    Email,
    /// Whether the constraint accepts each order of the value and its limit.
    Comparison(Validator, Ordering, bool),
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
                    Kind::Comparison(Validator::GreaterThan, Ordering::Greater, false),
                    &["value", "propertyPath"],
                ),
                b"GreaterThanOrEqual" | b"PositiveOrZero" => (
                    Kind::Comparison(Validator::GreaterThanOrEqual, Ordering::Greater, true),
                    &["value", "propertyPath"],
                ),
                b"LessThan" | b"Negative" => (
                    Kind::Comparison(Validator::LessThan, Ordering::Less, false),
                    &["value", "propertyPath"],
                ),
                b"LessThanOrEqual" | b"NegativeOrZero" => (
                    Kind::Comparison(Validator::LessThanOrEqual, Ordering::Less, true),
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

/// Whether a size respects two optional integers.
fn within(size: usize, min: &Zval, max: &Zval) -> Option<bool> {
    let size = i64::try_from(size).ok()?;
    let limit = |limit: &Zval| match limit.is_null() {
        true => Some(None),
        false => limit.long().map(Some),
    };
    Some(limit(min)?.is_none_or(|min| size >= min) && limit(max)?.is_none_or(|max| size <= max))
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
            let text = value.zend_str()?.as_bytes();
            found(&|choice| {
                choice
                    .zend_str()
                    .is_some_and(|choice| choice.as_bytes() == text)
            })
        }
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

impl Proof<'_> {
    /// False leaves the object to PHP, also when the value is only unusual.
    #[inline]
    pub(super) fn accepts(&mut self, known: &Known, constraint: &ZendObject, value: &Zval) -> bool {
        self.check(known, constraint, value).unwrap_or(false)
    }

    fn check(&mut self, known: &Known, constraint: &ZendObject, value: &Zval) -> Option<bool> {
        // SAFETY: The class of the constraint is the one that has these slots.
        // Each reader below only uses the fields that its kind has resolved.
        let field = |index: usize| unsafe { slot(constraint, known.offsets[index]) };
        // Without any value, most constraints have nothing to check.
        let absent = value.is_null();
        match known.kind {
            Kind::NotBlank => {
                if !field(1).is_null() {
                    return None;
                }
                Some(match value.get_type() {
                    DataType::Null => field(0).bool()?,
                    DataType::True | DataType::Long => true,
                    // PHP 8.5 warns about the conversion of NAN.
                    DataType::Double => !value.double()?.is_nan(),
                    DataType::String => !value.zend_str()?.as_bytes().is_empty(),
                    DataType::Array => !value.array()?.is_empty(),
                    DataType::Object(_) => standard_casts(value.object()?),
                    _ => false,
                })
            }
            Kind::NotNull => Some(!absent),
            _ if absent && !matches!(known.kind, Kind::Choice) => Some(true),
            Kind::Length => {
                let text = value.zend_str()?.as_bytes();
                if !field(3).is_null() || field(2).zend_str()?.as_bytes() != b"UTF-8" {
                    return None;
                }
                // Unlike PHP, this does not change the last encoding that mbstring
                // remembers, so a repeated notice about a deprecated encoding
                // such as HTML-ENTITIES can be missing.
                let text = simdutf8::basic::from_utf8(text).ok()?;
                let size = match field(4).zend_str()?.as_bytes() {
                    b"bytes" => text.len(),
                    b"codepoints" => {
                        self.functions |= FOR_LENGTH;
                        text.chars().count()
                    }
                    _ => return None,
                };
                self.functions |= FOR_BYTES;
                within(size, field(0), field(1))
            }
            Kind::Email => {
                let text = value.zend_str()?.as_bytes();
                if text.is_empty() {
                    return Some(true);
                }
                // PHP assigns the default mode to the constraint.
                let without_domain = match field(0).zend_str()?.as_bytes() {
                    b"html5" => false,
                    b"html5-allow-no-tld" => true,
                    _ => return None,
                };
                self.functions |= FOR_EMAIL;
                self.matched = true;
                Some(field(1).is_null() && email(text, without_domain))
            }
            Kind::Comparison(_, order, equal) => {
                if !field(1).is_null() {
                    return None;
                }
                let found = number(value)?.compare(limit(field(0))?)?;
                Some(found == order || (equal && found == Ordering::Equal))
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
                for (index, wrong) in [(0, Ordering::Less), (1, Ordering::Greater)] {
                    if !field(index).is_null() && number.compare(limit(field(index))?)? == wrong {
                        return None;
                    }
                }
                Some(true)
            }
            Kind::Choice => {
                let choices = field(0).array()?;
                if !field(1).is_null() || !field(2).bool()? {
                    return None;
                }
                let matches = field(4).bool()?;
                if absent {
                    return Some(true);
                }
                if !field(3).bool()? {
                    return Some(listed(value, choices)? == matches);
                }
                let values = value.array()?;
                Some(
                    visit(values, |entry| {
                        listed(entry.value.dereference(), choices) == Some(matches)
                    }) && within(values.len(), field(5), field(6))?,
                )
            }
            Kind::Count => {
                if !field(2).is_null() {
                    return None;
                }
                within(value.array()?.len(), field(0), field(1))
            }
            Kind::Type => {
                self.functions |= FOR_TYPE;
                let types = field(0);
                if types.is_string() {
                    return self.is_type(value, types);
                }
                for kind in packed(types.array()?)? {
                    if self.is_type(value, kind.dereference())? {
                        return Some(true);
                    }
                }
                Some(false)
            }
            Kind::Regex => {
                if !value.is_string() || !field(1).is_null() {
                    return None;
                }
                if value.zend_str()?.as_bytes().is_empty() {
                    return Some(true);
                }
                let expected = i64::from(field(2).bool()?);
                let mut result = Zval::new();
                self.functions |= FOR_REGEX;
                // SAFETY: Both strings outlive this call, which runs no PHP
                // code. PHP applies the pattern again if the object is refused.
                let applied = unsafe { symfony_zend_match_cached(field(0), value, &mut result) };
                Some(applied && result.long() == Some(expected))
            }
        }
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
