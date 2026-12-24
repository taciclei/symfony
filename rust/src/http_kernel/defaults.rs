#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(crate) enum DefaultArgument {
    Declared,
    Null,
    Unresolved,
}

pub(crate) fn select(
    declared: bool,
    typed: bool,
    nullable: bool,
    variadic: bool,
) -> DefaultArgument {
    if declared {
        DefaultArgument::Declared
    } else if typed && nullable && !variadic {
        DefaultArgument::Null
    } else {
        DefaultArgument::Unresolved
    }
}

#[cfg(test)]
mod tests {
    use super::{DefaultArgument::*, select};

    #[test]
    fn declared_default_takes_precedence() {
        for bits in 0..8 {
            assert_eq!(
                select(true, bits & 1 != 0, bits & 2 != 0, bits & 4 != 0),
                Declared
            );
        }
    }

    #[test]
    fn only_a_typed_nullable_single_argument_gets_implicit_null() {
        for bits in 0..8 {
            let expected = if bits == 3 { Null } else { Unresolved };
            assert_eq!(
                select(false, bits & 1 != 0, bits & 2 != 0, bits & 4 != 0),
                expected
            );
        }
    }
}
