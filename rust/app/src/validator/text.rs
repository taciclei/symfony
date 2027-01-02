//! The constraints of a text that contains a date, a time or an address.

use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};

use super::{Constraint, Context, Subject, written};

/// Read a number of exactly this size.
fn digits(text: &str, size: usize) -> Option<u32> {
    let valid = text.len() == size && text.bytes().all(|byte| byte.is_ascii_digit());
    valid.then(|| text.parse().ok()).flatten()
}

fn is_date(year: u32, month: u32, day: u32) -> bool {
    let leap = year.is_multiple_of(4) && (!year.is_multiple_of(100) || year.is_multiple_of(400));
    let days = match month {
        1 | 3 | 5 | 7 | 8 | 10 | 12 => 31,
        4 | 6 | 9 | 11 => 30,
        2 if leap => 29,
        2 => 28,
        _ => 0,
    };
    (1..=days).contains(&day)
}

/// A text such as `2026-01-31`. Use the type
/// [`DateTimeImmutable`](crate::DateTimeImmutable) to receive a date.
pub struct Date;

impl Constraint<str> for Date {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        let Some(text) = written(value) else {
            return;
        };
        let code = match text.split('-').collect::<Vec<_>>()[..] {
            [year, month, day] => {
                let date = (digits(year, 4), digits(month, 2), digits(day, 2));
                match date {
                    // The year 0 does not exist.
                    (Some(year), Some(month), Some(day))
                        if year > 0 && is_date(year, month, day) =>
                    {
                        return;
                    }
                    (Some(_), Some(_), Some(_)) => "3c184ce5-b31d-4de7-8b76-326da7b2be93",
                    _ => "69819696-02ac-4a99-9ff0-14e127c4d1bc",
                }
            }
            _ => "69819696-02ac-4a99-9ff0-14e127c4d1bc",
        };
        let parameters = vec![("{{ value }}", text.format().into())];
        context.add("This value is not a valid date.", code, parameters);
    }
}

/// A text such as `09:30:00`.
pub struct Time {
    seconds: bool,
}

impl Time {
    #[allow(clippy::new_without_default)]
    pub const fn new() -> Self {
        Self { seconds: true }
    }

    /// `new Time(withSeconds: false)`, for a text such as `09:30`.
    pub const fn without_seconds() -> Self {
        Self { seconds: false }
    }
}

impl Constraint<str> for Time {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        let Some(text) = written(value) else {
            return;
        };
        let time = match text.split(':').collect::<Vec<_>>()[..] {
            [hour, minute, second] if self.seconds => Some((hour, minute, second)),
            [hour, minute] if !self.seconds => Some((hour, minute, "00")),
            _ => None,
        };
        let time = time.and_then(|(hour, minute, second)| {
            Some((digits(hour, 2)?, digits(minute, 2)?, digits(second, 2)?))
        });
        let code = match time {
            Some((0..24, 0..60, 0..60)) => return,
            Some(_) => "8532f9e1-84b2-4d67-8989-0818bc38533b",
            None => "9d27b2bb-f755-4fbf-b725-39b1edbdebdf",
        };
        let parameters = vec![("{{ value }}", text.format().into())];
        context.add("This value is not a valid time.", code, parameters);
    }
}

/// A text with the format of `\DateTimeImmutable::createFromFormat()`, `Y-m-d H:i:s`
/// by default.
///
/// The format can have the letters "d", "j", "m", "n", "Y", "H", "G", "i" and "s",
/// spaces, the characters "-/.,:;()", and any other ASCII one after a "\". Another
/// format panics when it is created.
pub struct DateTime {
    format: &'static str,
}

impl DateTime {
    #[allow(clippy::new_without_default)]
    pub const fn new() -> Self {
        Self {
            format: "Y-m-d H:i:s",
        }
    }

    /// # Panics
    ///
    /// If the format is not supported.
    pub fn format(format: &'static str) -> Self {
        let mut rest = format.bytes();
        while let Some(byte) = rest.next() {
            let known = match byte {
                b'\\' => rest.next().is_some_and(|byte| byte.is_ascii_graphic()),
                _ => b"djmnYHGis -/.,:;()".contains(&byte),
            };
            assert!(known, "The format {format} is not supported.");
        }
        Self { format }
    }
}

/// What `createFromFormat()` finds in a text that has its format.
enum Found {
    Valid,
    WrongDate,
    WrongTime,
}

