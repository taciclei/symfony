//! Read the text of a JSON string by words of eight bytes, without PHP.

pub(crate) const ONES: u64 = u64::MAX / 255;
pub(crate) const HIGH: u64 = ONES << 7;

/// The high bits of the bytes to escape. A wrong one can only follow another.
#[inline(always)]
pub(crate) fn escaped(word: u64) -> u64 {
    let quote = word ^ (ONES * 0x22);
    let slash = word ^ (ONES * 0x5c);
    ((word.wrapping_sub(ONES * 0x20) & !word)
        | (quote.wrapping_sub(ONES) & !quote)
        | (slash.wrapping_sub(ONES) & !slash))
        & HIGH
}

/// The bytes of a text of at most eight ones, then letters.
#[inline(always)]
pub(crate) fn word(text: &[u8]) -> u64 {
    let filled = (ONES * u64::from(b'a')).checked_shl(8 * text.len() as u32);
    let length = text.len();
    let bytes = if let (Some(first), Some(last)) = (text.first_chunk(), text.last_chunk()) {
        u64::from(u32::from_le_bytes(*first))
            | u64::from(u32::from_le_bytes(*last)) << (8 * (length - 4))
    } else if let (Some(first), Some(last)) = (text.first(), text.last()) {
        u64::from(*first)
            | u64::from(text[length / 2]) << (8 * (length / 2))
            | u64::from(*last) << (8 * (length - 1))
    } else {
        0
    };
    bytes | filled.unwrap_or(0)
}
