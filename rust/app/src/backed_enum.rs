//! The backed enumerations of PHP.

use std::borrow::Cow;

use crate::extract::PathValue;
use crate::input::Input;
use crate::payload::{Kind, Payload, Reader, integer};
use crate::validator::{Key, Path, Subject};

/// An enumeration whose cases have a value. Write it with
/// [`backed_enum!`](crate::backed_enum!).
pub trait BackedEnum: Copy + 'static {
    /// `i64` or `&'static str`
    type Backing: Backing;
    const NAME: &'static str;
    const CASES: &'static [Self];

    /// `$case->value`
    fn backing(self) -> Self::Backing;

    /// `$case->name`
    fn case(self) -> &'static str;

    /// `Status::tryFrom($value)`
    fn try_from_backing(value: Self::Backing) -> Option<Self> {
        let mut cases = Self::CASES.iter().copied();
        cases.find(|case| case.backing() == value)
    }
}

/// The type of the values of an enumeration.
pub trait Backing: Copy + PartialEq {
    #[doc(hidden)]
    const NAME: &'static str;

    #[doc(hidden)]
    fn show(self) -> String;

    /// Whether PHP converts this text to this value.
    #[doc(hidden)]
    fn is(self, text: &str) -> bool;
}

impl Backing for &'static str {
    const NAME: &'static str = "string";

    fn show(self) -> String {
        format!("\"{self}\"")
    }

    fn is(self, text: &str) -> bool {
        self == text
    }
}

impl Backing for i64 {
    const NAME: &'static str = "int";

    fn show(self) -> String {
        self.to_string()
    }

    fn is(self, text: &str) -> bool {
        integer(text) == Some(self)
    }
}

fn find<T: BackedEnum>(text: &str) -> Option<T> {
    let mut cases = T::CASES.iter().copied();
    cases.find(|case| case.backing().is(text))
}

impl<T: BackedEnum> PathValue for T {
    fn parse(text: &str) -> Option<Self> {
        find(text)
    }
}

impl<T: BackedEnum> Subject for T {
    fn format(&self) -> String {
        self.case().into()
    }

    fn key(&self) -> Key<'_> {
        Key::Case(self.case())
    }
}

impl<T: BackedEnum> Payload for T {
    type Value = Self;
    const KIND: Kind = Kind::Class;

    fn name() -> Cow<'static, str> {
        T::NAME.into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let (value, given) = match input {
            Input::Text(text) => (find(&text), "string"),
            Input::Integer(number) => (find(&number.to_string()), "int"),
            _ => {
                let hint = format!(
                    "The data is neither an integer nor a string, you should pass an integer or a string that can be parsed as an enumeration case of type {}.",
                    T::NAME
                );
                reader.refuse(path, Some("int|string".into()), Some(hint));
                return None;
            }
        };
        let expected = T::Backing::NAME;
        if value.is_none() && given != expected {
            let hint = format!("The data must be of type {expected}");
            reader.refuse(path, Some(expected.into()), Some(hint));
        } else if value.is_none() {
            let cases = T::CASES.iter().map(|case| case.backing().show());
            let cases = cases.collect::<Vec<_>>().join(", ");
            let hint = format!("The data must be one of the following values: {cases}");
            reader.refuse(path, None, Some(hint));
        }
        value
    }

    fn value(&self) -> Option<&Self> {
        Some(self)
    }
}

/// Define an enumeration that a request can send, a path can contain and a
/// response can show, like a backed enumeration of PHP.
///
/// ```
/// symfony_app::backed_enum! {
///     pub enum Status: string {
///         Draft = "draft",
///         Published = "published",
///     }
/// }
///
/// symfony_app::backed_enum! {
///     pub enum Priority: int { Low = 1, High = 2 }
/// }
///
/// use symfony_app::BackedEnum;
/// assert_eq!(Status::Draft.backing(), "draft");
/// assert_eq!(Priority::try_from_backing(2), Some(Priority::High));
/// ```
#[macro_export]
macro_rules! backed_enum {
    (
        $(#[$meta:meta])*
        $visibility:vis enum $name:ident: $backing:ident {
            $($(#[$case_meta:meta])* $case:ident = $value:expr),+ $(,)?
        }
    ) => {
        $(#[$meta])*
        #[derive(Clone, Copy, Debug, Eq, Hash, PartialEq)]
        $visibility enum $name {
            $($(#[$case_meta])* $case,)+
        }

        impl $crate::BackedEnum for $name {
            type Backing = $crate::backed_enum!(@type $backing);
            const NAME: &'static str = stringify!($name);
            const CASES: &'static [Self] = &[$(Self::$case),+];

            fn backing(self) -> Self::Backing {
                match self {
                    $(Self::$case => $value,)+
                }
            }

            fn case(self) -> &'static str {
                match self {
                    $(Self::$case => stringify!($case),)+
                }
            }
        }

        impl $crate::__private::Serialize for $name {
            fn serialize<S: $crate::__private::Serializer>(
                &self,
                serializer: S,
            ) -> ::std::result::Result<S::Ok, S::Error> {
                $crate::__private::Serialize::serialize(
                    &$crate::BackedEnum::backing(*self),
                    serializer,
                )
            }
        }
    };
    (@type string) => { &'static str };
    (@type int) => { i64 };
}
