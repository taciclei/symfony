//! Write JSON as `json_encode()` does, from any type that serde can serialize.

use std::fmt::{self, Display};

use serde::{Serialize, ser};
use symfony_shared::{JSON_HEX, write_json_string};

/// Why a value has no JSON text: an infinite number, a key that is not a text
/// nor an integer, or an error of the type itself.
#[derive(Debug)]
pub struct JsonError(String);

impl Display for JsonError {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(&self.0)
    }
}

impl std::error::Error for JsonError {}

impl ser::Error for JsonError {
    fn custom<T: Display>(message: T) -> Self {
        Self(message.to_string())
    }
}

type Result<T = ()> = std::result::Result<T, JsonError>;

/// The text that a `JsonResponse` has for this value.
pub fn to_json<T: Serialize + ?Sized>(value: &T) -> Result<Vec<u8>> {
    write(value, JSON_HEX)
}

/// The text of `json_encode()` without options, as for the errors.
pub(crate) fn to_plain_json<T: Serialize + ?Sized>(value: &T) -> Result<Vec<u8>> {
    write(value, 0)
}

fn write<T: Serialize + ?Sized>(value: &T, options: i64) -> Result<Vec<u8>> {
    let mut writer = Writer {
        output: Vec::with_capacity(256),
        options,
    };
    value.serialize(&mut writer)?;
    Ok(writer.output)
}

struct Writer {
    output: Vec<u8>,
    options: i64,
}

impl Writer {
    fn open(&mut self, start: u8, end: &'static [u8]) -> List<'_> {
        self.output.push(start);
        List {
            writer: self,
            end,
            empty: true,
        }
    }

    /// `{"name":`, before the value of a variant.
    fn variant(&mut self, name: &str) {
        self.output.push(b'{');
        write_json_string(&mut self.output, name, self.options);
        self.output.push(b':');
    }
}

/// A list or an object whose elements are being written.
struct List<'a> {
    writer: &'a mut Writer,
    end: &'static [u8],
    empty: bool,
}

impl List<'_> {
    fn next(&mut self) {
        if !self.empty {
            self.writer.output.push(b',');
        }
        self.empty = false;
    }

    fn element<T: Serialize + ?Sized>(&mut self, value: &T) -> Result {
        self.next();
        value.serialize(&mut *self.writer)
    }

    fn field<T: Serialize + ?Sized>(&mut self, name: &str, value: &T) -> Result {
        self.next();
        write_json_string(&mut self.writer.output, name, self.writer.options);
        self.writer.output.push(b':');
        value.serialize(&mut *self.writer)
    }

    fn close(self) -> Result {
        self.writer.output.extend_from_slice(self.end);
        Ok(())
    }
}

macro_rules! integers {
    ($($method:ident: $type:ty),*) => {$(
        fn $method(self, value: $type) -> Result {
            self.output.extend_from_slice(itoa::Buffer::new().format(value).as_bytes());
            Ok(())
        }
    )*};
}

impl<'a> ser::Serializer for &'a mut Writer {
    type Ok = ();
    type Error = JsonError;
    type SerializeSeq = List<'a>;
    type SerializeTuple = List<'a>;
    type SerializeTupleStruct = List<'a>;
    type SerializeTupleVariant = List<'a>;
    type SerializeMap = List<'a>;
    type SerializeStruct = List<'a>;
    type SerializeStructVariant = List<'a>;

    integers!(
        serialize_i8: i8, serialize_i16: i16, serialize_i32: i32, serialize_i64: i64,
        serialize_u8: u8, serialize_u16: u16, serialize_u32: u32, serialize_u64: u64
    );

    fn serialize_bool(self, value: bool) -> Result {
        let text: &[u8] = if value { b"true" } else { b"false" };
        self.output.extend_from_slice(text);
        Ok(())
    }

    fn serialize_f32(self, value: f32) -> Result {
        self.serialize_f64(value.into())
    }

    fn serialize_f64(self, value: f64) -> Result {
        if !value.is_finite() {
            return Err(JsonError("Inf and NaN cannot be JSON encoded".into()));
        }
        self.output
            .extend_from_slice(float(value, Precision::Exact, 'e').as_bytes());
        Ok(())
    }

