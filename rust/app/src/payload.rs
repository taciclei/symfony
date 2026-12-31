//! Read the objects that a request sends, and report every wrong type at once.
//!
//! serde stops at the first error, so it cannot answer like Symfony. This is
//! why the types that come from a request have a trait of their own.

use std::borrow::Cow;

use crate::input::Input;
use crate::validator::{Constraint, Context, Path, Subject, Violation, is_full};

/// What PHP ignores around a number or a boolean.
const BLANK: [char; 6] = [' ', '\t', '\n', '\r', '\x0b', '\x0c'];

/// A type that the body or the query string of a request can contain. Use
/// [`payload!`](crate::payload!) for your structures.
pub trait Payload: Sized {
    /// Whether this is a structure with properties.
    const OBJECT: bool = false;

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
        reader.mismatch(path, Self::missing_name(), Some(hint));
        None
    }

    /// What the constraints see.
    fn subject(&self) -> Subject<'_>;

    /// Validate the objects inside.
    fn validate(&self, _path: Path<'_>, _violations: &mut Vec<Violation>) {}
}

/// The state of the conversion of a request.
pub struct Reader {
    /// A form only has texts, that are converted.
    pub(crate) converts: bool,
    pub(crate) violations: Vec<Violation>,
}

impl Reader {
    fn mismatch(&mut self, path: Path<'_>, name: Cow<'static, str>, hint: Option<String>) {
        let mut parameters = vec![("{{ type }}", name.into_owned().into())];
        parameters.extend(hint.map(|hint| ("hint", hint.into())));
        self.violations.push(Violation {
            property_path: path.to_string(),
            template: "This value should be of type {{ type }}.",
            parameters,
            code: None,
            plural: None,
        });
    }

    fn expect<T: Payload>(&mut self, value: Option<T>, path: Path<'_>) -> Option<T> {
        if value.is_none() {
            self.mismatch(path, T::name(), None);
        }
        value
    }
}

impl Payload for i64 {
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

    fn subject(&self) -> Subject<'_> {
        Subject::Integer(*self)
    }
}

impl Payload for f64 {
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

    fn subject(&self) -> Subject<'_> {
        Subject::Float(*self)
    }
}

impl Payload for bool {
    fn name() -> Cow<'static, str> {
        "bool".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let value = match input {
            Input::Bool(value) => Some(value),
            Input::Text(text) if reader.converts => {
                symfony_shared::boolean(text.trim_matches(BLANK))
            }
            _ => None,
        };
        reader.expect(value, path)
    }

    fn subject(&self) -> Subject<'_> {
        Subject::Bool(*self)
    }
}

impl Payload for String {
    fn name() -> Cow<'static, str> {
        "string".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let value = match input {
            Input::Text(text) => Some(text.into_owned()),
            _ => None,
        };
        reader.expect(value, path)
    }

    fn subject(&self) -> Subject<'_> {
        Subject::Text(self)
    }
}

impl<T: Payload> Payload for Option<T> {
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
            _ if T::OBJECT => return reader.expect(None, path),
            _ => {}
        }
        // A text that is not a number has a message of its own.
        let number = matches!(input, Input::Text(_))
            && reader.converts
            && matches!(&*T::name(), "int" | "float");
        let known = reader.violations.len();
        let value = T::read(input, path, reader);
        // The message about this value has all the types that it can have.
        if value.is_none()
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

    fn subject(&self) -> Subject<'_> {
        self.as_ref().map_or(Subject::Null, T::subject)
    }

    fn validate(&self, path: Path<'_>, violations: &mut Vec<Violation>) {
        if let Some(value) = self {
            value.validate(path, violations);
        }
    }
}

/// An object of the request is also read as a list, without its keys.
impl<T: Payload> Payload for Vec<T> {
    fn name() -> Cow<'static, str> {
        if T::OBJECT {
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
        let mut add = |value: Option<T>| match value {
            Some(value) => list.push(value),
            None => valid = false,
        };
        match input {
            Input::List(items) => {
                for (index, item) in items.into_iter().enumerate() {
                    add(T::read(item, Path::Index(&path, index), reader));
                    if is_full(&reader.violations) {
                        return None;
                    }
                }
            }
            Input::Map(items) => {
                for (key, item) in last_values(items) {
                    add(T::read(item, Path::Key(&path, &key), reader));
                    if is_full(&reader.violations) {
                        return None;
                    }
                }
            }
            Input::Text(text) if reader.converts && text.is_empty() => {}
            _ => return reader.expect(None, path),
        }
        valid.then_some(list)
    }

    fn subject(&self) -> Subject<'_> {
        Subject::List(self.len())
    }

    fn validate(&self, path: Path<'_>, violations: &mut Vec<Violation>) {
        for (index, item) in self.iter().enumerate() {
            item.validate(Path::Index(&path, index), violations);
            if is_full(violations) {
                break;
            }
        }
    }
}

/// Keep the last value of each name, at the place of the first one.
fn last_values<'a>(items: Vec<(Cow<'a, str>, Input<'a>)>) -> Vec<(Cow<'a, str>, Input<'a>)> {
    let mut positions = std::collections::HashMap::with_capacity(items.len());
    let mut unique: Vec<(Cow<'a, str>, Input<'a>)> = Vec::with_capacity(items.len());
    for (key, item) in items {
        let position = *positions.entry(key.clone()).or_insert(unique.len());
        match unique.get_mut(position) {
            Some(known) => known.1 = item,
            None => unique.push((key, item)),
        }
    }
    unique
}

/// The properties of an object that is being read, for `payload!`.
#[doc(hidden)]
pub struct Fields<'a>(Vec<(Cow<'a, str>, Input<'a>)>);

impl<'a> Fields<'a> {
    /// Like the cast of PHP to an array, another value has no property.
    pub fn new(input: Input<'a>) -> Self {
        match input {
            Input::Map(fields) => Self(fields),
            _ => Self(Vec::new()),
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
        let value = self.0.iter_mut().rev().find(|(key, _)| key == name);
        match (value, default) {
            (Some((_, value)), _) => T::read(std::mem::replace(value, Input::Null), path, reader),
            (None, Some(default)) => Some(default()),
            (None, None) => T::missing(path, name, reader),
        }
    }
}

/// Validate a property, for `payload!`.
#[doc(hidden)]
pub fn validate<T: Payload>(
    value: &T,
    path: Path<'_>,
    constraints: &[&dyn Constraint],
    violations: &mut Vec<Violation>,
) {
    for constraint in constraints {
        constraint.validate(value.subject(), &mut Context { path, violations });
    }
    if constraints.iter().any(|constraint| constraint.cascades()) {
        value.validate(path, violations);
    }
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

        impl $crate::Payload for $name {
            const OBJECT: bool = true;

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

            fn subject(&self) -> $crate::validator::Subject<'_> {
                $crate::validator::Subject::Object
            }

            #[allow(unused_variables)]
            fn validate(
                &self,
                path: $crate::validator::Path<'_>,
                violations: &mut ::std::vec::Vec<$crate::validator::Violation>,
            ) {
                $(
                    $crate::__private::validate(
                        &self.$field,
                        $crate::validator::Path::Property(
                            &path,
                            $crate::payload!(@name $field $($serialized)?),
                        ),
                        &[$($(&$constraint),+)?],
                        violations,
                    );
                )*
            }
        }
    };
    (@name $field:ident $serialized:literal) => { $serialized };
    (@name $field:ident) => { stringify!($field) };
    (@default $type:ty, $default:expr) => {
        ::std::option::Option::Some((|| $default) as fn() -> $type)
    };
    (@default $type:ty) => { ::std::option::Option::None };
}
