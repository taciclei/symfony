//! The conversions between the formats of the UUIDs and ULIDs, and the objects
//! that hold them. PHP keeps their generation, and the identifiers that are not
//! valid.
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendStr, Zval};

pub(crate) mod create;
mod text;

const BASE58: &[u8; 58] = b"123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz";
const BASE32: &[u8; 32] = b"0123456789ABCDEFGHJKMNPQRSTVWXYZ";
const INVALID: u8 = 255;

/// The most digits that always fit in 64 bits.
const CHUNK: usize = 10;
const POWER: u128 = 58_u128.pow(10);

const DIGITS58: [u8; 256] = digits(BASE58);
const DIGITS32: [u8; 256] = digits(BASE32);

const fn digits(alphabet: &[u8]) -> [u8; 256] {
    let mut digits = [INVALID; 256];
    let mut index = 0;
    while index < alphabet.len() {
        #[allow(clippy::cast_possible_truncation)]
        {
            digits[alphabet[index] as usize] = index as u8;
        }
        index += 1;
    }
    digits
}

fn from_base58(text: &[u8]) -> Option<u128> {
    let mut value = 0_u128;
    // The first chunk has two digits, and the next ones have ten.
    for chunk in std::iter::once(&text[..2]).chain(text[2..].chunks(CHUNK)) {
        let mut part = 0_u64;
        for &byte in chunk {
            let digit = DIGITS58[usize::from(byte)];
            if digit == INVALID {
                return None;
            }
            part = part * 58 + u64::from(digit);
        }
        value = value.checked_mul(POWER)?.checked_add(u128::from(part))?;
    }
    Some(value)
}

fn from_base32(text: &[u8]) -> Option<u128> {
    if text[0] > b'7' {
        return None;
    }
    let mut value = 0_u128;
    let mut digits = 0;
    // The first chunk has two digits, and the next ones have twelve.
    for chunk in [&text[..2], &text[2..14], &text[14..26]] {
        let mut part = 0_u64;
        for &byte in chunk {
            let digit = DIGITS32[usize::from(byte)];
            digits |= digit;
            part = part << 5 | u64::from(digit);
        }
        value = value << 60 | u128::from(part);
    }
    // A wrong digit has bits that the others do not have.
    (digits < 32).then_some(value)
}

fn from_rfc(text: &[u8]) -> Option<u128> {
    text::decode(text.try_into().ok()?).map(u128::from_be_bytes)
}

/// Read an identifier, whose length gives the format.
#[inline(always)]
fn read(text: &[u8]) -> Option<u128> {
    match text.len() {
        16 => Some(u128::from_be_bytes(text.try_into().ok()?)),
        22 => from_base58(text),
        26 => from_base32(text),
        36 => from_rfc(text),
        _ => None,
    }
}

/// Write an identifier in the format that has this length.
#[inline(always)]
fn write(mut value: u128, length: i64, output: &mut [u8; 36]) -> Option<&[u8]> {
    match length {
        16 => output[..16].copy_from_slice(&value.to_be_bytes()),
        22 => {
            for chunk in output[..22].rchunks_mut(CHUNK) {
                #[allow(clippy::cast_possible_truncation)]
                let mut part = (value % POWER) as u64;
                value /= POWER;
                for byte in chunk.iter_mut().rev() {
                    *byte = BASE58[(part % 58) as usize];
                    part /= 58;
                }
            }
        }
        26 => {
            // As above: two digits, then twelve and twelve.
            for (start, end) in [(14, 26), (2, 14), (0, 2)] {
                #[allow(clippy::cast_possible_truncation)]
                let mut part = value as u64;
                value >>= 60;
                for byte in output[start..end].iter_mut().rev() {
                    *byte = BASE32[(part & 31) as usize];
                    part >>= 5;
                }
            }
        }
        36 => *output = text::encode(value.to_be_bytes()),
        _ => return None,
    }
    output.get(..usize::try_from(length).ok()?)
}

/// Convert an identifier between the binary (16), base 58 (22), base 32 (26) and
/// RFC 9562 (36) formats, or return null when it is not valid.
#[php_function]
pub fn symfony_rust_uid_convert(uid: &Zval, length: i64) -> Zval {
    let mut result = Zval::new();
    let value = uid.dereference().zend_str().map(ZendStr::as_bytes);
    if let Some(value) = value.and_then(read)
        && let Some(text) = write(value, length, &mut [0; 36])
    {
        result.set_zend_string(ZendStr::new(text, false));
    }
    result
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_uid_convert))
}

#[cfg(test)]
mod tests {
    use super::{read, write};

    #[test]
    fn converts_every_format() {
        let samples = [0, 1, 57, 58, u128::from(u64::MAX), 1 << 127, u128::MAX];
        for value in samples {
            for length in [16, 22, 26, 36] {
                let mut output = [0; 36];
                let text = write(value, length, &mut output).unwrap();
                assert_eq!(Some(value), read(text));
            }
        }
        let mut output = [0; 36];
        assert_eq!(
            b"7ZZZZZZZZZZZZZZZZZZZZZZZZZ",
            write(u128::MAX, 26, &mut output).unwrap()
        );
        assert_eq!(None, write(0, 20, &mut output));
    }

    #[test]
    fn refuses_invalid_identifiers() {
        for text in [
            "",
            "zzzzzzzzzzzzzzzzzzzzzz",
            "111111111111111111111O",
            "80000000000000000000000000",
            "0000000000000000000000000U",
            "0000000000000000000000000a",
            "00000000-0000-0000-0000-00000000000g",
            "00000000-0000-0000-00000-00000000000",
        ] {
            assert_eq!(None, read(text.as_bytes()), "{text}");
        }
    }
}
