//! Read the objects that a request sends, and report every wrong type at once.
//!
//! serde stops at the first error, so it cannot answer like Symfony. This is
//! why the types that come from a request have a trait of their own.

use std::borrow::Cow;
use std::collections::HashMap;
use std::sync::Arc;

use http::StatusCode;

use crate::input::{Input, Map};
use crate::limits::{FREE, Share};
use crate::validator::{Constraint, Path, Property, Subject, ValidationGroups, Violation, is_full};

/// What PHP ignores around a number or a boolean.
pub(crate) const BLANK: [char; 6] = [' ', '\t', '\n', '\r', '\x0b', '\x0c'];

/// The integer that PHP gives to a function that expects one. A fraction is
/// removed, and a text that is not a number has none.
pub(crate) fn integer(text: &str) -> Option<i64> {
    let text = text.trim_matches(BLANK);
    if let Ok(integer) = text.parse() {
        return Some(integer);
    }
    // Rust also reads names, such as "inf".
    let numeric = |byte: u8| byte.is_ascii_digit() || b".eE+-".contains(&byte);
    let float: f64 = text.parse().ok().filter(|_| text.bytes().all(numeric))?;
    // 2^63 is the first number that is too large.
    let limit = -(i64::MIN as f64);
    (-limit..limit).contains(&float).then_some(float as i64)
}

/// What a type is for the serializer of Symfony, which has other messages for
/// each of them.
#[derive(Clone, Copy, Debug, PartialEq)]
pub enum Kind {
    /// A text, a number, a boolean or a list.
    Builtin,
    /// A structure with properties.
    Structure,
    /// An object that is written as a text or a number, such as a date.
    Class,
}

/// A type that the body or the query string of a request can contain. Use
/// [`payload!`](crate::payload!) for your structures, and
/// [`backed_enum!`](crate::backed_enum!) for your enumerations.
pub trait Payload: Sized {
    /// What the constraints see: a property only accepts the constraints of
    /// this type.
    type Value: Subject + ?Sized;
    const KIND: Kind = Kind::Builtin;

    /// The name of the type in the messages.
    fn name() -> Cow<'static, str>;

    /// The name in the message about a property that is not there.
    fn missing_name() -> Cow<'static, str> {
        Self::name()
    }

    /// Return nothing after adding a violation to the reader.
    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self>;

    /// The value of a property that is not there and has no default.
    fn missing(path: Path<'_>, property: &str, reader: &mut Reader) -> Option<Self> {
        let hint = format!(
            "Failed to create object because the class misses the \"{property}\" property."
        );
        reader.refuse(path, Some(Self::missing_name()), Some(hint));
        None
    }

    /// None is the null of PHP.
    fn value(&self) -> Option<&Self::Value>;

    /// The bytes that the value has outside of itself, to count the ones of a
    /// default value. The others are counted when they are read.
    fn memory(&self) -> usize {
        0
    }

    /// Validate the objects inside.
    fn validate(
        &self,
        _path: Path<'_>,
        _groups: ValidationGroups<'_>,
        _violations: &mut Vec<Violation>,
    ) {
    }

    /// Create the constraints when the application starts: a wrong one, such as
    /// an expression with an error, does not wait for a request to fail.
    fn prepare() {}

    /// What a null of a form becomes in a property with this type: PHP reads it as
    /// a boolean, which is false.
    #[doc(hidden)]
    fn from_null() -> Option<Self> {
        None
    }

    #[doc(hidden)]
    fn filter(self) -> Self {
        self
    }
}

/// The state of the conversion of a request.
pub struct Reader {
    /// A form only has texts, that are converted.
    pub(crate) converts: bool,
    pub(crate) violations: Vec<Violation>,
    /// The bytes that the values can still take without asking the server.
    room: usize,
    /// None outside of a server, which has no limit.
    share: Option<Arc<Share>>,
    /// Why the server had no memory for a value.
    full: Option<StatusCode>,
}

/// The memory of a text. The system gives 16 bytes at least.
fn text_memory(bytes: usize) -> usize {
    bytes.next_multiple_of(16)
}

/// The memory of a text that is not borrowed from the request.
#[allow(clippy::ptr_arg, reason = "a &str does not say who owns it")]
fn owned(text: &Cow<'_, str>) -> usize {
    match text {
        Cow::Borrowed(_) => 0,
        Cow::Owned(text) => text_memory(text.capacity()),
    }
}

