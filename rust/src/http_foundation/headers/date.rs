use super::*;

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
