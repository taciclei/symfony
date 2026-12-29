//! The strings of json_encode(), with its options for some characters.
use crate::json_streamer::encode::{HIGH, ONES, escaped, word};

const HEX_TAG: i64 = 1;
const HEX_AMP: i64 = 1 << 1;
const HEX_APOS: i64 = 1 << 2;
const HEX_QUOT: i64 = 1 << 3;
const UNESCAPED_SLASHES: i64 = 1 << 6;
const UNESCAPED_UNICODE: i64 = 1 << 8;
const UNESCAPED_LINE_TERMINATORS: i64 = 1 << 11;
/// The bytes to read before the next request for memory.
const BLOCK: usize = 1024;
/// The options that this writer follows.
pub(super) const FLAGS: i64 = HEX_TAG
    | HEX_AMP
    | HEX_APOS
    | HEX_QUOT
    | UNESCAPED_SLASHES
    | UNESCAPED_UNICODE
    | UNESCAPED_LINE_TERMINATORS;

/// The high bits of the bytes that an option can escape, and of those that are
/// not ASCII. A wrong one can only follow another.
#[inline(always)]
fn marked(word: u64) -> u64 {
    marked_ascii(word) | word & HIGH
}

/// The same without the bytes that are not ASCII.
#[inline(always)]
fn marked_ascii(word: u64) -> u64 {
    let zero = |word: u64| word.wrapping_sub(ONES) & !word;
    escaped(word)
        | (zero(word ^ (ONES * 0x2f))
            // < and > only differ by this bit, and so do & and ' by the next one.
            | zero((word & !(ONES * 2)) ^ (ONES * 0x3c))
            | zero((word & !ONES) ^ (ONES * 0x26)))
            & HIGH
}

/// Whether no option escapes a byte of this text.
pub(super) fn is_plain(text: &[u8]) -> bool {
    text.chunks(8).all(|text| marked(word_of(text)) == 0)
}

/// The bytes of a text of at most eight ones, then letters.
#[inline(always)]
fn word_of(text: &[u8]) -> u64 {
    text.first_chunk()
        .map_or_else(|| word(text), |bytes| u64::from_le_bytes(*bytes))
}

/// Write a plain name of a property, with its colon.
#[inline(always)]
pub(super) fn write_plain_key(output: &mut Vec<u8>, name: &[u8]) {
    copy(output, name, |_| 0);
    output.push(b':');
}

/// Write a text between quotes, and tell which bytes the function has marked.
#[inline(always)]
fn copy(output: &mut Vec<u8>, text: &[u8], mark: impl Fn(u64) -> u64) -> u64 {
    let length = text.len();
    output.reserve(length + 10);
    let start = output.len();
    let mut found = 0;
    // SAFETY: The quotes and a word of eight bytes fit after the text.
    unsafe {
        let at = output.as_mut_ptr().add(start);
        at.write(b'"');
        let at = at.add(1);
        let mut put = |index: usize, word: u64| {
            found |= mark(word);
            at.add(index).cast::<[u8; 8]>().write(word.to_le_bytes());
        };
        if let Some(last) = text.last_chunk() {
            for (index, bytes) in text.as_chunks().0.iter().enumerate() {
                put(index * 8, u64::from_le_bytes(*bytes));
            }
            put(length - 8, u64::from_le_bytes(*last));
        } else {
            put(0, word(text));
        }
        at.add(length).write(b'"');
        output.set_len(start + length + 2);
    }
    found
}

#[derive(Clone, Copy)]
pub(super) struct Style(pub(super) i64);

impl Style {
    /// Write a string between quotes, or nothing if it is not valid UTF-8.
    #[inline]
    pub(super) fn write(self, output: &mut Vec<u8>, text: &[u8]) -> bool {
        let start = output.len();
        if copy(output, text, marked) == 0 {
            return true;
        }
        output.truncate(start);
        self.escape(output, text)
    }

    fn has(self, flag: i64) -> bool {
        self.0 & flag != 0
    }

    fn escape(self, output: &mut Vec<u8>, bytes: &[u8]) -> bool {
        if simdutf8::basic::from_utf8(bytes).is_err() {
            return false;
        }
        // Without this byte, no character has an escape of its own.
        let raw = self.has(UNESCAPED_UNICODE)
            && (self.has(UNESCAPED_LINE_TERMINATORS) || memchr::memchr(0xe2, bytes).is_none());
        if raw {
            self.blocks::<true>(output, bytes);
        } else {
            self.blocks::<false>(output, bytes);
        }
        true
    }