    fn serialize_char(self, value: char) -> Result {
        self.serialize_str(value.encode_utf8(&mut [0; 4]))
    }

    fn serialize_str(self, value: &str) -> Result {
        write_json_string(&mut self.output, value, self.options);
        Ok(())
    }

    fn serialize_bytes(self, value: &[u8]) -> Result {
        self.collect_seq(value)
    }

    fn serialize_none(self) -> Result {
        self.serialize_unit()
    }

    fn serialize_some<T: Serialize + ?Sized>(self, value: &T) -> Result {
        value.serialize(self)
    }

    fn serialize_unit(self) -> Result {
        self.output.extend_from_slice(b"null");
        Ok(())
    }

    fn serialize_unit_struct(self, _: &'static str) -> Result {
        self.serialize_unit()
    }

    fn serialize_unit_variant(self, _: &'static str, _: u32, name: &'static str) -> Result {
        self.serialize_str(name)
    }

    fn serialize_newtype_struct<T: Serialize + ?Sized>(self, _: &'static str, value: &T) -> Result {
        value.serialize(self)
    }

    fn serialize_newtype_variant<T: Serialize + ?Sized>(
        self,
        _: &'static str,
        _: u32,
        name: &'static str,
        value: &T,
    ) -> Result {
        self.variant(name);
        value.serialize(&mut *self)?;
        self.output.push(b'}');
        Ok(())
    }

    fn serialize_seq(self, _: Option<usize>) -> Result<List<'a>> {
        Ok(self.open(b'[', b"]"))
    }

    fn serialize_tuple(self, _: usize) -> Result<List<'a>> {
        Ok(self.open(b'[', b"]"))
    }

    fn serialize_tuple_struct(self, _: &'static str, _: usize) -> Result<List<'a>> {
        Ok(self.open(b'[', b"]"))
    }

    fn serialize_tuple_variant(
        self,
        _: &'static str,
        _: u32,
        name: &'static str,
        _: usize,
    ) -> Result<List<'a>> {
        self.variant(name);
        Ok(self.open(b'[', b"]}"))
    }

    fn serialize_map(self, _: Option<usize>) -> Result<List<'a>> {
        Ok(self.open(b'{', b"}"))
    }

    fn serialize_struct(self, _: &'static str, _: usize) -> Result<List<'a>> {
        Ok(self.open(b'{', b"}"))
    }

    fn serialize_struct_variant(
        self,
        _: &'static str,
        _: u32,
        name: &'static str,
        _: usize,
    ) -> Result<List<'a>> {
        self.variant(name);
        Ok(self.open(b'{', b"}}"))
    }
}

macro_rules! lists {
    ($($trait:ident::$method:ident),*) => {$(
        impl ser::$trait for List<'_> {
            type Ok = ();
            type Error = JsonError;

            fn $method<T: Serialize + ?Sized>(&mut self, value: &T) -> Result {
                self.element(value)
            }

            fn end(self) -> Result {
                self.close()
            }
        }
    )*};
}

lists!(
    SerializeSeq::serialize_element,
    SerializeTuple::serialize_element,
    SerializeTupleStruct::serialize_field,
    SerializeTupleVariant::serialize_field
);

macro_rules! objects {
    ($($trait:ident),*) => {$(
        impl ser::$trait for List<'_> {
            type Ok = ();
            type Error = JsonError;

            fn serialize_field<T: Serialize + ?Sized>(&mut self, name: &'static str, value: &T) -> Result {
                self.field(name, value)
            }

            fn end(self) -> Result {
                self.close()
            }
        }
    )*};
}

objects!(SerializeStruct, SerializeStructVariant);

impl ser::SerializeMap for List<'_> {
    type Ok = ();
    type Error = JsonError;

    fn serialize_key<T: Serialize + ?Sized>(&mut self, key: &T) -> Result {
        self.next();
        let start = self.writer.output.len();
        key.serialize(&mut *self.writer)?;
        let output = &mut self.writer.output;
        match output.get(start) {
            Some(b'"') => {}
            Some(b'-' | b'0'..=b'9') => {
                output.insert(start, b'"');
                output.push(b'"');
            }
            _ => return Err(JsonError("A key must be a text or a number".into())),
        }
        output.push(b':');
        Ok(())
    }

    fn serialize_value<T: Serialize + ?Sized>(&mut self, value: &T) -> Result {
        value.serialize(&mut *self.writer)
    }

    fn end(self) -> Result {
        self.close()
    }
}

