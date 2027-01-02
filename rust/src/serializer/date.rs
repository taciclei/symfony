//! Dates in the default format, which PHP reads again for each date.
use super::class_name;
use crate::json_streamer::writer::{Date, RFC3339, php_format_date_obj};
use ext_php_rs::ffi::{ZEND_MODULE_API_NO, ext_php_rs_zend_string_release};
use ext_php_rs::types::{ZendObject, Zval};
use ext_php_rs::zend::ClassEntry;
use std::ffi::{CStr, c_char, c_int, c_uint, c_void};
use std::sync::OnceLock;

unsafe extern "C" {
    fn php_date_get_date_ce() -> *mut ClassEntry;
    fn php_date_get_immutable_ce() -> *mut ClassEntry;
    fn php_date_initialize(
        date: *mut Date,
        text: *const c_char,
        length: usize,
        format: *const c_char,
        zone: *mut Zval,
        flags: c_int,
    ) -> bool;
    fn php_date_instantiate(class: *mut ClassEntry, object: *mut Zval) -> *mut Zval;
    fn php_date_initialize_from_ts_long(date: *mut Date, seconds: i64, microseconds: c_int);
}

/// The length of a date in this format, for a year of four digits.
pub(super) const LENGTH: usize = 25;
/// No time zone is further from UTC, in seconds.
const LARGEST_OFFSET: i64 = 15 * 3600;

/// The start of timelib_time, which holds the local date.
#[repr(C)]
struct Time {
    year: i64,
    month: i64,
    day: i64,
    hour: i64,
    minute: i64,
    second: i64,
    microsecond: i64,
    offset: c_int,
    abbreviation: *const c_void,
    zone: *const Zone,
    summer: c_int,
    /// timelib_rel_time
    relative: [i64; 13],
    /// Seconds since 1970 in UTC.
    epoch: i64,
    parts: [c_uint; 5],
    /// Whether the epoch and the local date are up to date.
    current: [c_uint; 2],
    local: c_uint,
    /// 1 for an offset, 2 for an abbreviation, 3 for a name.
    kind: c_uint,
}

/// tlocinfo
#[repr(C)]
struct Location {
    country: [c_char; 3],
    latitude: f64,
    longitude: f64,
    comments: *const c_char,
}

/// The start of timelib_tzinfo.
#[repr(C)]
struct Zone {
    name: *const c_char,
    /// The counts of the first part of the file, which PHP does not use.
    old: [u32; 6],
    before: [u64; 3],
    count: u64,
    after: [u64; 2],
    transitions: *const i64,
    indexes: *const u8,
    types: *const c_void,
    abbreviations: *const c_char,
    leaps: *const c_void,
    old_format: u8,
    location: Location,
    /// The rule after the last transition.
    rule: *const c_char,
}

impl Zone {
    /// Whether the offset did not change around a time. A date can keep an hour
    /// that a transition has skipped.
    fn is_quiet(&self, epoch: i64, year: i64) -> bool {
        const DAY: i64 = 86_400;
        // SAFETY: The zone owns its transitions, in order, and its rule. The
        // engine frees no zone before the end of the request.
        let (transitions, rule) = unsafe {
            let transitions = if self.count == 0 || self.transitions.is_null() {
                &[]
            } else {
                std::slice::from_raw_parts(self.transitions, self.count as usize)
            };
            let rule = (!self.rule.is_null()).then(|| CStr::from_ptr(self.rule));
            (transitions, rule)
        };
        let next = transitions.partition_point(|time| *time <= epoch);
        let settled = next > 0 && epoch - transitions[next - 1] >= DAY;
        match transitions.get(next) {
            Some(time) => settled && time - epoch >= DAY,
            None => {
                (settled || transitions.is_empty())
                    && rule.is_none_or(|rule| is_far(rule.to_bytes(), epoch.div_euclid(DAY), year))
            }
        }
    }
}

