//! Percent quoting for parameter values. The placeholder scanner leaves
//! pairs intact until the unescape pass runs.

use std::mem::MaybeUninit;

// One bit per matching byte. Mask the high bits before adding to
// prevent carries between adjacent bytes, including in binary strings.
#[inline]
fn markers(chunk: &[u8; 8]) -> u64 {
    const LOW: u64 = 0x7f7f_7f7f_7f7f_7f7f;
    let x = u64::from_le_bytes(*chunk) ^ u64::from_le_bytes([b'%'; 8]);
    !(((x & LOW) + LOW) | x | LOW)
}

fn pair(mut text: &[u8]) -> Option<usize> {
    let mut base = 0;
    while let Some(word) = text.first_chunk() {
        let mask = markers(word);
        let pairs = mask & (mask >> 8);
        if pairs != 0 {
            return Some(base + pairs.trailing_zeros() as usize / 8);
        }
        // Keep the final byte in case the pair crosses a word boundary.
        base += 7;
        text = &text[7..];
    }
    text.windows(2).position(|w| w == b"%%").map(|i| base + i)
}

pub(super) struct Change<'a> {
    text: &'a [u8],
    first: usize,
    escape: bool,
}

impl<'a> Change<'a> {
    // Return None to reuse the original PHP string, including binary input.
    pub fn find(text: &'a [u8], escape: bool) -> Option<Self> {
        let first = if escape {
            super::percent(text)?
        } else if text.len() < 32 {
            pair(text)?
        } else {
            let first = super::percent(text)?;
            first + pair(&text[first..])?
        };
        Some(Self {
            text,
            first,
            escape,
        })
    }

    pub fn capacity(&self) -> usize {
        if self.escape && self.text.len() < 32 {
            self.text.len() * 2 - self.first
        } else if self.escape {
            self.text.len() + 1 + super::percent_count(&self.text[self.first + 1..])
        } else {
            self.text.len() - 1
        }
    }

    // Only the returned prefix is initialized. Consume a whole run at a
    // time so an odd final percent survives and is never processed twice.
    pub fn write(&self, output: &mut [MaybeUninit<u8>]) -> usize {
        if self.escape && self.text.len() < 32 {
            output[..self.first].write_copy_of_slice(&self.text[..self.first]);
            let mut i = self.first;
            for &byte in &self.text[self.first..] {
                output[i].write(byte);
                i += 1;
                if byte == b'%' {
                    output[i].write(byte);
                    i += 1;
                }
            }
            return i;
        }
        let mut start = 0;
        let mut next = self.first;
        let mut used = 0;
        loop {
            let literal = &self.text[start..next];
            output[used..used + literal.len()].write_copy_of_slice(literal);
            used += literal.len();

            start = next + 1;
            while self.text.get(start) == Some(&b'%') {
                start += 1;
            }
            let run = start - next;
            let size = if self.escape {
                run * 2
            } else {
                run.div_ceil(2)
            };
            output[used..used + size].fill(MaybeUninit::new(b'%'));
            used += size;

            let tail = &self.text[start..];
            let Some(delta) = super::percent(tail) else {
                output[used..used + tail.len()].write_copy_of_slice(tail);
                return used + tail.len();
            };
            next = start + delta;
        }
    }
}

#[cfg(test)]
mod tests {
    use super::{Change, MaybeUninit};

    fn apply(input: &[u8], escape: bool) -> Vec<u8> {
        let Some(change) = Change::find(input, escape) else {
            return input.to_vec();
        };
        let mut buffer = vec![MaybeUninit::new(0); change.capacity()];
        let len = change.write(&mut buffer);
        // SAFETY: Every element was initialized before writing the result.
        unsafe { buffer[..len].assume_init_ref().to_vec() }
    }

    #[test]
    fn unchanged_strings_need_no_buffer() {
        for input in [b"".as_slice(), b"no markers", b"\xff\0"] {
            assert!(Change::find(input, true).is_none());
            assert!(Change::find(input, false).is_none());
        }
        assert!(Change::find(b"%x% %", false).is_none());
    }

    #[test]
    fn pairs_are_consumed_once() {
        assert_eq!(apply(b"a%b%%%c%%%%d%", false), b"a%b%%c%%d%");
        assert_eq!(apply(b"\0%\xff%%", true), b"\0%%\xff%%%%");
    }

    #[test]
    fn all_short_byte_combinations_match_non_overlapping_replacement() {
        for mut index in 0..3usize.pow(8) {
            let mut input = [0; 8];
            for value in &mut input {
                *value = b"%a\0"[index % 3];
                index /= 3;
            }
            let text = std::str::from_utf8(&input).unwrap();
            for (escape, from, to) in [(true, "%", "%%"), (false, "%%", "%")] {
                assert_eq!(apply(&input, escape), text.replace(from, to).as_bytes());
            }
        }
    }

    #[test]
    fn every_pair_boundary_and_binary_neighbor() {
        for byte in 0..=255 {
            for first in 0..=40 {
                let mut input = [byte; 48];
                input[first..first + 2].fill(b'%');
                let expected = input.windows(2).position(|w| w == b"%%");
                assert_eq!(super::pair(&input), expected);
                assert_eq!(apply(&apply(&input, true), false), input);
            }
        }
    }

    #[test]
    fn arbitrary_bytes_round_trip_across_long_runs() {
        let mut input: Vec<u8> = (0..=255).collect();
        input.extend([b'%'; 8193]);
        input.extend([0xff; 4096]);
        input.push(b'%');
        assert_eq!(apply(&apply(&input, true), false), input);
    }
}
