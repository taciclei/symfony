//! Emit the object and method before PHP joins the arguments. The dumper
//! validates the method and retains its namespace-sensitive implode call.
use super::constructor_arguments::Arguments;

pub(super) fn open(out: &mut Arguments, name: &[u8]) -> Option<()> {
    if name.is_empty() || name.len() > 4096 {
        return None;
    }
    out.raw(b"->")?;
    out.raw(name)?;
    out.raw(b"(")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn keeps_parentheses_around_service_selection() {
        let mut out = Arguments::default();
        out.service(b"($container->services['shop'] ?? null)")
            .unwrap();
        open(&mut out, b"build").unwrap();
        assert_eq!(out.bytes, b"($container->services['shop'] ?? null)->build(");
    }

    #[test]
    fn accepts_byte_names_and_invoke() {
        for method in [b"__invoke".as_slice(), b"\x7f\xff42"] {
            let mut out = Arguments::default();
            out.raw(b"$source").unwrap();
            open(&mut out, method).unwrap();
            assert_eq!(out.bytes, [b"$source->".as_slice(), method, b"("].concat());
        }
    }

    #[test]
    fn declines_empty_and_long_names_before_writing() {
        let mut out = Arguments::default();
        assert!(open(&mut out, b"").is_none());
        assert!(open(&mut out, &[b'a'; 4097]).is_none());
        assert!(out.bytes.is_empty());
    }

    #[test]
    fn receiver_counts_toward_the_output_limit() {
        let mut out = Arguments::default();
        out.raw(&vec![b'a'; (1 << 20) - 4]).unwrap();
        assert!(open(&mut out, b"create").is_none());
    }
}