/// Ask the server for more than one value at a time.
const PART: usize = 64 * 1024;

impl Reader {
    pub(crate) fn new(converts: bool, share: Option<Arc<Share>>) -> Self {
        Self {
            converts,
            violations: Vec::new(),
            room: if share.is_some() { FREE } else { usize::MAX },
            share,
            full: None,
        }
    }

    /// The status of the response if there was no memory for a value.
    pub(crate) fn full(&self) -> Option<StatusCode> {
        self.full
    }

    /// Count the memory of a value before it exists. After a refusal, nothing
    /// else is accepted: the whole request fails.
    fn take(&mut self, bytes: usize) -> bool {
        if self.room < bytes
            && let Some(share) = &self.share
        {
            if share.take(bytes.max(PART)).is_ok() {
                self.room += bytes.max(PART);
            } else if let Err(status) = share.take(bytes) {
                self.full = Some(status);
            } else {
                self.room += bytes;
            }
        }
        if self.full.is_none() {
            self.room -= bytes;
        }
        self.full.is_none()
    }

    /// Add a value to a list, whose size doubles when it is full.
    fn push<T>(&mut self, list: &mut Vec<T>, value: T) {
        if list.len() == list.capacity() {
            let more = list.len().max(4);
            if !self.take(more.saturating_mul(size_of::<T>())) {
                return;
            }
            list.reserve_exact(more);
        }
        list.push(value);
    }

    /// Add a violation: the value does not have the expected type, if there is
    /// one. The hint is a parameter of the message that the client can read.
    pub fn refuse(
        &mut self,
        path: Path<'_>,
        expected: Option<Cow<'static, str>>,
        hint: Option<String>,
    ) {
        let template = match expected {
            Some(_) => "This value should be of type {{ type }}.",
            None => "This value was of an unexpected type.",
        };
        let expected = expected.map(|name| ("{{ type }}", name.into_owned().into()));
        let hint = hint.map(|hint| ("hint", hint.into()));
        self.violations.push(Violation {
            property_path: path.to_string(),
            template,
            parameters: expected.into_iter().chain(hint).collect(),
            code: None,
            plural: None,
        });
    }

    fn expect<T: Payload>(&mut self, value: Option<T>, path: Path<'_>) -> Option<T> {
        if value.is_none() {
            self.refuse(path, Some(T::name()), None);
        }
        value
    }
}

impl Payload for i64 {
    type Value = i64;

    fn name() -> Cow<'static, str> {
        "int".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let value = match input {
            Input::Integer(value) => Some(value),
            Input::Text(text) if reader.converts => {
                let digits = text.strip_prefix('-').unwrap_or(&text);
                // Like the cast of PHP, stop at the limits of the type.
                (!digits.is_empty() && digits.bytes().all(|byte| byte.is_ascii_digit())).then(
                    || {
                        text.parse().unwrap_or(if digits.len() < text.len() {
                            i64::MIN
                        } else {
                            i64::MAX
                        })
                    },
                )
            }
            _ => None,
        };
        reader.expect(value, path)
    }

    fn value(&self) -> Option<&Self::Value> {
        Some(self)
    }
}

impl Payload for f64 {
    type Value = f64;

    fn name() -> Cow<'static, str> {
        "float".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let value = match input {
            Input::Float(value) => Some(value),
            Input::Integer(value) => Some(value as f64),
            Input::Text(text) if reader.converts => match &*text {
                "NaN" => Some(f64::NAN),
                "INF" => Some(f64::INFINITY),
                "-INF" => Some(f64::NEG_INFINITY),
                text => {
                    let text = text.trim_matches(BLANK);
                    // Rust also accepts names, such as "inf".
                    let numeric =
                        |byte| matches!(byte, b'0'..=b'9' | b'.' | b'e' | b'E' | b'+' | b'-');
                    text.parse().ok().filter(|_| text.bytes().all(numeric))
                }
            },
            _ => None,
        };
        reader.expect(value, path)
    }

    fn value(&self) -> Option<&Self::Value> {
        Some(self)
    }
}

impl Payload for bool {
    type Value = bool;

    fn name() -> Cow<'static, str> {
        "bool".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let value = match input {
            Input::Bool(value) => Some(value),
            Input::Text(text) if reader.converts => {
                // filter_var() keeps the form feeds.
                symfony_shared::boolean(text.trim_matches(&BLANK[..5]))
            }
            _ => None,
        };
        reader.expect(value, path)
    }

    fn from_null() -> Option<Self> {
        Some(false)
    }

    fn value(&self) -> Option<&Self::Value> {
        Some(self)
    }
}

