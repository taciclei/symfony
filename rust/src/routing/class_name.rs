//! The first class that a PHP file declares, without all the tokens of the file.

use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;
use memchr::memmem;

/// Words that PHP does not read as a name after `class`.
const KEYWORDS: &[&str] = &[
    "__class__",
    "__dir__",
    "__file__",
    "__function__",
    "__halt_compiler",
    "__line__",
    "__method__",
    "__namespace__",
    "__property__",
    "__trait__",
    "abstract",
    "and",
    "array",
    "as",
    "break",
    "callable",
    "case",
    "catch",
    "class",
    "clone",
    "const",
    "continue",
    "declare",
    "default",
    "die",
    "do",
    "echo",
    "else",
    "elseif",
    "empty",
    "enddeclare",
    "endfor",
    "endforeach",
    "endif",
    "endswitch",
    "endwhile",
    "enum",
    "eval",
    "exit",
    "extends",
    "final",
    "finally",
    "fn",
    "for",
    "foreach",
    "function",
    "global",
    "goto",
    "if",
    "implements",
    "include",
    "include_once",
    "instanceof",
    "insteadof",
    "interface",
    "isset",
    "list",
    "match",
    "namespace",
    "new",
    "or",
    "print",
    "private",
    "protected",
    "public",
    "readonly",
    "require",
    "require_once",
    "return",
    "static",
    "switch",
    "throw",
    "trait",
    "try",
    "unset",
    "use",
    "var",
    "while",
    "xor",
    "yield",
];

fn word(byte: u8) -> bool {
    byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'\\') || !byte.is_ascii()
}

fn keyword(name: &[u8]) -> bool {
    KEYWORDS
        .iter()
        .any(|keyword| name.eq_ignore_ascii_case(keyword.as_bytes()))
}

fn length(code: &[u8]) -> usize {
    code.iter().position(|b| !word(*b)).unwrap_or(code.len())
}

/// Returns the length of the white space and comments at the start.
fn blank(code: &[u8]) -> Option<usize> {
    let mut at = 0;
    loop {
        let rest = &code[at..];
        at += match rest {
            [b' ' | b'\t' | b'\n' | b'\r', ..] => 1,
            [b'/', b'*', ..] => memmem::find(&rest[2..], b"*/")? + 4,
            [b'#', b'[', ..] => return Some(at),
            [b'#', ..] | [b'/', b'/', ..] => {
                let end = rest.iter().position(|b| matches!(b, b'\n' | b'\r'))?;
                // This closing tag ends the PHP code.
                if memmem::find(&rest[..end], b"?>").is_some() {
                    return None;
                }
                end
            }
            _ => return Some(at),
        };
    }
}

fn quoted(code: &[u8]) -> Option<usize> {
    let mut at = 1;
    loop {
        at += match *code.get(at)? {
            b'\\' => 2,
            // PHP splits a text that contains variables.
            b'$' if code[0] == b'"' => return None,
            byte if byte == code[0] => return Some(at + 1),
            _ => 1,
        };
    }
}

/// Returns null when the start of the file has other code than imports,
/// attributes and simple declarations.
fn find(code: &[u8]) -> Option<(&[u8], &[u8])> {
    let mut rest = code.strip_prefix(b"<?php")?;
    if !matches!(rest.first()?, b' ' | b'\t' | b'\n' | b'\r') {
        return None;
    }
    let mut namespace: Option<&[u8]> = None;
    let mut last: &[u8] = b"";
    loop {
        rest = &rest[blank(rest)?..];
        let size = match rest.first()? {
            b'\'' | b'"' => quoted(rest)?,
            b':' if rest.starts_with(b"::") => 2,
            b'#' => 2,
            b'?' if rest.get(1) == Some(&b'>') => return None,
            b'<' if rest.starts_with(b"<<<") => return None,
            b'-' if rest.get(1) == Some(&b'>') => return None,
            b';' | b',' | b'{' | b'}' | b'(' | b')' | b'[' | b']' | b'=' | b':' | b'|' | b'&'
            | b'?' | b'.' | b'+' | b'-' | b'*' | b'/' | b'<' | b'>' | b'!' | b'%' | b'^' | b'~' => {
                1
            }
            // PHP ends a number, or a separator alone, before the next word.
            byte if byte.is_ascii_digit() => {
                let size = length(rest);
                if !rest[..size].iter().all(u8::is_ascii_digit) {
                    return None;
                }
                size
            }
            byte if word(*byte) => {
                let size = length(rest);
                let mut parts = rest[..size].split(|b| *b == b'\\').skip(1);
                if parts.any(|part| part.first().is_none_or(u8::is_ascii_digit)) {
                    return None;
                }
                size
            }
            _ => return None,
        };
        let (token, after) = rest.split_at(size);
        rest = after;
        if token.eq_ignore_ascii_case(b"namespace") {
            rest = &rest[blank(rest)?..];
            let (name, after) = rest.split_at(length(rest));
            if namespace.is_some()
                || keyword(name)
                || name.is_empty()
                || name[0] == b'\\'
                || name[0].is_ascii_digit()
            {
                return None;
            }
            let mut parts = name.split(|b| *b == b'\\');
            if name.len() > 9 && name[..10].eq_ignore_ascii_case(b"namespace\\")
                || parts.any(|part| part.first().is_none_or(u8::is_ascii_digit))
            {
                return None;
            }
            rest = &after[blank(after)?..];
            if !matches!(rest.first()?, b';' | b'{') {
                return None;
            }
            namespace = Some(name);
        } else if token.eq_ignore_ascii_case(b"class") && last != b"::" {
            // A named argument or an anonymous class.
            if matches!(last, b"(" | b",") || last.eq_ignore_ascii_case(b"new") {
                last = token;
                continue;
            }
            rest = &rest[blank(rest)?..];
            let name = &rest[..length(rest)];
            if name.is_empty() || name.contains(&b'\\') || name[0].is_ascii_digit() || keyword(name)
            {
                return None;
            }
            let rest = &rest[name.len()..];
            let rest = &rest[blank(rest)?..];
            let next = &rest[..length(rest)];
            // The declaration must be complete.
            if rest.first() != Some(&b'{')
                && !next.eq_ignore_ascii_case(b"extends")
                && !next.eq_ignore_ascii_case(b"implements")
            {
                return None;
            }
            return Some((namespace?, name));
        } else if token.len() > 9 && token[..10].eq_ignore_ascii_case(b"namespace\\")
            || token.eq_ignore_ascii_case(b"__halt_compiler")
        {
            return None;
        }
        last = token;
    }
}

#[php_function]
pub fn symfony_rust_declared_class(code: &Zval) -> Option<Zval> {
    let (namespace, name) = find(code.zend_str()?.as_bytes())?;
    let mut value = Zval::new();
    value.set_zend_string(ext_php_rs::types::ZendStr::new(
        [namespace, b"\\", name].concat(),
        false,
    ));
    Some(value)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_declared_class))
}
