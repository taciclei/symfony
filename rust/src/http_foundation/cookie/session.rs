use super::render::append_name;
use crate::http_foundation::request::path::query::encode;
use crate::values::builtin_function;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::io::Write;
use std::mem::MaybeUninit;
use std::time::{SystemTime, UNIX_EPOCH};

unsafe extern "C" {
    fn symfony_zend_cookie_fields(cookie: &Zval, fields: *mut *const Zval) -> bool;
}

const DAY: i64 = 86_400;
// The last second of the year 9999. Later years have five digits.
const LAST: i64 = 253_402_300_799;
// PHP dates a deleted cookie one year and one second ago.
const DELETED: i64 = 31_536_001;

/// The current second, unless a test or an application replaces the clock.
fn now() -> Option<i64> {
    macro_rules! standard {
        ($($name:literal),+) => {
            $(builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name))&&+
        };
    }
    if !standard!("time", "gmdate", "max") {
        return None;
    }
    let elapsed = SystemTime::now().duration_since(UNIX_EPOCH).ok()?;
    i64::try_from(elapsed.as_secs()).ok()
}

/// The same text as `gmdate('D, d M Y H:i:s T')`.
fn append_date(out: &mut Vec<u8>, time: i64) -> Option<()> {
    if !(0..=LAST).contains(&time) {
        return None;
    }
    let (days, clock) = (time / DAY, time % DAY);
    // Count from 1 March of the year 0, so that leap days end a year.
    let shifted = days + 719_468;
    let (era, day) = (shifted / 146_097, shifted % 146_097);
    let year = (day - day / 1_460 + day / 36_524 - day / 146_096) / 365;
    let rest = day - (365 * year + year / 4 - year / 100);
    let month = (5 * rest + 2) / 153;
    let date = rest - (153 * month + 2) / 5 + 1;
    let month = if month < 10 { month + 3 } else { month - 9 };
    let year = era * 400 + year + i64::from(month <= 2);
    const DAYS: [&str; 7] = ["Thu", "Fri", "Sat", "Sun", "Mon", "Tue", "Wed"];
    const MONTHS: [&str; 12] = [
        "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
    ];
    write!(
        out,
        "{}, {date:02} {} {year:04} {:02}:{:02}:{:02} GMT",
        DAYS[(days % 7) as usize],
        MONTHS[(month - 1) as usize],
        clock / 3_600,
        clock / 60 % 60,
        clock % 60,
    )
    .ok()
}

// Other cookies and replaced functions keep the getters and calls of PHP.
fn line(cookie: &Zval) -> Option<Vec<u8>> {
    let mut fields = [std::ptr::null(); 11];
    // SAFETY: The bridge fills eleven pointers only for the exact non-lazy
    // Cookie layout. The argument keeps its properties alive without callbacks.
    if !unsafe { symfony_zend_cookie_fields(cookie, fields.as_mut_ptr()) } {
        return None;
    }
    // SAFETY: Every slot was initialized above. References remain scoped
    // to this call and no borrowed values are written through.
    let [
        name,
        value,
        expires,
        path,
        domain,
        secure,
        default,
        http,
        raw,
        same_site,
        partitioned,
    ] = fields.map(|slot| unsafe { &*slot });
    let name = name.zend_str()?.as_bytes();
    let value = if value.is_null() {
        b""
    } else {
        value.zend_str()?.as_bytes()
    };
    let expires = expires.long()?;
    if name.len() + value.len() > 16384 {
        return None;
    }
    let raw = raw.bool()?;
    let mut out = Vec::with_capacity(name.len() + value.len() + 100);
    append_name(&mut out, name, raw);
    if value.is_empty() {
        out.extend_from_slice(b"deleted; expires=");
        append_date(&mut out, now()? - DELETED)?;
        out.extend_from_slice(b"; Max-Age=0");
    } else {
        if raw {
            out.extend_from_slice(value);
        } else {
            encode(&mut out, value);
        }
        if expires != 0 {
            out.extend_from_slice(b"; expires=");
            append_date(&mut out, expires)?;
            write!(out, "; Max-Age={}", (expires - now()?).max(0)).ok()?;
        }
    }
    for (field, prefix) in [(path, b"; path=".as_slice()), (domain, b"; domain=")] {
        if field.is_null() {
            continue;
        }
        let bytes = field.zend_str()?.as_bytes();
        if bytes.len() > 4096 {
            return None;
        }
        if !matches!(bytes, b"" | b"0") {
            out.extend_from_slice(prefix);
            out.extend_from_slice(bytes);
        }
    }
    if if secure.is_null() {
        default.bool()?
    } else {
        secure.bool()?
    } {
        out.extend_from_slice(b"; secure");
    }
    if http.bool()? {
        out.extend_from_slice(b"; httponly");
    }
    if !same_site.is_null() {
        let bytes = same_site.zend_str()?.as_bytes();
        if bytes.len() > 128 {
            return None;
        }
        out.extend_from_slice(b"; samesite=");
        out.extend_from_slice(bytes);
    }
    if partitioned.bool()? {
        out.extend_from_slice(b"; partitioned");
    }
    Some(out)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_render_cookie(cookie: &Zval, result: &mut MaybeUninit<Zval>) {
    if let Some(line) = line(cookie) {
        let mut value = Zval::null();
        value.set_zend_string(ZendStr::new(&line, false));
        result.write(value);
    }
}

pub(in crate::http_foundation) fn rows(cookies: &ZendHashTable) -> Option<Vec<Vec<u8>>> {
    let mut rows = Vec::new();
    let mut budget = 256_usize;
    let mut bytes = 1024 * 1024_usize;
    for (_, paths) in cookies.iter() {
        budget = budget.checked_sub(1)?;
        for (_, group) in paths.array()?.iter() {
            budget = budget.checked_sub(1)?;
            for (_, cookie) in group.array()?.iter() {
                budget = budget.checked_sub(1)?;
                let row = line(cookie)?;
                bytes = bytes.checked_sub(row.len())?;
                rows.push(row);
            }
        }
    }
    Some(rows)
}

#[cfg(test)]
mod tests {
    use super::{LAST, append_date};

    #[test]
    fn dates_follow_the_calendar() {
        for (time, expected) in [
            (0, "Thu, 01 Jan 1970 00:00:00 GMT"),
            (951_782_400, "Tue, 29 Feb 2000 00:00:00 GMT"),
            (1_900_000_000, "Sun, 17 Mar 2030 17:46:40 GMT"),
            (4_107_542_399, "Sun, 28 Feb 2100 23:59:59 GMT"),
            (4_107_542_400, "Mon, 01 Mar 2100 00:00:00 GMT"),
            (LAST, "Fri, 31 Dec 9999 23:59:59 GMT"),
        ] {
            let mut out = Vec::new();
            append_date(&mut out, time).unwrap();
            assert_eq!(std::str::from_utf8(&out), Ok(expected));
        }
        assert!(append_date(&mut Vec::new(), -1).is_none());
        assert!(append_date(&mut Vec::new(), LAST + 1).is_none());
    }
}
