//! The constraints of Symfony's Validator, with its messages and codes.

use serde::{Serialize, Serializer};
use symfony_shared::is_email;

use crate::json::{Precision, float};

/// What a constraint sees of a property.
#[derive(Clone, Copy, Debug)]
pub enum Subject<'a> {
    Null,
    Bool(bool),
    Integer(i64),
    Float(f64),
    Text(&'a str),
    /// A list and its number of elements.
    List(usize),
    Object,
}

impl From<i64> for Subject<'_> {
    fn from(value: i64) -> Self {
        Self::Integer(value)
    }
}

impl From<f64> for Subject<'_> {
    fn from(value: f64) -> Self {
        Self::Float(value)
    }
}

impl<'a> From<&'a str> for Subject<'a> {
    fn from(value: &'a str) -> Self {
        Self::Text(value)
    }
}

impl Subject<'_> {
    /// `ConstraintValidator::formatValue()`
    pub fn format(self) -> String {
        match self {
            Self::Null => "null".into(),
            Self::Bool(value) => value.to_string(),
            Self::Integer(value) => value.to_string(),
            Self::Float(value) if value.is_nan() => "NAN".into(),
            Self::Float(value) if value.is_infinite() => {
                if value > 0.0 { "INF" } else { "-INF" }.into()
            }
            Self::Float(value) => float(value, Precision::Text, 'E'),
            Self::Text(value) => format!("\"{value}\""),
            Self::List(_) => "array".into(),
            Self::Object => "object".into(),
        }
    }

    fn number(self) -> Option<f64> {
        match self {
            Self::Integer(value) => Some(value as f64),
            Self::Float(value) => Some(value),
            _ => None,
        }
    }

    /// Compare two numbers as PHP does.
    fn is_less(self, other: Self) -> bool {
        match (self, other) {
            (Self::Integer(left), Self::Integer(right)) => left < right,
            _ => self.number() < other.number(),
        }
    }
}

/// The value of a parameter of a message.
#[derive(Clone, Debug, PartialEq)]
pub enum Parameter {
    Text(String),
    Number(usize),
}

impl From<String> for Parameter {
    fn from(value: String) -> Self {
        Self::Text(value)
    }
}

impl From<&str> for Parameter {
    fn from(value: &str) -> Self {
        Self::Text(value.into())
    }
}

impl From<usize> for Parameter {
    fn from(value: usize) -> Self {
        Self::Number(value)
    }
}

impl Serialize for Parameter {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        match self {
            Self::Text(value) => serializer.serialize_str(value),
            Self::Number(value) => serializer.serialize_u64(*value as u64),
        }
    }
}

/// A value that a constraint, or the type of its property, refuses.
#[derive(Clone, Debug, PartialEq)]
pub struct Violation {
    pub property_path: String,
    /// The message, with the names of its parameters.
    pub template: &'static str,
    pub parameters: Vec<(&'static str, Parameter)>,
    pub code: Option<&'static str>,
    /// The number that chooses between the two messages around "|".
    pub plural: Option<usize>,
}

impl Violation {
    pub fn message(&self) -> String {
        let template = match (self.plural, self.template.split_once('|')) {
            (Some(1), Some((one, _))) => one,
            (Some(_), Some((_, many))) => many,
            _ => self.template,
        };
        let mut message = template.to_owned();
        for (name, value) in &self.parameters {
            if message.contains(name) {
                let value = match value {
                    Parameter::Text(value) => value,
                    Parameter::Number(value) => &value.to_string(),
                };
                message = message.replace(name, value);
            }
        }
        message
    }
}

/// The size of the violations after which a list is not read further. With the
/// "memory_limit" of 128 MiB, Symfony fails before it.
const VIOLATIONS: usize = 1024 * 1024;

/// Whether a list has too many violations to look for others: a small request
/// could take all the memory. They have about the same size in a list.
pub(crate) fn is_full(violations: &[Violation]) -> bool {
    let last = violations.last();
    last.is_some_and(|last| violations.len() * (64 + last.property_path.len()) > VIOLATIONS)
}

/// The place of a value in the payload. Its text is only written for an error.
#[derive(Clone, Copy)]
pub enum Path<'a> {
    Root,
    Property(&'a Path<'a>, &'static str),
    Index(&'a Path<'a>, usize),
    Key(&'a Path<'a>, &'a str),
}

impl Path<'_> {
    fn write(&self, output: &mut String) {
        match self {
            Self::Root => {}
            Self::Property(parent, name) => {
                parent.write(output);
                if !output.is_empty() {
                    output.push('.');
                }
                output.push_str(name);
            }
            Self::Index(parent, index) => Path::Key(parent, &index.to_string()).write(output),
            Self::Key(parent, key) => {
                parent.write(output);
                output.push('[');
                output.push_str(key);
                output.push(']');
            }
        }
    }
}

impl std::fmt::Display for Path<'_> {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        let mut output = String::new();
        self.write(&mut output);
        formatter.write_str(&output)
    }
}

