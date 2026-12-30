//! Recognize the usual requirements of a route without a regular expression.
//! A refusal only means that PHP has to check the value itself.

/// The ASCII bytes that one element of a pattern accepts.
#[derive(Clone, Copy)]
struct Set {
    ascii: u128,
    /// Accept any other byte, as "[^/]" and "." do.
    other: bool,
}

const fn range(first: u8, last: u8) -> u128 {
    let mut set = 0;
    let mut byte = first;
    while byte <= last {
        set |= 1 << byte;
        byte += 1;
    }
    set
}

const DIGITS: u128 = range(b'0', b'9');
const LETTERS: u128 = range(b'a', b'z') | range(b'A', b'Z');
const WORD: u128 = DIGITS | LETTERS | 1 << b'_';

/// Requirements ignore the case.
const fn fold(set: u128) -> u128 {
    let upper = set & range(b'A', b'Z');
    let lower = set & range(b'a', b'z');
    set | upper << 32 | lower >> 32
}

fn escape(byte: u8) -> Option<u128> {
    match byte {
        b'd' => Some(DIGITS),
        b'w' => Some(WORD),
        b'-' | b'.' | b'/' | b'_' => Some(1 << byte),
        _ => None,
    }
}

/// Read "[...]" after its first bracket.
fn class(input: &mut &[u8]) -> Option<Set> {
    // PCRE can read "[:a:]" as the name of a class.
    if matches!(input.first(), Some(b':' | b'.' | b'=')) {
        return None;
    }
    let negated = input.first() == Some(&b'^');
    if negated {
        *input = &input[1..];
    }
    let mut set = 0;
    let mut empty = true;
    loop {
        let (&byte, rest) = input.split_first()?;
        *input = rest;
        match byte {
            b']' if empty => return None,
            b']' => break,
            b'\\' => {
                let (&byte, rest) = input.split_first()?;
                *input = rest;
                set |= escape(byte)?;
                // "\w-x" has several readings.
                if matches!(input, [b'-', next, ..] if *next != b']') {
                    return None;
                }
            }
            b'-' if !empty && input.first() != Some(&b']') => return None,
            // PHP removes lookarounds first, even between brackets.
            b'[' | b'(' | b'#' | b'\0'..=b'\x1f' | b'\x7f'.. => return None,
            _ => {
                if let [b'-', last, ..] = *input
                    && *last != b']'
                {
                    if !last.is_ascii_alphanumeric()
                        || !byte.is_ascii_alphanumeric()
                        || *last < byte
                    {
                        return None;
                    }
                    set |= range(byte, *last);
                    *input = &input[2..];
                } else {
                    set |= 1 << byte;
                }
            }
        }
        empty = false;
    }
    let set = fold(set);
    Some(if negated {
        Set {
            ascii: !set,
            // Some letters and digits have a variant outside of ASCII.
            other: set & (LETTERS | DIGITS) == 0,
        }
    } else {
        Set {
            ascii: set,
            other: false,
        }
    })
}

/// Read the number of repetitions. None in the second place has no limit.
fn repetitions(input: &mut &[u8]) -> Option<(usize, Option<usize>)> {
    let (count, length) = match input.first() {
        Some(b'+') => ((1, None), 1),
        Some(b'*') => ((0, None), 1),
        Some(b'?') => ((0, Some(1)), 1),
        Some(b'{') => {
            let end = input.iter().position(|&byte| byte == b'}')?;
            let number = |text: &[u8]| {
                (matches!(text.len(), 1..=3) && text.iter().all(u8::is_ascii_digit)).then(|| {
                    text.iter()
                        .fold(0, |n, &byte| n * 10 + usize::from(byte - b'0'))
                })
            };
            let text = &input[1..end];
            let count = match text.iter().position(|&byte| byte == b',') {
                None => {
                    let count = number(text)?;
                    (count, Some(count))
                }
                Some(comma) if comma + 1 == text.len() => (number(&text[..comma])?, None),
                Some(comma) => (number(&text[..comma])?, Some(number(&text[comma + 1..])?)),
            };
            (count, end + 1)
        }
        _ => return Some((1, Some(1))),
    };
    if count.1.is_some_and(|most| most < count.0) {
        return None;
    }
    *input = &input[length..];
    // A possessive or lazy mark does not change a match of the whole value.
    if matches!(input.first(), Some(b'+' | b'?')) {
        *input = &input[1..];
    }
    Some(count)
}

/// Match one alternative against the whole value. Only the last element may
/// have a variable length, so there is nothing to backtrack. Stop at "|".
fn alternative(pattern: &mut &[u8], mut value: &[u8], ascii: bool) -> Option<bool> {
    let mut matches = true;
    let mut elements = 0;
    let mut variable = false;
    while let Some((&byte, rest)) = pattern.split_first() {
        if byte == b'|' {
            break;
        }
        if variable {
            return None;
        }
        *pattern = rest;
        elements += 1;
        let set = match byte {
            b'[' => class(pattern)?,
            b'.' => Set {
                ascii: !(1 << b'\n'),
                other: true,
            },
            b'\\' => {
                let (&byte, rest) = pattern.split_first()?;
                *pattern = rest;
                Set {
                    ascii: fold(escape(byte)?),
                    other: false,
                }
            }
            b'-' | b'_' | b'/' | b'0'..=b'9' | b'a'..=b'z' | b'A'..=b'Z' => Set {
                ascii: fold(1 << byte),
                other: false,
            },
            _ => return None,
        };
        let (least, most) = repetitions(pattern)?;
        variable = most != Some(least);
        // A character outside of ASCII has several bytes, so do not count.
        if !ascii && (elements > 1 || least > 1 || most.is_some()) {
            return None;
        }
        let limit = most.unwrap_or(value.len()).min(value.len());
        let count = value[..limit]
            .iter()
            .take_while(|&&byte| {
                if byte < 128 {
                    set.ascii >> byte & 1 == 1
                } else {
                    set.other
                }
            })
            .count();
        matches &= count >= least;
        value = &value[count..];
    }
    Some(matches && value.is_empty())
}