/// Whether a day is not close to the start or to the end of the summer time, in
/// a rule such as `CET-1CEST,M3.5.0,M10.5.0/3`.
fn is_far(rule: &[u8], day: i64, year: i64) -> bool {
    const MARGIN: i64 = 3;
    let mut parts = rule.split(|byte| *byte == b',');
    parts.next();
    parts.all(|part| {
        // The month, the week and the day of the week, of one digit each but
        // the month. A time beyond 24 hours is left to PHP.
        let (date, time) = match part.iter().position(|byte| *byte == b'/') {
            Some(at) => (&part[..at], &part[at + 1..]),
            None => (part, &b""[..]),
        };
        let digit = |byte: u8| i64::from(byte.wrapping_sub(b'0'));
        let (month, week, weekday) = match date {
            [b'M', month, b'.', week, b'.', weekday] => {
                (digit(*month), digit(*week), digit(*weekday))
            }
            [b'M', ten, one, b'.', week, b'.', weekday] => (
                digit(*ten) * 10 + digit(*one),
                digit(*week),
                digit(*weekday),
            ),
            _ => return false,
        };
        let short = matches!(
            time,
            [] | [b'-' | b'0'..=b'9'] | [b'-' | b'0'..=b'1', b'0'..=b'9'] | [b'2', b'0'..=b'4']
        );
        if !(2..=11).contains(&month) || !(1..=5).contains(&week) || weekday > 6 || !short {
            return false;
        }
        // The fifth week is the last one of the month.
        let start = if week == 5 {
            days(year, month + 1, 1) - 7
        } else {
            days(year, month, 1) + 7 * (week - 1)
        };
        // 1970 started on a Thursday.
        let change = start + (weekday - (start + 4)).rem_euclid(7);
        (day - change).abs() > MARGIN
    })
}

/// The versions of PHP whose structures are described above.
const KNOWN: bool = matches!(ZEND_MODULE_API_NO, 20_240_924 | 20_250_925);

fn date(object: &ZendObject) -> *const Date {
    // SAFETY: The offset of the handlers leads to the date of a date object.
    unsafe {
        std::ptr::from_ref(object)
            .byte_sub((*object.handlers).offset as usize)
            .cast()
    }
}

/// The days between 1970 and a date of the Gregorian calendar.
fn days(year: i64, month: i64, day: i64) -> i64 {
    let year = if month <= 2 { year - 1 } else { year };
    let century = year.div_euclid(400);
    let rest = year - century * 400;
    let day_of_year = (153 * ((month + 9) % 12) + 2) / 5 + day - 1;
    century * 146_097 + rest * 365 + rest / 4 - rest / 100 + day_of_year - 719_468
}

/// Write a date as `Y-m-d\TH:i:sP`, or leave an unusual one to PHP.
fn format(time: &Time) -> Option<[u8; LENGTH]> {
    let fields = [time.month, time.day, time.hour, time.minute, time.second];
    if !(0..=9999).contains(&time.year)
        || !(1..=12).contains(&time.month)
        || fields.iter().any(|field| !(0..=99).contains(field))
        || time.local != 1
        || time.current != [1, 1]
    {
        return None;
    }
    let seconds = days(time.year, time.month, time.day) * 86_400
        + time.hour * 3600
        + time.minute * 60
        + time.second;
    let offset = match time.kind {
        1 => i64::from(time.offset),
        2 => i64::from(time.offset) + i64::from(time.summer) * 3600,
        // SAFETY: A date with a named zone refers to it.
        3 if unsafe { time.zone.as_ref()? }.is_quiet(time.epoch, time.year) => {
            seconds.checked_sub(time.epoch)?
        }
        _ => return None,
    };
    if offset % 60 != 0 || !(-LARGEST_OFFSET..=LARGEST_OFFSET).contains(&offset) {
        return None;
    }
    let mut text = *b"0000-00-00T00:00:00+00:00";
    let mut put = |at: usize, value: i64| {
        #[allow(clippy::cast_possible_truncation, clippy::cast_sign_loss)]
        let value = value as u8;
        text[at] = b'0' + value / 10;
        text[at + 1] = b'0' + value % 10;
    };
    put(0, time.year / 100);
    put(2, time.year % 100);
    put(5, time.month);
    put(8, time.day);
    put(11, time.hour);
    put(14, time.minute);
    put(17, time.second);
    put(20, offset.abs() / 3600);
    put(23, offset.abs() / 60 % 60);
    if offset < 0 {
        text[19] = b'-';
    }
    Some(text)
}

