//! `\DateTimeImmutable`, for the dates that a client sends.

use std::borrow::Cow;
use std::cmp::Ordering;
use std::fmt;
use std::time::{SystemTime, UNIX_EPOCH};

use serde::{Serialize, Serializer};

use crate::input::Input;
use crate::payload::{Kind, Payload, Reader};
use crate::validator::{Key, Path, Subject};

const DAY: i64 = 86_400;

/// A date and its offset from UTC. Its text has the format of the serializer,
/// `2026-01-31T09:30:00+01:00`. The order of two dates is the one of their time.
#[derive(Clone, Copy, Debug)]
pub struct DateTimeImmutable {
    /// Seconds since 1970.
    timestamp: i64,
    microsecond: u32,
    /// Seconds to the east of UTC.
    offset: i32,
}

impl DateTimeImmutable {
    pub const fn from_timestamp(timestamp: i64, offset: i32) -> Self {
        Self {
            timestamp,
            microsecond: 0,
            offset,
        }
    }

    /// The date of this moment, in UTC.
    pub fn now() -> Self {
        let now = SystemTime::now().duration_since(UNIX_EPOCH);
        let now = now.unwrap_or_default();
        Self {
            timestamp: now.as_secs() as i64,
            microsecond: now.subsec_micros(),
            offset: 0,
        }
    }

    /// The start of its day in UTC.
    pub(crate) fn midnight(self) -> Self {
        Self::from_timestamp(self.timestamp.div_euclid(DAY) * DAY, 0)
    }

    /// The local date and time in the messages of the validator, as
    /// `\IntlDateFormatter` writes them in English: "Jan 31, 2026, 9:30\u{202f}AM".
    pub(crate) fn pretty(self) -> String {
        const MONTHS: [&str; 12] = [
            "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
        ];
        let local = self.timestamp.saturating_add(i64::from(self.offset));
        let (day, time) = (local.div_euclid(DAY), local.rem_euclid(DAY));
        // Before this day, it has the calendar of that time.
        let [year, month, day] = if day < days([1582, 10, 15]) {
            julian_date(day)
        } else {
            date(day)
        };
        // There is no year 0, and no "BC" in this format.
        let year = if year < 1 { 1 - year } else { year };
        let (hour, minute) = (time / 3600, time / 60 % 60);
        format!(
            "{} {day}, {year}, {}:{minute:02}\u{202f}{}",
            MONTHS[month as usize - 1],
            (hour + 11) % 12 + 1,
            if hour < 12 { "AM" } else { "PM" }
        )
    }

    pub const fn timestamp(self) -> i64 {
        self.timestamp
    }

    pub const fn microsecond(self) -> u32 {
        self.microsecond
    }

    pub const fn offset(self) -> i32 {
        self.offset
    }

    /// Read `2026-01-31`, or `2026-01-31T09:30` with optional seconds, fraction
    /// and offset. A space can replace the "T". Without an offset, the date is
    /// in UTC. As in PHP, 30 February is 2 March.
    ///
    /// PHP reads other texts, such as "tomorrow" or "1 May 2026 Europe/Paris".
    pub fn parse(text: &str) -> Option<Self> {
        Self::read(text, false)
    }

    /// The dates of the constructor of PHP, which refuses "99:99:99".
    pub(crate) fn parse_strictly(text: &str) -> Option<Self> {
        Self::read(text, true)
    }

