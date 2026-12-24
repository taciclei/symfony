//! A non-shared service stores a factory for every subsequent request. The slot is
//! chosen before proxy generation. The body is only known after setup.
use super::{container_maps::quoted, service_accessors, service_blocks};

const FACTORIES: &[u8] = b"$container->factories";
const PRIVATE: &[u8] = b"['service_container']";

pub(super) fn slot(id: &[u8], public: bool) -> Option<Vec<u8>> {
    if !service_accessors::supported(id) {
        return None;
    }
    let mut out = Vec::new();
    out.try_reserve(FACTORIES.len() + PRIVATE.len() + id.len() * 2 + 4)
        .ok()?;
    out.extend_from_slice(FACTORIES);
    if !public {
        out.extend_from_slice(PRIVATE);
    }
    out.push(b'[');
    quoted(&mut out, id)?;
    out.push(b']');
    Some(out)
}

pub(super) fn closure(slot: &[u8], body: &[u8], lazy: bool) -> Option<Vec<u8>> {
    const START: &[u8] = b"        ";
    const HEAD: &[u8] = b" = function ($container";
    const LAZY: &[u8] = b", $lazyLoad = true";
    const OPEN: &[u8] = b") {\n";
    const RETURN: &[u8] = b"        };\n\n        return ";
    const CALL: &[u8] = b"($container);\n";
    if slot.len() > service_blocks::LIMIT / 2 || body.len() > service_blocks::LIMIT {
        return None;
    }
    let flag = if lazy { LAZY } else { &[] };
    let end = RETURN.len() + slot.len() + CALL.len();
    let size = START.len() + slot.len() + HEAD.len() + flag.len() + OPEN.len() + body.len() + end;
    if size > service_blocks::LIMIT {
        return None;
    }
    let mut out = Vec::new();
    out.try_reserve((size + 64).min(service_blocks::LIMIT))
        .ok()?;
    for part in [START, slot, HEAD, flag, OPEN] {
        out.extend_from_slice(part);
    }
    service_blocks::indent_into(&mut out, body)?;
    if out.len() + end > service_blocks::LIMIT {
        return None;
    }
    out.try_reserve(end).ok()?;
    out.extend_from_slice(RETURN);
    out.extend_from_slice(slot);
    out.extend_from_slice(CALL);
    Some(out)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn public_and_private_factories_have_distinct_slots() {
        assert_eq!(slot(b"0", true).unwrap(), b"$container->factories['0']");
        assert_eq!(
            slot(b"", false).unwrap(),
            b"$container->factories['service_container']['']"
        );
    }

    #[test]
    fn escapes_binary_keys_once() {
        assert_eq!(
            slot(b"it'\\\xff", false).unwrap(),
            b"$container->factories['service_container']['it\\'\\\\\xff']"
        );
        assert!(slot(&[b'\''; 4096], false).is_some());
    }

    #[test]
    fn special_exports_stay_in_php() {
        for id in [b"a\nb", b"a\0b"] {
            assert_eq!(slot(id, true), None);
        }
        assert_eq!(slot(&[b'x'; 4097], true), None);
    }

    #[test]
    fn preserves_the_original_slot_and_false_lines() {
        assert_eq!(closure(b"%s", b"a\n0\n\nb\n", false).unwrap(),
            b"        %s = function ($container) {\n    a\n0\n\n    b\n        };\n\n        return %s($container);\n");
    }

    #[test]
    fn lazy_signature_does_not_change_the_invocation() {
        assert_eq!(closure(b"f", b"\xff\0", true).unwrap(),
            b"        f = function ($container, $lazyLoad = true) {\n    \xff\0        };\n\n        return f($container);\n");
    }

    #[test]
    fn bounds_include_both_slot_copies_and_the_indent() {
        let overhead = closure(b"f", b"x", true).unwrap().len() - 1;
        let mut body = vec![b'x'; service_blocks::LIMIT - overhead];
        assert_eq!(
            closure(b"f", &body, true).unwrap().len(),
            service_blocks::LIMIT
        );
        body.push(b'x');
        assert_eq!(closure(b"f", &body, true), None);
        assert_eq!(closure(&body, b"", true), None);
        assert_eq!(
            closure(b"f", &vec![b'\n'; service_blocks::LIMIT], false),
            None
        );
    }
}
