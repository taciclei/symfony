//! Assemble the container declaration and constructor in one pass. PHP
//! supplies its original template so inheritance and namespaces stay literal.
use super::parameter_metadata::{self, Rows};
use crate::values::{builtin_function, dense_buckets, visit};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use memchr::{memchr2_iter, memmem};

const BASE: i64 = 1;
const FILES: i64 = 2;
const TARGET: i64 = 4;
const DEPRECATED: i64 = 8;
const REQUIRED: i64 = 16;
const LINES: i64 = 32;
const MAX_SOURCE: usize = 3 << 20;

const TEMPLATE: &[u8] = b"    private const DEPRECATED_PARAMETERS = [];\n\n    private const NONEMPTY_PARAMETERS = [];\n\n    protected $parameters = [];\n\n    public function __construct()\n    {\n";
const DEPRECATIONS: &[u8] = b"    private const DEPRECATED_PARAMETERS = [\n";
const MESSAGES: &[u8] = b"    private const NONEMPTY_PARAMETERS = [\n";
const CONSTRUCTOR: &[u8] = b"__construct()";
const SPLIT: &[u8] =
    b"__construct(private array $buildParameters = [], protected string $containerDir = __DIR__)";
const PROPERTY: &[u8] = b"$parameters = []";
const WITH_TARGET: &[u8] = b"$targetDir;\n    protected $parameters = []";

#[derive(Clone, Copy)]
struct Layout {
    files: bool,
    target: bool,
}

impl Layout {
    fn sites(self) -> i64 {
        BASE | if self.files { FILES } else { 0 } | if self.target { TARGET } else { 0 }
    }

    fn append(self, out: &mut Vec<u8>, source: &[u8]) -> Option<()> {
        // The original replacements cover the entire class. The constructor
        // token or property can also occur inside a message or the class name.
        let mut start = 0;
        if self.files {
            for i in memchr2_iter(b'_', b'$', source) {
                let (from, to) = if source[i..].starts_with(CONSTRUCTOR) {
                    (CONSTRUCTOR, SPLIT)
                } else if self.target && source[i..].starts_with(PROPERTY) {
                    (PROPERTY, WITH_TARGET)
                } else {
                    continue;
                };
                if out.len() + i - start + to.len() > MAX_SOURCE {
                    return None;
                }
                out.extend_from_slice(&source[start..i]);
                out.extend_from_slice(to);
                start = i + from.len();
            }
        }
        out.extend_from_slice(&source[start..]);
        (out.len() <= MAX_SOURCE).then_some(())
    }

    fn assemble(self, prefix: &[u8], deprecated: &[u8], required: &[u8]) -> Option<Vec<u8>> {
        let mut out = Vec::new();
        out.try_reserve(prefix.len() + deprecated.len() + required.len() + 512)
            .ok()?;
        self.append(&mut out, prefix)?;
        for (label, body) in [(DEPRECATIONS, deprecated), (MESSAGES, required)] {
            if !body.is_empty() {
                out.extend_from_slice(label);
                self.append(&mut out, body)?;
                out.extend_from_slice(b"    ];\n\n");
            }
        }
        out.extend_from_slice(b"    protected ");
        out.extend_from_slice(if self.target { WITH_TARGET } else { PROPERTY });
        out.extend_from_slice(b";\n\n    public function ");
        out.extend_from_slice(if self.files { SPLIT } else { CONSTRUCTOR });
        out.extend_from_slice(b"\n    {\n");
        if self.target {
            out.extend_from_slice(b"        $this->targetDir = \\dirname($containerDir);\n");
        }
        (out.len() <= MAX_SOURCE).then_some(out)
    }
}

fn prefix(code: &[u8]) -> Option<&[u8]> {
    let prefix = code.strip_suffix(TEMPLATE)?;
    // A name containing another constant placeholder needs PHP's sequential
    // replacements. Metadata strings cannot contain unescaped newlines.
    if memmem::find(prefix, b"    private const ").is_some() {
        return None;
    }
    Some(prefix)
}

// While binding, PHP must run the real calls. Only verify that the bag
// cannot invoke user code and that each active table exports a plain key.
// Do not allocate, sort or generate the same rows twice.
fn inspect(text: &[u8], sites: &mut i64) -> Option<bool> {
    if text.len() > 4096 {
        return None;
    }
    let plain = !text.contains(&b'\n');
    if !plain {
        *sites |= LINES;
    }
    Some(plain)
}

fn inspect_value(value: &Zval, sites: &mut i64) -> Option<bool> {
    if value.is_reference() || value.is_indirect() {
        return None;
    }
    inspect(value.zend_str()?.as_bytes(), sites)
}

