//! Assemble PHP argument expressions in iteration order. Keep the output
//! private until the caller has checked the whole input for callbacks.

pub(super) const EXPORT: i64 = 1;
pub(super) const ID: i64 = 2;
pub(super) const TEXT: i64 = 4;
pub(super) const ARRAY: i64 = 8;
pub(super) const SEARCH: i64 = 16;
pub(super) const CLASS: i64 = 32;
const LIMIT: usize = 1 << 20;

#[derive(Default)]
pub(super) struct Arguments {
    pub(super) sites: i64,
    pub(super) bytes: Vec<u8>,
    visited: usize,
    emitted: usize,
    unbound: i64,
}

impl Arguments {
    pub(super) fn with_bindings(bound: i64) -> Self {
        Self {
            unbound: !bound,
            ..Self::default()
        }
    }

    pub(super) fn missing(&self) -> i64 {
        self.sites & self.unbound
    }

    pub(super) fn visit(&mut self, depth: u8) -> Option<()> {
        self.visited += 1;
        (depth <= 32 && self.visited <= 4096).then_some(())
    }

    pub(super) fn raw(&mut self, text: &[u8]) -> Option<()> {
        self.emitted = self.emitted.checked_add(text.len())?;
        if self.emitted > LIMIT {
            return None;
        }
        // Once PHP has to bind a function, it will render the entire batch.
        // Keep validating every subsequent value and counting its exact size.
        if self.missing() == 0 {
            if self.bytes.capacity() - self.bytes.len() < text.len() {
                // Leave space for the receiver, method and a short argument list.
                self.bytes.try_reserve(text.len().max(96)).ok()?;
            }
            self.bytes.extend_from_slice(text);
        }
        Some(())
    }

    /// Qualify a PHP class or function directly into the statement. During
    /// binding, validate the same bytes and account for the same output size.
    pub(super) fn qualified_name(&mut self, literal: &[u8]) -> Option<()> {
        let length = if self.missing() == 0 {
            let start = self.bytes.len();
            super::literal_class::write(literal, |byte| self.bytes.push(byte))?;
            self.bytes.len() - start
        } else {
            let mut count = 0;
            super::literal_class::write(literal, |_| count += 1)?;
            count
        };
        self.emitted = self.emitted.checked_add(length)?;
        (self.emitted <= LIMIT).then_some(())
    }

    pub(super) fn name(&mut self, name: &[u8]) -> Option<()> {
        self.raw(name)?;
        self.raw(b": ")
    }

    pub(super) fn integer(&mut self, n: i64) -> Option<()> {
        self.sites |= EXPORT;
        if n == i64::MIN {
            // PHP spells this as subtraction to avoid a floating-point literal.
            return self.raw(b"-9223372036854775807-1");
        }
        self.raw(itoa::Buffer::new().format(n).as_bytes())
    }

    pub(super) fn cached(&mut self, input: &[u8], exported: &[u8]) -> Option<()> {
        // A placeholder or an escaped percent needs PHP's interpolation pass.
        if input.len() > 4096
            || exported.len() > 8192
            || input.contains(&b'%')
            || exported.contains(&b'%')
        {
            return None;
        }
        self.sites |= TEXT;
        self.raw(exported)
    }

    pub(super) fn scalar(&mut self, literal: &[u8]) -> Option<()> {
        self.sites |= EXPORT;
        self.raw(literal)
    }

    pub(super) fn service(&mut self, code: &[u8]) -> Option<()> {
        if code != b"null" && code != b"$container" {
            self.sites |= EXPORT | ID;
        }
        self.raw(code)
    }

    pub(super) fn inline(&mut self, id: &[u8], public: bool, class: &[u8]) -> Option<()> {
        self.sites |= EXPORT | ID | TEXT | CLASS;
        self.raw(if public {
            b"($container->services["
        } else {
            b"($container->privates["
        })?;
        let space = id.len().checked_mul(2)?.checked_add(2)?;
        if space > LIMIT - self.emitted {
            return None;
        }
        self.quoted(id)?;
        self.raw(b"] ??= new ")?;
        self.raw(class)?;
        self.raw(b"())")
    }

    pub(super) fn quoted(&mut self, id: &[u8]) -> Option<()> {
        let max = id.len().checked_mul(2)?.checked_add(2)?;
        if id.len() > LIMIT - self.emitted {
            return None;
        }
        let emit = self.missing() == 0;
        if emit {
            self.bytes.try_reserve(max.min(LIMIT)).ok()?;
        }
        let mut size = 0;
        super::container_maps::write_quoted(id, |piece| {
            size += piece.len();
            if emit {
                self.bytes.extend_from_slice(piece);
            }
        })?;
        self.emitted = self.emitted.checked_add(size)?;
        (self.emitted <= LIMIT).then_some(())
    }