    /// Write a valid text between quotes, whose characters that are not ASCII
    /// keep their bytes if it is raw.
    fn blocks<const RAW: bool>(self, output: &mut Vec<u8>, bytes: &[u8]) {
        output.push(b'"');
        let mut index = 0;
        while index < bytes.len() {
            // Each byte of a block gives at most six, and a word is written after.
            let end = bytes.len().min(index + BLOCK);
            output.reserve(BLOCK * 6 + 32);
            let length = output.len();
            // SAFETY: The room above has all that the block can write.
            unsafe {
                let first = output.as_mut_ptr().add(length);
                let mut at = first;
                while index < end {
                    if let Some(word) = bytes[index..end].first_chunk() {
                        let word = u64::from_le_bytes(*word);
                        let found = if RAW {
                            marked_ascii(word)
                        } else {
                            marked(word)
                        };
                        if found == 0 {
                            at.cast::<[u8; 8]>().write(word.to_le_bytes());
                            at = at.add(8);
                            index += 8;
                            continue;
                        }
                    }
                    // Reading the next bytes one by one costs less than finding
                    // the first one to escape.
                    for _ in 0..8 {
                        let Some(&byte) = bytes[..end].get(index) else {
                            break;
                        };
                        if PLAIN[usize::from(byte)] || RAW && byte >= 0x80 {
                            at.write(byte);
                            at = at.add(1);
                            index += 1;
                            continue;
                        }
                        // The room is initialized, then holds the result.
                        let room = at.cast::<[u8; 12]>();
                        room.write([0; 12]);
                        let (count, width) = self.replace(&bytes[index..], RAW, &mut *room);
                        at = at.add(count);
                        index += width;
                    }
                }
                output.set_len(length + at.offset_from_unsigned(first));
            }
        }
        output.push(b'"');
    }

    /// Write what the first character of a text becomes. Give the length of the
    /// result and the one of the character.
    #[inline(always)]
    fn replace(self, text: &[u8], raw: bool, result: &mut [u8; 12]) -> (usize, usize) {
        let byte = text[0];
        if byte >= 0x80 && !raw {
            let (code, width) = decode(text);
            if !self.has(UNESCAPED_UNICODE)
                || matches!(code, 0x2028 | 0x2029) && !self.has(UNESCAPED_LINE_TERMINATORS)
            {
                return (hexadecimal(code, result), width);
            }
            for (to, from) in result.iter_mut().zip(&text[..width]) {
                *to = *from;
            }
            return (width, width);
        }
        let short = match byte {
            b'"' if !self.has(HEX_QUOT) => b'"',
            b'\\' => b'\\',
            b'/' if !self.has(UNESCAPED_SLASHES) => b'/',
            0x08 => b'b',
            0x0c => b'f',
            b'\n' => b'n',
            b'\r' => b'r',
            b'\t' => b't',
            _ => 0,
        };
        if short != 0 {
            result[0] = b'\\';
            result[1] = short;
            return (2, 1);
        }
        let option = match byte {
            b'"' => HEX_QUOT,
            b'<' | b'>' => HEX_TAG,
            b'&' => HEX_AMP,
            b'\'' => HEX_APOS,
            _ => 0,
        };
        if option & self.0 != 0 {
            result[..6].copy_from_slice(b"\\u0020");
            result[4] = b'0' + (byte >> 4);
            result[5] = b"0123456789ABCDEF"[usize::from(byte & 15)];
            return (6, 1);
        }
        if byte < b' ' {
            return (hexadecimal(u32::from(byte), result), 1);
        }
        result[0] = byte;
        (1, 1)
    }
}

/// The first character of a valid text that is not ASCII, and its length.
#[inline(always)]
fn decode(text: &[u8]) -> (u32, usize) {
    let low = |byte: u8| u32::from(byte & 0x3f);
    match *text {
        [a @ 0xc0..=0xdf, b, ..] => (u32::from(a & 0x1f) << 6 | low(b), 2),
        [a @ 0xe0..=0xef, b, c, ..] => (u32::from(a & 0x0f) << 12 | low(b) << 6 | low(c), 3),
        [a, b, c, d, ..] => (
            u32::from(a & 0x07) << 18 | low(b) << 12 | low(c) << 6 | low(d),
            4,
        ),
        _ => (0, 1),
    }
}