/// The common case of a list of words, such as the locales of a site.
fn one_of(pattern: &[u8], value: &[u8]) -> Option<bool> {
    const PLAIN: [bool; 256] = {
        let mut table = [false; 256];
        let mut index = 0;
        while index < table.len() {
            table[index] =
                (index as u8).is_ascii_alphanumeric() || matches!(index as u8, b'-' | b'_' | b'|');
            index += 1;
        }
        table
    };
    if !pattern
        .iter()
        .fold(true, |plain, byte| plain & PLAIN[usize::from(*byte)])
    {
        return None;
    }
    Some(
        pattern
            .split(|byte| *byte == b'|')
            .any(|word| word.len() == value.len() && word.eq_ignore_ascii_case(value)),
    )
}

/// Whether the requirement certainly accepts the whole value.
#[cfg(test)]
fn accepts(pattern: &[u8], value: &[u8]) -> bool {
    check(pattern, value) == Some(true)
}

/// Whether the requirement accepts the whole value. None leaves it to PCRE.
pub(super) fn check(mut pattern: &[u8], value: &[u8]) -> Option<bool> {
    // "$" ignores a final newline. A long value or pattern can reach the limits
    // of PCRE.
    if pattern.len() > 1000 || value.len() > 1000 || value.contains(&b'\n') {
        return None;
    }
    let ascii = value.is_ascii();
    if !ascii && std::str::from_utf8(value).is_err() {
        return None;
    }
    // Some letters outside of ASCII are variants of "k" and "s".
    let certain = |accepted: bool| (accepted || ascii).then_some(accepted);
    if let Some(accepted) = one_of(pattern, value) {
        return certain(accepted);
    }
    // Requirement::ASCII_SLUG
    if pattern == b"[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*" {
        return certain(
            value
                .split(|&byte| byte == b'-')
                .all(|word| !word.is_empty() && word.iter().all(u8::is_ascii_alphanumeric)),
        );
    }
    let mut accepted = false;
    loop {
        // Read the whole pattern: its end can contain an unsupported element.
        accepted |= alternative(&mut pattern, value, ascii)?;
        match pattern.split_first() {
            Some((_, rest)) => pattern = rest,
            None => return certain(accepted),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::{accepts, check};

    #[test]
    fn usual_requirements() {
        for (pattern, value, expected) in [
            ("[^/]++", "a.b", true),
            ("[^/]++", "é", true),
            ("[^/]++", "a/b", false),
            ("[^/]++", "", false),
            (r"\d+", "42", true),
            (r"\d+", "4x", false),
            (r"\d+", "42\n", false),
            ("[a-z0-9-]+", "Some-Slug", true),
            (r"[\w-]+", "a_b-c", true),
            (r"[\w-.]+", "a", false),
            ("en|fr|pt_BR", "pt_br", true),
            ("en|fr", "e", false),
            ("en||fr", "", true),
            ("en|fr", "", false),
            ("en|f.", "FR", true),
            ("pt-br|x_1", "X_1", true),
            ("en|fr", "enfr", false),
            ("[1-9][0-9]*", "10", true),
            ("[1-9][0-9]*", "01", false),
            (r"\d{4}-\d{2}-\d{2}", "2026-12-25", true),
            (r"\d{4}-\d{2}-\d{2}", "2026-12-2", false),
            (r"\d{2,3}", "1234", false),
            (r"\d+x", "1x", false),
            (".+", "a/b", true),
            (".*", "", true),
            (".{2}", "é", false),
            ("[^s]+", "é", false),
            ("[^s]+", "S", false),
            ("(a|b)", "a", false),
            ("a|(b)", "a", false),
            ("[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*", "a-b1", true),
            ("[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*", "a--b", false),
            ("", "", true),
            ("[]a]+", "a", false),
            ("[a", "a", false),
            ("a{", "a", false),
            (r"a\", "a", false),
            (r"[^\d]+", "a", true),
            (r"[^\d]+", "\u{663}", false),
            ("[^:a:]+", "b", true),
            ("[:alnum:]+", "a", false),
            ("[.a.]+", "a", false),
            ("[=a=]", "a", false),
            ("[(?!a)b]+", "a", false),
            ("en|f{3,2}", "en", false),
        ] {
            assert_eq!(
                accepts(pattern.as_bytes(), value.as_bytes()),
                expected,
                "{pattern} {value:?}"
            );
        }
        assert!(!accepts(b"[^/]++", b"\xff"));
    }

    #[test]
    fn only_a_certain_refusal_avoids_pcre() {
        for (pattern, value, expected) in [
            (r"\d+", "4x", Some(false)),
            (r"\d+", "", Some(false)),
            (r"\d+", "42\n", None),
            ("en|fr", "de", Some(false)),
            ("en|sk", "s\u{212a}", None),
            ("[a-z]+", "\u{212a}", None),
            ("[^/]++", "a/b", Some(false)),
            ("[^/]++", "é", Some(true)),
            ("a|(b)", "c", None),
            (r"\d{4}-\d{2}", "2026-1", Some(false)),
        ] {
            assert_eq!(
                check(pattern.as_bytes(), value.as_bytes()),
                expected,
                "{pattern} {value:?}"
            );
        }
        assert_eq!(check(b"[^/]++", b"\xff"), None);
    }
}
