//! The constraints of Symfony's Validator, with its messages and codes.

use std::cmp::Ordering;
use std::net::Ipv4Addr;
use std::sync::LazyLock;

use serde::{Serialize, Serializer};
use symfony_shared::is_email;

use crate::json::{Precision, float};
use crate::payload::Payload;

mod comparison;
mod composite;
mod text;

pub use comparison::*;
pub use composite::{All, Groups, Key, Unique};
pub use text::{Date, DateTime, Ip, Time};

/// A value that the constraints see.
pub trait Subject {
    /// `ConstraintValidator::formatValue()`
    fn format(&self) -> String {
        "object".into()
    }

    /// Whether `NotBlank` refuses the value.
    fn is_blank(&self) -> bool {
        false
    }

    /// What `Unique` compares.
    fn key(&self) -> Key<'_> {
        Key::Other { object: true }
    }
}

impl Subject for str {
    fn format(&self) -> String {
        format!("\"{self}\"")
    }

    fn is_blank(&self) -> bool {
        self.is_empty()
    }

    fn key(&self) -> Key<'_> {
        Key::Text(self)
    }
}

impl Subject for bool {
    fn format(&self) -> String {
        self.to_string()
    }

    fn is_blank(&self) -> bool {
        !self
    }

    fn key(&self) -> Key<'_> {
        Key::Bool(*self)
    }
}

impl Subject for i64 {
    fn format(&self) -> String {
        self.to_string()
    }

    fn key(&self) -> Key<'_> {
        Key::Integer(*self)
    }
}

impl Subject for f64 {
    fn format(&self) -> String {
        if self.is_nan() {
            "NAN".into()
        } else if self.is_infinite() {
            if *self > 0.0 { "INF" } else { "-INF" }.into()
        } else {
            float(*self, Precision::Text, 'E')
        }
    }

    fn key(&self) -> Key<'_> {
        if self.is_nan() {
            return Key::Other { object: false };
        }
        // The two zeros are equal.
        Key::Float(if *self == 0.0 { 0.0_f64 } else { *self }.to_bits())
    }
}

impl<T: Payload> Subject for [T] {
    fn format(&self) -> String {
        "array".into()
    }

    fn is_blank(&self) -> bool {
        self.is_empty()
    }

    fn key(&self) -> Key<'_> {
        Key::List(self.iter().map(composite::key).collect())
    }
}

/// A limit of a number. PHP compares an integer with a float.
#[derive(Clone, Copy, Debug)]
pub enum Number {
    Integer(i64),
    Float(f64),
}

impl From<i64> for Number {
    fn from(value: i64) -> Self {
        Self::Integer(value)
    }
}

impl From<f64> for Number {
    fn from(value: f64) -> Self {
        Self::Float(value)
    }
}

impl Number {
    fn format(self) -> String {
        match self {
            Self::Integer(value) => value.format(),
            Self::Float(value) => value.format(),
        }
    }

    /// `get_debug_type()`
    fn name(self) -> &'static str {
        match self {
            Self::Integer(_) => "int",
            Self::Float(_) => "float",
        }
    }

    /// None if one of them is not a number.
    fn compare(self, other: Self) -> Option<Ordering> {
        let float = |number| match number {
            Self::Integer(value) => value as f64,
            Self::Float(value) => value,
        };
        match (self, other) {
            (Self::Integer(left), Self::Integer(right)) => Some(left.cmp(&right)),
            _ => float(self).partial_cmp(&float(other)),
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
            // The only ones that the English translation of Symfony changes.
            _ if self.template == UUID => "This value is not a valid UUID.",
            _ if self.template == text::IP => "This value is not a valid IP address.",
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
    /// Whether this constraint has already seen the property in another group.
    pub(crate) again: bool,
    /// Whether it must not add the same violations again.
    pub(crate) done: bool,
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

/// A rule for the properties whose value is a `T`: `str`, `i64`, `f64`, `bool`,
/// `[U]` for a list, or the type itself for the other ones. Implement it to add
/// your own.
#[diagnostic::on_unimplemented(
    message = "the constraint `{Self}` does not support a property whose value is `{T}`",
    label = "this constraint is for another type"
)]
pub trait Constraint<T: ?Sized>: Send + Sync {
    /// The value is None if it is null in PHP. Most constraints accept it.
    fn validate(&self, value: Option<&T>, context: &mut Context<'_>);

    /// Whether the objects in this property are validated too.
    fn cascades(&self) -> bool {
        false
    }

    /// The groups of [`Groups`], or None for the default ones.
    fn groups(&self) -> Option<&'static [&'static str]> {
        None
    }

