//! Remove the three-line branches from PhpDumper's parameter methods.
//! The build checks include a following blank line. The other checks
//! include the preceding newline and only the first match is removed.
use crate::values::builtin_function;
use ext_php_rs::types::{ZendStr, Zval};
use memchr::{memchr, memmem, memrchr};

fn without_block(source: &[u8], section: i64) -> Option<Vec<u8>> {
    let marker: &[u8] = match section {
        1 => b"buildParameters",
        2 => b"DEPRECATED_PARAMETERS",
        4 => b"NONEMPTY_PARAMETERS",
        _ => return None,
    };
    let mut output = Vec::new();
    output.try_reserve(source.len()).ok()?;
    let mut remaining = source;
    let find = memmem::Finder::new(marker);
    while let Some(offset) = find.find(remaining) {
        let line = memrchr(b'\n', &remaining[..offset]);
        let start = if section == 1 {
            line.map_or(0, |i| i + 1)
        } else {
            line?
        };
        output.extend_from_slice(&remaining[..start]);
        remaining = &remaining[offset..];
        for _ in 0..3 {
            remaining = &remaining[memchr(b'\n', remaining)? + 1..];
        }
        if section != 1 {
            break;
        }
        if let Some(tail) = remaining.strip_prefix(b"\n") {
            remaining = tail;
        }
    }
    output.extend_from_slice(remaining);
    Some(output)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_block(out: &mut Zval, code: &ZendStr, section: i64, bound: i64) {
    if bound & section == 0
        && !builtin_function(
            r"symfony\component\dependencyinjection\dumper\preg_replace",
            "preg_replace",
        )
    {
        return;
    }
    if let Some(bytes) = without_block(code.as_bytes(), section) {
        out.set_zend_string(ZendStr::new(&bytes, false));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn build_checks_skip_one_blank_line_and_repeat() {
        let code = b"prefix\nif buildParameters\n    get\n}\n\n\nbody\nforeach buildParameters\n    set\n}\nend\n";
        assert_eq!(without_block(code, 1).unwrap(), b"prefix\n\nbody\nend\n");
    }

    #[test]
    fn remove_one_guard_but_keep_constructor_arguments() {
        for (id, name) in [(2, "DEPRECATED_PARAMETERS"), (4, "NONEMPTY_PARAMETERS")] {
            let source = format!("method\nif {name}\n    warn\n}}\n\nreturn {name};\n");
            assert_eq!(
                without_block(source.as_bytes(), id).unwrap(),
                format!("method\nreturn {name};\n").as_bytes()
            );
        }
    }

    #[test]
    fn reject_truncated_or_unknown_sections() {
        assert!(without_block(b"x\nbuildParameters\ny\n", 1).is_none());
        assert!(without_block(b"DEPRECATED_PARAMETERS\nx\ny\n", 2).is_none());
        assert!(without_block(b"", 3).is_none());
    }
}
