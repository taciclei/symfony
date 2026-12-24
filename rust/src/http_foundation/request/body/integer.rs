// JSON_BIGINT_AS_STRING returns the original spelling of an integer that
// cannot fit in a zend_long. The block scanner starts well past that limit.
// Mixed tokens still need the scalar grammar or PHP's complete decoder.
#[inline]
pub(super) fn wide(bytes: &[u8]) -> bool {
    if !(32..=65_536).contains(&bytes.len()) {
        return false;
    }
    let magnitude = bytes.strip_prefix(b"-").unwrap_or(bytes);
    matches!(magnitude.first(), Some(b'1'..=b'9')) && digits(magnitude) == magnitude.len()
}

// Find the first non-digit, including a decimal point or exponent marker.
// Only skip blocks that consist entirely of ASCII digits.
#[inline]
pub(super) fn digits(input: &[u8]) -> usize {
    let mut offset = 0;
    for block in input.as_chunks::<32>().0 {
        if block.iter().fold(0_u8, |flags, &byte| {
            flags | u8::from(!byte.is_ascii_digit())
        }) != 0
        {
            break;
        }
        offset += 32;
    }
    offset
        + input[offset..]
            .iter()
            .take_while(|b| b.is_ascii_digit())
            .count()
}

#[cfg(test)]
mod tests {
    use super::{digits, wide};

    #[test]
    fn reject_non_digits_in_every_lane_and_tail() {
        for size in [31, 32, 33, 63, 64, 65, 127] {
            let mut input = vec![b'7'; size];
            assert_eq!(digits(&input), size);
            assert_eq!(wide(&input), size >= 32);
            for i in 0..size {
                for invalid in [0, b'/', b':', b'.', b'e', b' ', 0x80, 0xff] {
                    input[i] = invalid;
                    assert_eq!(digits(&input), i);
                    assert!(!wide(&input));
                }
                input[i] = b'7';
            }
        }
    }

    #[test]
    fn wide_integer_requires_a_complete_bounded_token() {
        let n = "9".repeat(4097);
        for prefix in ["", "-"] {
            assert!(wide(format!("{prefix}{n}").as_bytes()));
            assert!(!wide(format!("{prefix}0{n}").as_bytes()));
            assert!(!wide(format!("{prefix}{n}e0").as_bytes()));
        }
        assert!(!wide(format!("+{n}").as_bytes()));
        assert!(wide(&[b'1'; 65_536]));
        assert!(!wide(&[b'1'; 65_537]));
    }
}
