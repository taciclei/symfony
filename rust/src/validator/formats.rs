//! The codes and the numbers that have a fixed format.
use super::loaded_class;
use ext_php_rs::ffi::{zend_class_constant, zend_hash_str_find};
use ext_php_rs::types::ZendHashTable;

/// Two digits for each part, separated by ":". None if this is not a time.
pub(super) fn time(text: &[u8], seconds: bool) -> Option<bool> {
    if text.len() != if seconds { 8 } else { 5 } {
        return None;
    }
    let mut valid = true;
    for (index, part) in text.chunks(3).enumerate() {
        let [tens, ones, end @ ..] = part else {
            return None;
        };
        if !tens.is_ascii_digit() || !ones.is_ascii_digit() || !matches!(end, [] | [b':']) {
            return None;
        }
        let number = (tens - b'0') * 10 + (ones - b'0');
        valid &= number < if index == 0 { 24 } else { 60 };
    }
    Some(valid)
}

/// The code of the error of LuhnValidator.
pub(super) fn luhn(text: &[u8]) -> Result<(), &'static str> {
    if !text.iter().all(u8::is_ascii_digit) {
        return Err("dfad6d23-1b74-4374-929b-5cbb56fc0d9e");
    }
    let sum: u64 = text
        .iter()
        .rev()
        .enumerate()
        .map(|(index, digit)| {
            let digit = u64::from(digit - b'0');
            match index % 2 {
                0 => digit,
                _ => 2 * digit / 10 + 2 * digit % 10,
            }
        })
        .sum();
    if sum == 0 || !sum.is_multiple_of(10) {
        return Err("4d760774-3f50-4cd5-a6d5-b10a3299d8d3");
    }
    Ok(())
}

/// The text of a list that a loaded class has as a constant.
fn constant<'a>(class: &str, name: &str) -> Option<&'a ZendHashTable> {
    let class = loaded_class(class)?;
    // SAFETY: This table only has constants, which live as long as their class.
    unsafe {
        zend_hash_str_find(&class.constants_table, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<zend_class_constant>()
            .as_ref()?
            .value
            .array()
    }
}

/// Whether a part of a format accepts a byte.
type Test = fn(&u8) -> bool;

/// Whether the text has this format: `\d{2}`, `[A-Z]{4}`, `[\dA-Z]{2}` and plain
/// characters. None for another pattern.
fn matches(mut format: &[u8], mut text: &[u8]) -> Option<bool> {
    while let Some(&first) = format.first() {
        let classes: [(&[u8], Test); 3] = [
            (br"\d{", u8::is_ascii_digit),
            (b"[A-Z]{", u8::is_ascii_uppercase),
            (br"[\dA-Z]{", |byte| {
                byte.is_ascii_digit() || byte.is_ascii_uppercase()
            }),
        ];
        let found = classes
            .iter()
            .find_map(|(class, test)| Some((format.strip_prefix(*class)?, test)));
        if let Some((rest, test)) = found {
            let end = rest.iter().position(|&byte| byte == b'}')?;
            let count: usize = std::str::from_utf8(&rest[..end]).ok()?.parse().ok()?;
            if text.len() < count || !text[..count].iter().all(test) {
                return Some(false);
            }
            (format, text) = (&rest[end + 1..], &text[count..]);
        } else if first.is_ascii_alphanumeric() {
            if text.first() != Some(&first) {
                return Some(false);
            }
            (format, text) = (&format[1..], &text[1..]);
        } else {
            return None;
        }
    }
    Some(text.is_empty())
}

/// What IbanValidator answers, and whether it has applied a pattern. None leaves
/// the value to PHP.
pub(super) fn iban(text: &[u8]) -> Option<(Result<(), &'static str>, bool)> {
    const CHARACTERS: &str = "8d3d85e4-784f-4719-a5bc-d9e40d45a3a5";
    const COUNTRY: &str = "de78ee2c-bd50-44e2-aec8-3d8228aeadb9";
    const UNKNOWN: &str = "e2c259f3-4b46-48e6-b72e-891658158ec8";
    const FORMAT: &str = "c8d318f1-2ecc-41ba-b983-df70d225cf5a";
    const CHECKSUM: &str = "b9401321-f9bf-4dcb-83c1-f31094440795";
    let mut plain = Vec::with_capacity(text.len());
    let mut rest = text;
    while let Some((&first, next)) = rest.split_first() {
        let space = [&b" "[..], b"\xC2\xA0", b"\xE2\x80\xAF"]
            .iter()
            .find_map(|space| rest.strip_prefix(*space));
        rest = space.unwrap_or_else(|| {
            plain.push(first.to_ascii_uppercase());
            next
        });
    }
    // The locale decides what the other bytes are.
    if !plain.is_ascii() {
        return None;
    }
    if plain.is_empty() || !plain.iter().all(u8::is_ascii_alphanumeric) {
        return Some((Err(CHARACTERS), false));
    }
    let country = &plain[..plain.len().min(2)];
    if !country.iter().all(u8::is_ascii_alphabetic) {
        return Some((Err(COUNTRY), false));
    }
    let formats = constant(
        r"symfony\component\validator\constraints\ibanvalidator",
        "FORMATS",
    )?;
    let Some(format) = formats.get(std::str::from_utf8(country).ok()?) else {
        return Some((Err(UNKNOWN), false));
    };
    if !matches(format.zend_str()?.as_bytes(), &plain)? {
        return Some((Err(FORMAT), true));
    }
    let [_, _, tens, ones, ..] = plain[..] else {
        return None;
    };
    if !tens.is_ascii_digit() || !ones.is_ascii_digit() {
        return None;
    }
    let rest = plain[4..]
        .iter()
        .chain(&plain[..4])
        .fold(0, |rest: u32, &byte| match byte {
            b'0'..=b'9' => (rest * 10 + u32::from(byte - b'0')) % 97,
            _ => (rest * 100 + u32::from(byte - 55)) % 97,
        });
    let check = (tens - b'0') * 10 + (ones - b'0');
    let valid = (2..=98).contains(&check) && rest == 1;
    Some((if valid { Ok(()) } else { Err(CHECKSUM) }, true))
}

/// What BicValidator answers without an IBAN.
pub(super) fn bic(
    text: &[u8],
    mode: &[u8],
    exists: impl FnOnce(&[u8]) -> Option<bool>,
) -> Option<Result<(), &'static str>> {
    let plain: Vec<u8> = text.iter().copied().filter(|&byte| byte != b' ').collect();
    if !matches!(plain.len(), 8 | 11) {
        return Some(Err("66dad313-af0b-4214-8566-6c799be9789c"));
    }
    if !plain.is_ascii() {
        return None;
    }
    if !plain.iter().all(u8::is_ascii_alphanumeric) {
        return Some(Err("f424c529-7add-4417-8f2d-4b656e4833e2"));
    }
    let mut country = [plain[4], plain[5]];
    if mode == b"case-insensitive" {
        country.make_ascii_uppercase();
    }
    let countries = constant(
        r"symfony\component\validator\constraints\bicvalidator",
        "BIC_COUNTRY_TO_IBAN_COUNTRY_MAP",
    )?;
    if countries
        .get(std::str::from_utf8(&country).ok()?)
        .is_none_or(ext_php_rs::types::Zval::is_null)
        && !exists(&country)?
    {
        return Some(Err("1ce76f8d-3c1f-451c-9e62-fe9c3ed486ae"));
    }
    if mode == b"strict" && plain.iter().any(u8::is_ascii_lowercase) {
        return Some(Err("11884038-3312-4ae5-9d04-699f782130c7"));
    }
    Some(Ok(()))
}

