use super::super::{format::accept, prepare, request_header};
use super::locale::Locale;
use crate::http_foundation::packed;
use crate::values::builtin_function;
use ext_php_rs::types::Zval;
use std::mem::MaybeUninit;

#[unsafe(no_mangle)]
extern "C" fn symfony_language_builtins() -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name)
        };
    }
    standard!("array_filter")
        && standard!("array_merge")
        && standard!("array_unique")
        && standard!("preg_match")
        && standard!("str_replace")
        && standard!("str_starts_with")
        && standard!("strtoupper")
        && standard!("substr")
        && standard!("ucfirst")
}

fn format(raw: &[u8]) -> Option<Vec<u8>> {
    // The historical i- prefix is removed before deduplication.
    if let [b'i' | b'I', b'-' | b'_', name @ ..] = raw
        && name.len() >= 5
        && name.iter().all(u8::is_ascii_alphabetic)
    {
        return Some(name.to_ascii_lowercase());
    }
    Some(Locale::parse(raw)?.render())
}

fn languages(request: &Zval) -> Option<Zval> {
    let raw = match request_header(request, "accept-language")? {
        Some(value) if !value.is_null() => value.str()?,
        _ => "",
    };
    let mut ranges = accept::Ranges::default();
    let items = ranges.ordered(raw)?;
    let mut seen = Vec::with_capacity(items.len());
    let mut result = Zval::new_array();
    let array = crate::listener_array(&mut result).ok()?;
    for (index, &(name, _)) in items.iter().enumerate() {
        let locale = format(name.as_bytes())?;
        if !seen.contains(&locale) {
            // array_unique preserves the first key even after a gap.
            array.insert(index as i64, prepare::string(&locale)).ok()?;
            seen.push(locale);
        }
    }
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_languages(request: &Zval, out: &mut MaybeUninit<Zval>) -> bool {
    let Some(list) = languages(request) else {
        return false;
    };
    out.write(list);
    true
}

fn locale(value: &Zval) -> Option<Locale> {
    Locale::parse(value.zend_str()?.as_bytes())
}

fn preferred(languages: &Zval, locales: &Zval) -> Option<Zval> {
    let languages = languages.array()?;
    if locales.is_null() || locales.array()?.is_empty() {
        return match languages.get_index(0) {
            None => Some(Zval::null()),
            Some(first) if first.is_string() || first.is_null() => Some(first.shallow_clone()),
            _ => None,
        };
    }

    // Reject holes, named arguments, references and coercions. Symfony maps
    // every available locale before reading the preferred combinations.
    let available = packed(locales.array()?)?;
    let wanted = packed(languages)?;
    if available.len() > 64 || wanted.len() > 32 {
        return None;
    }
    let available = available.iter().map(locale).collect::<Option<Vec<_>>>()?;
    let mut selected = None;
    for value in wanted {
        let language = locale(value)?;
        if selected.is_none() {
            selected = language.select(&available);
        }
    }
    let best = selected.as_ref().unwrap_or(available.first()?);
    Some(super::binary(best.render()))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_language_select(
    languages: &Zval,
    locales: &Zval,
    out: &mut MaybeUninit<Zval>,
) {
    // The bridge initialized the fallback sentinel to false.
    if let Some(value) = preferred(languages, locales) {
        out.write(value);
    }
}
