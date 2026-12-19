use super::super::prepare;
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendLong, Zval};

// Compact collections produced by JSON encoders. Keep the speculative work
// bounded. PHP decodes the original bytes on any unsupported or invalid token,
// so only its decoder can report an error or interpret Unicode escapes and fractions.
pub(super) fn collection(bytes: &[u8]) -> Option<Zval> {
    // Skip allocation for a truncated body or trailing whitespace. Only PHP
    // can decide whether an unsupported suffix is valid or an error.
    if bytes.len() > 65_536 || !matches!(bytes, [b'[', .., b']'] | [b'{', .., b'}']) {
        return None;
    }
    let mut input = Input(bytes);
    let value = input.value(0)?;
    input.0.is_empty().then_some(value)
}

struct Input<'a>(&'a [u8]);

impl<'a> Input<'a> {
    fn take(&mut self, byte: u8) -> bool {
        if let Some(tail) = self.0.strip_prefix(&[byte]) {
            self.0 = tail;
            true
        } else {
            false
        }
    }

    #[inline]
    fn string(&mut self) -> Option<std::borrow::Cow<'a, str>> {
        let bytes = self.0.strip_prefix(b"\"")?;
        // Most object keys are short. Borrow them without scanning an
        // entire block of the following field or constructing a buffer.
        for (index, &byte) in bytes.iter().take(12).enumerate() {
            if byte == b'"' {
                self.0 = &bytes[index + 1..];
                return Some(std::borrow::Cow::Borrowed(
                    std::str::from_utf8(&bytes[..index]).ok()?,
                ));
            }
            if byte < 32 || byte == b'\\' {
                break;
            }
        }
        let (value, rest) = super::text::quoted(bytes)?;
        self.0 = rest;
        Some(value)
    }

    fn number(&mut self, result: &mut Zval) -> Option<()> {
        let src = self.0;
        self.take(b'-');
        let n = self.0.iter().take_while(|b| b.is_ascii_digit()).count();
        if n == 0 || (n > 1 && self.0[0] == b'0') {
            return None;
        }
        self.0 = &self.0[n..];
        let token = &src[..src.len() - self.0.len()];
        // The grammar above admits only an optional minus and decimal digits.
        // JSON_BIGINT_AS_STRING keeps the original sign and all digits on overflow.
        if let Ok(value) = std::str::from_utf8(token).ok()?.parse::<ZendLong>() {
            result.set_long(value);
        } else {
            *result = prepare::string(token);
        }
        Some(())
    }

    fn value(&mut self, depth: u8) -> Option<Zval> {
        let mut result = Zval::null();
        match self.0.first()? {
            b'"' => return Some(prepare::string(self.string()?.as_bytes())),
            b'0'..=b'9' | b'-' => self.number(&mut result)?,
            b't' => {
                self.0 = self.0.strip_prefix(b"true")?;
                result.set_bool(true);
            }
            b'f' => {
                self.0 = self.0.strip_prefix(b"false")?;
                result.set_bool(false);
            }
            b'n' => self.0 = self.0.strip_prefix(b"null")?,
            b'[' | b'{' if depth < 16 => {
                let object = self.0[0] == b'{';
                let end = if object { b'}' } else { b']' };
                self.0 = &self.0[1..];
                let mut fields = ZendHashTable::new();
                if !self.take(end) {
                    loop {
                        if object {
                            let name = self.string()?;
                            // Numeric PHP keys have platform-specific index rules.
                            if matches!(name.as_bytes().first(), Some(b'0'..=b'9' | b'-'))
                                || !self.take(b':')
                            {
                                return None;
                            }
                            // A numeric key already delegated the document to PHP.
                            // Pass the known string key without parsing it a second time.
                            fields
                                .insert(ArrayKey::Str(&name), self.value(depth + 1)?)
                                .ok()?;
                        } else {
                            fields.push(self.value(depth + 1)?).ok()?;
                        }
                        if self.take(end) {
                            break;
                        }
                        if !self.take(b',') {
                            return None;
                        }
                    }
                }
                result.set_hashtable(fields);
            }
            _ => return None,
        }
        Some(result)
    }
}