/// Where a constraint adds its violations.
pub struct Context<'a> {
    pub(crate) path: Path<'a>,
    pub(crate) violations: &'a mut Vec<Violation>,
}

impl Context<'_> {
    pub fn add(
        &mut self,
        template: &'static str,
        code: &'static str,
        parameters: Vec<(&'static str, Parameter)>,
    ) {
        self.violations.push(Violation {
            property_path: self.path.to_string(),
            template,
            parameters,
            code: Some(code),
            plural: None,
        });
    }

    fn add_plural(
        &mut self,
        template: &'static str,
        code: &'static str,
        parameters: Vec<(&'static str, Parameter)>,
        limit: usize,
    ) {
        self.add(template, code, parameters);
        if let Some(violation) = self.violations.last_mut() {
            violation.plural = Some(limit);
        }
    }
}

/// A rule of a property. Implement it to add your own.
///
/// # Panics
///
/// As in Symfony, a constraint fails on a type that it does not support.
pub trait Constraint {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>);

    /// Whether the objects in this property are validated too.
    fn cascades(&self) -> bool {
        false
    }
}

fn unsupported(constraint: &str, value: Subject<'_>) -> ! {
    panic!("The constraint {constraint} does not support {value:?}.")
}

/// Validate the object, or each object of the list, that the property contains.
pub struct Valid;

impl Constraint for Valid {
    fn validate(&self, _: Subject<'_>, _: &mut Context<'_>) {}

    fn cascades(&self) -> bool {
        true
    }
}

pub struct NotBlank;

impl Constraint for NotBlank {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>) {
        if matches!(
            value,
            Subject::Null | Subject::Bool(false) | Subject::Text("") | Subject::List(0)
        ) {
            context.add(
                "This value should not be blank.",
                "c1051bb4-d103-4f74-8988-acbcafc7fdc3",
                vec![("{{ value }}", value.format().into())],
            );
        }
    }
}

pub struct Email;

impl Constraint for Email {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>) {
        match value {
            Subject::Null | Subject::Text("") => {}
            Subject::Text(text) => {
                if !is_email(text) {
                    context.add(
                        "This value is not a valid email address.",
                        "bd79c0ab-ddba-46cc-a703-a7a4b08de310",
                        vec![("{{ value }}", value.format().into())],
                    );
                }
            }
            _ => unsupported("Email", value),
        }
    }
}

/// The limits of `Length` and of `Count`.
#[derive(Clone, Copy)]
struct Limits {
    min: Option<usize>,
    max: Option<usize>,
}

impl Limits {
    const fn new(min: Option<usize>, max: Option<usize>) -> Self {
        Self { min, max }
    }

    fn exact(self) -> bool {
        self.min == self.max
    }
}

macro_rules! limited {
    ($name:ident) => {
        impl $name {
            pub const fn min(min: usize) -> Self {
                Self(Limits::new(Some(min), None))
            }

            pub const fn max(max: usize) -> Self {
                Self(Limits::new(None, Some(max)))
            }

            pub const fn between(min: usize, max: usize) -> Self {
                Self(Limits::new(Some(min), Some(max)))
            }

            pub const fn exactly(length: usize) -> Self {
                Self::between(length, length)
            }
        }
    };
}

/// The number of characters of a text.
pub struct Length(Limits);

limited!(Length);

impl Constraint for Length {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>) {
        let text = match value {
            Subject::Null => return,
            Subject::Text(text) => text,
            _ => unsupported("Length", value),
        };
        let Limits { min, max } = self.0;
        let length = text.chars().count();
        let (template, code, other, limit, name) = match (min, max) {
            (_, Some(max)) if length > max => (
                "This value is too long. It should have {{ limit }} character or less.|This value is too long. It should have {{ limit }} characters or less.",
                "d94b19cc-114f-4f44-9cc4-4138e80a87b9",
                min.map(|min| ("{{ min }}", min.into())),
                max,
                "{{ max }}",
            ),
            (Some(min), _) if length < min => (
                "This value is too short. It should have {{ limit }} character or more.|This value is too short. It should have {{ limit }} characters or more.",
                "9ff3fdc4-b214-49db-8718-39c315e33d45",
                max.map(|max| ("{{ max }}", max.into())),
                min,
                "{{ min }}",
            ),
            _ => return,
        };
        let (template, code) = if self.0.exact() {
            (
                "This value should have exactly {{ limit }} character.|This value should have exactly {{ limit }} characters.",
                "4b6f5c76-22b4-409d-af16-fbe823ba9332",
            )
        } else {
            (template, code)
        };
        let mut parameters = Vec::from_iter(other);
        parameters.extend([
            ("{{ value }}", value.format().into()),
            ("{{ limit }}", limit.into()),
            (name, limit.into()),
            ("{{ value_length }}", length.into()),
        ]);
        context.add_plural(template, code, parameters, limit);
    }
}

