use super::{is_token, quality};
use std::borrow::Cow;
use std::collections::BTreeMap;

pub(super) fn token<'a>(input: &mut &'a str) -> Option<&'a str> {
    let len = input.bytes().take_while(|&c| is_token(c)).count();
    let (word, rest) = input.split_at(len);
    *input = rest.trim_start_matches([' ', '\t']);
    (len != 0).then_some(word)
}

// Consume a quoted value in one pass so escaped delimiters never split a
// field. Leave unclosed quotes and control bytes to HeaderUtils.
pub(super) fn value<'a>(input: &mut &'a str) -> Option<Cow<'a, str>> {
    let Some(quoted) = input.strip_prefix('"') else {
        return token(input).map(Cow::Borrowed);
    };
    let mut decoded = String::new();
    let mut bytes = quoted.bytes().enumerate();
    while let Some((index, byte)) = bytes.next() {
        let c = match byte {
            b'"' => {
                *input = quoted[index + 1..].trim_start_matches([' ', '\t']);
                return Some(Cow::Owned(decoded));
            }
            b'\\' => bytes.next()?.1,
            byte => byte,
        };
        if !matches!(c, b'\t' | b' '..=b'~') {
            return None;
        }
        decoded.push(char::from(c));
    }
    None
}

pub(super) fn append_value(out: &mut String, value: &str, used: &mut u8) {
    if !value.contains([' ', '\t', ',', ';', '=']) {
        out.push_str(value);
        return;
    }
    *used |= super::QUOTED;
    out.push('"');
    for c in value.chars() {
        if matches!(c, '"' | '\\') {
            out.push('\\');
        }
        out.push(c);
    }
    out.push('"');
}

fn item<'a>(input: &mut &'a str, used: &mut u8) -> Option<(Cow<'a, str>, u16)> {
    let name = token(input)?;
    let mut weight = 1000;
    let mut params = BTreeMap::new();
    while let Some(rest) = input.strip_prefix(';') {
        *input = rest.trim_start_matches([' ', '\t']);
        let key = token(input)?;
        *input = input.strip_prefix('=')?.trim_start_matches([' ', '\t']);
        let text = value(input)?;
        if key.eq_ignore_ascii_case("q") {
            weight = quality(&text)?;
        } else {
            // PHP ksort applies numeric key rules. Only compare names whose
            // ordering is the same under both string and regular sorting.
            if !key.as_bytes()[0].is_ascii_alphabetic() {
                return None;
            }
            params.insert(key.to_ascii_lowercase(), text);
        }
    }
    if params.is_empty() {
        return Some((Cow::Borrowed(name), weight));
    }
    *used |= super::PARAMETER;
    let mut canonical = name.to_owned();
    for (key, text) in params {
        canonical.push(';');
        canonical.push_str(&key);
        canonical.push('=');
        append_value(&mut canonical, &text, used);
    }
    Some((Cow::Owned(canonical), weight))
}

// The short, plain list uses the stack parser. Bound additional work here
// before allocating a canonical string or exposing anything to Zend.
pub(super) fn ordered(input: &str) -> Option<Vec<(Cow<'_, str>, u16)>> {
    ordered_with_sites(input, &mut 0)
}

pub(super) fn ordered_with_sites<'a>(
    mut input: &'a str,
    used: &mut u8,
) -> Option<Vec<(Cow<'a, str>, u16)>> {
    if input.len() > 8192 {
        return None;
    }
    input = input.trim_matches([' ', '\t']);
    let mut items = Vec::new();
    for _ in 0..128 {
        let (key, weight) = item(&mut input, used)?;
        if let Some(pos) = items.iter().position(|(name, _)| *name == key) {
            items.remove(pos);
        }
        items.push((key, weight));
        if input.is_empty() {
            items.sort_by_key(|&(_, weight)| std::cmp::Reverse(weight));
            return Some(items);
        }
        input = input.strip_prefix(',')?.trim_start_matches([' ', '\t']);
    }
    None
}

#[cfg(test)]
mod tests {
    use super::ordered;

    #[test]
    fn canonical_parameters_keep_escaped_quotes_and_delimiters() {
        let rows = ordered(r#"a;Z=old;A="b\",c";z=new;q=0.1,b,a;z=new;a="b\",c""#).unwrap();
        assert_eq!(rows.len(), 2);
        assert_eq!(rows[0].0, "b");
        assert_eq!(rows[1].0, r#"a;a="b\",c";z=new"#);
        assert_eq!(rows[1].1, 1000);
    }

    #[test]
    fn reject_unsupported_fields_before_publication() {
        for raw in [
            "a,b;q=.5",
            "a;flag",
            "a;x=\"unterminated",
            "a;1=2",
            "a;q=7",
            "a;v=é",
            "a,",
        ] {
            assert!(ordered(raw).is_none());
        }
        assert_eq!(ordered(&"x".repeat(8192)).unwrap().len(), 1);
        assert!(ordered(&"x".repeat(8193)).is_none());
        assert_eq!(ordered(&["x"; 128].join(",")).unwrap().len(), 1);
        assert!(ordered(&["x"; 129].join(",")).is_none());
    }
}
