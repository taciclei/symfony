//! Lossless controller argument conversions. Ambiguous values stay in PHP
//! for its normal warnings, exceptions and weak typing.
use std::str::FromStr;

/// The caller selects the signed integer type matching PHP on this platform.
/// Controller arguments accept zero padding, unlike ParameterBag::getInt.
pub(super) fn integer<T: FromStr>(bytes: &[u8]) -> Option<T> {
    if bytes.len() > 20 {
        return None;
    }
    std::str::from_utf8(bytes).ok()?.parse().ok()
}

/// PHP reads an integer token before converting it to a float, so "-0"
/// becomes positive zero. A decimal point preserves the sign. Leave long
/// inputs, exponents, whitespace and diagnostics to the PHP conversion.
pub(super) fn decimal(bytes: &[u8]) -> Option<f64> {
    if bytes.len() > 16 {
        return None;
    }
    let text = std::str::from_utf8(bytes).ok()?;
    let digits = text.strip_prefix(['+', '-']).unwrap_or(text);
    if !digits
        .bytes()
        .all(|byte| byte.is_ascii_digit() || byte == b'.')
    {
        return None;
    }
    let result = text.parse::<f64>().ok()?;
    Some(if result == 0.0 && !digits.contains('.') {
        0.0
    } else {
        result
    })
}

pub(super) fn flag(bytes: &[u8]) -> Option<bool> {
    match bytes {
        b"1" => Some(true),
        b"0" | b"" => Some(false),
        _ if bytes.eq_ignore_ascii_case(b"yes")
            || bytes.eq_ignore_ascii_case(b"true")
            || bytes.eq_ignore_ascii_case(b"on") =>
        {
            Some(true)
        }
        _ if bytes.eq_ignore_ascii_case(b"no")
            || bytes.eq_ignore_ascii_case(b"false")
            || bytes.eq_ignore_ascii_case(b"off") =>
        {
            Some(false)
        }
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::{decimal, flag, integer};

    #[test]
    fn decimal_conversion_preserves_the_sign_of_fractional_zero() {
        assert_eq!(decimal(b"-00").map(f64::to_bits), Some(0_f64.to_bits()));
        assert_eq!(
            decimal(b"-0.00").map(f64::to_bits),
            Some((-0_f64).to_bits())
        );
        assert_eq!(decimal(b"+003.25"), Some(3.25));
        assert_eq!(decimal(b"-.5"), Some(-0.5));
        for value in [
            b"01.2.3".as_slice(),
            b"INF",
            b"NaN",
            b"2e2",
            b" 7",
            b"12345678901234567",
        ] {
            assert_eq!(decimal(value), None);
        }
    }

    #[test]
    fn accept_signed_and_padded_integers_within_the_target_width() {
        assert_eq!(integer::<i32>(b"+006"), Some(6));
        assert_eq!(integer::<i32>(b"-07"), Some(-7));
        assert_eq!(integer::<i32>(b"2147483648"), None);
        assert_eq!(integer::<i64>(b"2147483648"), Some(2147483648));
        assert_eq!(integer::<i64>(b"-9223372036854775808"), Some(i64::MIN));
        assert_eq!(integer::<i64>(b"9223372036854775808"), None);
    }

    #[test]
    fn delegate_lossy_or_ambiguous_values() {
        for input in [
            b"".as_slice(),
            b"4.5",
            b"2e2",
            b" 06",
            b"7\0",
            b"\xff",
            b"0000000000000000000001",
        ] {
            assert_eq!(integer::<i64>(input), None);
        }
    }

    #[test]
    fn only_convert_unambiguous_boolean_strings() {
        for input in [b"1".as_slice(), b"On", b"TRUE", b"yES"] {
            assert_eq!(flag(input), Some(true));
        }
        for input in [b"0".as_slice(), b"OFF", b"falSE", b"no", b""] {
            assert_eq!(flag(input), Some(false));
        }
        for input in [b"01".as_slice(), b" true ", b"t", b"2", b"off\0", b"\xff"] {
            assert_eq!(flag(input), None);
        }
    }
}
