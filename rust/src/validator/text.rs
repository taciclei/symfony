//! The parts of a text that a validator reads.
use std::cmp::Ordering;

/// A longer address can reach the limits of PCRE.
pub(super) const EMAIL: usize = 1000;
/// The characters before the "@".
const LOCAL: [bool; 256] = {
    let mut accepted = [false; 256];
    let mut byte = 0;
    while byte < 128u8 {
        accepted[byte as usize] = byte.is_ascii_alphanumeric();
        byte += 1;
    }
    let others = b".!#$%&'*+/=?^_`{|}~-";
    let mut index = 0;
    while index < others.len() {
        accepted[others[index] as usize] = true;
        index += 1;
    }
    accepted
};
/// The integers up to this one are exact as floats.
const EXACT: u64 = 1 << 53;

/// EmailValidator::PATTERN_HTML5 and EmailValidator::PATTERN_HTML5_ALLOW_NO_TLD
pub(super) fn email(value: &[u8], without_domain: bool) -> bool {
    let Some(at) = value.iter().position(|&byte| byte == b'@') else {
        return false;
    };
    let (local, domain) = (&value[..at], &value[at + 1..]);
    value.len() <= EMAIL
        && !local.is_empty()
        && local.iter().all(|&byte| LOCAL[usize::from(byte)])
        && (without_domain || domain.contains(&b'.'))
        && domain.split(|&byte| byte == b'.').all(|label| {
            matches!(label.len(), 1..=63)
                && label[0].is_ascii_alphanumeric()
                && label[label.len() - 1].is_ascii_alphanumeric()
                && label
                    .iter()
                    .all(|&byte| byte.is_ascii_alphanumeric() || byte == b'-')
        })
}

#[derive(Clone, Copy, Debug, PartialEq)]
pub(super) enum Number {
    Integer(i64),
    Float(f64),
}

impl Number {
    /// Read a plain decimal number. PHP also accepts other notations.
    pub(super) fn parse(text: &[u8]) -> Option<Self> {
        let digits = text.strip_prefix(b"-").unwrap_or(text);
        if digits.len() > 16 {
            return None;
        }
        let number = std::str::from_utf8(text).ok()?;
        let all = |digits: &[u8]| !digits.is_empty() && digits.iter().all(u8::is_ascii_digit);
        match digits.iter().position(|&byte| byte == b'.') {
            None if all(digits) => number.parse().ok().map(Self::Integer),
            Some(point) if all(&digits[..point]) && all(&digits[point + 1..]) => {
                number.parse().ok().map(Self::Float)
            }
            _ => None,
        }
    }

    /// None if the numbers are not comparable without a loss.
    pub(super) fn compare(self, other: Self) -> Option<Ordering> {
        if let (Self::Integer(left), Self::Integer(right)) = (self, other) {
            return Some(left.cmp(&right));
        }
        let float = |number| match number {
            Self::Float(value) => Some(value),
            Self::Integer(value) => (value.unsigned_abs() <= EXACT).then_some(value as f64),
        };
        float(self)?.partial_cmp(&float(other)?)
    }
}

#[cfg(test)]
mod tests {
    use super::{Number, email};
    use std::cmp::Ordering;

    #[test]
    fn addresses() {
        let label = "a".repeat(63);
        for (value, html5, without_domain) in [
            ("ada@example.com", true, true),
            ("a.b+c/d'e@x-y.example", true, true),
            ("ada@localhost", false, true),
            ("ada@example.com\n", false, false),
            ("ada@-example.com", false, false),
            ("ada@example-.com", false, false),
            ("ada@example..com", false, false),
            ("ada@.com", false, false),
            ("ada@example.com.", false, false),
            ("@example.com", false, false),
            ("ada@", false, false),
            ("ada", false, false),
            ("a@b@example.com", false, false),
            ("a\\b@example.com", false, false),
            ("a b@example.com", false, false),
            ("é@example.com", false, false),
            ("ada@é.com", false, false),
            ("", false, false),
            (&format!("a@{label}.c"), true, true),
            (&format!("a@{label}a.c"), false, false),
        ] {
            assert_eq!(email(value.as_bytes(), false), html5, "{value:?}");
            assert_eq!(email(value.as_bytes(), true), without_domain, "{value:?}");
        }
        assert!(!email(
            format!("{}@b.c", "a".repeat(1000)).as_bytes(),
            false
        ));
    }

    #[test]
    fn numbers() {
        use Number::{Float, Integer};
        for (text, expected) in [
            ("12", Some(Integer(12))),
            ("-007", Some(Integer(-7))),
            ("12.50", Some(Float(12.5))),
            ("-0.5", Some(Float(-0.5))),
            ("", None),
            ("-", None),
            (".5", None),
            ("5.", None),
            ("1.2.3", None),
            ("1e3", None),
            (" 1", None),
            ("+1", None),
            ("0x1", None),
            ("12345678901234567", None),
        ] {
            assert_eq!(Number::parse(text.as_bytes()), expected, "{text:?}");
        }
        let compare = |left: Number, right| left.compare(right);
        assert_eq!(compare(Integer(1), Float(1.5)), Some(Ordering::Less));
        assert_eq!(
            compare(Integer(i64::MAX), Integer(0)),
            Some(Ordering::Greater)
        );
        assert_eq!(compare(Integer(i64::MAX), Float(0.0)), None);
        assert_eq!(compare(Float(f64::NAN), Integer(0)), None);
    }
}
