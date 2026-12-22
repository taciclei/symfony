//! Join an already exported class and its rendered arguments. The caller
//! reserves service names and evaluates callbacks before reaching this step.

const LIMIT: usize = 1 << 20;

pub(super) fn render<'a>(
    class: &[u8],
    method: Option<&[u8]>,
    args: impl Iterator<Item = Option<&'a [u8]>>,
) -> Option<Vec<u8>> {
    let class = super::literal_class::qualified(class)?;
    let mut out = Vec::with_capacity(class.len() + 16);
    if method.is_none() {
        out.extend_from_slice(b"new ");
    }
    out.extend_from_slice(&class);
    if let Some(name) = method {
        if name.is_empty()
            || name.len() > 4096
            || !name.iter().enumerate().all(|(index, &byte)| {
                byte == b'_'
                    || byte >= 127
                    || byte.is_ascii_alphabetic()
                    || (index > 0 && byte.is_ascii_digit())
            })
        {
            return None;
        }
        out.extend_from_slice(b"::");
        out.extend_from_slice(name);
    }
    out.push(b'(');
    for (index, arg) in args.enumerate() {
        let arg = arg?;
        if index >= 4096
            || arg.len() > LIMIT.checked_sub(out.len() + 1 + 2 * usize::from(index != 0))?
        {
            return None;
        }
        if index != 0 {
            out.extend_from_slice(b", ");
        }
        out.extend_from_slice(arg);
    }
    out.push(b')');
    Some(out)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn class_and_static_factory_accept_the_same_arguments() {
        let args = [Some(b"$catalog" as &[u8]), Some(b"title: 'book'")];
        assert_eq!(
            render(br"'\\Shop\\Page'", None, args.into_iter()).unwrap(),
            br"new \Shop\Page($catalog, title: 'book')"
        );
        assert_eq!(
            render(br"'Shop\\Page'", Some(b"make2"), args.into_iter()).unwrap(),
            br"\Shop\Page::make2($catalog, title: 'book')"
        );
        assert_eq!(
            render(b"'Store'", None, std::iter::empty()).unwrap(),
            br"new \Store()"
        );
    }

    #[test]
    fn keeps_binary_method_names_and_literals() {
        assert_eq!(
            render(b"'A'", Some(b"\xff"), [Some(&b"'\x80'"[..])].into_iter()).unwrap(),
            b"\\A::\xff('\x80')"
        );
    }

    #[test]
    fn rejects_dynamic_classes_and_invalid_methods() {
        for name in [b"" as &[u8], b"2bad", b"a-b", b"a\0b", b"a\n"] {
            assert!(render(b"'A'", Some(name), std::iter::empty()).is_none());
        }
        assert!(render(b"$class", None, std::iter::empty()).is_none());
    }

    #[test]
    fn partial_or_oversized_output_stays_private() {
        assert!(render(b"'A'", None, [Some(&b"1"[..]), None].into_iter()).is_none());
        assert!(render(b"'A'", None, std::iter::repeat_n(Some(&b"1"[..]), 4097)).is_none());
        let arg = vec![b'a'; LIMIT];
        assert!(render(b"'A'", None, [Some(arg.as_slice())].into_iter()).is_none());
    }
}