    /// Panic if the constraint is wrong. The application calls it when it starts.
    fn prepare(&self) {}

    /// Whether the constraint looks at the value again in each of its groups.
    #[doc(hidden)]
    fn repeats(&self) -> bool {
        false
    }
}

/// The validation groups of a request: the ones of the route, or "Default".
#[derive(Clone, Copy)]
pub struct ValidationGroups<'a> {
    names: &'a [&'static str],
    /// The first ones have already validated the object.
    done: usize,
    /// Whether "Default" is the only one.
    default: bool,
}

impl<'a> ValidationGroups<'a> {
    const DEFAULT: &'static str = "Default";

    /// Like Symfony, no group is the default one.
    pub fn new(names: &'a [&'static str]) -> Self {
        let names = if names.is_empty() {
            &[Self::DEFAULT]
        } else {
            names
        };
        Self {
            names,
            done: 0,
            default: names == [Self::DEFAULT],
        }
    }
}

/// A constraint and its groups, or None for the default ones.
struct Rule<T: ?Sized> {
    groups: Option<&'static [&'static str]>,
    /// Whether it is in "Default".
    default: bool,
    cascades: bool,
    constraint: Box<dyn Constraint<T>>,
}

/// The constraints of a property of type `T`.
pub(crate) struct Property<T: Payload> {
    /// The name of the structure, which is also a group.
    structure: &'static str,
    rules: Vec<Rule<T::Value>>,
    /// Whether the objects inside are validated in the same groups.
    cascades: bool,
}

impl<T: Payload> Property<T> {
    pub(crate) fn new(
        structure: &'static str,
        constraints: Vec<Box<dyn Constraint<T::Value>>>,
    ) -> Self {
        let cascading = constraints
            .iter()
            .filter(|constraint| constraint.cascades());
        assert!(
            cascading.count() < 2,
            "A property of {structure} has Valid twice."
        );
        let rules = constraints.into_iter().map(|constraint| {
            constraint.prepare();
            let groups = constraint.groups();
            Rule {
                groups,
                default: groups.is_none_or(|names| names.contains(&ValidationGroups::DEFAULT)),
                cascades: constraint.cascades(),
                constraint,
            }
        });
        // As in Symfony, a Valid without groups comes after the other constraints.
        let (after, rules): (Vec<_>, _) =
            rules.partition(|rule| rule.groups.is_none() && rule.cascades);
        Self {
            structure,
            rules,
            cascades: !after.is_empty(),
        }
    }

    /// `RecursiveContextualValidator::validateGenericNode()`
    pub(crate) fn validate(
        &self,
        value: &T,
        path: Path<'_>,
        groups: ValidationGroups<'_>,
        violations: &mut Vec<Violation>,
    ) {
        if groups.default {
            // The same as below, without looking at the names.
            for rule in self.rules.iter().filter(|rule| rule.default) {
                if rule.cascades {
                    value.validate(path, groups, violations);
                } else {
                    let mut context = Context {
                        path,
                        violations,
                        again: false,
                        done: false,
                    };
                    rule.constraint.validate(value.value(), &mut context);
                }
            }
        } else {
            self.validate_in(value, path, groups, violations);
        }
        if self.cascades {
            value.validate(path, groups, violations);
        }
    }