const TOO_SHORT: &str = "949acbb0-8ef5-43ed-a0e9-032dfd08ae45";
const TOO_LONG: &str = "3171387d-f80a-47b3-bd6e-60598545316a";
const WRONG_CHARACTERS: &str = "23d21cea-da99-453d-98b1-a7d916fbb339";
const WRONG_SUM: &str = "2881c032-660f-46b6-8153-d352d9706640";

fn isbn10(text: &[u8]) -> Result<(), &'static str> {
    let mut sum = 0;
    for index in 0..10 {
        let digit = match text.get(index) {
            None => return Err(TOO_SHORT),
            Some(b'X') if index == 9 => 10,
            Some(digit) if digit.is_ascii_digit() => usize::from(digit - b'0'),
            Some(_) => return Err(WRONG_CHARACTERS),
        };
        sum += digit * (10 - index);
    }
    match (text.len(), sum % 11) {
        (10, 0) => Ok(()),
        (10, _) => Err(WRONG_SUM),
        _ => Err(TOO_LONG),
    }
}

fn isbn13(text: &[u8]) -> Result<(), &'static str> {
    if text.is_empty() || !text.iter().all(u8::is_ascii_digit) {
        return Err(WRONG_CHARACTERS);
    }
    match text.len() {
        ..13 => return Err(TOO_SHORT),
        13 => (),
        _ => return Err(TOO_LONG),
    }
    let sum: u32 = text
        .iter()
        .enumerate()
        .map(|(index, digit)| u32::from(digit - b'0') * if index % 2 == 0 { 1 } else { 3 })
        .sum();
    if sum.is_multiple_of(10) {
        Ok(())
    } else {
        Err(WRONG_SUM)
    }
}

/// The error of IsbnValidator for one kind of number, or for both.
pub(super) fn isbn(text: &[u8], kind: Option<&[u8]>) -> Result<(), &'static str> {
    let plain: Vec<u8> = text.iter().copied().filter(|&byte| byte != b'-').collect();
    match kind {
        Some(b"isbn10") => isbn10(&plain),
        Some(b"isbn13") => isbn13(&plain),
        _ => match isbn10(&plain) {
            Err(TOO_LONG) => match isbn13(&plain) {
                Err(TOO_SHORT) => Err("fa54a457-f042-441f-89c4-066ee5bdd3e1"),
                other => other,
            },
            other => other,
        },
    }
}