    fn read(text: &str, strict: bool) -> Option<Self> {
        let mut text = Parser(text.as_bytes());
        let date = text.date()?;
        let Some(separator) = text.any(b"T ") else {
            return (text.0.is_empty() && is_loose(date, [0; 3], None))
                .then(|| Self::new(date, [0; 3], 0, 0));
        };
        let (hour, minute) = (text.number(2)?, text.after(b":")?.number(2)?);
        let second = text.after(b":").map(|text| text.number(2));
        let microsecond = match second {
            Some(_) => text.after(b".").map(Parser::fraction),
            None => None,
        };
        let offset = text.offset()?;
        let time = [hour, minute, second.unwrap_or(Some(0))?];
        // The format of the serializer accepts "99:99:99", four days later. The
        // other ones have the limits of a calendar and of a clock.
        let exact = separator == b'T' && second.is_some() && microsecond.is_none();
        if (strict || !(exact && offset.is_some())) && !is_loose(date, time, offset) {
            return None;
        }
        let (hours, minutes) = offset.unwrap_or_default();
        let minutes = hours * 60 + minutes.unwrap_or(0);
        let microsecond = microsecond.unwrap_or(Some(0))?;
        Some(Self::new(date, time, microsecond, minutes))
    }

    fn new(date: [i64; 3], time: [i64; 3], microsecond: u32, offset: i64) -> Self {
        let [hour, minute, second] = time;
        let time = (hour * 60 + minute - offset) * 60 + second;
        Self {
            timestamp: days(date) * DAY + time,
            microsecond,
            offset: (offset * 60) as i32,
        }
    }
}

/// The days between 1970 and a date of the Gregorian calendar. A month or a day
/// that does not exist is counted from the first one.
fn days([year, month, day]: [i64; 3]) -> i64 {
    // The years start in March: a leap day is the last one.
    let months = year * 12 + month - 3;
    let (year, month) = (months.div_euclid(12), months.rem_euclid(12));
    let leaps = year.div_euclid(4) - year.div_euclid(100) + year.div_euclid(400);
    year * 365 + leaps + (month * 153 + 2) / 5 + day - 719_469
}

/// The opposite of `days()`.
fn date(days: i64) -> [i64; 3] {
    // Each of these periods starts on 1 March, and its leap day ends it.
    let days = days + 719_468;
    let (era, day) = (days.div_euclid(146_097), days.rem_euclid(146_097));
    let year = (day - day / 1_460 + day / 36_524 - day / 146_096) / 365;
    let day = day - (year * 365 + year / 4 - year / 100);
    let month = (day * 5 + 2) / 153;
    let day = day - (month * 153 + 2) / 5 + 1;
    let (next, month) = if month < 10 {
        (0, month + 3)
    } else {
        (1, month - 9)
    };
    [era * 400 + year + next, month, day]
}

/// The same with the Julian calendar, where each fourth year has a leap day.
fn julian_date(days: i64) -> [i64; 3] {
    // The years start in March, as above.
    let days = days + 719_470;
    let (period, day) = (days.div_euclid(1_461), days.rem_euclid(1_461));
    let year = (day - day / 1_460) / 365;
    let day = day - year * 365;
    let month = (day * 5 + 2) / 153;
    let day = day - (month * 153 + 2) / 5 + 1;
    let (next, month) = if month < 10 {
        (0, month + 3)
    } else {
        (1, month - 9)
    };
    [period * 4 + year + next, month, day]
}

fn is_loose(date: [i64; 3], time: [i64; 3], offset: Option<Offset>) -> bool {
    let (hours, minutes) = offset.unwrap_or_default();
    date[1] <= 12
        && date[2] <= 31
        && time[0] <= 24
        && time[1] <= 59
        && time[2] <= 60
        // Hours alone have no limit.
        && minutes.is_none_or(|minutes| hours.abs() <= 24 && minutes.abs() <= 59)
}

/// The hours, and the minutes if the text has them.
type Offset = (i64, Option<i64>);

/// The bytes that are still to read.
struct Parser<'a>(&'a [u8]);

