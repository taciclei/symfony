//! Join an already exported class and its rendered arguments. The caller
//! reserves service names and evaluates callbacks before reaching this step.

const LIMIT: usize = 1 << 20;

pub(super) fn valid_method(name: &[u8]) -> bool {
    !name.is_empty()
        && name.len() <= 4096
        && name.iter().enumerate().all(|(index, &byte)| {
            byte == b'_'
                || byte >= 127
                || byte.is_ascii_alphabetic()
                || (index > 0 && byte.is_ascii_digit())
        })
}

/// The first PHP call has already rendered the expression. Check the
/// same target without creating another copy just to discard it.
pub(super) fn supported(class: &[u8], method: Option<&[u8]>) -> bool {
    method.is_none_or(valid_method) && super::literal_class::write(class, |_| {}).is_some()
}

pub(super) fn render<'a>(
    class: &[u8],
    method: Option<&[u8]>,
    args: impl Iterator<Item = Option<&'a [u8]>>,
) -> Option<Vec<u8>> {
    if class.len() > super::literal_class::MAX_LITERAL || !method.is_none_or(valid_method) {
        return None;
    }
    // Allow room for a short argument list after the class and method.
    let mut out = Vec::with_capacity(class.len() + method.map_or(0, <[u8]>::len) + 32);
    if method.is_none() {
        out.extend_from_slice(b"new ");
    }
    super::literal_class::write(class, |byte| out.push(byte))?;
    if let Some(name) = method {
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

#[cfg(test)]
mod binding_tests {
    use super::*;

    #[test]
    fn check_and_render_agree_for_each_byte_in_a_segment_and_method() {
        for ch in 0..=255 {
            let class = [39, 65, 92, 92, ch, 39];
            let method = [ch, b'2'];
            for (input, name) in [
                (&class[..], None),
                (&b"'Shop'"[..], Some(&method[..])),
                (&class[..], Some(&b"make"[..])),
            ] {
                assert_eq!(
                    supported(input, name),
                    render(input, name, std::iter::empty()).is_some()
                );
            }
        }
    }

    #[test]
    fn method_and_class_limits_apply_before_output() {
        let mut class = vec![b'a'; 4096];
        class[0] = b'\'';
        class[4095] = b'\'';
        let mut method = vec![b'm'; 4096];
        assert!(supported(&class, Some(&method)));
        let out = render(&class, Some(&method), std::iter::empty()).unwrap();
        assert_eq!(out.len(), 4095 + 2 + 4096 + 2);
        method.push(b'2');
        assert!(!supported(&class, Some(&method)));
        assert!(render(&class, Some(&method), std::iter::empty()).is_none());
        class.insert(1, b'b');
        assert!(!supported(&class, None));
        assert!(render(&class, None, std::iter::empty()).is_none());
    }
}