fn bindable(values: &ZendHashTable, deprecated: bool, sites: &mut i64) -> Option<()> {
    let entries = dense_buckets(values)?;
    let mut plain = false;
    for entry in entries {
        // SAFETY: The frozen table owns all keys until this call returns.
        let key = unsafe { entry.key.as_ref()? };
        plain |= inspect(key.as_bytes(), sites)?;
        if deprecated {
            if entry.val.is_reference() || entry.val.is_indirect() {
                return None;
            }
            let fields = entry.val.array()?;
            if fields.nNumUsed > 16
                || !visit(fields, |field| inspect_value(field.value, sites).is_some())
            {
                return None;
            }
        } else {
            inspect_value(&entry.val, sites)?;
        }
    }
    (entries.is_empty() || plain).then_some(())
}

fn table(values: &ZendHashTable, deprecated: bool) -> Option<Rows> {
    if values.is_empty() {
        return Some(Rows::default());
    }
    parameter_metadata::render(values, deprecated, false)
}

#[cold]
fn available(sites: i64) -> bool {
    (sites & (BASE | FILES | TARGET) == 0
        || builtin_function(
            r"symfony\component\dependencyinjection\dumper\str_replace",
            "str_replace",
        ))
        && (sites & (DEPRECATED | REQUIRED) == 0
            || parameter_metadata::builtins(sites & DEPRECATED != 0, false))
        && (sites & LINES == 0 || parameter_metadata::builtins(false, true))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_container_header(
    out: &mut Zval,
    code: &ZendStr,
    deprecated: &ZendHashTable,
    required: &ZendHashTable,
    files: bool,
    directory: bool,
    bound: i64,
) {
    let layout = Layout {
        files,
        target: files && directory,
    };
    let mut sites = layout.sites();
    if !deprecated.is_empty() {
        sites |= DEPRECATED;
    }
    if !required.is_empty() {
        sites |= REQUIRED;
    }
    let Some(prefix) = prefix(code.as_bytes()) else {
        return;
    };
    if sites & !bound != 0 {
        // A namespaced explode can install a str_replace override between
        // the two constants. Check every call the first PHP pass can make.
        if bindable(deprecated, true, &mut sites).is_some()
            && bindable(required, false, &mut sites).is_some()
            && available(sites)
        {
            out.set_long(sites & !bound);
        }
        return;
    }
    let Some(old) = table(deprecated, true) else {
        return;
    };
    let Some(messages) = table(required, false) else {
        return;
    };
    if old.multiline || messages.multiline {
        if bound & LINES == 0 {
            if available(LINES) {
                out.set_long(LINES);
            }
            return;
        }
        if !builtin_function(
            r"symfony\component\dependencyinjection\dumper\var_export",
            "var_export",
        ) {
            return;
        }
    }
    if let Some(source) = layout.assemble(prefix, &old.bytes, &messages.bytes) {
        out.set_zend_string(ZendStr::new(&source, false));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn exact_template_and_literal_prefix() {
        let code = [b"namespace \xff;\n".as_slice(), TEMPLATE].concat();
        assert_eq!(prefix(&code), Some(b"namespace \xff;\n".as_slice()));
        assert_eq!(prefix(&code[..code.len() - 1]), None);
        assert_eq!(prefix(&[TEMPLATE, TEMPLATE].concat()), None);
    }

    #[test]
    fn empty_single_file_has_no_metadata() {
        let layout = Layout {
            files: false,
            target: false,
        };
        assert_eq!(layout.sites(), BASE);
        assert_eq!(
            layout.assemble(b"{\n", b"", b"").unwrap(),
            b"{\n    protected $parameters = [];\n\n    public function __construct()\n    {\n"
        );
    }

    #[test]
    fn replacements_include_adjacent_tokens_in_messages() {
        let layout = Layout {
            files: true,
            target: true,
        };
        let mut body = Vec::new();
        layout
            .append(&mut body, b"'__construct()__construct()$parameters = []'")
            .unwrap();
        assert_eq!(
            body,
            [b"'".as_slice(), SPLIT, SPLIT, WITH_TARGET, b"'"].concat()
        );
        let code = layout.assemble(b"{\n", b"old\n", b"new\n").unwrap();
        assert!(code.ends_with(b"        $this->targetDir = \\dirname($containerDir);\n"));
        assert!(
            memmem::find(&code, DEPRECATIONS).unwrap() < memmem::find(&code, MESSAGES).unwrap()
        );
    }

    #[test]
    fn split_without_target_keeps_original_property() {
        let layout = Layout {
            files: true,
            target: false,
        };
        let code = layout.assemble(b"", b"", b"message\n").unwrap();
        assert_eq!(layout.sites(), BASE | FILES);
        assert!(code.starts_with(MESSAGES));
        assert!(memmem::find(&code, PROPERTY).is_some());
        assert!(memmem::find(&code, WITH_TARGET).is_none());
    }
}