impl Parser<'_> {
    /// Skip one of these bytes.
    fn any(&mut self, bytes: &[u8]) -> Option<u8> {
        let (first, rest) = self.0.split_first()?;
        bytes.contains(first).then(|| {
            self.0 = rest;
            *first
        })
    }

    fn after(&mut self, bytes: &[u8]) -> Option<&mut Self> {
        self.any(bytes).map(|_| self)
    }

    fn number(&mut self, digits: usize) -> Option<i64> {
        let (number, rest) = self.0.split_at_checked(digits)?;
        self.0 = rest;
        number.iter().try_fold(0, |number, digit| {
            digit
                .is_ascii_digit()
                .then(|| number * 10 + i64::from(digit - b'0'))
        })
    }

    fn date(&mut self) -> Option<[i64; 3]> {
        let year = self.number(4)?;
        let month = self.after(b"-")?.number(2)?;
        Some([year, month, self.after(b"-")?.number(2)?])
    }

    /// The digits after the sixth one are ignored.
    fn fraction(&mut self) -> Option<u32> {
        let digits = self.0.iter().take_while(|byte| byte.is_ascii_digit());
        let (digits, rest) = self.0.split_at(digits.count());
        self.0 = rest;
        let digit = |index| digits.get(index).map_or(0, |digit| u32::from(digit - b'0'));
        (!digits.is_empty()).then(|| (0..6).fold(0, |value, index| value * 10 + digit(index)))
    }

    /// The hours and the minutes of the offset, which ends the text.
    fn offset(&mut self) -> Option<Option<Offset>> {
        let offset = match self.any(b"Zz+-") {
            None => None,
            Some(b'Z' | b'z') => Some((0, None)),
            Some(sign) => {
                let hours = self.number(2)?;
                let minutes = if self.0.is_empty() {
                    None
                } else {
                    let _ = self.any(b":");
                    Some(self.number(2)?)
                };
                let sign = if sign == b'-' { -1 } else { 1 };
                Some((hours * sign, minutes.map(|minutes| minutes * sign)))
            }
        };
        self.0.is_empty().then_some(offset)
    }
}

impl PartialEq for DateTimeImmutable {
    fn eq(&self, other: &Self) -> bool {
        self.cmp(other).is_eq()
    }
}

impl Eq for DateTimeImmutable {}

impl PartialOrd for DateTimeImmutable {
    fn partial_cmp(&self, other: &Self) -> Option<Ordering> {
        Some(self.cmp(other))
    }
}

impl Ord for DateTimeImmutable {
    fn cmp(&self, other: &Self) -> Ordering {
        let key = |date: &Self| (date.timestamp, date.microsecond);
        key(self).cmp(&key(other))
    }
}

/// `\DateTimeInterface::RFC3339`
impl fmt::Display for DateTimeImmutable {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        let local = self.timestamp.saturating_add(i64::from(self.offset));
        let [year, month, day] = date(local.div_euclid(DAY));
        let time = local.rem_euclid(DAY);
        let (hour, minute, second) = (time / 3600, time / 60 % 60, time % 60);
        let offset = self.offset.unsigned_abs() / 60;
        let sign = if self.offset < 0 { '-' } else { '+' };
        write!(
            formatter,
            "{}{:04}-{month:02}-{day:02}T{hour:02}:{minute:02}:{second:02}{sign}{:02}:{:02}",
            if year < 0 { "-" } else { "" },
            year.abs(),
            offset / 60,
            offset % 60
        )
    }
}

impl Serialize for DateTimeImmutable {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        serializer.collect_str(self)
    }
}

impl Subject for DateTimeImmutable {
    fn key(&self) -> Key<'_> {
        Key::Date(self.timestamp, self.microsecond)
    }
}

impl Payload for DateTimeImmutable {
    type Value = Self;
    const KIND: Kind = Kind::Class;