impl Payload for String {
    type Value = str;

    fn name() -> Cow<'static, str> {
        "string".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let Input::Text(text) = input else {
            return reader.expect(None, path);
        };
        // A text with escape sequences has the size that they had.
        let bytes = owned(&text).max(text_memory(text.len()));
        reader.take(bytes).then(|| text.into_owned())
    }

    fn value(&self) -> Option<&Self::Value> {
        Some(self)
    }

    fn memory(&self) -> usize {
        text_memory(self.capacity())
    }
}

impl<T: Payload> Payload for Option<T> {
    type Value = T::Value;

    fn name() -> Cow<'static, str> {
        let name = T::name();
        if *name < *"null" {
            format!("{name}|null").into()
        } else {
            format!("null|{name}").into()
        }
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        match input {
            Input::Null => return Some(None),
            // An empty field of a form is only a value for a text or a list.
            Input::Text(text)
                if reader.converts
                    && text.is_empty()
                    && !matches!(&*T::missing_name(), "string" | "array") =>
            {
                return Some(None);
            }
            Input::List(_) | Input::Map(_) => {}
            _ if T::KIND == Kind::Structure => return reader.expect(None, path),
            _ => {}
        }
        // A text that is not a number has a message of its own.
        let text = reader.converts && matches!(input, Input::Text(_));
        let number = text && matches!(&*T::name(), "int" | "float");
        let known = reader.violations.len();
        let value = T::read(input, path, reader);
        if value.is_none() && text && T::from_null().is_some() {
            // Symfony gives null for a text that is not a boolean.
            reader.violations.truncate(known);
            return Some(None);
        }
        // The message about this value has all the types that it can have.
        if value.is_none()
            && T::KIND != Kind::Class
            && !number
            && let [violation] = &mut reader.violations[known..]
            && violation.property_path == path.to_string()
        {
            violation.parameters = vec![("{{ type }}", Self::name().into_owned().into())];
        }
        value.map(Some)
    }

    fn missing(_: Path<'_>, _: &str, _: &mut Reader) -> Option<Self> {
        Some(None)
    }

    fn filter(self) -> Self {
        self.or_else(T::from_null)
    }

    fn value(&self) -> Option<&T::Value> {
        self.as_ref().and_then(T::value)
    }

    fn memory(&self) -> usize {
        self.as_ref().map_or(0, T::memory)
    }

    fn validate(
        &self,
        path: Path<'_>,
        groups: ValidationGroups<'_>,
        violations: &mut Vec<Violation>,
    ) {
        if let Some(value) = self {
            value.validate(path, groups, violations);
        }
    }

    fn prepare() {
        T::prepare();
    }
}

/// An object of the request is also read as a list, without its keys.
impl<T: Payload> Payload for Vec<T> {
    type Value = [T];

    fn name() -> Cow<'static, str> {
        if T::KIND != Kind::Builtin {
            format!("{}[]", T::name()).into()
        } else {
            Self::missing_name()
        }
    }

    fn missing_name() -> Cow<'static, str> {
        "array".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let mut valid = true;
        let mut list = Vec::new();
        // Return whether to read the next value.
        let mut add = |item, path: Path<'_>, reader: &mut Reader| {
            let value = T::read(item, path, reader);
            valid &= value.is_some();
            if let Some(value) = value {
                reader.push(&mut list, value);
            }
            // Symfony stops at the first wrong object of these types.
            (valid || T::KIND != Kind::Class)
                && !is_full(&reader.violations)
                && reader.full.is_none()
        };
        match input {
            Input::List(items) => {
                for (index, item) in items.enumerate() {
                    if !add(item, Path::Index(&path, index), reader) {
                        return None;
                    }
                }
            }
            Input::Map(items) => {
                for (key, item) in last_values(items, reader) {
                    if !add(item, Path::Key(&path, &key), reader) {
                        return None;
                    }
                }
            }
            Input::Text(text) if reader.converts && text.is_empty() => {}
            _ => return reader.expect(None, path),
        }
        valid.then_some(list)
    }

    fn value(&self) -> Option<&[T]> {
        Some(self)
    }

    fn memory(&self) -> usize {
        self.capacity() * size_of::<T>() + self.iter().map(T::memory).sum::<usize>()
    }

    fn validate(
        &self,
        path: Path<'_>,
        groups: ValidationGroups<'_>,
        violations: &mut Vec<Violation>,
    ) {
        for (index, item) in self.iter().enumerate() {
            item.validate(Path::Index(&path, index), groups, violations);
            if is_full(violations) {
                break;
            }
        }
    }

    fn prepare() {
        T::prepare();
    }
}

