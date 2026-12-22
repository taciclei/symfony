//! Assemble PHP argument expressions in iteration order. Keep the output
//! private until the caller has checked the whole input for callbacks.

use std::io::Write;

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
}

impl Arguments {
    pub(super) fn visit(&mut self, depth: u8) -> Option<()> {
        self.visited += 1;
        (depth <= 32 && self.visited <= 4096).then_some(())
    }

    pub(super) fn raw(&mut self, text: &[u8]) -> Option<()> {
        self.emitted = self.emitted.checked_add(text.len())?;
        if self.emitted > LIMIT {
            return None;
        }
        self.bytes.try_reserve(text.len()).ok()?;
        self.bytes.extend_from_slice(text);
        Some(())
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
        let start = self.bytes.len();
        write!(self.bytes, "{n}").ok()?;
        self.emitted += self.bytes.len() - start;
        (self.emitted <= LIMIT).then_some(())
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
        self.bytes.try_reserve(space).ok()?;
        let start = self.bytes.len();
        super::container_maps::quoted(&mut self.bytes, id)?;
        self.emitted += self.bytes.len() - start;
        self.raw(b"] ??= new ")?;
        self.raw(class)?;
        self.raw(b"())")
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
