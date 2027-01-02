//! The constraints that compare a value with a limit.

use std::cmp::Ordering;

use super::{Constraint, Context, Number, Subject};
use crate::date::DateTimeImmutable;
use crate::payload::BLANK;

/// The limit of a comparison: a number for a number, and a text for a text or a date.
pub trait Limit {
    type Stored;

    fn store(self) -> Self::Stored;
}

macro_rules! limits {
    ($($given:ty => $stored:ty),*) => {$(
        impl Limit for $given {
            type Stored = $stored;

            fn store(self) -> $stored {
                self.into()
            }
        }
    )*};
}

limits!(i64 => Number, f64 => Number, Number => Number, &'static str => &'static str);

/// A value and a limit of the same type, which a comparison can show.
trait Comparable: Copy {
    /// None if PHP finds no order between them.
    fn order(self, other: Self) -> Option<Ordering>;
    fn show(self) -> String;
    /// `get_debug_type()`
    fn type_name(self) -> &'static str;
}

impl Comparable for Number {
    fn order(self, other: Self) -> Option<Ordering> {
        self.compare(other)
    }

    fn show(self) -> String {
        self.format()
    }

    fn type_name(self) -> &'static str {
        self.name()
    }
}

impl Comparable for &str {
    fn order(self, other: Self) -> Option<Ordering> {
        Some(compare_texts(self, other))
    }

    fn show(self) -> String {
        self.format()
    }

    fn type_name(self) -> &'static str {
        "string"
    }
}

impl Comparable for DateTimeImmutable {
    fn order(self, other: Self) -> Option<Ordering> {
        Some(self.cmp(&other))
    }

    fn show(self) -> String {
        self.pretty()
    }

    fn type_name(self) -> &'static str {
        "DateTimeImmutable"
    }
}

/// `$left <=> $right`: PHP compares two texts that are numbers as numbers.
fn compare_texts(left: &str, right: &str) -> Ordering {
    let as_texts = || left.cmp(right);
    let (Some(first), Some(second)) = (numeric(left), numeric(right)) else {
        return as_texts();
    };
    match (first, second) {
        // Two floats that are equal because they are not exact.
        (Numeric::Large(first, side), Numeric::Large(second, other))
            if side == other && first == second =>
        {
            as_texts()
        }
        (Numeric::Large(_, side), Numeric::Integer(_)) => side,
        (Numeric::Integer(_), Numeric::Large(_, side)) => side.reverse(),
        (Numeric::Integer(first), Numeric::Integer(second)) => first.cmp(&second),
        (first, second) => {
            let (first, second) = (first.float(), second.float());
            if first == second && first.is_infinite() {
                as_texts()
            } else {
                // A text is never NAN.
                first.partial_cmp(&second).unwrap_or(Ordering::Equal)
            }
        }
    }
}

#[derive(Clone, Copy)]
enum Numeric {
    Integer(i64),
    Float(f64),
    /// A number whose integer does not have 64 bits, and whether it is above or
    /// below the other ones.
    Large(f64, Ordering),
}

impl Numeric {
    fn float(self) -> f64 {
        match self {
            Self::Integer(value) => value as f64,
            Self::Float(value) | Self::Large(value, _) => value,
        }
    }
}

/// `is_numeric()`
fn numeric(text: &str) -> Option<Numeric> {
    let text = text.trim_start_matches(BLANK);
    // For PHP, the lowest integer is too large when a blank follows it.
    let blank = text.ends_with(BLANK);
    let text = text.trim_end_matches(BLANK);
    let digits = text.strip_prefix(['+', '-']).unwrap_or(text);
    let end = digits.find(|c: char| !c.is_ascii_digit());
    let integer = &digits[..end.unwrap_or(digits.len())];
    if end.is_none()
        && let Ok(value) = text.parse()
        && !(blank && value == i64::MIN)
    {
        return Some(Numeric::Integer(value));
    }
    // Rust also reads names, such as "inf".
    let known = |byte: u8| byte.is_ascii_digit() || b".eE+-".contains(&byte);
    let float = text
        .bytes()
        .all(known)
        .then(|| text.parse().ok())
        .flatten()?;
    // PHP stops at the 20th digit, before it finds a fraction.
    let large = end.is_none() || integer.trim_start_matches('0').len() >= 20;
    Some(match text.starts_with('-') {
        _ if !large => Numeric::Float(float),
        true => Numeric::Large(float, Ordering::Less),
        false => Numeric::Large(float, Ordering::Greater),
    })
}

