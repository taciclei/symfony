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

/// Whether the date exists, or None if this is not a date.
pub(super) fn date(value: &[u8]) -> Option<bool> {
    if value.len() != 10 || value[4] != b'-' || value[7] != b'-' {
        return None;
    }
    let number = |digits: &[u8]| {
        digits.iter().try_fold(0, |number, digit| {
            digit
                .is_ascii_digit()
                .then(|| number * 10 + u32::from(digit - b'0'))
        })
    };
    let (year, month, day) = (
        number(&value[..4])?,
        number(&value[5..7])?,
        number(&value[8..])?,
    );
    let leap = year % 4 == 0 && (year % 100 != 0 || year % 400 == 0);
    let days = match month {
        2 => 28 + u32::from(leap),
        4 | 6 | 9 | 11 => 30,
        1..=12 => 31,
        _ => 0,
    };
    Some(year != 0 && (1..=days).contains(&day))
}

/// The text that UuidValidator checks when it is not strict.
pub(super) fn loose_uuid(value: &[u8]) -> &[u8] {
    let wrapper = |byte: &u8| b"[]{}".contains(byte);
    let start = value.iter().take_while(|byte| wrapper(byte)).count();
    let end = value[start..].iter().rev().take_while(|byte| wrapper(byte));
    &value[start..value.len() - end.count()]
}

/// The code of the error that ends UuidValidator::validateStrict() or
/// UuidValidator::validateLoose().
pub(super) fn uuid(value: &[u8], strict: bool) -> Option<&'static str> {
    const TOO_SHORT: &str = "aa314679-dac9-4f54-bf97-b2049df8f2a3";
    const TOO_LONG: &str = "494897dd-36f8-4d31-8923-71a8d5f3000d";
    const CHARACTERS: &str = "51120b12-a2bc-41bf-aa53-cd73daf330d0";
    const HYPHEN: &str = "98469c83-0309-4f5d-bf95-a496dcaa869c";
    let (mut hyphen, mut size) = if strict { (8, 36) } else { (4, 39) };
    let mut index = 0;
    while index < size {
        let Some(byte) = value.get(index) else {
            return Some(TOO_SHORT);
        };
        if *byte == b'-' {
            if index != hyphen {
                return Some(HYPHEN);
            }
            if !strict || hyphen < 23 {
                hyphen += 5;
            }
        } else {
            if index == hyphen && !strict {
                hyphen += 4;
                size -= 1;
            }
            if !byte.is_ascii_hexdigit() {
                return Some(CHARACTERS);
            }
            if index == hyphen && strict {
                return Some(HYPHEN);
            }
        }
        index += 1;
    }
    // The strict validator continues after this error.
    (!strict && value.len() > index).then_some(TOO_LONG)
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
    use super::{Number, date, email, loose_uuid, uuid};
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
    fn dates() {
        for (value, expected) in [
            ("2024-02-29", Some(true)),
            ("1900-02-29", Some(false)),
            ("2000-02-29", Some(true)),
            ("2026-04-31", Some(false)),
            ("2026-12-31", Some(true)),
            ("2026-13-01", Some(false)),
            ("2026-01-00", Some(false)),
            ("0000-01-01", Some(false)),
            ("2026-1-010", None),
            ("2026-01-0a", None),
            ("2026-01-01\n", None),
        ] {
            assert_eq!(date(value.as_bytes()), expected, "{value:?}");
        }
    }

    #[test]
    fn uuids() {
        let text = b"018f4b5e-7c1a-7b3e-9d2f-3a4b5c6d7e8f";
        assert_eq!(uuid(text, true), None);
        assert_eq!(uuid(b"018f4b5e7c1a7b3e9d2f3a4b5c6d7e8f", false), None);
        assert_eq!(
            uuid(b"018f-4b5e-7c1a-7b3e-9d2f-3a4b-5c6d-7e8f", false),
            None
        );
        for size in 0..text.len() {
            assert!(uuid(&text[..size], true).is_some());
        }
        assert_eq!(uuid(text, false), None);
        assert_eq!(loose_uuid(b"[{a-}b]"), b"a-}b");
        assert_eq!(loose_uuid(b"{}["), b"");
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
