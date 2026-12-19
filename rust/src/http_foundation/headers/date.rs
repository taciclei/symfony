use super::*;
use ext_php_rs::types::ZendStr;

#[php_function]
pub fn symfony_rust_header_date(
    bag: &Zval,
    name: &Zval,
    default: &Zval,
    parse: &Zval,
    invalid: &Zval,
) -> PhpResult<Zval> {
    let value = copy(&bag.call_method("get", vec![name])?);
    if value.is_null() {
        return if default.is_null() {
            Ok(Zval::null())
        } else {
            builtin("DateTimeImmutable::createFromInterface", vec![default])
        };
    }
    let date = parse.try_call(vec![&value])?;
    if date.is_null() {
        return Ok(invalid.try_call(vec![&value])?);
    }
    Ok(date)
}

#[php_function]
pub fn symfony_rust_header_date_parse(
    value: &Zval,
    matches: &Zval,
    current_year: &Zval,
) -> PhpResult<Zval> {
    let value = builtin("trim", vec![value])?;
    let patterns = [
        r"/^([a-z]{3}), (\d{1,2}) ([a-z]{3}) (\d{4}) (\d{1,2}:\d\d:\d\d) ([a-z]+|[+-]\d{4})$/i",
        r"/^([a-z]{6,9}), (\d\d)-([a-z]{3})-(\d\d) (\d\d:\d\d:\d\d) ([a-z]+|[+-]\d{4})$/i",
        r"/^([a-z]{3}) ([a-z]{3}) ([ \d]\d) (\d\d:\d\d:\d\d) (\d{4})$/i",
    ];
    for (index, pattern) in patterns.iter().enumerate() {
        let result = matches.try_call(vec![pattern, &value])?;
        if !at(&result, 0)?.coerce_to_bool() {
            continue;
        }
        let parts = at(&result, 1)?;
        let weekday = at(&parts, 1)?;
        let (day, month, mut year, time, zone) = if index == 2 {
            (
                at(&parts, 3)?,
                at(&parts, 2)?,
                at(&parts, 5)?,
                at(&parts, 4)?,
                text("GMT")?,
            )
        } else {
            (
                at(&parts, 2)?,
                at(&parts, 3)?,
                at(&parts, 4)?,
                at(&parts, 5)?,
                at(&parts, 6)?,
            )
        };
        if index == 1 {
            let now = current_year
                .try_call(vec![])?
                .long()
                .ok_or_else(|| PhpException::from("Expected the current HTTP year."))?;
            let mut expanded = builtin("intval", vec![&year])?
                .long()
                .ok_or_else(|| PhpException::from("Expected an HTTP year."))?
                + 100 * (now / 100);
            if expanded > now + 50 {
                expanded -= 100;
            }
            year = expanded.into_zval(false)?;
        }
        let value = builtin(
            "sprintf",
            vec![&"%d %s %d %s %s", &day, &month, &year, &time, &zone],
        )?;
        let date = builtin(
            "DateTimeImmutable::createFromFormat",
            vec![&"!j M Y H:i:s O", &value],
        )?;
        if date.is_false() || !builtin("DateTimeImmutable::getLastErrors", vec![])?.is_false() {
            return Ok(Zval::null());
        }
        let format = if bytes(&weekday)?.len() > 3 { "l" } else { "D" };
        let actual = date.call_method("format", vec![&format])?;
        if builtin("strcasecmp", vec![&weekday, &actual])?.long() != Some(0) {
            return Ok(Zval::null());
        }
        return Ok(date);
    }
    Ok(Zval::null())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_header_date))
        .function(wrap_function!(symfony_rust_header_date_parse))
}

// HTTP's fixed GMT form can skip the regex captures and sprintf. Require
// a valid Gregorian date and matching weekday before returning the bytes
// for DateTimeImmutable. Its timezone identity and last-error state remain
// observable in PHP, so the date object is always constructed there.
fn http_date(line: &[u8]) -> Option<&[u8]> {
    if line.len() != 29
        || &line[3..5] != b", "
        || line[7] != b' '
        || line[11] != b' '
        || line[16] != b' '
        || line[19] != b':'
        || line[22] != b':'
        || &line[25..] != b" GMT"
    {
        return None;
    }
    let pair = |i: usize| {
        let a = line[i];
        let b = line[i + 1];
        if !a.is_ascii_digit() || !b.is_ascii_digit() {
            return None;
        }
        Some(usize::from(a - b'0') * 10 + usize::from(b - b'0'))
    };
    let year = pair(12)? * 100 + pair(14)?;
    let day = pair(5)?;
    if year < 1600 || day == 0 || pair(17)? > 23 || pair(20)? > 59 || pair(23)? > 59 {
        return None;
    }
    let month = [
        b"Jan", b"Feb", b"Mar", b"Apr", b"May", b"Jun", b"Jul", b"Aug", b"Sep", b"Oct", b"Nov",
        b"Dec",
    ]
    .iter()
    .position(|name| **name == line[8..11])?;
    let leap = year.is_multiple_of(4) && (!year.is_multiple_of(100) || year.is_multiple_of(400));
    if day
        > [
            31,
            28 + usize::from(leap),
            31,
            30,
            31,
            30,
            31,
            31,
            30,
            31,
            30,
            31,
        ][month]
    {
        return None;
    }
    // Count complete years, then complete months. 1 January 1 was a Monday.
    let y = year - 1;
    let offset = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334][month]
        + usize::from(leap && month > 1);
    let weekday = (y + y / 4 - y / 100 + y / 400 + offset + day) % 7;
    if [b"Sun", b"Mon", b"Tue", b"Wed", b"Thu", b"Fri", b"Sat"][weekday] != &line[..3] {
        return None;
    }
    Some(&line[if day < 10 { 6 } else { 5 }..])
}

#[unsafe(no_mangle)]
extern "C" fn symfony_http_date_value(line: &ZendStr, result: &mut std::mem::MaybeUninit<Zval>) {
    if let Some(bytes) = http_date(line.as_bytes()) {
        let mut value = Zval::null();
        value.set_zend_string(ZendStr::new(bytes, false));
        result.write(value);
    }
}