    pub(super) fn array(&mut self, nonempty: bool) -> Option<()> {
        self.sites |= ARRAY;
        if nonempty {
            self.sites |= SEARCH;
        }
        self.raw(b"[")
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn names_and_scalar_literals_are_byte_exact() {
        let mut args = Arguments::default();
        args.name(b"\xffitem").unwrap();
        args.integer(i64::MIN).unwrap();
        assert_eq!(args.bytes, b"\xffitem: -9223372036854775807-1");
        args.bytes.clear();
        args.integer(i64::MAX).unwrap();
        assert_eq!(args.bytes, b"9223372036854775807");
        assert_eq!(args.sites, EXPORT);
    }

    #[test]
    fn cached_text_still_respects_interpolation() {
        let mut args = Arguments::default();
        assert!(args.cached(b"%name%", b"'test'").is_none());
        assert!(args.cached(b"name", b"'%%'").is_none());
        args.cached(b"x'y", br"'x\'y'").unwrap();
        assert_eq!(args.sites, TEXT);
    }

    #[test]
    fn only_read_services_bind_the_id_exporter() {
        let mut args = Arguments::default();
        args.service(b"null").unwrap();
        args.service(b"$container").unwrap();
        assert_eq!(args.sites, 0);
        args.service(b"$container->get('id')").unwrap();
        assert_eq!(args.sites, EXPORT | ID);
    }

    #[test]
    fn inline_constructor_assigns_the_original_private_slot() {
        let mut args = Arguments::default();
        args.inline(b"i'tem", false, br"\Shop\Item").unwrap();
        assert_eq!(
            args.bytes,
            br"($container->privates['i\'tem'] ??= new \Shop\Item())"
        );
        assert_eq!(args.sites, EXPORT | ID | TEXT | CLASS);
    }

    #[test]
    fn array_search_runs_only_for_nonempty_inputs() {
        let mut args = Arguments::default();
        args.array(false).unwrap();
        assert_eq!(args.sites, ARRAY);
        args.array(true).unwrap();
        assert_eq!(args.sites, ARRAY | SEARCH);
    }

    #[test]
    fn depth_and_size_limits_cover_the_whole_batch() {
        let mut args = Arguments::default();
        assert!(args.visit(33).is_none());
        let mut args = Arguments::default();
        for _ in 0..4096 {
            args.visit(32).unwrap();
        }
        assert!(args.visit(0).is_none());
        args.raw(&vec![0; LIMIT]).unwrap();
        args.bytes.clear();
        assert!(args.scalar(b"NULL").is_none());
    }
}

#[cfg(test)]
mod binding_tests {
    use super::*;

    #[test]
    fn missing_sites_accumulate_without_allocating_or_skipping_the_tail() {
        let mut out = Arguments::with_bindings(0);
        out.integer(3).unwrap();
        out.array(true).unwrap();
        out.cached(b"name", b"'name'").unwrap();
        assert_eq!(out.missing(), EXPORT | ARRAY | SEARCH | TEXT);
        assert_eq!(out.bytes.capacity(), 0);
        assert!(out.cached(b"invalid%", b"'value'").is_none());
        assert!(out.visit(33).is_none());
    }

    #[test]
    fn a_late_missing_site_stops_output_but_keeps_the_batch_limit() {
        let mut out = Arguments::with_bindings(EXPORT);
        out.integer(i64::MAX).unwrap();
        let prefix = out.bytes.clone();
        out.cached(b"title", b"'title'").unwrap();
        out.integer(i64::MIN).unwrap();
        assert_eq!(out.missing(), TEXT);
        assert_eq!(
            out.emitted,
            prefix.len() + 7 + b"-9223372036854775807-1".len()
        );
        out.raw(&vec![0; LIMIT - out.emitted]).unwrap();
        assert!(out.raw(b"!").is_none());
        assert_eq!(out.bytes, prefix);
    }

    #[test]
    fn inline_size_includes_escaped_bytes_in_both_modes() {
        for id in [b"n".as_slice(), b"'", b"\\", b"a'b\\c", b"\0", b"a\nb"] {
            for public in [true, false] {
                let mut checking = Arguments::with_bindings(0);
                let mut emitting = Arguments::with_bindings(i64::MAX);
                let valid = emitting.inline(id, public, b"\\Item");
                assert_eq!(checking.inline(id, public, b"\\Item"), valid);
                assert_eq!(checking.bytes.capacity(), 0);
                if valid.is_some() {
                    assert_eq!(checking.emitted, emitting.bytes.len());
                    assert_eq!(checking.missing(), emitting.sites);
                }
            }
        }
    }

    #[test]
    fn decimal_boundaries_match_php_integer_literals() {
        for power in 0..=18 {
            let base = 10_i64.pow(power);
            for n in [base - 1, base, base + 1, -base + 1, -base, -base - 1] {
                let mut out = Arguments::with_bindings(EXPORT);
                out.integer(n).unwrap();
                assert_eq!(out.bytes, n.to_string().as_bytes());
                assert_eq!(out.emitted, out.bytes.len());
            }
        }
    }
}
