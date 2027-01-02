//! The constraints of a list, and the ones that contain other constraints.

use std::hash::{BuildHasher, RandomState};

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

/// The first value of a list that is equal to a previous one.
///
/// A set of keys would take several times the memory of a list of numbers. This table
/// has 8 bytes for each place, at most 3 of 4 in use: the position of a value plus one,
/// or 0 when the place is free, then 32 bits of the hash of its key, which avoid most of
/// the comparisons and are enough to move the value to a larger table.
fn repeated<T: Payload>(list: &[T]) -> Option<&T> {
    // The keys of the hash are random: a client cannot choose values that collide.
    let state = RandomState::new();
    let mut places = vec![(0_u32, 0_u32); 16];
    let mut used = 0;
    for (index, item) in list.iter().enumerate() {
        let key = key(item);
        if !key.is_comparable() {
            continue;
        }
        if used * 4 >= places.len() * 3 {
            let mut larger = vec![(0, 0); places.len() * 2];
            for entry in places.into_iter().filter(|entry| entry.0 != 0) {
                let free = probe(&larger, entry.1, |_| false);
                larger[free] = entry;
            }
            places = larger;
        }
        #[allow(clippy::cast_possible_truncation)]
        let hash = state.hash_one(&key) as u32;
        let place = probe(&places, hash, |known| self::key(&list[known]) == key);
        if places[place].0 != 0 {
            return Some(item);
        }
        places[place] = (u32::try_from(index + 1).expect("A list is too long."), hash);
        used += 1;
    }
    None
}

/// The place of a value that has this hash and that is the one to find, or a free one.
fn probe(places: &[(u32, u32)], hash: u32, found: impl Fn(usize) -> bool) -> usize {
    let mut place = hash as usize % places.len();
    while places[place].0 != 0 && !(places[place].1 == hash && found(places[place].0 as usize - 1))
    {
        place = (place + 1) % places.len();
    }
    place
}

/// A list without two equal values. As with Symfony, this is for texts, numbers,
/// booleans, dates, enumerations, and lists of them: two other objects, such as two
/// `Uuid` or two structures, are always different.
pub struct Unique;

impl<T: Payload> Constraint<[T]> for Unique {
    fn validate(&self, value: Option<&[T]>, context: &mut Context<'_>) {
        if let Some(item) = repeated(value.unwrap_or_default()) {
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

#[cfg(test)]
mod tests {
    use super::repeated;

    #[test]
    fn finds_the_first_repeated_value_of_a_list_of_any_size() {
        for size in [0, 1, 2, 11, 12, 13, 24, 25, 1000, 50_000] {
            // Each value is different: the multiplier is odd.
            let mut list: Vec<i64> = (0..size)
                .map(|index: i64| index.wrapping_mul(0x9e37_79b9_7f4a_7c15_u64.cast_signed()))
                .collect();
            assert!(repeated(&list).is_none(), "{size} different values");
            for first in [0, size / 2, size - 1] {
                let Some(value) = usize::try_from(first)
                    .ok()
                    .and_then(|at| list.get(at))
                    .copied()
                else {
                    continue;
                };
                list.push(value);
                let found = repeated(&list).map(std::ptr::from_ref);
                assert_eq!(found, list.last().map(std::ptr::from_ref));
                list.pop();
            }
        }
    }

    #[test]
    fn two_values_that_are_not_comparable_are_different() {
        let mut list = vec![f64::NAN; 100];
        assert!(repeated(&list).is_none());
        list.extend([0.5, 0.5]);
        assert_eq!(repeated(&list), Some(&0.5));
        assert_eq!(repeated(&[None, Some(1_i64), None]), Some(&None));
    }
}