/// A date of a constraint: the ones that [`DateTimeImmutable::parse()`] reads,
/// "now", and "today", which is midnight in UTC.
fn date(text: &str) -> Option<DateTimeImmutable> {
    match text {
        "now" => Some(DateTimeImmutable::now()),
        "today" => Some(DateTimeImmutable::now().midnight()),
        _ => DateTimeImmutable::parse_strictly(text),
    }
}

/// # Panics
///
/// If the text is not a date. The constraints look at it when the application
/// starts.
fn limit_date(text: &str) -> DateTimeImmutable {
    date(text).unwrap_or_else(|| panic!("The compared value \"{text}\" is not a date."))
}

fn compare<T: Comparable>(
    value: T,
    limit: T,
    accepts: fn(Option<Ordering>) -> bool,
    (template, code): (&'static str, &'static str),
    context: &mut Context<'_>,
) {
    if !accepts(value.order(limit)) {
        context.add(
            template,
            code,
            vec![
                ("{{ value }}", value.show().into()),
                ("{{ compared_value }}", limit.show().into()),
                ("{{ compared_value_type }}", limit.type_name().into()),
            ],
        );
    }
}

/// The constraints with a limit, for the numbers, the texts and the dates.
macro_rules! comparisons {
    ($($(#[$doc:meta])* $name:ident, $accepts:expr, $template:literal, $code:literal;)*) => {$(
        $(#[$doc])*
        ///
        /// The limit of a date is a text: `2026-01-31`, `2026-01-31T09:30:00+01:00`,
        /// "now" or "today". Another one panics when the application starts.
        pub struct $name<L>(L);

        impl<L> $name<L> {
            pub fn new(limit: impl Limit<Stored = L>) -> Self {
                Self(limit.store())
            }
        }

        impl Constraint<i64> for $name<Number> {
            fn validate(&self, value: Option<&i64>, context: &mut Context<'_>) {
                if let Some(value) = value {
                    compare(Number::Integer(*value), self.0, $accepts, ($template, $code), context);
                }
            }
        }

        impl Constraint<f64> for $name<Number> {
            fn validate(&self, value: Option<&f64>, context: &mut Context<'_>) {
                if let Some(value) = value {
                    compare(Number::Float(*value), self.0, $accepts, ($template, $code), context);
                }
            }
        }

        impl Constraint<str> for $name<&'static str> {
            fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
                if let Some(value) = value {
                    compare(value, self.0, $accepts, ($template, $code), context);
                }
            }
        }

        impl Constraint<DateTimeImmutable> for $name<&'static str> {
            fn validate(&self, value: Option<&DateTimeImmutable>, context: &mut Context<'_>) {
                if let Some(value) = value {
                    compare(*value, limit_date(self.0), $accepts, ($template, $code), context);
                }
            }

            fn prepare(&self) {
                limit_date(self.0);
            }
        }
    )*};
}

// Two values without an order, such as NAN, are only different.
comparisons! {
    /// A value above this one.
    GreaterThan, |order| order.is_some_and(Ordering::is_gt),
        "This value should be greater than {{ compared_value }}.",
        "778b7ae0-84d3-481a-9dec-35fdb64b1d78";
    /// This value, or one above it.
    GreaterThanOrEqual, |order| order.is_some_and(Ordering::is_ge),
        "This value should be greater than or equal to {{ compared_value }}.",
        "ea4e51d1-3342-48bd-87f1-9e672cd90cad";
    /// A value below this one.
    LessThan, |order| order.is_some_and(Ordering::is_lt),
        "This value should be less than {{ compared_value }}.",
        "079d7420-2d13-460c-8756-de810eeb37d2";
    /// This value, or one below it.
    LessThanOrEqual, |order| order.is_some_and(Ordering::is_le),
        "This value should be less than or equal to {{ compared_value }}.",
        "30fbb013-d015-4232-8b3b-8f3be97a7e14";
    /// This value. As in PHP, the text `1.0` is equal to `1`.
    EqualTo, |order| order.is_some_and(Ordering::is_eq),
        "This value should be equal to {{ compared_value }}.",
        "478618a7-95ba-473d-9101-cabd45e49115";
    /// Any other value than this one.
    NotEqualTo, |order| !order.is_some_and(Ordering::is_eq),
        "This value should not be equal to {{ compared_value }}.",
        "aa2e33da-25c8-4d76-8c6c-812f02ea89dd";
}