/// Whether these digits are the number of a card. None for an unknown scheme.
pub(super) fn card(digits: &[u8], scheme: &[u8]) -> Option<bool> {
    let size = digits.len();
    // The first digits as a number, or 0 for a shorter text.
    let start = |count: usize| {
        digits.get(..count).map_or(0, |digits| {
            digits.iter().fold(0, |number: u32, digit| {
                number * 10 + u32::from(digit - b'0')
            })
        })
    };
    Some(match scheme {
        b"AMEX" => size == 15 && matches!(start(2), 34 | 37),
        b"CHINA_UNIONPAY" => (16..=19).contains(&size) && start(2) == 62,
        b"DINERS" => size == 14 && matches!(start(3), 300..=305 | 360..=369 | 380..=389),
        b"DISCOVER" => {
            size == 16
                && (start(4) == 6011
                    || matches!(start(3), 644..=649)
                    || start(2) == 65
                    || matches!(start(6), 622_126..=622_925))
        }
        b"INSTAPAYMENT" => size == 16 && matches!(start(3), 637..=639),
        b"JCB" => (size == 15 && matches!(start(4), 2131 | 1800)) || (size == 16 && start(2) == 35),
        b"LASER" => (16..=19).contains(&size) && matches!(start(4), 6304 | 6706 | 6709 | 6771),
        b"MAESTRO" => {
            (12..=19).contains(&size) && (start(1) == 6 || matches!(start(2), 50 | 56..=59))
        }
        b"MASTERCARD" => {
            size == 16 && (matches!(start(2), 51..=55) || matches!(start(6), 222_100..=272_099))
        }
        b"MIR" => (16..=19).contains(&size) && matches!(start(4), 2200..=2204),
        b"UATP" => size == 15 && start(1) == 1,
        b"VISA" => matches!(size, 13 | 16 | 19) && start(1) == 4,
        _ => return None,
    })
}

/// Whether an address of 6 bytes has the type of a MacAddress constraint.
pub(super) fn mac(text: &[u8], kind: &[u8]) -> Option<bool> {
    let digits: Vec<u8> = text
        .iter()
        .filter(|byte| !b":-.".contains(byte))
        .map(u8::to_ascii_lowercase)
        .collect();
    let second = *digits.get(1)?;
    let unicast = b"048c26ae".contains(&second);
    let local = b"26ae37bf".contains(&second);
    let broadcast = digits == b"ffffffffffff";
    Some(match kind {
        b"all" => true,
        b"all_no_broadcast" => !broadcast,
        b"local_all" => local,
        b"local_no_broadcast" => local && !broadcast,
        b"local_unicast" => local && unicast,
        b"local_multicast" => local && !unicast,
        b"local_multicast_no_broadcast" => local && !unicast && !broadcast,
        b"universal_all" => !local,
        b"universal_unicast" => !local && unicast,
        b"universal_multicast" => !local && !unicast,
        b"unicast_all" => unicast,
        b"multicast_all" => !unicast,
        b"multicast_no_broadcast" => !unicast && !broadcast,
        b"broadcast" => broadcast,
        _ => return None,
    })
}

#[cfg(test)]
mod tests {
    use super::{card, isbn, luhn, mac, matches, time};

    #[test]
    fn times() {
        for (text, seconds, expected) in [
            ("23:59:59", true, Some(true)),
            ("24:00:00", true, Some(false)),
            ("00:60", false, Some(false)),
            ("00:00", false, Some(true)),
            ("00:00", true, None),
            ("00:00:0a", true, None),
            ("00-00-00", true, None),
            ("00:00\n", false, None),
        ] {
            assert_eq!(time(text.as_bytes(), seconds), expected, "{text:?}");
        }
    }

    #[test]
    fn numbers() {
        assert!(luhn(b"4242424242424242").is_ok());
        assert!(luhn(b"4242424242424241").is_err());
        assert!(luhn(b"0000").is_err());
        assert!(isbn(b"978-2-07-036822-8", None).is_ok());
        assert!(isbn(b"2-7654-1005-4", None).is_ok());
        assert!(isbn(b"2-7654-1005-4", Some(b"isbn13")).is_err());
        assert_eq!(card(b"4242424242424242", b"VISA"), Some(true));
        assert_eq!(card(b"4242424242424242", b"AMEX"), Some(false));
        assert_eq!(card(b"2720990000000000", b"MASTERCARD"), Some(true));
        assert_eq!(card(b"2721000000000000", b"MASTERCARD"), Some(false));
        assert_eq!(card(b"4", b"OTHER"), None);
        assert_eq!(mac(b"02:00:00:00:00:00", b"local_unicast"), Some(true));
    }

    #[test]
    fn patterns() {
        let format = br"FR\d{2}[A-Z]{1}[\dA-Z]{2}";
        assert_eq!(matches(format, b"FR12AB3"), Some(true));
        assert_eq!(matches(format, b"FR12AB34"), Some(false));
        assert_eq!(matches(format, b"FR12A"), Some(false));
        assert_eq!(matches(br"FR\w", b"FR1"), None);
    }
}
