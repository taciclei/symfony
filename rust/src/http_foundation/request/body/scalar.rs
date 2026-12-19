use ext_php_rs::types::ZendLong;

// Request rejects top-level scalars. Determine the PHP result type
// without constructing a PHP scalar. Leave Unicode escapes, malformed
// input and long documents to the original decoder.
pub(super) fn kind(bytes: &[u8]) -> Option<&'static str> {
    if bytes.len() > 4096 && !matches!(bytes, [b'"', .., b'"'] if bytes.len() <= 65_536) {
        return None;
    }
    let mut token = bytes;
    while matches!(token.first(), Some(b' ' | b'\n' | b'\r' | b'\t')) {
        token = &token[1..];
    }
    while matches!(token.last(), Some(b' ' | b'\n' | b'\r' | b'\t')) {
        token = &token[..token.len() - 1];
    }
    match token {
        b"true" | b"false" => Some("bool"),
        b"null" => Some("null"),
        [b'"', text @ ..] if super::text::quoted(text).is_some_and(|(_, rest)| rest.is_empty()) => {
            Some("string")
        }
        [b'-' | b'0'..=b'9', ..] => number(token),
        _ => None,
    }
}

fn digits(input: &[u8]) -> Option<&[u8]> {
    let count = input.iter().take_while(|b| b.is_ascii_digit()).count();
    (count != 0).then_some(&input[count..])
}

fn number(token: &[u8]) -> Option<&'static str> {
    let integral = token.strip_prefix(b"-").unwrap_or(token);
    let mut rest = if let Some(tail) = integral.strip_prefix(b"0") {
        tail
    } else {
        digits(integral)?
    };
    if rest.is_empty() {
        // JSON_BIGINT_AS_STRING applies only to integers outside zend_long.
        return Some(
            if std::str::from_utf8(token).ok()?.parse::<ZendLong>().is_ok() {
                "int"
            } else {
                "string"
            },
        );
    }
    if let Some(tail) = rest.strip_prefix(b".") {
        rest = digits(tail)?;
    }
    if let [b'e' | b'E', exp @ ..] = rest {
        rest = digits(match exp {
            [b'+' | b'-', tail @ ..] => tail,
            _ => exp,
        })?;
    }
    rest.is_empty().then_some("float")
}

#[cfg(test)]
mod tests {
    use super::{ZendLong, kind};

    #[test]
    fn classify_complete_json_scalars() {
        for (src, expected) in [
            (" \tnull\r\n", "null"),
            ("false", "bool"),
            ("true", "bool"),
            ("\"é\"", "string"),
            ("\"\"", "string"),
            ("-0", "int"),
            ("-0.01", "float"),
            ("1e9999", "float"),
            ("3.5E-0", "float"),
        ] {
            assert_eq!(kind(src.as_bytes()), Some(expected));
        }
        for limit in [ZendLong::MIN, ZendLong::MAX] {
            assert_eq!(kind(limit.to_string().as_bytes()), Some("int"));
            assert_eq!(kind(format!("{limit}0").as_bytes()), Some("string"));
        }
    }

    #[test]
    fn leave_errors_and_unicode_escapes_to_the_decoder() {
        for src in [
            "",
            " ",
            "null\x0b",
            "true false",
            "true\0",
            "-",
            "+0",
            "-.1",
            "01",
            "-00",
            "00e8",
            "1e",
            "1e+",
            "1.e2",
            "2..2",
            "3e--4",
            "1e1e1",
            ".1",
            "1E 3",
            "\"a\\u0011\"",
            "\"a\n\"",
            "\"a\"b\"",
            "{}",
            "[1]",
        ] {
            assert_eq!(kind(src.as_bytes()), None, "{src:?}");
        }
        assert_eq!(kind(b"\"\xff\""), None);
        assert_eq!(kind(&[b'9'; 4097]), None);
    }
}
