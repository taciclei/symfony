//! Public and private slots in a generated container. A service shared
//! before setup needs a guard that removes exactly that slot on failure.
use super::{container_maps::quoted, service_blocks};

const MAX_ID: usize = 4096;
const TRY: &[u8] = b"        try {\n";
const CATCH: &[u8] = b"        } catch (\\Throwable $e) {\n            unset(";
const THROW: &[u8] = b");\n\n            throw $e;\n        }\n";

pub(super) fn supported(id: &[u8]) -> bool {
    id.len() <= MAX_ID && memchr::memchr2(b'\n', 0, id).is_none()
}

pub(super) fn render(id: &[u8], public: bool, setup: Option<&[u8]>) -> Option<Vec<u8>> {
    if id.len() > MAX_ID {
        return None;
    }
    let mut out = Vec::new();
    // Reserve for two quotes, a closing bracket and a possible escape per byte.
    let slot = 24 + id.len() * 2;
    if let Some(code) = setup {
        let extra = TRY.len() + CATCH.len() + THROW.len() + slot;
        if code.len() > service_blocks::LIMIT {
            return None;
        }
        out.try_reserve(extra + code.len() + 64).ok()?;
        out.extend_from_slice(TRY);
        service_blocks::indent_into(&mut out, code)?;
        out.try_reserve(CATCH.len() + THROW.len() + slot).ok()?;
        out.extend_from_slice(CATCH);
    } else {
        out.try_reserve(slot).ok()?;
    }
    out.extend_from_slice(if public {
        b"$container->services["
    } else {
        b"$container->privates["
    });
    quoted(&mut out, id)?;
    out.push(b']');
    if setup.is_some() {
        out.extend_from_slice(THROW);
    }
    (out.len() <= service_blocks::LIMIT).then_some(out)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn accessor(id: &[u8], public: bool) -> Option<Vec<u8>> {
        render(id, public, None)
    }

    #[test]
    fn public_and_private_keys() {
        assert_eq!(accessor(b"", true).unwrap(), b"$container->services['']");
        assert_eq!(accessor(b"0", false).unwrap(), b"$container->privates['0']");
    }

    #[test]
    fn quotes_binary_names_once() {
        assert_eq!(
            accessor(b"it'\\\xff", true).unwrap(),
            b"$container->services['it\\'\\\\\xff']"
        );
    }

    #[test]
    fn special_exports_stay_in_php() {
        assert_eq!(accessor(b"one\ntwo", false), None);
        assert_eq!(accessor(b"one\0two", true), None);
    }

    #[test]
    fn bounds_the_input_before_reserving() {
        assert!(accessor(&[b'\''; 4096], true).is_some());
        assert_eq!(accessor(&[b'a'; 4097], false), None);
    }

    #[test]
    fn cleanup_keeps_false_lines_and_rethrows() {
        let out = render(b"a'b", false, Some(b"a\n0\n\nb\n")).unwrap();
        assert_eq!(out, b"        try {\n    a\n0\n\n    b\n        } catch (\\Throwable $e) {\n            unset($container->privates['a\\'b']);\n\n            throw $e;\n        }\n");
    }

    #[test]
    fn limits_include_cleanup_and_escaping() {
        let id = b"a'b";
        let overhead = render(id, true, Some(b"x")).unwrap().len() - 1;
        let mut code = vec![b'x'; service_blocks::LIMIT - overhead];
        assert_eq!(
            render(id, true, Some(&code)).unwrap().len(),
            service_blocks::LIMIT
        );
        code.push(b'x');
        assert_eq!(render(id, true, Some(&code)), None);
        for id in [b"a\nb", b"a\0b"] {
            assert!(!supported(id));
            assert_eq!(render(id, true, Some(b"")), None);
        }
    }
}
