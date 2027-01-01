//! The values of a request before they get their types: a JSON document, or the
//! names and texts of a form or of a query string.

use std::borrow::Cow;
use std::collections::HashMap;

use crate::document::{Items, Names};

/// PHP ignores what follows this number of variables.
const VARIABLES: usize = 1000;
/// PHP ignores a variable with more nested keys.
const NESTING: usize = 64;

/// A value of a request. The texts are borrowed from it if they can.
#[derive(Clone)]
pub enum Input<'a> {
    Null,
    Bool(bool),
    Integer(i64),
    Float(f64),
    Text(Cow<'a, str>),
    List(List<'a>),
    Map(Map<'a>),
}

/// The values of a list, which are only read when this iterator reaches them.
#[derive(Clone)]
pub struct List<'a>(Values<Items<'a>, Input<'a>>);

/// The names and the values of an object, in their order. A name can be there
/// twice in a JSON object: its last value is the right one.
#[derive(Clone)]
pub struct Map<'a>(Values<Names<'a>, (Cow<'a, str>, Input<'a>)>);

#[derive(Clone)]
enum Values<J, T> {
    Json(J),
    Form(Box<std::vec::IntoIter<T>>),
}

impl<J: Iterator<Item = T>, T> Values<J, T> {
    fn form(values: Vec<T>) -> Self {
        Self::Form(Box::new(values.into_iter()))
    }

    fn next(&mut self) -> Option<T> {
        match self {
            Self::Json(values) => values.next(),
            Self::Form(values) => values.next(),
        }
    }
}

impl<'a> From<Items<'a>> for List<'a> {
    fn from(items: Items<'a>) -> Self {
        Self(Values::Json(items))
    }
}

impl<'a> From<Names<'a>> for Map<'a> {
    fn from(names: Names<'a>) -> Self {
        Self(Values::Json(names))
    }
}

impl<'a> Iterator for List<'a> {
    type Item = Input<'a>;

    fn next(&mut self) -> Option<Self::Item> {
        self.0.next()
    }
}

impl<'a> Iterator for Map<'a> {
    type Item = (Cow<'a, str>, Input<'a>);

    fn next(&mut self) -> Option<Self::Item> {
        self.0.next()
    }
}

impl<'a> Map<'a> {
    /// The value of a name. A property takes its value only once.
    pub(crate) fn remove(&mut self, name: &str) -> Option<Input<'a>> {
        match &mut self.0 {
            Values::Json(names) => names.last_value(name),
            Values::Form(values) => {
                let mut values = values.as_mut_slice().iter_mut();
                let value = values.find(|(key, _)| key == name);
                value.map(|(_, value)| std::mem::replace(value, Input::Null))
            }
        }
    }
}

impl<'a> Input<'a> {
    /// Read `a=1&b[c]=2&d[]=3` as `parse_str()` does. None without variables.
    pub(crate) fn from_form(form: &'a str) -> Option<Self> {
        let mut root = Node::default();
        let pairs = form.split('&').filter(|pair| !pair.is_empty());
        for pair in pairs.take(VARIABLES) {
            let (name, value) = pair.split_once('=').unwrap_or((pair, ""));
            root.insert(&decode(name), decode(value));
        }
        (!root.children.is_empty()).then(|| root.into_map())
    }

    pub(crate) fn empty() -> Self {
        Self::Map(Map(Values::form(Vec::new())))
    }
}

/// Decode a part of a form.
fn decode(text: &str) -> Cow<'_, str> {
    if !text.contains(['+', '%']) {
        return Cow::Borrowed(text);
    }
    Cow::Owned(lossy(percent_decode(text.replace('+', " ").as_bytes())))
}

/// Bytes that are not valid UTF-8 are replaced.
pub(crate) fn lossy(bytes: Vec<u8>) -> String {
    String::from_utf8(bytes)
        .unwrap_or_else(|error| String::from_utf8_lossy(error.as_bytes()).into_owned())
}

/// `rawurldecode()`
pub(crate) fn percent_decode(text: &[u8]) -> Vec<u8> {
    let digit = |byte: u8| char::from(byte).to_digit(16);
    let mut output = Vec::with_capacity(text.len());
    let mut rest = text;
    while let Some((&byte, after)) = rest.split_first() {
        rest = after;
        if byte == b'%'
            && let [high, low, after @ ..] = after
            && let (Some(high), Some(low)) = (digit(*high), digit(*low))
        {
            output.push((high * 16 + low) as u8);
            rest = after;
        } else {
            output.push(byte);
        }
    }
    output
}

/// A variable of a form while its keys are read.
#[derive(Default)]
struct Node<'a> {
    value: Option<Cow<'a, str>>,
    /// The keys in their order, and where they are.
    children: Vec<(String, Node<'a>)>,
    positions: HashMap<String, usize>,
    /// The key that "[]" adds.
    next: Option<i64>,
}

