//! The expressions of PHP in the syntax of the `regex` crate, or an error for
//! the ones that would not have the same meaning.

use regex::bytes::{Regex, RegexBuilder};

/// Compile `/^[a-z]+$/i`. The time of a search is always linear.
pub(crate) fn compile(pattern: &str) -> Result<Regex, String> {
    let (expression, modifiers) = split(pattern).ok_or("it has no delimiters.")?;
    let mut options = Options::default();
    for modifier in modifiers.chars() {
        match modifier {
            'i' => options.folded = true,
            's' => options.lines = true,
            'u' => options.unicode = true,
            'D' => options.end = true,
            _ => return Err(format!("the modifier \"{modifier}\" is not supported.")),
        }
    }
    let expression = translate(expression, options)?;
    RegexBuilder::new(&expression)
        .case_insensitive(options.folded)
        .dot_matches_new_line(options.lines)
        .unicode(options.unicode)
        .build()
        .map_err(|error| error.to_string())
}

#[derive(Clone, Copy, Default)]
struct Options {
    folded: bool,
    lines: bool,
    unicode: bool,
    /// Whether "$" is only the end of the text, and not the last line feed.
    end: bool,
}

/// Separate the expression and its modifiers.
fn split(pattern: &str) -> Option<(&str, &str)> {
    let first = pattern.chars().next()?;
    let last = match first {
        '(' => ')',
        '[' => ']',
        '{' => '}',
        '<' => '>',
        _ if first.is_ascii_punctuation() && first != '\\' => first,
        _ => return None,
    };
    pattern[1..].rsplit_once(last)
}

fn translate(expression: &str, options: Options) -> Result<String, String> {
    /// `\w` with the modifier "u" of PHP.
    const WORD: &str = r"\p{L}\p{N}\p{Mn}\p{Pc}";
    let error = |part: &str| Err(format!("\"{part}\" is not supported."));
    let mut output = String::new();
    let mut rest = expression;
    // Whether this is between the brackets of a class.
    let mut class = false;
    while let Some(first) = rest.chars().next() {
        let mut part = first.len_utf8();
        let after = &rest[part..];
        match first {
            '\\' => {
                let Some(escaped) = after.chars().next() else {
                    return error("\\");
                };
                part += escaped.len_utf8();
                match escaped {
                    'w' if options.unicode => output.push_str(&format!("[{WORD}]")),
                    'W' if options.unicode => output.push_str(&format!("[^{WORD}]")),
                    'd' | 'D' | 's' | 'S' | 'w' | 'W' | 'n' | 'r' | 't' => {
                        output.extend(['\\', escaped]);
                    }
                    // The words of these two would not be the ones of PHP.
                    'b' | 'B' if !class && !options.unicode => output.extend(['\\', escaped]),
                    'A' | 'z' if !class => output.extend(['\\', escaped]),
                    'p' | 'P' if options.unicode => output.extend(['\\', escaped]),
                    _ if escaped.is_ascii_punctuation() => {
                        output.push_str(&regex::escape(&escaped.to_string()));
                    }
                    _ => return error(&rest[..part]),
                }
            }
            '[' if class => {
                if after.starts_with([':', '.', '=']) {
                    // A class such as "[:alpha:]". With "u", PHP adds the characters of
                    // the other alphabets, unlike the other syntax.
                    let end = rest.find(":]");
                    let end = end.filter(|_| after.starts_with(':') && !options.unicode);
                    let Some(end) = end else {
                        return error(&rest[..2]);
                    };
                    part = end + 2;
                    output.push_str(&rest[..part]);
                } else {
                    output.push_str(r"\[");
                }
            }
            '[' => {
                class = true;
                output.push('[');
                if after.starts_with('^') {
                    part += 1;
                    output.push('^');
                }
                // A bracket at the first place is a character of the class.
                if rest[part..].starts_with(']') {
                    part += 1;
                    output.push_str(r"\]");
                }
            }
            ']' if class => {
                class = false;
                output.push(']');
            }
            // Two of them have another meaning in the other syntax.
            '&' | '~' if class => output.extend(['\\', first]),
            '-' if class && after.starts_with('-') => return error("--"),
            '$' if !class && !options.end => output.push_str(r"(?:\n?\z)"),
            '(' if !class && after.starts_with(['?', '*']) => {
                if !after.starts_with("?:") {
                    return error(rest.get(..3).unwrap_or(rest));
                }
                part += 2;
                output.push_str("(?:");
            }
            '*' | '+' | '?' | '}' if !class && after.starts_with('+') => {
                return error(&rest[..2]);
            }
            // Without "u", a quantifier only repeats the last byte of a character.
            _ if !class && !options.unicode && !first.is_ascii() => {
                for byte in rest[..part].bytes() {
                    output.push_str(&format!(r"\x{byte:02X}"));
                }
            }
            _ => output.push(first),
        }
        rest = &rest[part..];
    }
    Ok(output)
}

#[cfg(test)]
mod tests {
    use super::compile;

    #[test]
    fn expressions_have_the_meaning_of_php() {
        // php -r 'var_dump(preg_match($argv[1], $argv[2]));'
        for (pattern, text, expected) in [
            (r"/^\d+$/", "12\n", true),
            (r"/^\d+$/D", "12\n", false),
            (r"/^\d+$/", "12\n\n", false),
            (r"/^\d$/", "٣", false),
            (r"/\bb\B/", "a bc", true),
            (r"/^\d$/u", "٣", true),
            (r"/^.$/", "é", false),
            (r"/^.$/u", "é", true),
            (r"/^é+$/", "éé", false),
            (r"/^é+$/u", "éé", true),
            (r"/^é?$/", "", false),
            (r"/^\w$/u", "²", true),
            (r"/^\W$/u", "\u{200d}", true),
            (r"/^[\W\d]$/u", "é", false),
            (r"/É/iu", "é", true),
            (r"/É/i", "é", false),
            (r"/a.b/", "a\nb", false),
            (r"/a.b/s", "a\nb", true),
            ("{^[a&&b]$}", "&", true),
            ("~^[a[b]$~", "[", true),
            ("/^[]a]$/", "]", true),
            ("/^[^]a]$/", "b", true),
            ("/^[$]$/", "$", true),
            (r"#^\<\/\#a\>$#", "</#a>", true),
            ("/^[[:alpha:]]$/", "a", true),
            ("(^(?:a|b){2}$)", "ab", true),
        ] {
            let regex = compile(pattern).unwrap();
            assert_eq!(regex.is_match(text.as_bytes()), expected, "{pattern}");
        }
    }

    #[test]
    fn the_other_expressions_are_refused() {
        for pattern in [
            "",
            "abc",
            "/a",
            "/a/m",
            "/a/x",
            "/(a/",
            "/a++/",
            "/a{2}+/",
            "/(?=a)/",
            "/(?i)a/",
            "/(*UTF8)a/",
            r"/(a)\1/",
            r"/\ba/u",
            r"/\h/",
            r"/a\",
            "/[a--b]/",
            "/[[.a.]]/",
            "/[[:alpha:]]/u",
            "/[é]/",
        ] {
            assert!(compile(pattern).is_err(), "{pattern}");
        }
    }
}