/// The constraints of a number without a limit to write.
macro_rules! zero {
    ($($(#[$doc:meta])* $name:ident, $accepts:expr, $template:literal, $code:literal;)*) => {$(
        $(#[$doc])*
        pub struct $name;

        impl Constraint<i64> for $name {
            fn validate(&self, value: Option<&i64>, context: &mut Context<'_>) {
                if let Some(value) = value {
                    let zero = Number::Integer(0);
                    compare(Number::Integer(*value), zero, $accepts, ($template, $code), context);
                }
            }
        }

        impl Constraint<f64> for $name {
            fn validate(&self, value: Option<&f64>, context: &mut Context<'_>) {
                if let Some(value) = value {
                    let zero = Number::Integer(0);
                    compare(Number::Float(*value), zero, $accepts, ($template, $code), context);
                }
            }
        }
    )*};
}

zero! {
    /// A number above zero.
    Positive, |order| order.is_some_and(Ordering::is_gt),
        "This value should be positive.",
        "778b7ae0-84d3-481a-9dec-35fdb64b1d78";
    PositiveOrZero, |order| order.is_some_and(Ordering::is_ge),
        "This value should be either positive or zero.",
        "ea4e51d1-3342-48bd-87f1-9e672cd90cad";
    /// A number below zero.
    Negative, |order| order.is_some_and(Ordering::is_lt),
        "This value should be negative.",
        "079d7420-2d13-460c-8756-de810eeb37d2";
    NegativeOrZero, |order| order.is_some_and(Ordering::is_le),
        "This value should be either negative or zero.",
        "30fbb013-d015-4232-8b3b-8f3be97a7e14";
}

/// A number between two others, or a date between two others, which are accepted.
pub struct Range<L> {
    min: L,
    max: L,
}

impl<L> Range<L> {
    pub fn between(min: impl Limit<Stored = L>, max: impl Limit<Stored = L>) -> Self {
        Self {
            min: min.store(),
            max: max.store(),
        }
    }
}

fn range<T: Comparable>(value: T, min: T, max: T, context: &mut Context<'_>) {
    // PHP accepts a value that is not a number.
    let outside = |order: Option<Ordering>| order.is_some_and(Ordering::is_lt);
    if outside(value.order(min)) || outside(max.order(value)) {
        context.add(
            "This value should be between {{ min }} and {{ max }}.",
            "04b91c99-a946-4221-afc5-e65ebac401eb",
            vec![
                ("{{ value }}", value.show().into()),
                ("{{ min }}", min.show().into()),
                ("{{ max }}", max.show().into()),
            ],
        );
    }
}

impl Constraint<i64> for Range<Number> {
    fn validate(&self, value: Option<&i64>, context: &mut Context<'_>) {
        if let Some(value) = value {
            range(Number::Integer(*value), self.min, self.max, context);
        }
    }
}

impl Constraint<f64> for Range<Number> {
    fn validate(&self, value: Option<&f64>, context: &mut Context<'_>) {
        if let Some(value) = value {
            range(Number::Float(*value), self.min, self.max, context);
        }
    }
}

impl Constraint<DateTimeImmutable> for Range<&'static str> {
    fn validate(&self, value: Option<&DateTimeImmutable>, context: &mut Context<'_>) {
        if let Some(value) = value {
            range(*value, limit_date(self.min), limit_date(self.max), context);
        }
    }

    fn prepare(&self) {
        limit_date(self.min);
        limit_date(self.max);
    }
}

/// A multiple of this number.
pub struct DivisibleBy(Number);

impl DivisibleBy {
    pub fn new(divisor: impl Limit<Stored = Number>) -> Self {
        Self(divisor.store())
    }

    fn check(&self, value: Number, context: &mut Context<'_>) {
        if !is_multiple(value, self.0) {
            context.add(
                "This value should be a multiple of {{ compared_value }}.",
                "6d99d6c3-1464-4ccf-bdc7-14d083cf455c",
                vec![
                    ("{{ value }}", value.format().into()),
                    ("{{ compared_value }}", self.0.format().into()),
                    ("{{ compared_value_type }}", self.0.name().into()),
                ],
            );
        }
    }
}

/// `DivisibleByValidator::compareValues()`
fn is_multiple(value: Number, divisor: Number) -> bool {
    // abs(), which gives a float for the lowest integer.
    let absolute = |number| match number {
        Number::Integer(value) => value
            .checked_abs()
            .map_or(Number::Float(-(value as f64)), Number::Integer),
        Number::Float(value) => Number::Float(value.abs()),
    };
    let float = |number| match number {
        Number::Integer(value) => value as f64,
        Number::Float(value) => value,
    };
    // Two numbers with the same 13 first digits are the same one.
    let same = |left: f64, right: f64| format!("{left:.12e}") == format!("{right:.12e}");
    let (value, divisor) = (absolute(value), absolute(divisor));
    if float(divisor) == 0.0 {
        return false;
    }
    if let (Number::Integer(value), Number::Integer(divisor)) = (value, divisor) {
        return value % divisor == 0;
    }
    let (value, divides) = (float(value), float(divisor));
    let remainder = value % divides;
    if remainder == 0.0 {
        return true;
    }
    match divisor {
        Number::Float(divisor) if divisor != f64::INFINITY => {
            let quotient = value / divisor;
            same(quotient, round(quotient))
        }
        _ => same(divides, remainder),
    }
}

/// `round()` of a positive number. PHP 8.5 changes some numbers of 16 digits, which
/// have no fraction.
fn round(number: f64) -> f64 {
    const FIRST: f64 = (1_u64 << 52) as f64;
    if !(FIRST..1e16).contains(&number) {
        number.round()
    } else if number < 2.0 * FIRST && number % 2.0 != 0.0 {
        number
    } else {
        number + 1.0
    }
}

impl Constraint<i64> for DivisibleBy {
    fn validate(&self, value: Option<&i64>, context: &mut Context<'_>) {
        if let Some(value) = value {
            self.check(Number::Integer(*value), context);
        }
    }
}

impl Constraint<f64> for DivisibleBy {
    fn validate(&self, value: Option<&f64>, context: &mut Context<'_>) {
        if let Some(value) = value {
            self.check(Number::Float(*value), context);
        }
    }
}

macro_rules! booleans {
    ($($name:ident, $expected:literal, $template:literal, $code:literal;)*) => {$(
        pub struct $name;

        impl Constraint<bool> for $name {
            fn validate(&self, value: Option<&bool>, context: &mut Context<'_>) {
                if value.is_some_and(|value| *value != $expected) {
                    let value = (!$expected).format().into();
                    context.add($template, $code, vec![("{{ value }}", value)]);
                }
            }
        }
    )*};
}

booleans! {
    IsTrue, true, "This value should be true.", "2beabf1c-54c0-4882-a928-05249b26e23b";
    IsFalse, false, "This value should be false.", "d53a91b0-def3-426a-83d7-269da7ab4200";
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn texts_are_compared_like_php() {
        // php -r 'var_dump($argv[1] <=> $argv[2]);'
        for (left, right, expected) in [
            ("a", "b", Ordering::Less),
            ("10", "9", Ordering::Greater),
            ("10", "9a", Ordering::Less),
            (" 1", "1.0 ", Ordering::Equal),
            ("1e1", "10", Ordering::Equal),
            (".5", "0.5", Ordering::Equal),
            (".", "0", Ordering::Less),
            ("9223372036854775807", "9223372036854775808", Ordering::Less),
            ("9223372036854775808", "9223372036854775809", Ordering::Less),
            (
                "9223372036854775808",
                "9223372036854775808.0",
                Ordering::Equal,
            ),
            ("1e400", "1e500", Ordering::Less),
            ("inf", "1", Ordering::Greater),
        ] {
            assert_eq!(compare_texts(left, right), expected, "{left} {right}");
            assert_eq!(
                compare_texts(right, left),
                expected.reverse(),
                "{right} {left}"
            );
        }
    }

    #[test]
    fn multiples_are_the_ones_of_php() {
        // DivisibleByValidator::compareValues()
        for (value, divisor, expected) in [
            (0.3, 0.1, true),
            (0.35, 0.1, false),
            (4.0, 0.0, false),
            (1e22, 3.0, true),
            (f64::NAN, 0.1, true),
            (1.5, f64::INFINITY, false),
            (9_223_372_036_854_775_808.0, 986.654919, false),
        ] {
            let (value, divisor) = (Number::Float(value), Number::Float(divisor));
            assert_eq!(
                is_multiple(value, divisor),
                expected,
                "{value:?} {divisor:?}"
            );
        }
    }
}
