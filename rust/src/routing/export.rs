//! PHP literal syntax for the matcher and generator cache files.

pub(super) const SCALAR: i64 = 1;
pub(super) const ARRAY: i64 = 2;

// Keep the scratch buffer bounded. Larger values follow the PHP exporter.
const LIMIT: usize = 1 << 20;
// Most standalone strings fit without a temporary heap allocation.
pub(super) struct Writer {
    local: [u8; 128],
    used: usize,
    heap: Vec<u8>,
    pub sites: i64,
}

pub(super) fn boolean(value: bool) -> &'static [u8] {
    if value { b"true" } else { b"false" }
}

pub(super) fn decimal(number: i64, digits: &mut [u8; 20]) -> &[u8] {
    // PHP avoids parsing the magnitude of the minimum as a float.
    if number == i64::MIN {
        return b"-9223372036854775807-1";
    }

    let mut pos = digits.len();
    let mut n = number.unsigned_abs();
    loop {
        pos -= 1;
        digits[pos] = b'0' + (n % 10) as u8;
        n /= 10;
        if n == 0 {
            break;
        }
    }
    if number < 0 {
        pos -= 1;
        digits[pos] = b'-';
    }
    &digits[pos..]
}

impl Writer {
    pub fn new() -> Self {
        Self {
            local: [0; 128],
            used: 0,
            heap: Vec::new(),
            sites: 0,
        }
    }

    pub fn bytes(&self) -> &[u8] {
        if self.heap.is_empty() {
            &self.local[..self.used]
        } else {
            &self.heap
        }
    }

    /// Forget what follows this length.
    pub fn truncate(&mut self, length: usize) {
        self.used = length;
        // The start of the text stays in the local buffer.
        if length <= self.local.len() {
            self.heap.clear();
        } else {
            self.heap.truncate(length);
        }
    }

    #[cold]
    fn spill(&mut self, text: &[u8]) -> Option<()> {
        // Leave room for the closing quote after a long literal.
        self.heap
            .try_reserve((self.used + text.len() + 1).clamp(256, LIMIT))
            .ok()?;
        self.heap.extend_from_slice(&self.local[..self.used]);
        self.heap.extend_from_slice(text);
        Some(())
    }

    #[inline]
    pub fn raw(&mut self, text: &[u8]) -> Option<()> {
        if text.len() > LIMIT - self.used {
            return None;
        }
        let end = self.used + text.len();
        if end <= self.local.len() {
            self.local[self.used..end].copy_from_slice(text);
        } else if self.heap.is_empty() {
            self.spill(text)?;
        } else {
            self.heap.try_reserve(text.len()).ok()?;
            self.heap.extend_from_slice(text);
        }
        self.used = end;
        Some(())
    }

    pub fn integer(&mut self, number: i64) -> Option<()> {
        self.sites |= SCALAR;
        self.raw(decimal(number, &mut [0; 20]))
    }

    pub fn quoted(&mut self, input: &[u8]) -> Option<()> {
        self.sites |= SCALAR;
        if input.len() > LIMIT - self.used {
            return None;
        }
        if let [byte] = input
            && !matches!(*byte, b'\'' | b'\\' | 0 | b'\n')
        {
            return self.raw(&[b'\'', *byte, b'\'']);
        }
        self.raw(b"'")?;
        if input.len() < 64 {
            self.escape(input)?;
        } else {
            self.escape_blocks(input)?;
        }
        self.raw(b"'")
    }

    #[inline]
    fn escape(&mut self, input: &[u8]) -> Option<()> {
        let mut start = 0;
        for (i, &byte) in input.iter().enumerate() {
            let escape: &[u8] = match byte {
                b'\'' => br"\'",
                b'\\' => br"\\",
                0 => br#"' . "\0" . '"#,
                b'\n' => br#"'."\n".'"#,
                _ => continue,
            };
            self.raw(&input[start..i])?;
            self.raw(escape)?;
            start = i + 1;
        }
        self.raw(&input[start..])
    }

    #[inline(never)]
    fn escape_blocks(&mut self, input: &[u8]) -> Option<()> {
        // Combine the comparisons with bitwise OR. A match can lower to
        // scalar bit tests on x86-64, preventing vectorization of this loop.
        let mut start = 0;
        for (index, block) in input.chunks(64).enumerate() {
            if block.iter().fold(0u8, |mask, &byte| {
                mask | u8::from((byte == b'\'') | (byte == b'\\') | (byte == 0) | (byte == b'\n'))
            }) == 0
            {
                continue;
            }
            let offset = index * 64;
            self.raw(&input[start..offset])?;
            self.escape(block)?;
            start = offset + block.len();
        }
        self.raw(&input[start..])
    }

    pub fn index(&mut self, index: i64, next: &mut i64) -> Option<()> {
        if index != *next {
            self.integer(index)?;
            self.raw(b" => ")?;
        }
        if index >= *next {
            *next = index.saturating_add(1);
        }
        Some(())
    }
}

#[cfg(test)]
mod tests {
    use super::{LIMIT, SCALAR, Writer};

    #[test]
    fn quotes_and_backslashes_are_escaped_once() {
        let mut w = Writer::new();
        w.quoted(br"foo\bar's").unwrap();
        assert_eq!(w.bytes(), br"'foo\\bar\'s'");
        assert_eq!(w.sites, SCALAR);
    }

    #[test]
    fn binary_text_and_breaks_follow_the_dumper() {
        let mut w = Writer::new();
        w.quoted(b"\xff\0\r\n").unwrap();
        assert_eq!(w.bytes(), b"'\xff' . \"\\0\" . '\r'.\"\\n\".''");
    }

    #[test]
    fn indices_only_advance_after_an_equal_or_larger_key() {
        let mut w = Writer::new();
        let mut next = 0;
        for n in [0, 2, 1, -1, 3, i64::MAX, i64::MIN] {
            w.index(n, &mut next).unwrap();
        }
        assert_eq!(
            w.bytes(),
            b"2 => 1 => -1 => 9223372036854775807 => -9223372036854775807-1 => "
        );
    }

    #[test]
    fn expansion_stops_at_the_buffer_limit() {
        let mut w = Writer::new();
        assert_eq!(w.quoted(&vec![0; LIMIT / 3]), None);
        assert!(w.bytes().len() <= LIMIT);
    }
}
