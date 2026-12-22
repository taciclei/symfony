//! A root with scalar leaves needs no temporary variables. Inspect the
//! constructor and setup together, before emitting any code. An object or a
//! reference must go through the ordinary walk in PHP, in its original order.

use super::validity::TagValue;

pub(super) fn classify<T: TagValue>(inputs: [&T; 5], setup: bool, tracked: bool) -> Option<bool> {
    // A tracked root without setup also needs an instance variable, but
    // does not emit the blank line that precedes setup instructions.
    if tracked && !setup {
        return None;
    }
    let mut remaining = 4096;
    inputs
        .into_iter()
        .all(|value| plain(value, 0, &mut remaining))
        .then_some(!setup)
}

fn plain(value: &impl TagValue, depth: u8, remaining: &mut usize) -> bool {
    if *remaining == 0 || depth > 32 {
        return false;
    }
    *remaining -= 1;
    value.scalar_or_null() || value.all_children(|child| plain(child, depth + 1, remaining))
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