/// Whether this PHP stores its dates as described above.
fn is_known() -> bool {
    static SAME: OnceLock<bool> = OnceLock::new();
    *SAME.get_or_init(|| {
        let mut sample = Zval::null();
        // SAFETY: The engine creates a date that only this function owns, then
        // its text. The format is a literal with its exact length.
        unsafe {
            php_date_instantiate(php_date_get_immutable_ce(), &raw mut sample);
            let Some(object) = sample.object() else {
                return false;
            };
            let date = date(object);
            php_date_initialize_from_ts_long(date.cast_mut(), 981_173_106, 789_012);
            let Some(time) = (*date).time.cast::<Time>().as_ref() else {
                return false;
            };
            let expected = php_format_date_obj(RFC3339.as_ptr().cast(), RFC3339.len(), date);
            let Some(text) = expected.as_ref() else {
                return false;
            };
            let known = time.microsecond == 789_012
                && format(time).is_some_and(|date| date == text.as_bytes());
            ext_php_rs_zend_string_release(expected);
            known
        }
    })
}

/// The text of a date that belongs to one of the two classes of PHP.
pub(super) fn write(value: &Zval, style: &Zval) -> Option<[u8; LENGTH]> {
    if style.zend_str()?.as_bytes() != RFC3339
        || !matches!(
            class_name(value)?.as_bytes(),
            b"DateTimeImmutable" | b"DateTime"
        )
        || !(KNOWN && is_known())
    {
        return None;
    }
    let date = date(value.dereference().object()?);
    // SAFETY: An initialized date owns its time. No PHP code runs here.
    unsafe { (*date).time.cast::<Time>().as_ref() }.and_then(format)
}

/// The date that `createFromFormat()` returns, or None when PHP must report an error.
pub(super) fn read(text: &Zval, format: &Zval, class: &str) -> Option<Zval> {
    const FROM_FORMAT: c_int = 2;
    let (text, format) = (text.zend_str()?, format.zend_str()?);
    if text.as_bytes().contains(&0) || format.as_bytes().contains(&0) {
        return None;
    }
    let mut result = Zval::null();
    // SAFETY: This function owns the new date. Both texts end with a zero and live
    // during the call, as in createFromFormat().
    unsafe {
        let class = match class {
            "DateTime" => php_date_get_date_ce(),
            "DateTimeImmutable" | "DateTimeInterface" => php_date_get_immutable_ce(),
            _ => return None,
        };
        php_date_instantiate(class, &raw mut result);
        php_date_initialize(
            date(result.object()?).cast_mut(),
            text.as_bytes().as_ptr().cast(),
            text.as_bytes().len(),
            format.as_bytes().as_ptr().cast(),
            std::ptr::null_mut(),
            FROM_FORMAT,
        )
        .then_some(result)
    }
}

#[cfg(test)]
mod tests {
    use super::{days, is_far};

    #[test]
    fn rules_give_the_changes_of_a_year() {
        let far = |rule: &str, month, day| is_far(rule.as_bytes(), days(2026, month, day), 2026);
        for rule in ["CET-1CEST,M3.5.0,M10.5.0/3", "X,M3.5.0/-1,M10.4.0/24"] {
            // 29 March and 25 October 2026
            assert!(far(rule, 3, 25) && far(rule, 4, 2) && far(rule, 10, 21) && far(rule, 10, 29));
            assert!(
                !far(rule, 3, 26) && !far(rule, 4, 1) && !far(rule, 10, 22) && !far(rule, 10, 28)
            );
        }
        // 8 March and 1 November 2026
        let rule = "EST5EDT,M3.2.0,M11.1.0";
        assert!(!far(rule, 3, 8) && !far(rule, 11, 1) && far(rule, 3, 12) && far(rule, 7, 1));
        assert!(far("JST-9", 3, 8));
        for rule in ["X,M3.4.4/50,M10.4.4/50", "X,J60,J300", "X,M1.1.0,M12.1.0"] {
            assert!(!far(rule, 7, 1));
        }
    }

    #[test]
    fn days_follow_the_calendar() {
        let lengths = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        let mut expected = days(0, 1, 1);
        assert_eq!(0, days(1970, 1, 1));
        for year in 0..=9999 {
            let leap = year % 4 == 0 && year % 100 != 0 || year % 400 == 0;
            for (month, length) in (1..).zip(lengths) {
                for day in 1..=length + i64::from(month == 2 && leap) {
                    assert_eq!(expected, days(year, month, day));
                    expected += 1;
                }
            }
        }
    }
}