/// Keep the last value of each name, at the place of the first one.
fn last_values<'a>(items: Map<'a>, reader: &mut Reader) -> Vec<(Cow<'a, str>, Input<'a>)> {
    // An entry of the table and its control byte. The table can be half empty.
    const ENTRY: usize = 2 * (size_of::<(Cow<'_, str>, usize)>() + 1);

    let mut positions = HashMap::new();
    let mut unique: Vec<(Cow<'a, str>, Input<'a>)> = Vec::new();
    // What is free again for the values of the list, which are also counted when
    // they are read.
    let mut free = 0;
    for (key, item) in items {
        let text = match &item {
            Input::Text(text) => owned(text),
            _ => 0,
        };
        // The names with escape sequences are there twice.
        let name = owned(&key);
        if !reader.take(ENTRY + 2 * name + text) {
            return Vec::new();
        }
        let position = *positions.entry(key.clone()).or_insert(unique.len());
        match unique.get_mut(position) {
            Some(known) => {
                known.1 = item;
                reader.room += ENTRY + 2 * name;
                free += text;
            }
            None => {
                reader.push(&mut unique, (key, item));
                // The table ends with this function.
                free += ENTRY + name + text;
            }
        }
        if reader.full.is_some() {
            return Vec::new();
        }
    }
    reader.room += free;
    unique
}

/// The properties of an object that is being read, for `payload!`.
#[doc(hidden)]
pub struct Fields<'a>(Option<Map<'a>>);

impl<'a> Fields<'a> {
    /// Like the cast of PHP to an array, another value has no property.
    pub fn new(input: Input<'a>) -> Self {
        match input {
            Input::Map(fields) => Self(Some(fields)),
            _ => Self(None),
        }
    }

    pub fn read<T: Payload>(
        &mut self,
        path: Path<'_>,
        name: &'static str,
        default: Option<fn() -> T>,
        reader: &mut Reader,
    ) -> Option<T> {
        let path = Path::Property(&path, name);
        let value = self.0.as_mut().and_then(|fields| fields.remove(name));
        match (value, default) {
            (Some(value), _) => {
                let value = T::read(value, path, reader);
                if reader.converts {
                    value.map(T::filter)
                } else {
                    value
                }
            }
            (None, Some(default)) => {
                let value = default();
                reader.take(value.memory()).then_some(value)
            }
            (None, None) => T::missing(path, name, reader),
        }
    }
}

/// The constraints of a property, for `payload!`.
#[doc(hidden)]
pub struct Constraints<T: Payload>(Property<T>);

impl<T: Payload> Constraints<T> {
    pub fn new(structure: &'static str, list: Vec<Box<dyn Constraint<T::Value>>>) -> Self {
        Self(Property::new(structure, list))
    }

    pub fn validate(
        &self,
        value: &T,
        path: Path<'_>,
        groups: ValidationGroups<'_>,
        violations: &mut Vec<Violation>,
    ) {
        self.0.validate(value, path, groups, violations);
    }
}

/// Check that the property accepts this constraint, for `payload!`.
#[doc(hidden)]
pub fn constraint<T: ?Sized, C: Constraint<T> + 'static>(constraint: C) -> Box<dyn Constraint<T>> {
    Box::new(constraint)
}