    fn name() -> Cow<'static, str> {
        "DateTimeImmutable".into()
    }

    fn read(input: Input<'_>, path: Path<'_>, reader: &mut Reader) -> Option<Self> {
        // What the function trim() of PHP removes.
        let blank = [' ', '\t', '\n', '\r', '\0', '\x0b'];
        let (value, hint) = match input {
            Input::Text(text) if !text.trim_matches(blank).is_empty() => (Self::parse(&text), None),
            _ => {
                let hint = "The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.";
                (None, Some(hint.to_owned()))
            }
        };
        if value.is_none() {
            reader.refuse(path, Some("string".into()), hint);
        }
        value
    }

    fn value(&self) -> Option<&Self> {
        Some(self)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dates_are_read_like_php() {
        // php -r 'echo (new DateTimeImmutable($argv[1]))->format(DATE_RFC3339);'
        for (text, expected) in [
            ("2026-01-31T09:30:00+01:00", "2026-01-31T09:30:00+01:00"),
            ("2026-01-31T09:30:00.25Z", "2026-01-31T09:30:00+00:00"),
            ("2026-01-31 09:30", "2026-01-31T09:30:00+00:00"),
            ("2024-02-29", "2024-02-29T00:00:00+00:00"),
            ("2026-02-30", "2026-03-02T00:00:00+00:00"),
            ("2026-00-00", "2025-11-30T00:00:00+00:00"),
            ("0000-00-00T00:00:00Z", "-0001-11-30T00:00:00+00:00"),
            ("9999-12-31T23:59:60Z", "10000-01-01T00:00:00+00:00"),
            ("2026-01-01T99:99:99Z", "2026-01-05T04:40:39+00:00"),
            ("2026-01-01T00:00:00-0030", "2026-01-01T00:00:00-00:30"),
            ("2026-01-01T00:00:00+99:99", "2026-01-01T00:00:00+100:39"),
        ] {
            let date = DateTimeImmutable::parse(text).map(|date| date.to_string());
            assert_eq!(date.as_deref(), Some(expected), "{text}");
        }
        for text in [
            "",
            "zzz",
            "2026-13-01",
            "2026-01-32",
            "2026-01-01T25:00",
            "2026-01-01T00:00:00,5Z",
            "2026-01-01T00:00:00.5+60:00",
            "2026-01-01T00:00:00Z+",
            "2026-01-01T",
        ] {
            assert!(DateTimeImmutable::parse(text).is_none(), "{text}");
        }
    }

    #[test]
    fn the_order_is_the_one_of_the_time() {
        let date = |text| DateTimeImmutable::parse(text).unwrap();
        assert_eq!(
            date("2026-01-01T01:00:00+01:00"),
            date("2026-01-01T00:00:00Z")
        );
        assert!(date("2026-01-01T00:00:00.1Z") > date("2026-01-01T00:30:00+01:00"));
        let date = date("2026-01-01T00:00:00.000123+01:00");
        assert_eq!(
            (date.timestamp(), date.microsecond(), date.offset()),
            (1_767_222_000, 123, 3600)
        );
    }

    #[test]
    fn a_date_in_a_message_is_in_english() {
        // (new IntlDateFormatter('en', 2, 3, 'UTC'))->format($date)
        for (text, expected) in [
            ("2026-01-31T09:30:00+01:00", "Jan 31, 2026, 9:30\u{202f}AM"),
            ("2026-12-01T00:05", "Dec 1, 2026, 12:05\u{202f}AM"),
            ("2026-05-01T12:00", "May 1, 2026, 12:00\u{202f}PM"),
            ("1582-10-15", "Oct 15, 1582, 12:00\u{202f}AM"),
            ("1582-10-14", "Oct 4, 1582, 12:00\u{202f}AM"),
            ("1000-02-29T23:59", "Feb 24, 1000, 11:59\u{202f}PM"),
            ("0000-03-01", "Mar 3, 1, 12:00\u{202f}AM"),
        ] {
            let date = DateTimeImmutable::parse(text).unwrap();
            assert_eq!(date.pretty(), expected, "{text}");
        }
    }

    #[test]
    fn every_day_has_a_date() {
        for day in (-800_000..3_000_000).step_by(7) {
            assert_eq!(days(date(day)), day);
        }
        assert_eq!(date(0), [1970, 1, 1]);
    }
}
