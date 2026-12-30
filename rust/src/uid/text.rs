//! The RFC 9562 text of a UUID, without anything that belongs to PHP. The
//! loops have a fixed length and no early exit, so that they become a few
//! vector instructions.

pub(crate) type Text = [u8; 36];
pub(crate) type Bytes = [u8; 16];

/// The bytes of the text that a dash follows, or not, by group of digits.
const GROUPS: [(usize, usize, usize); 5] =
    [(0, 0, 8), (9, 8, 4), (14, 12, 4), (19, 16, 4), (24, 20, 12)];

const DASHES: [bool; 36] = {
    let mut dashes = [false; 36];
    dashes[8] = true;
    dashes[13] = true;
    dashes[18] = true;
    dashes[23] = true;
    dashes
};

/// Write a UUID in lower case, or return nothing when the format is wrong.
#[inline]
pub(crate) fn normalize(text: &Text) -> Option<Text> {
    let mut output = [0; 36];
    let mut valid = true;
    for index in 0..36 {
        let byte = text[index];
        // This bit is already set in the digits and in the dash.
        let lower = byte | 0x20;
        let digit = byte.wrapping_sub(b'0') < 10;
        let letter = lower.wrapping_sub(b'a') < 6;
        let dash = byte == b'-';
        valid &= (DASHES[index] & dash) | (!DASHES[index] & (digit | letter));
        output[index] = lower;
    }
    valid.then_some(output)
}

/// Repeat a byte in the eight places of a word.
const fn all(byte: u8) -> u64 {
    u64::from_ne_bytes([byte; 8])
}

/// Read the bytes of a UUID in any case.
#[inline]
pub(crate) fn decode(text: &Text) -> Option<Bytes> {
    let text = normalize(text)?;
    let mut digits = [0; 32];
    for (from, to, length) in GROUPS {
        digits[to..to + length].copy_from_slice(&text[from..from + length]);
    }
    let mut bytes = [0; 16];
    for (digits, bytes) in digits.as_chunks().0.iter().zip(bytes.as_chunks_mut().0) {
        // Eight digits at once. Only the letters have the bit 6.
        let word = u64::from_be_bytes(*digits);
        let word = (word & all(15)) + ((word >> 6) & all(1)) * 9;
        let word = (word | word >> 4) & 0x00FF_00FF_00FF_00FF;
        let word = (word | word >> 8) & 0x0000_FFFF_0000_FFFF;
        #[allow(clippy::cast_possible_truncation)]
        let value = (word | word >> 16) as u32;
        *bytes = value.to_be_bytes();
    }
    Some(bytes)
}

/// Write the bytes of a UUID in lower case.
#[inline]
pub(crate) fn encode(bytes: Bytes) -> Text {
    let mut digits = [0; 32];
    for (digits, bytes) in digits.as_chunks_mut().0.iter_mut().zip(bytes.as_chunks().0) {
        // Eight digits at once. A value above 9 becomes a letter.
        let word = u64::from(u32::from_be_bytes(*bytes));
        let word = (word | word << 16) & 0x0000_FFFF_0000_FFFF;
        let word = (word | word << 8) & 0x00FF_00FF_00FF_00FF;
        let word = (word | word << 4) & all(15);
        let letters = ((word + all(6)) >> 4) & all(1);
        *digits = (word + all(b'0') + letters * u64::from(b'a' - 10 - b'0')).to_be_bytes();
    }
    let mut text = [b'-'; 36];
    for (from, to, length) in GROUPS {
        text[from..from + length].copy_from_slice(&digits[to..to + length]);
    }
    text
}

/// What Uuid::fromString() creates for an identifier.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Kind {
    /// No class of its own: another variant, or a version without a class.
    Other,
    Nil,
    Max,
    /// The versions 1 and 3 to 8, with the variant of the RFC.
    Version(u8),
}

/// Choose the class of a UUID in lower case.
#[inline]
pub(crate) fn kind(text: &Text) -> Kind {
    if matches!(text[19], b'8' | b'9' | b'a' | b'b') {
        return match text[14] {
            digit @ (b'1' | b'3'..=b'8') => Kind::Version(digit - b'0'),
            _ => Kind::Other,
        };
    }
    if text == b"00000000-0000-0000-0000-000000000000" {
        Kind::Nil
    } else if text == b"ffffffff-ffff-ffff-ffff-ffffffffffff" {
        Kind::Max
    } else {
        Kind::Other
    }
}

#[cfg(test)]
mod tests {
    use super::{Kind, decode, encode, kind, normalize};

    const TEXT: &[u8; 36] = b"01890a5d-ac96-774b-bcce-b302099a8057";

    #[test]
    fn keeps_every_byte() {
        for byte in 0..=u8::MAX {
            let bytes = std::array::from_fn(|index| byte.wrapping_add(17 * index as u8));
            let text = encode(bytes);
            assert_eq!(Some(bytes), decode(&text));
            assert_eq!(
                Some(text),
                normalize(&text.map(|byte| byte.to_ascii_uppercase()))
            );
        }
        assert_eq!(TEXT, &encode(decode(TEXT).unwrap()));
    }

    #[test]
    fn accepts_digits_and_dashes_in_their_place_only() {
        for index in 0..36 {
            for byte in 0..=u8::MAX {
                let mut text = *TEXT;
                text[index] = byte;
                let valid = if matches!(index, 8 | 13 | 18 | 23) {
                    byte == b'-'
                } else {
                    byte.is_ascii_hexdigit()
                };
                let expected = valid.then(|| text.map(|byte| byte.to_ascii_lowercase()));
                assert_eq!(expected, normalize(&text));
                assert_eq!(valid, decode(&text).is_some());
            }
        }
    }

    #[test]
    fn chooses_the_class() {
        let with = |version, variant| {
            let mut text = *TEXT;
            text[14] = version;
            text[19] = variant;
            kind(&text)
        };
        for version in *b"13456789" {
            let expected = match version {
                b'9' => Kind::Other,
                _ => Kind::Version(version - b'0'),
            };
            for variant in *b"0123456789abcdef" {
                let known = b"89ab".contains(&variant);
                let expected = if known { expected } else { Kind::Other };
                assert_eq!(expected, with(version, variant));
            }
        }
        for version in *b"029abcdef" {
            assert_eq!(Kind::Other, with(version, b'8'));
        }
        assert_eq!(Kind::Nil, kind(&encode([0; 16])));
        assert_eq!(Kind::Max, kind(&encode([255; 16])));
    }
}