/// Define a structure that a request can send, like a class whose constructor
/// has promoted properties.
///
/// ```
/// use symfony_app::validator::{Email, Length, NotBlank};
///
/// symfony_app::payload! {
///     pub struct Message {
///         #[assert(NotBlank, Email)]
///         pub to: String,
///         #[assert(Length::max(200))]
///         pub text: Option<String>,
///         #[serialized_name("copyToMe")]
///         pub copy_to_me: bool = false,
///     }
/// }
/// ```
///
/// A property is required, unless it is an `Option` or has a default value.
/// The attributes of the structure go before it. Those of a property are its
/// documentation, then `serialized_name`, then `assert`.
///
/// A constraint that does not support the type of its property does not compile:
///
/// ```compile_fail,E0277
/// # use symfony_app::validator::Email;
/// symfony_app::payload! {
///     struct Wrong {
///         #[assert(Email)]
///         age: i64,
///     }
/// }
/// ```
///
/// One whose own value is wrong, such as an expression with an error, panics
/// when [`App::route()`](crate::App::route) receives a controller that reads the
/// structure, before the first request.
#[macro_export]
macro_rules! payload {
    (
        $(#[$meta:meta])*
        $visibility:vis struct $name:ident {
            $(
                $(#[doc = $doc:expr])*
                $(#[serialized_name($serialized:literal)])?
                $(#[assert($($constraint:expr),+ $(,)?)])?
                $field_visibility:vis $field:ident: $type:ty $(= $default:expr)?
            ),* $(,)?
        }
    ) => {
        $(#[$meta])*
        $visibility struct $name {
            $($(#[doc = $doc])* $field_visibility $field: $type,)*
        }

        impl $crate::validator::Subject for $name {}

        const _: () = {
            struct Constraints {
                $($field: $crate::__private::Constraints<$type>,)*
            }

            static CONSTRAINTS: ::std::sync::OnceLock<Constraints> = ::std::sync::OnceLock::new();

            fn create() -> Constraints {
                Constraints {
                    $($field: $crate::__private::Constraints::new(stringify!($name), ::std::vec![
                        $($($crate::__private::constraint::<
                            <$type as $crate::Payload>::Value,
                            _,
                        >($constraint)),+)?
                    ]),)*
                }
            }

            impl $crate::Payload for $name {
                type Value = Self;
                const KIND: $crate::Kind = $crate::Kind::Structure;

                fn name() -> ::std::borrow::Cow<'static, str> {
                    ::std::borrow::Cow::Borrowed(stringify!($name))
                }

                fn read(
                    input: $crate::Input<'_>,
                    path: $crate::validator::Path<'_>,
                    reader: &mut $crate::Reader,
                ) -> ::std::option::Option<Self> {
                    let mut fields = $crate::__private::Fields::new(input);
                    // Read all of them before the first "?", for all the errors.
                    $(
                        let $field = fields.read::<$type>(
                            path,
                            $crate::payload!(@name $field $($serialized)?),
                            $crate::payload!(@default $type $(, $default)?),
                            reader,
                        );
                    )*
                    ::std::option::Option::Some(Self { $($field: $field?),* })
                }

                fn value(&self) -> ::std::option::Option<&Self> {
                    ::std::option::Option::Some(self)
                }

                fn memory(&self) -> usize {
                    0 $(+ $crate::Payload::memory(&self.$field))*
                }

                #[allow(unused_variables)]
                fn validate(
                    &self,
                    path: $crate::validator::Path<'_>,
                    groups: $crate::validator::ValidationGroups<'_>,
                    violations: &mut ::std::vec::Vec<$crate::validator::Violation>,
                ) {
                    let constraints = CONSTRAINTS.get_or_init(create);
                    $(
                        constraints.$field.validate(
                            &self.$field,
                            $crate::validator::Path::Property(
                                &path,
                                $crate::payload!(@name $field $($serialized)?),
                            ),
                            groups,
                            violations,
                        );
                    )*
                }

                fn prepare() {
                    // A structure can contain a list of itself.
                    if CONSTRAINTS.get().is_none() {
                        CONSTRAINTS.get_or_init(create);
                        $(<$type as $crate::Payload>::prepare();)*
                    }
                }
            }
        };
    };
    (@name $field:ident $serialized:literal) => { $serialized };
    (@name $field:ident) => { stringify!($field) };
    (@default $type:ty, $default:expr) => {
        ::std::option::Option::Some((|| $default) as fn() -> $type)
    };
    (@default $type:ty) => { ::std::option::Option::None };
}

#[cfg(test)]
mod tests {
    use super::integer;

    #[test]
    fn integers_are_converted_like_php() {
        // php -r 'var_dump((fn (int $value) => $value)($argv[1]));'
        for (text, expected) in [
            ("1", Some(1)),
            (" \n1\t", Some(1)),
            ("1.5", Some(1)),
            ("-7.9", Some(-7)),
            ("1e3", Some(1000)),
            (".5", Some(0)),
            ("1.", Some(1)),
            ("+01", Some(1)),
            ("9223372036854775807", Some(i64::MAX)),
            ("9223372036854775808", None),
            ("1e400", None),
            ("1x", None),
            ("inf", None),
            ("0x1", None),
            (" ", None),
            ("", None),
        ] {
            assert_eq!(integer(text), expected, "{text}");
        }
    }
}
