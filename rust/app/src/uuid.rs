//! `Symfony\Component\Uid\Uuid`

use std::fmt;

use serde::{Serialize, Serializer};

use crate::extract::PathValue;
use crate::input::Input;
use crate::json::{Precision, float};
use crate::payload::{Kind, Payload, Reader};
use crate::validator::{Path, Subject};

/// An identifier such as `0189d6f0-1b2c-7abc-8def-0123456789ab`.
#[derive(Clone, Copy, Debug, Eq, Hash, Ord, PartialEq, PartialOrd)]
pub struct Uuid(u128);

impl Uuid {
    pub const fn from_u128(value: u128) -> Self {
        Self(value)
    }

    pub const fn as_u128(self) -> u128 {
        self.0
    }

    /// `Uuid::fromString()`, which also reads the base 58, the base 32 and the
    /// 16 bytes of an identifier.
    pub fn parse(text: &str) -> Option<Self> {
        const BASE58: &[u8] = b"123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz";
        const BASE32: &[u8] = b"0123456789ABCDEFGHJKMNPQRSTVWXYZ";
        let bytes = text.as_bytes();
        let read = |mut bytes: std::slice::Iter<'_, u8>, digits: &[u8]| {
            bytes.try_fold(0_u128, |value, byte| {
                let digit = digits.iter().position(|digit| digit == byte)?;
                let value = value.checked_mul(digits.len() as u128)?;
                value.checked_add(digit as u128)
            })
        };
        let value = match bytes.len() {
            16 => bytes.try_into().ok().map(u128::from_be_bytes),
            22 => read(bytes.iter(), BASE58),
            // The first digit has 3 bits only, or the number is too large.
            26 => read(bytes.to_ascii_uppercase().iter(), BASE32),
            36 => bytes.iter().enumerate().try_fold(0, |value, (at, byte)| {
                if matches!(at, 8 | 13 | 18 | 23) {
                    return (*byte == b'-').then_some(value);
                }
                Some(value << 4 | u128::from(char::from(*byte).to_digit(16)?))
            }),
            _ => None,
        };
        value.map(Self)
    }
}

impl fmt::Display for Uuid {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        let part = |shift: u32, digits: u32| (self.0 >> shift) & ((1 << (digits * 4)) - 1);
        write!(
            formatter,
            "{:08x}-{:04x}-{:04x}-{:04x}-{:012x}",
            part(96, 8),
            part(80, 4),
            part(64, 4),
            part(48, 4),
            part(0, 12)
        )
    }
}

impl Serialize for Uuid {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        serializer.collect_str(self)
    }
}

impl PathValue for Uuid {
    fn parse(text: &str) -> Option<Self> {
        Self::parse(text)
    }
}

impl Subject for Uuid {}

impl Payload for Uuid {
    type Value = Self;
    const KIND: Kind = Kind::Class;

    fn name() -> std::borrow::Cow<'static, str> {
        r"Symfony\Component\Uid\Uuid".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        let value = match input {
            Input::Text(text) => Self::parse(&text),
            // PHP converts a number to the text that the method expects.
            Input::Integer(value) => Self::parse(&value.to_string()),
            Input::Float(value) if value.is_finite() => {
                Self::parse(&float(value, Precision::Text, 'E'))
            }
            _ => None,
        };
        if value.is_none() {
            let hint = format!(
                "The data is not a valid \"{}\" string representation.",
                Self::name()
            );
            reader.refuse(path, Some("string".into()), Some(hint));
        }
        value
    }

    fn value(&self) -> Option<&Self> {
        Some(self)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn every_format_is_read() {
        // php -r 'echo Uuid::fromString($argv[1]);'
        for (text, expected) in [
            (
                "09748193-048A-4bfb-b825-8528cf74fdc1",
                "09748193-048a-4bfb-b825-8528cf74fdc1",
            ),
            (
                "2AifFTC3zXgZzK5fPrrprL",
                "09748193-048a-4bfb-b825-8528cf74fdc1",
            ),
            (
                "09ej0s614a9fxvg9c5537q9ze1",
                "09748193-048a-4bfb-b825-8528cf74fdc1",
            ),
            ("abcdefghijklmnop", "61626364-6566-6768-696a-6b6c6d6e6f70"),
        ] {
            assert_eq!(Uuid::parse(text).unwrap().to_string(), expected);
        }
        for text in [
            "",
            "09748193-048a-4bfb-b825-8528cf74fdcg",
            "09748193-048a-4bfb-b825_8528cf74fdc1",
            "09748193048a4bfbb8258528cf74fdc1",
            "zzzzzzzzzzzzzzzzzzzzzz",
            "81ARZ3NDEKTSV4RRFFQ69G5FAV",
            "01ARZ3NDEKTSV4RRFFQ69G5FAU",
        ] {
            assert_eq!(Uuid::parse(text), None, "{text}");
        }
    }
}
