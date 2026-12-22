//! PHP qualifies a function factory like a class, but copies a string
//! configurator verbatim. Keep both paths byte-oriented.

use std::mem::MaybeUninit;

/// These inputs have dedicated branches before dumpLiteralClass().
pub(super) fn ordinary(name: &[u8]) -> bool {
    !matches!(name, b"" | b"0" | b"current") && !name.starts_with(b"@=")
}

pub(super) struct Configurator<'a> {
    name: &'a [u8],
    variable: &'a [u8],
}

impl<'a> Configurator<'a> {
    pub(super) fn new(name: &'a [u8], variable: &'a [u8]) -> Option<Self> {
        if matches!(name, b"" | b"0") || name.len() > 65536 || variable.len() > 65536 {
            return None;
        }
        Some(Self { name, variable })
    }

    pub(super) fn len(&self) -> usize {
        b"        ($);\n".len() + self.name.len() + self.variable.len()
    }

    /// The output includes one extra byte for the PHP string terminator.
    pub(super) fn write(&self, output: &mut [MaybeUninit<u8>]) {
        let mut offset = 0;
        for part in [
            b"        " as &[u8],
            self.name,
            b"($",
            self.variable,
            b");\n\0",
        ] {
            output[offset..offset + part.len()].write_copy_of_slice(part);
            offset += part.len();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::super::{
        constructor_arguments::Arguments,
        instance_statements::{self, begin_function},
    };
    use super::*;

    #[test]
    fn function_names_preserve_qualification_and_binary_bytes() {
        for literal in [br"'Shop\\load'" as &[u8], br"'\\Shop\\load'"] {
            let mut out = Arguments::default();
            let tail = begin_function(&mut out, b"return ((", literal, true).unwrap();
            out.integer(-7).unwrap();
            tail.finish(&mut out).unwrap();
            assert_eq!(out.bytes, b"return ((\\Shop\\load(-7)));\n");
        }
        let mut out = Arguments::default();
        begin_function(&mut out, b"0", b"'f\xff'", false)
            .unwrap()
            .finish(&mut out)
            .unwrap();
        assert_eq!(out.bytes, b"0\\f\xff()");
    }

    #[test]
    fn functions_bind_their_own_join_at_the_first_nonempty_list() {
        let mut ordinary = Arguments::default();
        instance_statements::begin(&mut ordinary, b"return ", b"'C'", Some(b"method"), true)
            .unwrap();
        let mut empty = Arguments::with_bindings(ordinary.sites);
        begin_function(&mut empty, b"return ", b"'load'", false).unwrap();
        assert_ne!(empty.missing(), 0);
        let mut args = Arguments::with_bindings(ordinary.sites | empty.sites);
        begin_function(&mut args, b"return ", b"'load'", true).unwrap();
        assert_ne!(args.missing(), 0);
        assert!(!instance_statements::available(
            args.missing(),
            |_, name| name != "implode"
        ));
    }

    #[test]
    fn special_factories_and_invalid_literals_stay_in_php() {
        for name in [b"" as &[u8], b"0", b"current", b"@=arg(0)"] {
            assert!(!ordinary(name));
        }
        assert!(ordinary(b"Current"));
        assert!(ordinary(br"\current"));
        for literal in [b"'2wrong'" as &[u8], b"$dynamic", b"'a-b'", b"'%%'"] {
            assert!(begin_function(&mut Arguments::default(), b"", literal, false).is_none());
        }
    }

    #[test]
    fn raw_configurator_keeps_the_original_name_and_variable() {
        let call = Configurator::new(b"\\Shop\\f\xff", b"local\0id").unwrap();
        let mut output = vec![MaybeUninit::new(42); call.len() + 1];
        call.write(&mut output);
        // SAFETY: All bytes were initialized before the call.
        let bytes = unsafe { output.assume_init_ref() };
        assert_eq!(bytes, b"        \\Shop\\f\xff($local\0id);\n\0");
    }

    #[test]
    fn empty_and_oversized_configurators_delegate() {
        assert!(Configurator::new(b"0", b"v").is_none());
        assert!(Configurator::new(b"", b"v").is_none());
        assert!(Configurator::new(&vec![b'c'; 65537], b"v").is_none());
        assert!(Configurator::new(b"setup", &vec![b'v'; 65537]).is_none());
    }
}