    fn validate_in(
        &self,
        value: &T,
        path: Path<'_>,
        groups: ValidationGroups<'_>,
        violations: &mut Vec<Violation>,
    ) {
        for (index, group) in groups.names.iter().enumerate().skip(groups.done) {
            let before = &groups.names[..index];
            for rule in &self.rules {
                let constraint = &rule.constraint;
                let has = |group: &str| {
                    let default = group == ValidationGroups::DEFAULT || group == self.structure;
                    rule.default && default
                        || rule.groups.is_some_and(|names| names.contains(&group))
                };
                if !has(group) {
                    continue;
                }
                if rule.cascades {
                    // The objects are validated in this group, after the other ones.
                    let mut names: Vec<_> =
                        before.iter().copied().filter(|name| has(name)).collect();
                    let done = names.len();
                    names.push(group);
                    let groups = ValidationGroups {
                        names: &names,
                        done,
                        default: false,
                    };
                    value.validate(path, groups, violations);
                    continue;
                }
                let again = before.iter().any(|group| has(group));
                if !again || constraint.repeats() {
                    let mut context = Context {
                        path,
                        violations,
                        again,
                        done: again,
                    };
                    constraint.validate(value.value(), &mut context);
                }
            }
        }
    }
}

/// Validate the object, or each object of the list, that the property contains.
pub struct Valid;

impl<T: ?Sized> Constraint<T> for Valid {
    fn validate(&self, _: Option<&T>, _: &mut Context<'_>) {}

    fn cascades(&self) -> bool {
        true
    }
}

pub struct NotNull;

impl<T: ?Sized> Constraint<T> for NotNull {
    fn validate(&self, value: Option<&T>, context: &mut Context<'_>) {
        if value.is_none() {
            context.add(
                "This value should not be null.",
                "ad32d13f-c3d4-423b-909a-857b961eb720",
                vec![("{{ value }}", "null".into())],
            );
        }
    }
}

pub struct NotBlank;

impl<T: Subject + ?Sized> Constraint<T> for NotBlank {
    fn validate(&self, value: Option<&T>, context: &mut Context<'_>) {
        if value.is_none_or(T::is_blank) {
            context.add(
                "This value should not be blank.",
                "c1051bb4-d103-4f74-8988-acbcafc7fdc3",
                vec![("{{ value }}", value.map_or("null".into(), T::format).into())],
            );
        }
    }
}

pub struct Email;

impl Constraint<str> for Email {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        if let Some(text) = written(value)
            && !is_email(text)
        {
            context.add(
                "This value is not a valid email address.",
                "bd79c0ab-ddba-46cc-a703-a7a4b08de310",
                vec![("{{ value }}", text.format().into())],
            );
        }
    }
}

/// Most constraints on a text also accept an empty one.
fn written(value: Option<&str>) -> Option<&str> {
    value.filter(|text| !text.is_empty())
}

/// An expression that the text must match, or must not match.
///
/// The expression is the one of PHP, with its delimiters, for the message. It
/// runs in the `regex` crate, whose time does not explode, so it cannot have
/// assertions, references nor possessive quantifiers. The modifiers are "i",
/// "s", "u" and "D". Another expression panics when it is created.
pub struct Regex {
    pattern: &'static str,
    expression: regex::bytes::Regex,
    matches: bool,
}

impl Regex {
    /// # Panics
    ///
    /// If the expression is wrong, or not supported.
    pub fn new(pattern: &'static str) -> Self {
        Self {
            pattern,
            expression: crate::expression::compile(pattern)
                .unwrap_or_else(|error| panic!("The expression {pattern} is wrong: {error}")),
            matches: true,
        }
    }

    /// `new Regex($pattern, match: false)`
    ///
    /// # Panics
    ///
    /// If the expression is wrong, or not supported.
    pub fn not(pattern: &'static str) -> Self {
        Self {
            matches: false,
            ..Self::new(pattern)
        }
    }
}

impl Constraint<str> for Regex {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        if let Some(text) = written(value)
            && self.expression.is_match(text.as_bytes()) != self.matches
        {
            context.add(
                "This value is not valid.",
                "de1e3db3-5ed4-4941-aae4-59f3667cc3a3",
                vec![
                    ("{{ value }}", text.format().into()),
                    ("{{ pattern }}", self.pattern.into()),
                ],
            );
        }
    }
}

