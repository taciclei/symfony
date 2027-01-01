//! The constraints of a list, and the ones that contain other constraints.

use std::collections::HashSet;

use super::{Constraint, Context, Path, Subject, is_full};
use crate::payload::Payload;

/// What makes a value equal to another one of the same list, for `Unique`.
#[derive(Clone, Debug, Eq, Hash, PartialEq)]
#[non_exhaustive]
pub enum Key<'a> {
    Null,
    Bool(bool),
    Integer(i64),
    /// The bits of a float.
    Float(u64),
    Text(&'a str),
    /// The seconds and the microseconds of a date.
    Date(i64, u32),
    /// The case of an enumeration.
    Case(&'static str),
    List(Vec<Key<'a>>),
    /// A value that is not equal to any other one: another object, or NAN.
    Other {
        object: bool,
    },
}

impl Key<'_> {
    fn is_object(&self) -> bool {
        matches!(
            self,
            Self::Date(..) | Self::Case(_) | Self::Other { object: true }
        )
    }

    fn is_comparable(&self) -> bool {
        match self {
            Self::Other { .. } => false,
            Self::List(keys) => keys.iter().all(Self::is_comparable),
            _ => true,
        }
    }
}

pub(super) fn key<T: Payload>(value: &T) -> Key<'_> {
    value.value().map_or(Key::Null, T::Value::key)
}

/// A list without two equal values. As with Symfony, this is for texts, numbers,
/// booleans, dates, enumerations, and lists of them: two other objects, such as two
/// `Uuid` or two structures, are always different.
pub struct Unique;

impl<T: Payload> Constraint<[T]> for Unique {
    fn validate(&self, value: Option<&[T]>, context: &mut Context<'_>) {
        let mut known = HashSet::new();
        let repeated = value.unwrap_or_default().iter().find(|item| {
            let key = key(*item);
            key.is_comparable() && !known.insert(key)
        });
        if let Some(item) = repeated {
            let value = item.value().map_or("null".into(), T::Value::format);
            context.add(
                "This collection should contain only unique elements.",
                "7911c98d-b845-4da0-94b7-a8dac36bc55a",
                vec![("{{ value }}", value.into())],
            );
        }
    }
}

/// A constraint for each value of a list, or several of them in a tuple:
/// `All((NotBlank, Length::max(20)))`.
///
/// It cannot contain [`Valid`](super::Valid), which already looks at each object of
/// a list, nor [`Groups`]: this panics when the application starts.
pub struct All<C>(pub C);

impl<T: Payload, C: Constraint<T::Value>> Constraint<[T]> for All<C> {
    fn validate(&self, value: Option<&[T]>, context: &mut Context<'_>) {
        for (index, item) in value.unwrap_or_default().iter().enumerate() {
            let value = item.value();
            // Only the objects remember the constraints of another group.
            let done = context.again && value.is_some_and(|value| value.key().is_object());
            let mut context = Context {
                path: Path::Index(&context.path, index),
                violations: context.violations,
                again: context.again,
                done,
            };
            if !done || self.0.repeats() {
                self.0.validate(value, &mut context);
            }
            if is_full(context.violations) {
                break;
            }
        }
    }

    fn prepare(&self) {
        assert!(!self.0.cascades(), "Put Valid outside of All.");
        assert!(self.0.groups().is_none(), "Put Groups outside of All.");
        self.0.prepare();
    }

    fn repeats(&self) -> bool {
        true
    }
}

/// A constraint that is only for these validation groups, or several of them in a
/// tuple. Without it, a constraint is in the groups "Default" and the name of its
/// structure.
///
/// ```
/// use symfony_app::validator::{Groups, Length, NotBlank};
///
/// symfony_app::payload! {
///     struct Article {
///         #[assert(Length::max(100), Groups(&["publish"], NotBlank))]
///         title: Option<String>,
///     }
/// }
/// ```
///
/// A route chooses its groups with
/// [`Route::validation_groups()`](crate::Route::validation_groups).
pub struct Groups<C>(pub &'static [&'static str], pub C);

impl<T: ?Sized, C: Constraint<T>> Constraint<T> for Groups<C> {
    fn validate(&self, value: Option<&T>, context: &mut Context<'_>) {
        self.1.validate(value, context);
    }

    fn cascades(&self) -> bool {
        self.1.cascades()
    }

    fn groups(&self) -> Option<&'static [&'static str]> {
        Some(self.0)
    }

    fn prepare(&self) {
        assert!(self.1.groups().is_none(), "Groups contains other Groups.");
        self.1.prepare();
    }

    fn repeats(&self) -> bool {
        self.1.repeats()
    }
}

/// Several constraints in the place of one, for `All` and `Groups`.
macro_rules! tuples {
    ($(($($name:ident),*))*) => {$(
        #[allow(non_snake_case)]
        impl<T: ?Sized, $($name: Constraint<T>),*> Constraint<T> for ($($name,)*) {
            fn validate(&self, value: Option<&T>, context: &mut Context<'_>) {
                let ($($name,)*) = self;
                $(
                    if !context.done || $name.repeats() {
                        $name.validate(value, context);
                    }
                )*
            }

            fn prepare(&self) {
                let ($($name,)*) = self;
                $(
                    assert!(!$name.cascades(), "Put Valid outside of a tuple.");
                    assert!($name.groups().is_none(), "Put Groups outside of a tuple.");
                    $name.prepare();
                )*
            }

            fn repeats(&self) -> bool {
                let ($($name,)*) = self;
                $($name.repeats())||*
            }
        }
    )*};
}

tuples!((A, B)(A, B, C)(A, B, C, D)(A, B, C, D, E)(A, B, C, D, E, F));
