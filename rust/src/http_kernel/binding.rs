#[derive(Debug, PartialEq, Eq)]
pub(crate) enum Binding<T> {
    Value(T),
    Skip,
    Reflect,
}

/// A named view can be incomplete while listeners are replacing arguments.
/// Request a literal only for a missing optional position. A dynamic default
/// delegates the complete snapshot to PHP before any constructor runs.
pub(crate) fn bind<T>(
    index: u32,
    required: u32,
    supplied: Option<T>,
    literal: impl FnOnce() -> Option<T>,
) -> Binding<T> {
    match supplied {
        Some(value) => Binding::Value(value),
        None if index < required => Binding::Skip,
        None => literal().map_or(Binding::Reflect, Binding::Value),
    }
}

#[cfg(test)]
mod tests {
    use super::{Binding, bind};

    #[test]
    fn supplied_null_wins_over_a_default() {
        assert_eq!(
            bind(1, 1, Some(None::<i32>), || unreachable!()),
            Binding::Value(None)
        );
    }

    #[test]
    fn missing_required_positions_are_omitted() {
        assert_eq!(bind::<i32>(0, 1, None, || unreachable!()), Binding::Skip);
    }

    #[test]
    fn optional_positions_distinguish_null_from_an_expression() {
        assert_eq!(bind(1, 1, None, || Some(None::<i32>)), Binding::Value(None));
        assert_eq!(bind::<i32>(1, 1, None, || None), Binding::Reflect);
    }
}