/// The bytes that no option escapes.
const PLAIN: [bool; 256] = {
    let mut table = [false; 256];
    let mut byte = 0x20;
    while byte < 0x80 {
        table[byte as usize] = !matches!(byte, b'"' | b'\\' | b'/' | b'<' | b'>' | b'&' | b'\'');
        byte += 1;
    }
    table
};

/// The two digits of each byte.
const DIGITS: [[u8; 2]; 256] = {
    let digits = b"0123456789abcdef";
    let mut table = [[0; 2]; 256];
    let mut byte = 0;
    while byte < 256 {
        table[byte] = [digits[byte >> 4], digits[byte & 15]];
        byte += 1;
    }
    table
};

#[inline(always)]
fn hexadecimal(code: u32, output: &mut [u8; 12]) -> usize {
    let escape = |unit: u32| {
        let [high, low] = [unit >> 8 & 0xff, unit & 0xff].map(|byte| DIGITS[byte as usize]);
        [b'\\', b'u', high[0], high[1], low[0], low[1]]
    };
    let (parts, _) = output.as_chunks_mut::<6>();
    if code < 0x1_0000 {
        parts[0] = escape(code);
        6
    } else {
        let code = code - 0x1_0000;
        parts[0] = escape(0xd800 | code >> 10);
        parts[1] = escape(0xdc00 | code & 0x3ff);
        12
    }
}

#[cfg(test)]
mod tests {
    use super::{FLAGS, Style, is_plain};

    #[test]
    fn strings_follow_the_options() {
        let text = "</a> & 'b' \"c\"\\\u{1}\u{7f}é\u{2028}\u{1f600}\n";
        for (flags, expected) in [
            (
                0,
                r#""<\/a> & 'b' \"c\"\\\u0001"#.to_owned()
                    + "\u{7f}"
                    + r#"\u00e9\u2028\ud83d\ude00\n""#,
            ),
            (
                15,
                r#""\u003C\/a\u003E \u0026 \u0027b\u0027 \u0022c\u0022\\\u0001"#.to_owned()
                    + "\u{7f}"
                    + r#"\u00e9\u2028\ud83d\ude00\n""#,
            ),
            (
                64 | 256,
                r#""</a> & 'b' \"c\"\\\u0001"#.to_owned() + "\u{7f}é\\u2028\u{1f600}\\n\"",
            ),
            (
                64 | 256 | 2048,
                r#""</a> & 'b' \"c\"\\\u0001"#.to_owned() + "\u{7f}é\u{2028}\u{1f600}\\n\"",
            ),
        ] {
            let mut output = Vec::new();
            assert!(Style(flags).write(&mut output, text.as_bytes()));
            assert_eq!(expected, String::from_utf8(output).unwrap());
        }
        assert!(!Style(FLAGS).write(&mut Vec::new(), b"0123456789\xff"));
    }

    #[test]
    fn blocks_do_not_cut_a_character() {
        for length in 1015..1035 {
            let mut text = "k".repeat(length);
            text.push_str("é€\u{1f600}/\"é");
            let text = text.repeat(3);
            let mut output = Vec::new();
            assert!(Style(64 | 256).write(&mut output, text.as_bytes()));
            assert_eq!(
                format!("\"{}\"", text.replace('"', "\\\"")),
                String::from_utf8(output).unwrap()
            );
            let mut output = Vec::new();
            assert!(Style(0).write(&mut output, text.as_bytes()));
            let expected = text
                .replace('"', "\\\"")
                .replace('/', "\\/")
                .replace('é', "\\u00e9");
            let expected = expected
                .replace('€', "\\u20ac")
                .replace('\u{1f600}', "\\ud83d\\ude00");
            assert_eq!(
                format!("\"{expected}\""),
                String::from_utf8(output).unwrap()
            );
        }
    }

    #[test]
    fn plain_texts_keep_their_bytes() {
        for length in 0..40 {
            for byte in 0..=127_u8 {
                let mut text = vec![b'k'; length];
                text.insert(length / 2, byte);
                let mut output = Vec::new();
                assert!(Style(15).write(&mut output, &text));
                let plain = !matches!(
                    byte,
                    0..=31 | b'"' | b'\\' | b'/' | b'<' | b'>' | b'&' | b'\''
                );
                assert_eq!(plain, is_plain(&text));
                assert_eq!(plain, output[1..output.len() - 1] == text);
            }
        }
    }
}