/// An absolute URL, with "http" or "https" and a top-level domain by default.
pub struct Url {
    protocols: &'static [&'static str],
    relative: bool,
    tld: bool,
}

impl Url {
    #[allow(clippy::new_without_default)]
    pub const fn new() -> Self {
        Self {
            protocols: &["http", "https"],
            relative: false,
            tld: true,
        }
    }

    /// The accepted protocols, or `&["*"]` for all of them.
    #[must_use]
    pub const fn protocols(mut self, protocols: &'static [&'static str]) -> Self {
        self.protocols = protocols;
        self
    }

    /// Whether `//example.com` is accepted.
    #[must_use]
    pub const fn relative_protocol(mut self, relative: bool) -> Self {
        self.relative = relative;
        self
    }

    /// Whether `http://localhost` and `http://127.0.0.1` are refused.
    #[must_use]
    pub const fn require_tld(mut self, tld: bool) -> Self {
        self.tld = tld;
        self
    }

    fn accepts(&self, protocol: Option<&str>) -> bool {
        let Some(protocol) = protocol else {
            return self.relative;
        };
        self.protocols == ["*"]
            || self
                .protocols
                .iter()
                .any(|known| known.eq_ignore_ascii_case(protocol))
    }
}

/// `UrlValidator::PATTERN`, with any protocol in the first group and the host in
/// the second one. Its possessive quantifiers only make it faster with PCRE.
static URL: LazyLock<regex::Regex> = LazyLock::new(|| {
    let byte = "(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])";
    let word = "[0-9a-f]{1,4}";
    // The last 32 bits of an IPv6 address.
    let end = format!(r"(?:{word}:{word}|(?:{byte}\.){{3}}{byte})");
    let address = [
        format!("(?:{word}:){{6}}{end}"),
        format!("::(?:{word}:){{5}}{end}"),
        format!("(?:{word})?::(?:{word}:){{4}}{end}"),
        format!("(?:(?:{word}:){{0,1}}{word})?::(?:{word}:){{3}}{end}"),
        format!("(?:(?:{word}:){{0,2}}{word})?::(?:{word}:){{2}}{end}"),
        format!("(?:(?:{word}:){{0,3}}{word})?::{word}:{end}"),
        format!("(?:(?:{word}:){{0,4}}{word})?::{end}"),
        format!("(?:(?:{word}:){{0,5}}{word})?::{word}"),
        format!("(?:(?:{word}:){{0,6}}{word})?::"),
    ]
    .join("|");
    let encoded = "%[0-9A-Fa-f]{2}";
    let host = format!(
        r"(?:(?:[\pL\pN\pS\pM\-_]+\.)+(?:xn--[a-z0-9-]+|[\pL\pN\pM]+)|[a-z0-9\-_]+)\.?|\d{{1,3}}\.\d{{1,3}}\.\d{{1,3}}\.\d{{1,3}}|\[(?:{address})\]"
    );
    let user = format!(
        r"(?:[\pL\pN\-._\~!$\&'()*+,;=]|{encoded})+(?::(?:[:\pL\pN\-._\~!$\&'()*+,;=]|{encoded})*)?@"
    );
    let path = format!(r"(?:/(?:[\pL\pN\pS\pM\-._\~!$\&'()*+,;=:@]|{encoded})*)*");
    let query = format!(r"(?:\?(?:[\pL\pN\-._\~!$\&'()*+,;=:@/?\[\]]|{encoded})*)?");
    let fragment = format!(r"(?:\#(?:[\pL\pN\-._\~!$\&'()*+,;=:@/?\#]|{encoded})*)?");
    let pattern = format!(
        r"(?i)^(?:([a-z][a-z0-9+.-]*):)?//(?:{user})?({host})(?::([0-9]+))?{path}{query}{fragment}$"
    );
    regex::Regex::new(&pattern).expect("This expression never changes")
});