fn read(format: &str, text: &str) -> Option<Found> {
    let mut format = format.bytes();
    let mut text = text.as_bytes();
    let [
        mut year,
        mut month,
        mut day,
        mut hour,
        mut minute,
        mut second,
    ] = [None; 6];
    while let Some(letter) = format.next() {
        // A space of the format can be nothing, but not at the end.
        if text.is_empty() {
            return None;
        }
        let mut number = |sizes: std::ops::RangeInclusive<usize>| {
            let digits = text.iter().take(*sizes.end());
            let size = digits.take_while(|byte| byte.is_ascii_digit()).count();
            let (number, rest) = text.split_at(size);
            text = rest;
            let add = |number, digit: &u8| number * 10 + u32::from(digit - b'0');
            sizes.contains(&size).then(|| number.iter().fold(0, add))
        };
        match letter {
            b'Y' => year = Some(number(1..=4)?),
            b'm' | b'n' => month = Some(number(1..=2)?),
            b'd' | b'j' => day = Some(number(1..=2)?),
            b'H' | b'G' => hour = Some(number(1..=2)?),
            b'i' => minute = Some(number(2..=2)?),
            b's' => second = Some(number(2..=2)?),
            b' ' => {
                let blank = text.iter().take_while(|byte| b" \t".contains(byte));
                text = &text[blank.count()..];
            }
            _ => {
                let expected = if letter == b'\\' {
                    format.next()?
                } else {
                    letter
                };
                text = text.strip_prefix(&[expected])?;
            }
        }
    }
    if !text.is_empty() {
        return None;
    }
    let date = [year, month, day].into_iter().collect::<Option<Vec<_>>>();
    let time = [hour, minute, second].map(Option::unwrap_or_default);
    Some(match date.as_deref() {
        Some(&[year, month, day]) if !is_date(year, month, day) => Found::WrongDate,
        _ if matches!(time, [0..24, 0..60, 0..60]) => Found::Valid,
        _ => Found::WrongTime,
    })
}

impl Constraint<str> for DateTime {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        let Some(text) = written(value) else {
            return;
        };
        let code = match read(self.format, text) {
            Some(Found::Valid) => return,
            Some(Found::WrongDate) => "d52afa47-620d-4d99-9f08-f4d85b36e33c",
            Some(Found::WrongTime) => "5e797c9d-74f7-4098-baa3-94390c447b27",
            None => "1a9da513-2640-4f84-9b6a-4d99dcddc628",
        };
        let parameters = vec![
            ("{{ value }}", text.format().into()),
            ("{{ format }}", self.format.format().into()),
        ];
        context.add("This value is not a valid datetime.", code, parameters);
    }
}

pub(super) const IP: &str = "This is not a valid IP address.";

/// An IPv4 address by default.
pub struct Ip {
    v4: bool,
    v6: bool,
    public: bool,
}

impl Ip {
    /// `new Ip(version: Ip::V4)`
    #[allow(clippy::new_without_default)]
    pub const fn new() -> Self {
        Self {
            v4: true,
            v6: false,
            public: false,
        }
    }

    /// `new Ip(version: Ip::V6)`
    pub const fn v6() -> Self {
        Self {
            v4: false,
            v6: true,
            public: false,
        }
    }

    /// `new Ip(version: Ip::ALL)`
    pub const fn all() -> Self {
        Self {
            v4: true,
            v6: true,
            public: false,
        }
    }

    /// `Ip::V4_ONLY_PUBLIC`, `Ip::V6_ONLY_PUBLIC` or `Ip::ALL_ONLY_PUBLIC`: refuse the
    /// addresses that the internet does not reach.
    #[must_use]
    pub const fn only_public(mut self) -> Self {
        self.public = true;
        self
    }
}

impl Constraint<str> for Ip {
    fn validate(&self, value: Option<&str>, context: &mut Context<'_>) {
        let Some(text) = written(value) else {
            return;
        };
        let valid = match text.parse() {
            Ok(IpAddr::V4(address)) => self.v4 && !(self.public && is_special_v4(address)),
            // PHP finds that the ones that end like an IPv4 address are reserved.
            Ok(IpAddr::V6(address)) => {
                self.v6 && !(self.public && (text.contains('.') || is_special_v6(address)))
            }
            Err(_) => false,
        };
        if !valid {
            let parameters = vec![("{{ value }}", text.format().into())];
            context.add(IP, "b1b427ae-9f6f-41b0-aa9b-84511fbb3c5b", parameters);
        }
    }
}

/// `IpValidator::NON_PUBLIC_V4_SUBNETS`
fn is_special_v4(address: Ipv4Addr) -> bool {
    matches!(
        address.octets(),
        [0 | 10 | 127 | 224.., ..]
            | [100, 64..=127, ..]
            | [169, 254, ..]
            | [172, 16..=31, ..]
            | [192, 0, 0 | 2, _]
            | [192, 88, 99, _]
            | [192, 168, ..]
            | [198, 18 | 19, ..]
            | [198, 51, 100, _]
            | [203, 0, 113, _]
    )
}

/// `IpValidator::NON_PUBLIC_V6_SUBNETS`
fn is_special_v6(address: Ipv6Addr) -> bool {
    matches!(
        address.segments(),
        // The loopback, and the addresses with an IPv4 one.
        [0, 0, 0, 0, 0, 0 | 0xffff, ..]
            | [0xfc00..=0xfdff | 0xfe80..=0xfeff | 0xff00.., ..]
            | [0x100, 0, 0, 0, ..]
            | [0x2002, ..]
            | [0x2001, 0 | 0xdb8, ..]
            | [0x2001, 2, 0, ..]
            | [0x64, 0xff9b, 0, 0, 0, 0, ..]
            | [0x64, 0xff9b, 1, ..]
    )
}
