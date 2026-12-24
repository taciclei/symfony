//! Rules for collecting defaults and finalizing standard configuration children.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Action {
    Omit,
    Insert,
    Preserve,
    Descend,
    Delegate,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Node {
    Variable,
    Scalar,
    Boolean,
    Integer,
    Float,
    Enum,
    Array,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Value {
    Null,
    Boolean,
    Integer,
    Float,
    EmptyString,
    String,
    Array,
    Other,
}

impl Node {
    // getDefaultValue() collects declared defaults even for required children.
    // finalizeValue() checks for a missing required child before consulting it.
    pub(super) fn missing(self, required: bool, declared: bool) -> Action {
        if required {
            Action::Delegate
        } else if !declared {
            Action::Omit
        } else if self == Self::Array {
            Action::Descend
        } else {
            Action::Insert
        }
    }

    pub(super) fn present(self, value: Value, allow_empty: bool, nullable: bool) -> Action {
        use Value as V;
        let valid = match self {
            Self::Variable => allow_empty,
            Self::Scalar => match value {
                V::Null | V::EmptyString => allow_empty,
                V::Array | V::Other => false,
                _ => true,
            },
            Self::Boolean => value == V::Boolean || (nullable && value == V::Null),
            Self::Integer => value == V::Integer,
            // FloatNode validates a local cast. The returned integer keeps its type.
            Self::Float => matches!(value, V::Integer | V::Float),
            Self::Enum => false,
            Self::Array if value == V::Array => return Action::Descend,
            Self::Array => false,
        };
        if valid {
            Action::Preserve
        } else {
            Action::Delegate
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn required_precedes_a_declared_default() {
        for node in [Node::Variable, Node::Array, Node::Enum] {
            for declared in [false, true] {
                assert_eq!(node.missing(true, declared), Action::Delegate);
            }
            assert_eq!(node.missing(false, false), Action::Omit);
        }
    }

    #[test]
    fn nested_defaults_collect_children_without_required_checks() {
        assert_eq!(Node::Array.missing(false, true), Action::Descend);
        assert_eq!(Node::Scalar.missing(false, true), Action::Insert);
        assert_eq!(
            Node::Array.present(Value::Array, true, false),
            Action::Descend
        );
        assert_eq!(
            Node::Array.present(Value::Boolean, true, false),
            Action::Delegate
        );
    }

    #[test]
    fn null_is_a_present_value() {
        assert_eq!(
            Node::Boolean.present(Value::Null, true, false),
            Action::Delegate
        );
        assert_eq!(
            Node::Boolean.present(Value::Null, true, true),
            Action::Preserve
        );
        assert_eq!(
            Node::Variable.present(Value::Null, true, false),
            Action::Preserve
        );
        assert_eq!(
            Node::Enum.present(Value::String, true, false),
            Action::Delegate
        );
    }

    #[test]
    fn disallowing_empty_scalars_preserves_zero_and_false() {
        for value in [Value::Integer, Value::Float, Value::Boolean, Value::String] {
            assert_eq!(Node::Scalar.present(value, false, false), Action::Preserve);
        }
        for value in [Value::Null, Value::EmptyString, Value::Other, Value::Array] {
            assert_eq!(Node::Scalar.present(value, false, false), Action::Delegate);
        }
    }

    #[test]
    fn numeric_validation_keeps_integers_and_floats_distinct() {
        assert_eq!(
            Node::Integer.present(Value::Float, true, false),
            Action::Delegate
        );
        assert_eq!(
            Node::Float.present(Value::Integer, true, false),
            Action::Preserve
        );
        assert_eq!(
            Node::Float.present(Value::Float, true, false),
            Action::Preserve
        );
        assert_eq!(
            Node::Integer.present(Value::String, true, false),
            Action::Delegate
        );
    }
}
