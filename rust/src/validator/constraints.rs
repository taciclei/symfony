//! What each standard constraint certainly accepts or refuses.
use super::codes::{List, Names, canonicalize, listed as listed_code, named, user_assigned};
use super::formats;
use super::text::{EMAIL, Number, date, email, loose_uuid, uuid};
use super::url::{Url, is_plain, url};
use super::violations::option;
use super::{
    FOR_BIC, FOR_BYTES, FOR_CARD, FOR_CHOICES, FOR_CIDR, FOR_DATE, FOR_DATETIME, FOR_DAY,
    FOR_DIVISIBLE, FOR_EMAIL, FOR_HOSTNAME, FOR_IBAN, FOR_IP, FOR_ISBN, FOR_JSON, FOR_KIND,
    FOR_LENGTH, FOR_LIST, FOR_LOCALE, FOR_LUHN, FOR_MAC, FOR_NUMBER, FOR_RANGE, FOR_RANGE_TEXT,
    FOR_REGEX, FOR_TIME, FOR_TYPE, FOR_TYPES, FOR_ULID, FOR_ULID_PATTERN, FOR_UNIQUE, FOR_URL,
    FOR_URL_HOST, FOR_URL_IP, FOR_URL_LIST, FOR_URL_RELATIVE, FOR_UUID, FOR_UUID_LOOSE,
    FOR_UUID_VARIANT, FOR_ZONE, LONG, Proof, STARTED, can_forget_pattern_error,
    forget_pattern_error, has_class, standard_casts,
};
use crate::values::{Layout, packed, slot, visit};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, Function};
use std::cmp::Ordering;
use std::collections::HashSet;
use std::net::{Ipv4Addr, Ipv6Addr};

unsafe extern "C" {
    /// Apply a pattern that PHP already compiled. False if there is none.
    fn symfony_zend_match_cached(
        pattern: *const Zval,
        subject: *const Zval,
        result: *mut Zval,
    ) -> bool;
    /// `$left <=> $right`
    fn symfony_zend_compare(left: *const Zval, right: *const Zval) -> i32;
}

// FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME and FILTER_VALIDATE_MAC
const FILTER_DOMAIN: i64 = 277;
const FILTER_HOSTNAME: i64 = 1 << 20;
const FILTER_MAC: i64 = 276;
/// DateTimeZone::ALL
const ALL_ZONES: i64 = 2047;
/// Do not read a longer document that PHP may have to read again.
const JSON: usize = 1 << 16;
// IS_STR_INTERNED and IS_STR_VALID_UTF8
const INTERNED: u32 = 1 << 6;
const VALID_UTF8: u32 = 1 << 9;

/// The key of an array.
#[derive(Clone, Copy)]
pub(super) enum Field {
    Text(*const ZendStr),
    Index(i64),
}