impl<'a> Node<'a> {
    fn insert(&mut self, name: &str, value: Cow<'a, str>) {
        // PHP stops at this byte.
        let name = name.split('\0').next().unwrap_or_default();
        let name = name.trim_start_matches(' ');
        let (first, mut rest) = name.split_at(name.find('[').unwrap_or(name.len()));
        if first.is_empty() {
            return;
        }
        let mut first = first.replace(['.', ' '], "_");
        if !rest.is_empty() && !rest.contains(']') {
            // An open bracket is a part of the name.
            first.push('_');
            first.push_str(&rest[1..].replace(['.', ' ', '['], "_"));
            rest = "";
        }
        let mut keys = vec![Some(first)];
        while let Some((key, after)) = rest.strip_prefix('[').and_then(|rest| rest.split_once(']'))
        {
            // Stop now: the keys would take much more memory than their text.
            if keys.len() == NESTING {
                return;
            }
            let empty = key.bytes().all(|byte| byte.is_ascii_whitespace());
            keys.push((!empty).then(|| key.to_owned()));
            rest = after;
        }
        let mut node = self;
        for key in keys {
            node = node.child(key);
        }
        *node = Self {
            value: Some(value),
            ..Self::default()
        };
    }

    fn child(&mut self, key: Option<String>) -> &mut Self {
        // An array replaces the text that had its name.
        self.value = None;
        let key = key.unwrap_or_else(|| self.next.unwrap_or(0).to_string());
        if let Ok(number) = key.parse::<i64>()
            && self.next.is_none_or(|next| number >= next)
            && number.to_string() == key
        {
            self.next = Some(number.saturating_add(1));
        }
        let position = match self.positions.get(&key) {
            Some(position) => *position,
            None => {
                self.positions.insert(key.clone(), self.children.len());
                self.children.push((key, Self::default()));
                self.children.len() - 1
            }
        };
        &mut self.children[position].1
    }

    fn into_input(self) -> Input<'a> {
        if let Some(value) = self.value {
            return Input::Text(value);
        }
        let mut keys = self.children.iter().enumerate();
        if keys.all(|(index, (key, _))| *key == index.to_string()) {
            let values = self.children.into_iter();
            let values = values.map(|(_, node)| node.into_input()).collect();
            return Input::List(List(Values::form(values)));
        }
        self.into_map()
    }

    fn into_map(self) -> Input<'a> {
        let children = self.children.into_iter();
        let values = children.map(|(key, node)| (Cow::Owned(key), node.into_input()));
        Input::Map(Map(Values::form(values.collect())))
    }
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;
    use crate::document::Document;

    /// The text of a value, to compare it.
    pub(crate) fn show(input: Input<'_>) -> String {
        match input {
            Input::Null => "null".into(),
            Input::Bool(value) => value.to_string(),
            Input::Integer(value) => value.to_string(),
            Input::Float(value) => format!("{value:?}"),
            Input::Text(value) => format!("{value:?}"),
            Input::List(list) => format!("[{}]", list.map(show).collect::<Vec<_>>().join(",")),
            Input::Map(map) => {
                let map = map.map(|(name, value)| format!("{name:?}:{}", show(value)));
                format!("{{{}}}", map.collect::<Vec<_>>().join(","))
            }
        }
    }

    #[test]
    fn forms_are_read_like_php() {
        // php -r 'parse_str($argv[1], $a); echo json_encode($a);'
        for (form, expected) in [
            ("", "{}"),
            ("a=1&b=&c&=d", r#"{"a":"1","b":"","c":""}"#),
            ("a=1&a=2", r#"{"a":"2"}"#),
            (
                "a[]=1&a[]=2&a[5]=3&a[]=4",
                r#"{"a":{"0":"1","1":"2","5":"3","6":"4"}}"#,
            ),
            ("a[b][c]=1&a[b][d]=2", r#"{"a":{"b":{"c":"1","d":"2"}}}"#),
            ("a[][x]=1&a[][x]=2", r#"{"a":[{"x":"1"},{"x":"2"}]}"#),
            ("a.b=1&c d=2&+e=3", r#"{"a_b":"1","c_d":"2","e":"3"}"#),
            ("a[=1&b[c.d=2", r#"{"a_":"1","b_c_d":"2"}"#),
            ("a[b]c=1&a[b]c[d]=2", r#"{"a":{"b":"2"}}"#),
            ("a=1&a[b]=2", r#"{"a":{"b":"2"}}"#),
            ("a[b]=2&a=1", r#"{"a":"1"}"#),
            ("[a]=1&%5Bb=2", "{}"),
            (
                "a%00b=1%002&%C3%A9=%C3%A9+%2B%",
                "{\"a\":\"1\\u00002\",\"é\":\"é +%\"}",
            ),
            (
                "a[ b]=1&a[ ]=2&a[01]=3",
                r#"{"a":{" b":"1","0":"2","01":"3"}}"#,
            ),
            ("a[-3]=1&a[]=2", r#"{"a":{"-3":"1","-2":"2"}}"#),
        ] {
            let expected = Document::new(expected.as_bytes()).unwrap();
            let actual = Input::from_form(form).unwrap_or_else(Input::empty);
            assert_eq!(show(actual), show(expected.root()), "{form}");
        }
        for (depth, read) in [(NESTING, true), (NESTING + 1, false), (100_000, false)] {
            let form = format!("a{}=1", "[b]".repeat(depth - 1));
            assert_eq!(Input::from_form(&form).is_some(), read, "{depth}");
        }
        let long = "a[]=1&".repeat(VARIABLES + 5);
        let Some(Input::Map(mut fields)) = Input::from_form(&long) else {
            panic!()
        };
        let Some(Input::List(list)) = fields.remove("a") else {
            panic!()
        };
        assert_eq!(list.count(), VARIABLES);
    }
}
