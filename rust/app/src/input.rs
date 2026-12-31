//! The values of a request before they get their types: a JSON document, or the
//! names and texts of a form or of a query string.

use std::borrow::Cow;
use std::collections::HashMap;
use std::fmt;

use serde::de::{Deserialize, Deserializer, MapAccess, SeqAccess, Visitor};

/// PHP ignores what follows this number of variables.
const VARIABLES: usize = 1000;
/// PHP ignores a variable with more nested keys.
const NESTING: usize = 64;

/// A value of a request. The texts are borrowed from it if they can.
#[derive(Clone, Debug, PartialEq)]
pub enum Input<'a> {
    Null,
    Bool(bool),
    Integer(i64),
    Float(f64),
    Text(Cow<'a, str>),
    List(Vec<Input<'a>>),
    /// The last value of a name is the right one.
    Map(Vec<(Cow<'a, str>, Input<'a>)>),
}

impl<'a> Input<'a> {
    pub(crate) fn from_json(json: &'a [u8]) -> serde_json::Result<Self> {
        serde_json::from_slice(json)
    }

    /// Read `a=1&b[c]=2&d[]=3` as `parse_str()` does.
    pub(crate) fn from_form(form: &'a str) -> Self {
        let mut root = Node::default();
        let pairs = form.split('&').filter(|pair| !pair.is_empty());
        for pair in pairs.take(VARIABLES) {
            let (name, value) = pair.split_once('=').unwrap_or((pair, ""));
            root.insert(&decode(name), decode(value));
        }
        root.into_map()
    }
}

impl<'de: 'a, 'a> Deserialize<'de> for Input<'a> {
    fn deserialize<D: Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> {
        struct Any;

        impl<'de> Visitor<'de> for Any {
            type Value = Input<'de>;

            fn expecting(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
                formatter.write_str("a JSON value")
            }

            fn visit_unit<E>(self) -> Result<Self::Value, E> {
                Ok(Input::Null)
            }

            fn visit_bool<E>(self, value: bool) -> Result<Self::Value, E> {
                Ok(Input::Bool(value))
            }

            fn visit_i64<E>(self, value: i64) -> Result<Self::Value, E> {
                Ok(Input::Integer(value))
            }

            fn visit_u64<E>(self, value: u64) -> Result<Self::Value, E> {
                // An integer that is too large is a float in PHP.
                Ok(i64::try_from(value).map_or(Input::Float(value as f64), Input::Integer))
            }

            fn visit_f64<E>(self, value: f64) -> Result<Self::Value, E> {
                Ok(Input::Float(value))
            }

            fn visit_borrowed_str<E>(self, value: &'de str) -> Result<Self::Value, E> {
                Ok(Input::Text(Cow::Borrowed(value)))
            }

            fn visit_str<E>(self, value: &str) -> Result<Self::Value, E> {
                Ok(Input::Text(Cow::Owned(value.to_owned())))
            }

            fn visit_seq<A: SeqAccess<'de>>(self, mut items: A) -> Result<Self::Value, A::Error> {
                let mut list = Vec::new();
                while let Some(item) = items.next_element()? {
                    list.push(item);
                }
                Ok(Input::List(list))
            }

            fn visit_map<A: MapAccess<'de>>(self, mut items: A) -> Result<Self::Value, A::Error> {
                let mut map = Vec::new();
                while let Some((Key(key), value)) = items.next_entry()? {
                    map.push((key, value));
                }
                Ok(Input::Map(map))
            }
        }

        deserializer.deserialize_any(Any)
    }
}

/// `Cow<str>` always owns its text with serde.
struct Key<'a>(Cow<'a, str>);

impl<'de: 'a, 'a> Deserialize<'de> for Key<'a> {
    fn deserialize<D: Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> {
        struct Text;

        impl<'de> Visitor<'de> for Text {
            type Value = Key<'de>;

            fn expecting(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
                formatter.write_str("a name")
            }

            fn visit_borrowed_str<E>(self, value: &'de str) -> Result<Self::Value, E> {
                Ok(Key(Cow::Borrowed(value)))
            }

            fn visit_str<E>(self, value: &str) -> Result<Self::Value, E> {
                Ok(Key(Cow::Owned(value.to_owned())))
            }
        }

        deserializer.deserialize_str(Text)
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
            let empty = key.bytes().all(|byte| byte.is_ascii_whitespace());
            keys.push((!empty).then(|| key.to_owned()));
            rest = after;
        }
        if keys.len() > NESTING {
            return;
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
            return Input::List(values.map(|(_, node)| node.into_input()).collect());
        }
        self.into_map()
    }

    fn into_map(self) -> Input<'a> {
        let children = self.children.into_iter();
        Input::Map(
            children
                .map(|(key, node)| (Cow::Owned(key), node.into_input()))
                .collect(),
        )
    }
}

#[cfg(test)]
mod tests {
    use super::*;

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
            assert_eq!(
                Input::from_form(form),
                Input::from_json(expected.as_bytes()).unwrap(),
                "{form}"
            );
        }
        let long = "a[]=1&".repeat(VARIABLES + 5);
        let Input::Map(fields) = Input::from_form(&long) else {
            panic!()
        };
        assert!(matches!(&fields[0].1, Input::List(list) if list.len() == VARIABLES));
    }
}
