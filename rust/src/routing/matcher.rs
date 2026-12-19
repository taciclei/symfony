use crate::values::builtin_function;
use ext_php_rs::prelude::*;
use ext_php_rs::types::ZendStr;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_route_slash_builtin))
}

#[php_function]
pub fn symfony_rust_route_slash_builtin() -> bool {
    builtin_function(r"symfony\component\routing\matcher\strrpos", "strrpos")
        && builtin_function(
            r"symfony\component\routing\matcher\substr_replace",
            "substr_replace",
        )
}

// Symfony checks the last dollar byte, including in custom compiler output.
// Let PHP handle a missing or initial anchor and its negative string offset.
fn last_anchor(regex: &[u8]) -> Option<(usize, bool)> {
    let end = regex.iter().rposition(|&b| b == b'$')?;
    let previous = end.checked_sub(1)?;
    Some((end, regex[previous] == b'/'))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_slash(regex: &ZendStr, slash: &mut bool) -> usize {
    let Some((end, trailing)) = last_anchor(regex.as_bytes()) else {
        return 0;
    };
    *slash = trailing;
    end
}

#[cfg(test)]
mod tests {
    use super::last_anchor;

    #[test]
    fn only_the_last_anchor_controls_slash_insertion() {
        for (regex, expected) in [
            (b"{^/$}sD".as_slice(), (3, true)),
            (b"/item$", (5, false)),
            (b"/$/$", (3, true)),
            (b"/$\0\xff$flags", (4, false)),
            (b"//$", (2, true)),
        ] {
            assert_eq!(last_anchor(regex), Some(expected));
        }
    }

    #[test]
    fn unusual_offsets_defer_to_php() {
        for regex in [b"".as_slice(), b"no dollar", b"$", b"$first/"] {
            assert_eq!(last_anchor(regex), None);
        }
    }
}