impl Constraint<str> for Url {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        let Some(text) = written(value) else {
            return;
        };
        let found = URL.captures(text);
        let found = found.filter(|url| self.accepts(url.get(1).map(|protocol| protocol.as_str())));
        let (template, code) = match found {
            None => (
                "This value is not a valid URL.",
                "57c2f299-1154-4870-89bb-ef3b1f5ad229",
            ),
            Some(url) if self.tld && !has_tld(&url) => (
                "This URL is missing a top-level domain.",
                "8a5d387f-0716-46b4-844b-67367faf435a",
            ),
            Some(_) => return,
        };
        let parameters = vec![("{{ value }}", text.format().into())];
        context.add(template, code, parameters);
    }
}

fn has_tld(url: &regex::Captures<'_>) -> bool {
    // parse_url() fails on a port that is too large.
    let port = url.get(3).is_none_or(|port| is_port(port.as_str()));
    let host = url.get(2).map_or("", |host| host.as_str());
    port && host.contains('.') && host.parse::<Ipv4Addr>().is_err()
}

fn is_port(port: &str) -> bool {
    port.len() <= 5 && port.parse::<u16>().is_ok()
}

const UUID: &str = "This is not a valid UUID.";

/// The text of an identifier, for the properties that do not have the type
/// [`Uuid`](crate::Uuid). All the versions are accepted by default.
pub struct Uuid {
    versions: &'static [u8],
    strict: bool,
}

impl Uuid {
    const TIME_BASED: &'static [u8] = &[1, 6, 7];

    #[allow(clippy::new_without_default)]
    pub const fn new() -> Self {
        Self::versions(&[1, 2, 3, 4, 5, 6, 7, 8])
    }

    pub const fn versions(versions: &'static [u8]) -> Self {
        Self {
            versions,
            strict: true,
        }
    }

    /// `new Uuid(versions: Uuid::TIME_BASED_VERSIONS)`
    pub const fn time_based() -> Self {
        Self::versions(Self::TIME_BASED)
    }

    /// `new Uuid(strict: false)`: the hyphens can be at other places, and the
    /// brackets around the identifier are ignored.
    pub const fn loose() -> Self {
        Self {
            strict: false,
            ..Self::new()
        }
    }
}

impl Constraint<str> for Uuid {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        let Some(text) = written(value) else {
            return;
        };
        let mut add = |code| {
            context.add(UUID, code, vec![("{{ value }}", text.format().into())]);
        };
        if let Some(code) = symfony_shared::uuid_error(text, self.strict) {
            return add(code);
        }
        if !self.strict {
            return;
        }
        // The text has 36 characters at least, and the first ones are right.
        let bytes = text.as_bytes();
        if bytes.len() > 36 {
            add("494897dd-36f8-4d31-8923-71a8d5f3000d");
        }
        if !self
            .versions
            .iter()
            .any(|version| b'0' + version == bytes[14])
        {
            add(if self.versions == Self::TIME_BASED {
                "484081ca-6fbd-11ed-ade8-a3bdfd0fcf2f"
            } else {
                "21ba13b4-b185-4882-ac6f-d147355987eb"
            });
        }
        if !matches!(bytes[19], b'8' | b'9' | b'a' | b'b' | b'A' | b'B') {
            add("164ef693-2b9d-46de-ad7f-836201f0c2db");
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

impl Constraint<str> for Length {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        let Some(text) = value else {
            return;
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
            ("{{ value }}", text.format().into()),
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

impl<T> Constraint<[T]> for Count {
    fn validate(&self, value: Option<&[T]>, context: &mut Context<'_>) {
        let Some(count) = value.map(<[T]>::len) else {
            return;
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

/// One of these texts or integers.
pub struct Choice<T: 'static>(pub &'static [T]);

impl Constraint<str> for Choice<&'static str> {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        if let Some(value) = value
            && !self.0.contains(&value)
        {
            choose(value, self.0, context);
        }
    }
}

impl Constraint<i64> for Choice<i64> {
    fn validate(&self, value: Option<&i64>, context: &mut Context<'_>) {
        if let Some(value) = value
            && !self.0.contains(value)
        {
            choose(value, &self.0.iter().collect::<Vec<_>>(), context);
        }
    }
}

fn choose<T: Subject + ?Sized>(value: &T, choices: &[&T], context: &mut Context<'_>) {
    let choices = choices.iter().map(|choice| choice.format());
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
