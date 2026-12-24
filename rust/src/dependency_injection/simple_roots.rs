//! A root can skip the temporary-variable pass when every constructor
//! reference already has a known no-op action. Setup happens after instance
//! generation, so its objects always need a fresh decision in PHP.

use super::validity::TagValue;

pub(super) fn classify<T: TagValue>(inputs: [&T; 5], setup: bool, tracked: bool) -> Option<bool> {
    with_references(inputs, setup, tracked, |_| false)
}

pub(super) fn with_references<T: TagValue>(
    inputs: [&T; 5],
    setup: bool,
    tracked: bool,
    skip: impl Fn(&T) -> bool,
) -> Option<bool> {
    // A tracked root without setup also needs an instance variable, but
    // does not emit the blank line that precedes setup instructions.
    if tracked && !setup {
        return None;
    }
    let mut remaining = 4096;
    inputs
        .into_iter()
        .enumerate()
        .all(|(index, value)| plain(value, 0, &mut remaining, &|item| index < 2 && skip(item)))
        .then_some(!setup)
}

fn plain<T: TagValue>(
    value: &T,
    depth: u8,
    remaining: &mut usize,
    skip: &impl Fn(&T) -> bool,
) -> bool {
    if *remaining == 0 || depth > 32 {
        return false;
    }
    *remaining -= 1;
    value.scalar_or_null()
        || skip(value)
        || value.all_children(|child| plain(child, depth + 1, remaining, skip))
}

#[cfg(test)]
mod tests {
    use super::*;

    enum Value {
        Literal,
        Array(Vec<Value>),
        Object,
    }

    impl TagValue for Value {
        fn scalar_or_null(&self) -> bool {
            matches!(self, Self::Literal)
        }

        fn all_children(&self, visit: impl FnMut(&Self) -> bool) -> bool {
            matches!(self, Self::Array(items) if items.iter().all(visit))
        }
    }

    #[test]
    fn plain_arguments_allow_direct_return() {
        let tree = Value::Array(vec![Value::Array(vec![Value::Literal])]);
        assert_eq!(classify([&tree; 5], false, false), Some(true));
        assert_eq!(classify([&tree; 5], true, false), Some(false));
    }

    #[test]
    fn reset_without_setup_keeps_its_own_spacing() {
        assert_eq!(classify([&Value::Literal; 5], false, true), None);
        assert_eq!(classify([&Value::Literal; 5], true, true), Some(false));
    }

    #[test]
    fn inspect_every_source_of_inline_definitions() {
        let nested = Value::Array(vec![Value::Literal, Value::Array(vec![Value::Object])]);
        for i in 0..5 {
            let mut fields = [&Value::Literal; 5];
            fields[i] = &nested;
            assert_eq!(classify(fields, true, false), None);
        }
    }

    #[test]
    fn shared_work_limit_and_depth_bound() {
        let many = Value::Array((0..820).map(|_| Value::Literal).collect());
        assert_eq!(classify([&many; 5], false, false), None);
        let deep = (0..33).fold(Value::Literal, |v, _| Value::Array(vec![v]));
        assert_eq!(classify([&deep; 5], false, false), None);
    }
}

#[cfg(test)]
mod reference_tests {
    use super::*;

    enum Input {
        Literal,
        Id(u8),
        List(Vec<Input>),
    }

    impl TagValue for Input {
        fn scalar_or_null(&self) -> bool {
            matches!(self, Self::Literal)
        }
        fn all_children(&self, visit: impl FnMut(&Self) -> bool) -> bool {
            matches!(self, Self::List(items) if items.iter().all(visit))
        }
    }

    #[test]
    fn skip_only_the_two_constructor_fields() {
        let values = Input::List(vec![Input::Id(7), Input::Literal]);
        for index in 0..5 {
            let mut fields = [&Input::Literal; 5];
            fields[index] = &values;
            let skip = |item: &Input| matches!(item, Input::Id(7));
            assert_eq!(
                with_references(fields, true, false, skip),
                (index < 2).then_some(false)
            );
            assert_eq!(with_references(fields, false, true, skip), None);
        }
    }

    #[test]
    fn a_single_required_assignment_keeps_the_whole_pass() {
        let values = Input::List(vec![Input::Id(7), Input::List(vec![Input::Id(8)])]);
        let mut fields = [&Input::Literal; 5];
        fields[0] = &values;
        assert_eq!(
            with_references(fields, false, false, |v| matches!(v, Input::Id(7))),
            None
        );
        assert_eq!(
            with_references(fields, false, false, |v| matches!(v, Input::Id(_))),
            Some(true)
        );
    }

    #[test]
    fn skipped_references_still_count_toward_the_work_limit() {
        for size in [4091, 4092] {
            let values = Input::List((0..size).map(|_| Input::Id(7)).collect());
            let mut fields = [&Input::Literal; 5];
            fields[1] = &values;
            assert_eq!(
                with_references(fields, false, false, |v| matches!(v, Input::Id(7))),
                (size == 4091).then_some(true)
            );
        }
    }
}