/// Why PHP adds a violation, with what the message needs.
#[derive(Clone, Copy)]
pub(super) enum Reason {
    /// The code of a violation that only shows the value.
    Value(&'static str),
    /// The same, with the format of the constraint.
    Ulid(&'static str),
    /// A URL whose host has no top-level domain.
    Host,
    Charset,
    Long(usize),
    Short(usize),
    /// The code of the violation.
    Comparison(&'static str),
    Outside,
    Low,
    High,
    /// The first item that is already in the array.
    Duplicate(*const Zval),
    /// The wrong item of a multiple choice, or null for the value itself.
    Choice(*const Zval),
    FewChoices,
    ManyChoices,
    Few(usize),
    Many(usize),
    Type,
    Pattern,
    /// The field of a `Collection` that is missing.
    Missing(Field),
    /// The field that a `Collection` does not expect.
    Extra(Field),
    /// The same, with the name of the message.
    Message(&'static str, &'static str),
    /// A violation without any parameter.
    Plain(&'static str),
    /// The highest size of the mask of an address.
    Mask(i64),
    /// The code of the violation of a date.
    Date(&'static str),
    /// PHP parses this JSON or this date once the rest of the proof is certain. The flag tells
    /// whether the same constraint has already checked it in another group.
    Undecided(bool),
}

impl Reason {
    /// The functions that PHP calls to describe the violation.
    pub(super) fn functions(self, value: &Zval, constraint: &ZendObject) -> Option<u64> {
        let number = |value: &Zval| {
            if value.is_long() || value.is_double() {
                FOR_NUMBER
            } else {
                0
            }
        };
        Some(match self {
            // The invalid value is a string.
            Self::Undecided(_) => 0,
            Self::Missing(Field::Index(_)) | Self::Extra(Field::Index(_)) => FOR_NUMBER,
            Self::Value(_) => number(value),
            Self::Comparison(_) => number(value) | number(option(constraint, "value")?) | FOR_KIND,
            Self::Outside | Self::Low | Self::High => FOR_NUMBER,
            Self::Type => number(value) | FOR_TYPES,
            // SAFETY: The item belongs to the value.
            Self::Duplicate(item) => number(unsafe { item.as_ref()? }),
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
    /// UuidValidator can add up to three violations.
    Several([Option<&'static str>; 3]),
    Composite(Parts),
}

/// What the caller checks for a constraint that contains others.
#[derive(Clone, Copy)]
pub(super) enum Parts {
    /// Each item of the value.
    Items,
    /// The fields of `Collection`, and whether some can be extra or missing.
    Fields(bool, bool),
    /// The value itself, until a constraint fails.
    Steps,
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
    /// Whether PHP also compares the types, and the expected result.
    Equality(Validator, bool, bool, &'static str),
    IsTrue,
    IsFalse,
    IsNull,
    Uuid,
    Ulid,
    Url,
    Date,
    Json,
    Ip,
    All,
    Collection,
    Unique,
    Range,
    Choice,
    Count,
    Type,
    Regex,
    Blank,
    Time,
    DateTime,
    Luhn,
    Iban,
    Bic,
    Isbn,
    Hostname,
    MacAddress,
    CardScheme,
    Cidr,
    DivisibleBy,
    Country,
    Currency,
    Language,
    Locale,
    Timezone,
    Sequentially,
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
    EqualTo,
    NotEqualTo,
    IdenticalTo,
    NotIdenticalTo,
    IsTrue,
    IsFalse,
    IsNull,
    Uuid,
    Ulid,
    Url,
    Date,
    Json,
    Ip,
    All,
    Collection,
    Unique,
    Blank,
    Time,
    DateTime,
    Luhn,
    Iban,
    Bic,
    Isbn,
    Hostname,
    MacAddress,
    CardScheme,
    Cidr,
    DivisibleBy,
    Country,
    Currency,
    Language,
    Locale,
    Timezone,
    Sequentially,
}

impl Validator {
    pub(super) fn bit(self) -> u64 {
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
            Regex,
            EqualTo,
            NotEqualTo,
            IdenticalTo,
            NotIdenticalTo,
            IsTrue,
            IsFalse,
            IsNull,
            Uuid,
            Ulid,
            Url,
            Date,
            Json,
            Ip,
            All,
            Collection,
            Unique,
            Blank,
            Time,
            DateTime,
            Luhn,
            Iban,
            Bic,
            Isbn,
            Hostname,
            MacAddress,
            CardScheme,
            Cidr,
            DivisibleBy,
            Country,
            Currency,
            Language,
            Locale,
            Timezone,
            Sequentially
        )
    }
}

const FIELDS: usize = 7;
const ALL: &[u8] = br"Symfony\Component\Validator\Constraints\All";
const COLLECTION: &[u8] = br"Symfony\Component\Validator\Constraints\Collection";
const SEQUENTIALLY: &[u8] = br"Symfony\Component\Validator\Constraints\Sequentially";
const REQUIRED: &[u8] = br"Symfony\Component\Validator\Constraints\Required";
const OPTIONAL: &[u8] = br"Symfony\Component\Validator\Constraints\Optional";

/// Whether PHP applies this constraint again in each group.
pub(super) fn is_composite(constraint: &Zval) -> bool {
    [ALL, COLLECTION, SEQUENTIALLY]
        .iter()
        .any(|class| has_class(constraint, class))
}

/// Whether a `Collection` needs this field.
pub(super) fn is_required(field: &Zval) -> Option<bool> {
    let required = has_class(field, REQUIRED);
    (required || has_class(field, OPTIONAL)).then_some(required)
}

/// Whether this constraint `Valid` has no group and the default options.
pub(super) fn cascades_always(constraint: &Zval) -> bool {
    constraint.dereference().object().is_some_and(|constraint| {
        // PHP leaves this property without any value if there is no group.
        option(constraint, "groups").is_none_or(Zval::is_null)
            && option(constraint, "traverse").and_then(Zval::bool) == Some(true)
    })
}

/// Whether Rust knows this constraint and the ones that it contains.
pub(super) fn is_known(known: &mut Vec<Known>, constraint: &Zval) -> bool {
    let Some(object) = constraint.object() else {
        return false;
    };
    let Some(kind) = Known::find(known, object).map(|known| known.kind) else {
        return false;
    };
    let mut all = |constraints: &Zval| {
        constraints.array().is_some_and(|constraints| {
            visit(constraints, |entry| {
                is_known(known, entry.value.dereference())
            })
        })
    };
    match kind {
        Kind::All | Kind::Sequentially => option(object, "constraints").is_some_and(all),
        Kind::Collection => option(object, "fields")
            .and_then(Zval::array)
            .is_some_and(|fields| {
                visit(fields, |entry| {
                    let field = entry.value.dereference();
                    is_required(field).is_some()
                        && field
                            .object()
                            .and_then(|field| option(field, "constraints"))
                            .is_some_and(&mut all)
                })
            }),
        _ => true,
    }
}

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

    /// What Rust knows about the class of a constraint.
    #[inline(always)]
    pub(super) fn find(known: &mut Vec<Self>, constraint: &ZendObject) -> Option<Self> {
        let class = constraint.ce;
        if let Some(known) = known.iter().find(|known| known.is(class)) {
            return Some(*known);
        }
        let new = Self::resolve(class)?;
        known.push(new);
        Some(new)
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
                b"EqualTo" => (
                    Kind::Equality(
                        Validator::EqualTo,
                        false,
                        true,
                        "478618a7-95ba-473d-9101-cabd45e49115",
                    ),
                    &["value", "propertyPath"],
                ),
                b"NotEqualTo" => (
                    Kind::Equality(
                        Validator::NotEqualTo,
                        false,
                        false,
                        "aa2e33da-25c8-4d76-8c6c-812f02ea89dd",
                    ),
                    &["value", "propertyPath"],
                ),
                b"IdenticalTo" => (
                    Kind::Equality(
                        Validator::IdenticalTo,
                        true,
                        true,
                        "2a8cc50f-58a2-4536-875e-060a2ce69ed5",
                    ),
                    &["value", "propertyPath"],
                ),
                b"NotIdenticalTo" => (
                    Kind::Equality(
                        Validator::NotIdenticalTo,
                        true,
                        false,
                        "4aaac518-0dda-4129-a6d9-e216b9b454a0",
                    ),
                    &["value", "propertyPath"],
                ),
                b"IsTrue" => (Kind::IsTrue, &[]),
                b"IsFalse" => (Kind::IsFalse, &[]),
                b"IsNull" => (Kind::IsNull, &[]),
                b"Uuid" => (Kind::Uuid, &["versions", "strict", "normalizer"]),
                b"Ulid" => (Kind::Ulid, &["format"]),
                b"Url" => (
                    Kind::Url,
                    &["protocols", "relativeProtocol", "requireTld", "normalizer"],
                ),
                b"Date" => (Kind::Date, &[]),
                b"Json" => (Kind::Json, &[]),
                b"Ip" => (Kind::Ip, &["version", "normalizer"]),
                b"All" => (Kind::All, &[]),
                b"Collection" => (
                    Kind::Collection,
                    &["allowExtraFields", "allowMissingFields"],
                ),
                b"Unique" => (
                    Kind::Unique,
                    &["fields", "normalizer", "errorPath", "stopOnFirstError"],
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
                b"Blank" => (Kind::Blank, &[]),
                b"Time" => (Kind::Time, &["withSeconds"]),
                b"DateTime" => (Kind::DateTime, &["format"]),
                b"Luhn" => (Kind::Luhn, &[]),
                b"Iban" => (Kind::Iban, &[]),
                b"Bic" => (Kind::Bic, &["mode", "iban", "ibanPropertyPath"]),
                b"Isbn" => (Kind::Isbn, &["type", "message"]),
                b"Hostname" => (Kind::Hostname, &["requireTld"]),
                b"MacAddress" => (Kind::MacAddress, &["type", "normalizer"]),
                b"CardScheme" => (Kind::CardScheme, &["schemes"]),
                b"Cidr" => (
                    Kind::Cidr,
                    &["version", "normalizer", "netmaskMin", "netmaskMax"],
                ),
                b"DivisibleBy" => (Kind::DivisibleBy, &["value", "propertyPath"]),
                b"Country" => (Kind::Country, &["alpha3"]),
                b"Currency" => (Kind::Currency, &[]),
                b"Language" => (Kind::Language, &["alpha3"]),
                b"Locale" => (Kind::Locale, &["canonicalize"]),
                b"Timezone" => (Kind::Timezone, &["zone", "countryCode", "intlCompatible"]),
                b"Sequentially" => (Kind::Sequentially, &[]),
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
            Kind::Comparison(validator, ..) | Kind::Equality(validator, ..) => validator,
            Kind::Range => Validator::Range,
            Kind::Choice => Validator::Choice,
            Kind::Count => Validator::Count,
            Kind::Type => Validator::Type,
            Kind::Regex => Validator::Regex,
            Kind::IsTrue => Validator::IsTrue,
            Kind::IsFalse => Validator::IsFalse,
            Kind::IsNull => Validator::IsNull,
            Kind::Uuid => Validator::Uuid,
            Kind::Ulid => Validator::Ulid,
            Kind::Url => Validator::Url,
            Kind::Date => Validator::Date,
            Kind::Json => Validator::Json,
            Kind::Ip => Validator::Ip,
            Kind::All => Validator::All,
            Kind::Collection => Validator::Collection,
            Kind::Unique => Validator::Unique,
            Kind::Blank => Validator::Blank,
            Kind::Time => Validator::Time,
            Kind::DateTime => Validator::DateTime,
            Kind::Luhn => Validator::Luhn,
            Kind::Iban => Validator::Iban,
            Kind::Bic => Validator::Bic,
            Kind::Isbn => Validator::Isbn,
            Kind::Hostname => Validator::Hostname,
            Kind::MacAddress => Validator::MacAddress,
            Kind::CardScheme => Validator::CardScheme,
            Kind::Cidr => Validator::Cidr,
            Kind::DivisibleBy => Validator::DivisibleBy,
            Kind::Country => Validator::Country,
            Kind::Currency => Validator::Currency,
            Kind::Language => Validator::Language,
            Kind::Locale => Validator::Locale,
            Kind::Timezone => Validator::Timezone,
            Kind::Sequentially => Validator::Sequentially,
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

/// The type of a value that PHP compares without any code or warning.
fn scalar(value: &Zval) -> Option<DataType> {
    match value.get_type() {
        DataType::True | DataType::False => Some(DataType::Bool),
        DataType::Double if value.double()?.is_nan() => None,
        kind @ (DataType::Long | DataType::Double | DataType::String) => Some(kind),
        _ => None,
    }
}

/// Whether the text is an address without any space or leading zero.
fn is_address<T: std::str::FromStr>(text: &[u8]) -> bool {
    std::str::from_utf8(text).is_ok_and(|text| text.parse::<T>().is_ok())
}

/// Whether an IP address has this version. None leaves it to PHP.
fn address(text: &[u8], version: &Zval) -> Option<bool> {
    let (short, long) = match version.zend_str()?.as_bytes() {
        b"4" => (true, false),
        b"6" => (false, true),
        b"all" => (true, true),
        _ => return None,
    };
    if !text.contains(&b':') {
        Some(short && is_address::<Ipv4Addr>(text))
    } else if !long {
        Some(false)
    } else {
        // PHP does not accept exactly the same texts.
        (!text.contains(&b'.') && is_address::<Ipv6Addr>(text)).then_some(true)
    }
}

/// `filter_var()`, which runs no PHP code.
fn filter(value: &Zval, filter: i64, flags: i64) -> Option<bool> {
    let result = Function::try_from_function("filter_var")?
        .try_call(vec![value, &filter, &flags])
        .ok()?;
    Some(result.is_string())
}

fn coded(result: Result<(), &'static str>) -> Check {
    result.map_or_else(|code| Check::Failed(Reason::Value(code)), |()| Check::Valid)
}

/// A value that UniqueValidator identifies by its type and its content.
#[derive(PartialEq, Eq, Hash)]
enum Item<'a> {
    Null,
    Flag(bool),
    Integer(i64),
    Text(&'a [u8]),
}

impl<'a> Item<'a> {
    fn new(value: &'a Zval) -> Option<Self> {
        match value.get_type() {
            DataType::Null => Some(Self::Null),
            DataType::True | DataType::False => value.bool().map(Self::Flag),
            DataType::Long => value.long().map(Self::Integer),
            DataType::String => value.zend_str().map(|text| Self::Text(text.as_bytes())),
            _ => None,
        }
    }
}

fn is_text(value: &Zval, text: &[u8]) -> bool {
    value
        .zend_str()
        .is_some_and(|value| value.as_bytes() == text)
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

impl<const PART: bool> Proof<'_, PART> {
    /// Whether PHP has already called these functions. If not, it also has to
    /// validate this value, so do not read a long text before.
    fn has_called(&mut self, functions: u64, text: &[u8]) -> bool {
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
                    Reason::Value("c1051bb4-d103-4f74-8988-acbcafc7fdc3"),
                )
            }
            Kind::NotNull => Check::new(
                !absent,
                Reason::Value("ad32d13f-c3d4-423b-909a-857b961eb720"),
            ),
            Kind::Sequentially => Check::Composite(Parts::Steps),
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
                if !self.forgets_pattern_error() {
                    return None;
                }
                Check::new(
                    email(text, without_domain),
                    Reason::Value("bd79c0ab-ddba-46cc-a703-a7a4b08de310"),
                )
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
            Kind::Equality(_, identical, expected, code) => {
                let limit = field(0);
                if !field(1).is_null() {
                    return None;
                }
                let (kind, other) = (scalar(value)?, scalar(limit)?);
                let same = if identical && kind != other {
                    false
                } else if identical && value.is_string() {
                    is_text(limit, value.zend_str()?.as_bytes())
                } else {
                    // SAFETY: These values are no objects, so this runs no PHP code.
                    unsafe { symfony_zend_compare(value, limit) == 0 }
                };
                Check::new(same == expected, Reason::Comparison(code))
            }
            Kind::IsTrue => Check::new(
                value.bool() == Some(true) || value.long() == Some(1) || is_text(value, b"1"),
                Reason::Value("2beabf1c-54c0-4882-a928-05249b26e23b"),
            ),
            Kind::IsFalse => Check::new(
                value.bool() == Some(false) || value.long() == Some(0) || is_text(value, b"0"),
                Reason::Value("d53a91b0-def3-426a-83d7-269da7ab4200"),
            ),
            Kind::IsNull => Check::Failed(Reason::Value("60d2f30b-8cfa-4372-b155-9656634de120")),
            Kind::Uuid => {
                let text = value.zend_str()?.as_bytes();
                if !field(2).is_null() {
                    return None;
                }
                let strict = field(1).bool()?;
                let digits = if strict {
                    text
                } else {
                    self.functions |= FOR_UUID_LOOSE;
                    loose_uuid(text)
                };
                match digits.first() {
                    None if text.is_empty() => return Some(Check::Valid),
                    // PHP does not call the same functions.
                    None | Some(b'-') => return None,
                    Some(_) => self.functions |= FOR_UUID,
                }
                self.uuid(digits, strict, field(0))?
            }
            Kind::Ulid => {
                let text = value.zend_str()?.as_bytes();
                if text.is_empty() {
                    return Some(Check::Valid);
                }
                let format = field(0).zend_str()?.as_bytes();
                let (size, others): (_, &[u8]) = match format {
                    b"base32" => (26, b"ILOUilou"),
                    b"base58" => (22, b"0IOl"),
                    b"rfc4122" => (36, b""),
                    _ => return None,
                };
                if text.len() != size {
                    return Some(Check::Failed(Reason::Ulid(if text.len() < size {
                        "7b44804e-37d5-4df4-9bdd-b738d4a45bb4"
                    } else {
                        "9608249f-6da1-4d53-889e-9864b58c4d37"
                    })));
                }
                self.functions |= FOR_ULID;
                let digit = |byte: u8| match others {
                    b"" => byte.is_ascii_hexdigit() || byte == b'-',
                    _ => byte.is_ascii_alphanumeric() && !others.contains(&byte),
                };
                if !text.iter().all(|&byte| digit(byte)) {
                    return Some(Check::Failed(Reason::Ulid(
                        "e4155739-5135-4258-9c81-ae7b44b5311e",
                    )));
                }
                match size {
                    26 => Check::new(
                        text[0] <= b'7',
                        Reason::Ulid("df8cfb9a-ce6d-4a69-ae5a-eea7ab6f278b"),
                    ),
                    36 => {
                        self.functions |= FOR_ULID_PATTERN;
                        if !self.forgets_pattern_error() {
                            return None;
                        }
                        let hyphens = text.iter().enumerate();
                        Check::new(
                            hyphens
                                .map(|(index, &byte)| {
                                    (byte == b'-', matches!(index, 8 | 13 | 18 | 23))
                                })
                                .all(|(hyphen, expected)| hyphen == expected),
                            Reason::Ulid("34d5cdd7-5aac-4ba0-b9a2-b45e0bab3e2e"),
                        )
                    }
                    _ => Check::Valid,
                }
            }
            Kind::Url => {
                let text = value.zend_str()?.as_bytes();
                if text.is_empty() {
                    return Some(Check::Valid);
                }
                if !field(3).is_null() {
                    return None;
                }
                self.functions |= FOR_URL;
                let (relative, protocols) = (field(1).bool()?, field(0).array()?);
                if relative {
                    self.functions |= FOR_URL_RELATIVE;
                }
                let any = packed(protocols)
                    .is_some_and(|names| names.len() == 1 && is_text(names[0].dereference(), b"*"));
                let plain = |name: &Zval| {
                    name.zend_str()
                        .is_some_and(|name| is_plain(name.as_bytes()))
                };
                if !any {
                    self.functions |= FOR_URL_LIST;
                    if protocols.is_empty()
                        || !visit(protocols, |name| plain(name.value.dereference()))
                    {
                        return None;
                    }
                }
                let accepts = |protocol: &[u8]| {
                    if any {
                        return protocol.first().is_some_and(u8::is_ascii_alphabetic)
                            && protocol
                                .iter()
                                .all(|byte| byte.is_ascii_alphanumeric() || b"+.-".contains(byte));
                    }
                    !visit(protocols, |name| {
                        !name
                            .value
                            .dereference()
                            .zend_str()
                            .is_some_and(|name| name.as_bytes().eq_ignore_ascii_case(protocol))
                    })
                };
                let found = url(text, relative, accepts)?;
                if !self.forgets_pattern_error() {
                    return None;
                }
                let (host, certain) = match found {
                    Url::Invalid => {
                        return Some(Check::Failed(Reason::Value(
                            "57c2f299-1154-4870-89bb-ef3b1f5ad229",
                        )));
                    }
                    Url::Valid(host, certain) => (host, certain),
                };
                if !field(2).bool()? {
                    return Some(Check::Valid);
                }
                if !certain {
                    return None;
                }
                self.functions |= FOR_URL_HOST;
                if !host.contains(&b'.') {
                    return Some(Check::Failed(Reason::Host));
                }
                self.functions |= FOR_URL_IP;
                Check::new(!is_address::<Ipv4Addr>(host), Reason::Host)
            }
            Kind::Date => {
                let text = value.zend_str()?.as_bytes();
                if text.is_empty() {
                    return Some(Check::Valid);
                }
                self.functions |= FOR_DATE;
                if !self.forgets_pattern_error() {
                    return None;
                }
                let Some(valid) = date(text) else {
                    return Some(Check::Failed(Reason::Value(
                        "69819696-02ac-4a99-9ff0-14e127c4d1bc",
                    )));
                };
                self.functions |= FOR_DAY;
                Check::new(valid, Reason::Value("3c184ce5-b31d-4de7-8b76-326da7b2be93"))
            }
            Kind::Json => {
                let text = value.zend_str()?.as_bytes();
                if text.is_empty() {
                    return Some(Check::Valid);
                }
                if text.len() > JSON {
                    return None;
                }
                self.functions |= FOR_JSON;
                Check::Failed(Reason::Undecided(false))
            }
            Kind::Ip => {
                let text = value.zend_str()?.as_bytes();
                if !field(1).is_null() {
                    return None;
                }
                if text.is_empty() {
                    return Some(Check::Valid);
                }
                self.functions |= FOR_IP;
                let valid = address(text, field(0))?;
                Check::new(valid, Reason::Value("b1b427ae-9f6f-41b0-aa9b-84511fbb3c5b"))
            }
            Kind::All => Check::Composite(Parts::Items),
            Kind::Collection => Check::Composite(Parts::Fields(field(0).bool()?, field(1).bool()?)),
            Kind::Unique => {
                let values = value.array()?;
                if !field(0).array()?.is_empty()
                    || !field(1).is_null()
                    || !field(2).is_null()
                    || !field(3).bool()?
                {
                    return None;
                }
                if !values.is_empty() {
                    self.functions |= FOR_UNIQUE;
                }
                // A late refusal would waste the comparison of a long list.
                if !visit(values, |entry| {
                    Item::new(entry.value.dereference()).is_some()
                }) {
                    return None;
                }
                let mut seen = HashSet::with_capacity(values.len());
                let mut duplicate = Some(std::ptr::null());
                visit(values, |entry| {
                    let item = entry.value.dereference();
                    duplicate = Item::new(item).map(|key| match seen.insert(key) {
                        true => std::ptr::null(),
                        false => item,
                    });
                    duplicate.is_some_and(<*const Zval>::is_null)
                });
                let duplicate: *const Zval = duplicate?;
                Check::new(duplicate.is_null(), Reason::Duplicate(duplicate))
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
            _ => return self.format(constraint, value),
        })
    }

    /// The less common constraints, which most often only accept a text. They stay out of the function that
    /// checks the most common ones, which would save more registers.
    #[inline(never)]
    fn format(&mut self, constraint: &ZendObject, value: &Zval) -> Option<Check> {
        // A parameter would make the caller copy it for every constraint.
        let known = Known::find(self.known, constraint)?;
        // SAFETY: As in `check()`.
        let field = |index: usize| unsafe { slot(constraint, known.offsets[index]) };
        match known.kind {
            Kind::Blank => {
                return Some(Check::new(
                    is_text(value, b""),
                    Reason::Value("183ad2de-533d-4796-a439-6d3c3852b549"),
                ));
            }
            // An integer without rest is the only certain division.
            Kind::DivisibleBy => {
                let (number, limit) = (value.long()?, field(0).long()?);
                if !field(1).is_null() {
                    return None;
                }
                self.functions |= FOR_DIVISIBLE;
                let (number, limit) = (number.checked_abs()?, limit.checked_abs()?);
                return Some(Check::new(
                    limit != 0 && number % limit == 0,
                    Reason::Comparison("6d99d6c3-1464-4ccf-bdc7-14d083cf455c"),
                ));
            }
            _ => (),
        }
        let text = value.zend_str()?.as_bytes();
        if text.is_empty() {
            return Some(Check::Valid);
        }
        let exists = |found: Option<bool>, code| Some(Check::new(found?, Reason::Value(code)));
        let countries =
            |long: bool, text: &[u8]| listed_code(List::Countries(long, user_assigned()?), text);
        Some(match known.kind {
            Kind::Time => {
                self.functions |= FOR_TIME;
                if !self.forgets_pattern_error() {
                    return None;
                }
                coded(match formats::time(text, field(0).bool()?) {
                    None => Err("9d27b2bb-f755-4fbf-b725-39b1edbdebdf"),
                    Some(false) => Err("8532f9e1-84b2-4d67-8989-0818bc38533b"),
                    Some(true) => Ok(()),
                })
            }
            Kind::DateTime => {
                self.functions |= FOR_DATETIME;
                Check::Failed(Reason::Undecided(false))
            }
            Kind::Luhn => {
                self.functions |= FOR_LUHN;
                coded(formats::luhn(text))
            }
            Kind::Iban => {
                self.functions |= FOR_IBAN;
                let (result, pattern) = formats::iban(text)?;
                if pattern && !self.forgets_pattern_error() {
                    return None;
                }
                coded(result)
            }
            Kind::Bic => {
                if !field(1).is_null() || !field(2).is_null() {
                    return None;
                }
                self.functions |= FOR_BIC;
                let mode = field(0).zend_str()?.as_bytes();
                coded(formats::bic(text, mode, |country| {
                    countries(false, country)
                })?)
            }
            Kind::Isbn => {
                self.functions |= FOR_ISBN;
                let kind = match field(0) {
                    kind if kind.is_null() => None,
                    kind => Some(kind.zend_str()?.as_bytes()),
                };
                let message = match kind {
                    _ if !field(1).is_null() => "message",
                    Some(b"isbn10") => "isbn10Message",
                    Some(b"isbn13") => "isbn13Message",
                    _ => "bothIsbnMessage",
                };
                match formats::isbn(text, kind) {
                    Ok(()) => Check::Valid,
                    Err(code) => Check::Failed(Reason::Message(message, code)),
                }
            }
            Kind::Hostname => {
                self.functions |= FOR_HOSTNAME;
                let last = text.rsplit(|&byte| byte == b'.').next()?;
                let reserved: [&[u8]; 4] = [b"example", b"invalid", b"localhost", b"test"];
                let valid = filter(value, FILTER_DOMAIN, FILTER_HOSTNAME)?
                    && (!field(0).bool()? || text.contains(&b'.') && !reserved.contains(&last));
                Check::new(valid, Reason::Value("7057ffdb-0af4-4f7e-bd5e-e9acfa6d7a2d"))
            }
            Kind::MacAddress => {
                if !field(1).is_null() {
                    return None;
                }
                self.functions |= FOR_MAC;
                let valid = filter(value, FILTER_MAC, 0)?
                    && formats::mac(text, field(0).zend_str()?.as_bytes())?;
                Check::new(valid, Reason::Value("a183fbff-6968-43b4-82a2-cc5cf7150036"))
            }
            Kind::CardScheme => {
                self.functions |= FOR_CARD;
                if !text.iter().all(u8::is_ascii_digit) {
                    // PHP also accepts other notations.
                    return (!text.iter().any(u8::is_ascii_digit)).then_some(Check::Failed(
                        Reason::Value("a2ad9231-e827-485f-8a1e-ef4d9a6d5c2e"),
                    ));
                }
                let schemes = field(0);
                let schemes = match schemes.array() {
                    Some(schemes) => packed(schemes)?,
                    None => std::slice::from_ref(schemes),
                };
                let mut valid = false;
                for scheme in schemes {
                    valid |= formats::card(text, scheme.dereference().zend_str()?.as_bytes())?;
                }
                if schemes.is_empty() || !self.forgets_pattern_error() {
                    return None;
                }
                Check::new(valid, Reason::Value("a8faedbf-1c2f-4695-8d22-55783be8efed"))
            }
            Kind::Cidr => {
                if !field(1).is_null() {
                    return None;
                }
                self.functions |= FOR_CIDR;
                let wrong = Check::Failed(Reason::Plain("5649e53a-5afb-47c5-a360-ffbab3be8567"));
                let Some(slash) = text.iter().position(|&byte| byte == b'/') else {
                    return Some(wrong);
                };
                let (ip, mask) = (&text[..slash], &text[slash + 1..]);
                if ip.is_empty() || mask.is_empty() || !mask.iter().all(u8::is_ascii_digit) {
                    return Some(wrong);
                }
                if !address(ip, field(0))? {
                    return Some(wrong);
                }
                let mask: i64 = std::str::from_utf8(mask).ok()?.parse().ok()?;
                let (min, mut max) = (field(2).long()?, field(3).long()?);
                if !ip.contains(&b':') {
                    max = max.min(32);
                }
                Check::new((min..=max).contains(&mask), Reason::Mask(max))
            }
            Kind::Country => exists(
                countries(field(0).bool()?, text),
                "8f900c12-61bd-455d-9398-996cd040f7f0",
            )?,
            Kind::Currency => exists(
                listed_code(List::Currencies, text),
                "69945ac1-2db4-405f-bec7-d2772f73df52",
            )?,
            Kind::Language => {
                let names = if field(0).bool()? {
                    Names::LongLanguages
                } else {
                    Names::Languages
                };
                exists(named(names, text), "ee65fec4-9a20-4202-9f39-ca558cd7bdf7")?
            }
            Kind::Locale => {
                let code = "a0af4293-1f1a-4a1c-a328-979cba6182a2";
                if !field(0).bool()? {
                    return exists(named(Names::Locales, text), code);
                }
                self.functions |= FOR_LOCALE;
                let plain = |byte: &u8| byte.is_ascii_alphanumeric() || b"_-".contains(byte);
                // PHP also accepts a codeset and a modifier.
                if !text.iter().all(plain) || !self.forgets_pattern_error() {
                    return None;
                }
                let locale = canonicalize(std::str::from_utf8(text).ok()?)?;
                exists(named(Names::Locales, locale.zend_str()?.as_bytes()), code)?
            }
            Kind::Timezone => {
                if field(2).bool()? {
                    return None;
                }
                self.functions |= FOR_ZONE;
                let (zone, country) = (field(0).long()?, field(1));
                let code = match (country.str(), zone) {
                    (Some("" | "0"), _) => return None,
                    (Some(_), _) => "c4a22222-dc92-4fc0-abb0-d95b268c7d0b",
                    (None, ALL_ZONES) => "5ce113e6-5e64-4ea2-90fe-d2233956db13",
                    _ => "b57767b1-36c0-40ac-a3d7-629420c775b8",
                };
                exists(listed_code(List::Zones(zone, country.string()), text), code)?
            }
            _ => return None,
        })
    }

    /// PHP calls the initializers before it applies a pattern.
    fn forgets_pattern_error(&self) -> bool {
        if self.visited.is_some() {
            can_forget_pattern_error()
        } else {
            forget_pattern_error()
        }
    }

    /// The errors of a text that is not empty, in the order of PHP.
    fn uuid(&mut self, text: &[u8], strict: bool, versions: &Zval) -> Option<Check> {
        if let Some(code) = uuid(text, strict) {
            return Some(Check::Failed(Reason::Value(code)));
        }
        if !strict {
            return Some(Check::Valid);
        }
        self.functions |= FOR_UUID_VARIANT;
        let versions = packed(versions.array()?)?;
        let version = char::from(text[14]).to_digit(10).map(i64::from);
        let mut known = false;
        for allowed in versions {
            known |= Some(allowed.dereference().long()?) == version;
        }
        let failed = |failed: bool, code| failed.then_some(code);
        let errors = [
            failed(text.len() > 36, "494897dd-36f8-4d31-8923-71a8d5f3000d"),
            failed(
                !known,
                // Uuid::TIME_BASED_VERSIONS
                if versions
                    .iter()
                    .map(|version| version.dereference().long())
                    .eq([Some(1), Some(6), Some(7)])
                {
                    "484081ca-6fbd-11ed-ade8-a3bdfd0fcf2f"
                } else {
                    "21ba13b4-b185-4882-ac6f-d147355987eb"
                },
            ),
            failed(
                !matches!(text[19], b'8' | b'9' | b'a' | b'b' | b'A' | b'B'),
                "164ef693-2b9d-46de-ad7f-836201f0c2db",
            ),
        ];
        Some(if errors.iter().all(Option::is_none) {
            Check::Valid
        } else {
            Check::Several(errors)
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