/// The number of elements of a list.
pub struct Count(Limits);

limited!(Count);

impl Constraint for Count {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>) {
        let count = match value {
            Subject::Null => return,
            Subject::List(count) => count,
            _ => unsupported("Count", value),
        };
        let (template, code, limit) = match (self.0.min, self.0.max) {
            (_, Some(max)) if count > max => (
                "This collection should contain {{ limit }} element or less.|This collection should contain {{ limit }} elements or less.",
                "756b1212-697c-468d-a9ad-50dd783bb169",
                max,
            ),
            (Some(min), _) if count < min => (
                "This collection should contain {{ limit }} element or more.|This collection should contain {{ limit }} elements or more.",
                "bef8e338-6ae5-4caf-b8e2-50e7b0579e69",
                min,
            ),
            _ => return,
        };
        let (template, code) = if self.0.exact() {
            (
                "This collection should contain exactly {{ limit }} element.|This collection should contain exactly {{ limit }} elements.",
                "9fe5d43f-3784-4ece-a0e1-473fc02dadbc",
            )
        } else {
            (template, code)
        };
        let parameters = vec![("{{ count }}", count.into()), ("{{ limit }}", limit.into())];
        context.add_plural(template, code, parameters, limit);
    }
}

/// A number above zero.
pub struct Positive;

impl Constraint for Positive {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>) {
        match value {
            Subject::Null => {}
            Subject::Integer(_) | Subject::Float(_) => {
                if !Subject::Integer(0).is_less(value) {
                    context.add(
                        "This value should be positive.",
                        "778b7ae0-84d3-481a-9dec-35fdb64b1d78",
                        vec![
                            ("{{ value }}", value.format().into()),
                            ("{{ compared_value }}", "0".into()),
                            ("{{ compared_value_type }}", "int".into()),
                        ],
                    );
                }
            }
            _ => unsupported("Positive", value),
        }
    }
}

/// A number between two others, which are accepted.
pub struct Range {
    min: Subject<'static>,
    max: Subject<'static>,
}

impl Range {
    pub fn between<T: Into<Subject<'static>>>(min: T, max: T) -> Self {
        Self {
            min: min.into(),
            max: max.into(),
        }
    }
}

impl Constraint for Range {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>) {
        match value {
            Subject::Null => {}
            Subject::Integer(_) | Subject::Float(_) => {
                if value.is_less(self.min) || self.max.is_less(value) {
                    context.add(
                        "This value should be between {{ min }} and {{ max }}.",
                        "04b91c99-a946-4221-afc5-e65ebac401eb",
                        vec![
                            ("{{ value }}", value.format().into()),
                            ("{{ min }}", self.min.format().into()),
                            ("{{ max }}", self.max.format().into()),
                        ],
                    );
                }
            }
            _ => unsupported("Range", value),
        }
    }
}

/// One of these texts or integers.
pub struct Choice<T: 'static>(pub &'static [T]);

impl<T: Copy + Into<Subject<'static>>> Constraint for Choice<T> {
    fn validate(&self, value: Subject<'_>, context: &mut Context<'_>) {
        let mut choices = self.0.iter().map(|choice| (*choice).into());
        let accepted = match value {
            Subject::Null => return,
            Subject::Text(text) => choices.any(|c| matches!(c, Subject::Text(c) if c == text)),
            Subject::Integer(n) => choices.any(|c| matches!(c, Subject::Integer(c) if c == n)),
            _ => unsupported("Choice", value),
        };
        if !accepted {
            let choices = self.0.iter().map(|choice| (*choice).into().format());
            context.add(
                "The value you selected is not a valid choice.",
                "8e179f1b-97aa-4560-a02f-2a8b42e49df7",
                vec![
                    ("{{ value }}", value.format().into()),
                    (
                        "{{ choices }}",
                        choices.collect::<Vec<_>>().join(", ").into(),
                    ),
                ],
            );
        }
    }
}