#[derive(Clone, Copy)]
pub(crate) enum Precision {
    /// The shortest text that gives the same number, as "serialize_precision".
    Exact,
    /// The 14 digits of `(string) $float`, as "precision".
    Text,
}

/// Write a finite number as `php_gcvt()` does.
pub(crate) fn float(value: f64, precision: Precision, exponent: char) -> String {
    let (scientific, limit) = match precision {
        Precision::Exact => (format!("{value:e}"), 17),
        Precision::Text => (format!("{value:.13e}"), 14),
    };
    let (mantissa, power) = scientific.split_once('e').unwrap_or((&scientific, "0"));
    let (sign, mantissa) = match mantissa.strip_prefix('-') {
        Some(mantissa) => ("-", mantissa),
        None => ("", mantissa),
    };
    let digits = mantissa.replace('.', "");
    let digits = match digits.trim_end_matches('0') {
        "" => "0",
        digits => digits,
    };
    let power: i32 = power.parse().unwrap_or(0);
    if !(-4..limit).contains(&power) {
        let (first, rest) = digits.split_at(1);
        let rest = if rest.is_empty() { "0" } else { rest };
        return format!("{sign}{first}.{rest}{exponent}{power:+}");
    }
    if power < 0 {
        let zeros = "0".repeat(power.unsigned_abs() as usize - 1);
        return format!("{sign}0.{zeros}{digits}");
    }
    let whole = power as usize + 1;
    if digits.len() <= whole {
        return format!("{sign}{digits:0<whole$}");
    }
    let (whole, fraction) = digits.split_at(whole);
    format!("{sign}{whole}.{fraction}")
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::BTreeMap;

    #[test]
    fn numbers_follow_the_precision_of_php() {
        // php -r 'foreach ([...] as $v) var_dump(json_encode($v), (string) $v);'
        for (value, exact, text) in [
            (0.0, "0", "0"),
            (-0.0, "-0", "-0"),
            (0.1 + 0.2, "0.30000000000000004", "0.3"),
            (1e14, "100000000000000", "1.0E+14"),
            (123456789012345.0, "123456789012345", "1.2345678901234E+14"),
            (99999999999999.9, "99999999999999.9", "1.0E+14"),
            (1e16, "10000000000000000", "1.0E+16"),
            (1e17, "1.0e+17", "1.0E+17"),
            (0.0001, "0.0001", "0.0001"),
            (-0.00012345, "-0.00012345", "-0.00012345"),
            (0.00001, "1.0e-5", "1.0E-5"),
            (1.0 / 3.0, "0.3333333333333333", "0.33333333333333"),
            (100.25, "100.25", "100.25"),
        ] {
            assert_eq!(float(value, Precision::Exact, 'e'), exact);
            assert_eq!(float(value, Precision::Text, 'E'), text);
        }
    }

    #[derive(Serialize)]
    enum Shape {
        Empty,
        Circle(u8),
        Box { width: u8 },
        Line(u8, u8),
    }

    #[test]
    fn every_kind_of_value_is_written() {
        let shapes = [
            Shape::Empty,
            Shape::Circle(1),
            Shape::Box { width: 2 },
            Shape::Line(3, 4),
        ];
        assert_eq!(
            String::from_utf8(to_json(&shapes).unwrap()).unwrap(),
            r#"["Empty",{"Circle":1},{"Box":{"width":2}},{"Line":[3,4]}]"#
        );
        let numbers = BTreeMap::from([(1, Some('é')), (2, None)]);
        assert_eq!(
            to_json(&numbers).unwrap(),
            br#"{"1":"\u00e9","2":null}"#.to_vec()
        );
        assert!(to_json(&BTreeMap::from([(true, 1)])).is_err());
        assert!(to_json(&f64::NAN).is_err());
    }
}
