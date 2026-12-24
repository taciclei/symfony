//! The opening comment and signature for a named, class-backed factory.
//! No lookup here may reserve a name or resolve an environment placeholder.
use memchr::{memchr, memmem};

pub(super) const COMMENT: i64 = 1;
pub(super) const SPLIT: i64 = 2;
pub(super) const ENV: i64 = 4;

pub(super) struct Header<'a> {
    pub id: &'a [u8],
    pub class: &'a [u8],
    pub method: &'a [u8],
    pub public: bool,
    pub shared: bool,
    pub autowired: bool,
    pub lazy: bool,
    pub debug: bool,
    pub split: bool,
}

const RETURN: &[u8] = b"@return \\";
const PARAMETER: &[u8] = b"@return object A ";
const INSTANCE: &[u8] = b" instance";
const SIGNATURE: &[u8] = b"protected static function ";

fn comment(out: &mut Vec<u8>, mut text: &[u8]) {
    while let Some(i) = memchr(b'*', text) {
        out.extend_from_slice(&text[..=i]);
        text = &text[i + 1..];
        if text.starts_with(b"/") {
            out.push(b'\\');
        }
    }
    out.extend_from_slice(text);
}

impl Header<'_> {
    fn name(&self) -> &[u8] {
        let mut name = self.class;
        while let Some(rest) = name.strip_prefix(b"\\") {
            name = rest;
        }
        name
    }

    pub(super) fn sites(&self) -> Option<i64> {
        if self.id.len() > 4096
            || self.class.len() > 4096
            || self.method.len() > 4096
            || matches!(self.class, b"" | b"0")
            || self.method.is_empty()
            || memchr(b'\n', self.class).is_some()
        {
            return None;
        }
        // PHP replaces the signature throughout the whole string, including
        // the docblock. Delegate if it might also match in user-supplied text.
        if self.split
            && (memmem::find(self.id, SIGNATURE).is_some()
                || memmem::find(self.class, SIGNATURE).is_some())
        {
            return None;
        }
        let mut sites = COMMENT | if self.split { SPLIT } else { 0 };
        let prefix = if self.class.starts_with(b"%") {
            PARAMETER.len() + INSTANCE.len()
        } else {
            RETURN.len()
        };
        // resolveEnvPlaceholders checks both the class and the complete
        // @return string, but only searches strings of at least 38 bytes.
        if self.class.len() >= 38 || self.name().len() + prefix >= 38 {
            if memchr::memchr2_iter(b'e', b'E', self.class).any(|i| {
                self.class[i..]
                    .get(..4)
                    .is_some_and(|s| s.eq_ignore_ascii_case(b"env_"))
            }) {
                return None;
            }
            sites |= ENV;
        }
        Some(sites)
    }

    pub(super) fn render(&self) -> Vec<u8> {
        let mut out =
            Vec::with_capacity(240 + self.id.len() + self.class.len() + self.method.len());
        out.extend_from_slice(b"\n    /*");
        if self.debug {
            out.push(b'*');
        }
        out.extend_from_slice(b"\n     * Gets the ");
        out.extend_from_slice(if self.public { b"public" } else { b"private" });
        out.extend_from_slice(b" '");
        comment(&mut out, self.id);
        out.push(b'\'');
        if self.shared {
            out.extend_from_slice(b" shared");
        }
        if self.autowired {
            out.extend_from_slice(b" autowired");
        }
        out.extend_from_slice(b" service.\n     *\n     * ");
        if self.class.starts_with(b"%") {
            out.extend_from_slice(PARAMETER);
            comment(&mut out, self.class);
            out.extend_from_slice(INSTANCE);
        } else {
            out.extend_from_slice(RETURN);
            comment(&mut out, self.name());
        }
        out.extend_from_slice(b"\n     */\n    ");
        if self.split {
            out.extend_from_slice(b"public static function do");
        } else {
            out.extend_from_slice(SIGNATURE);
            out.extend_from_slice(self.method);
        }
        out.extend_from_slice(b"($container");
        if self.split || self.lazy {
            out.extend_from_slice(b", $lazyLoad = true");
        }
        out.extend_from_slice(b")\n    {\n");
        out
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn header<'a>(class: &'a [u8]) -> Header<'a> {
        Header {
            class,
            id: b"entry",
            method: b"getEntryService",
            public: true,
            shared: true,
            autowired: false,
            lazy: false,
            debug: true,
            split: false,
        }
    }

    #[test]
    fn ordinary_and_lazy_keep_the_reserved_name() {
        let mut h = header(b"\\\\Store\\Item");
        assert_eq!(h.sites(), Some(COMMENT));
        assert_eq!(h.render(),b"\n    /**\n     * Gets the public 'entry' shared service.\n     *\n     * @return \\Store\\Item\n     */\n    protected static function getEntryService($container)\n    {\n");
        h.lazy = true;
        assert!(
            h.render()
                .ends_with(b"getEntryService($container, $lazyLoad = true)\n    {\n")
        );
    }

    #[test]
    fn split_parameter_comment_is_binary_safe() {
        let h = Header {
            id: b"**/\xff\0*/",
            public: false,
            shared: false,
            autowired: true,
            debug: false,
            split: true,
            ..header(b"%app.*/%")
        };
        assert_eq!(h.sites(), Some(COMMENT | SPLIT));
        assert_eq!(h.render(),b"\n    /*\n     * Gets the private '**\\/\xff\0*\\/' autowired service.\n     *\n     * @return object A %app.*\\/% instance\n     */\n    public static function do($container, $lazyLoad = true)\n    {\n");
    }

    #[test]
    fn placeholder_lookup_can_first_be_needed_by_the_comment() {
        for size in [37, 38] {
            let name = vec![b'A'; size - RETURN.len()];
            assert_eq!(
                header(&name).sites(),
                Some(if size == 37 { COMMENT } else { COMMENT | ENV })
            );
        }
        assert!(header(b"short_EnV_value").sites().is_some());
        assert!(
            header(b"shop\\Catalog\\Product\\Env_value")
                .sites()
                .is_none()
        );
        assert!(header(b"%app.env_price%").sites().is_none());
    }

    #[test]
    fn delegate_ambiguous_or_oversized_inputs() {
        for class in [b"".as_slice(), b"0", b"a\n     * \nb", &[b'x'; 4097]] {
            assert!(header(class).sites().is_none());
        }
        let mut h = Header {
            id: b"protected static function getEntryService(",
            ..header(b"Item")
        };
        assert!(h.sites().is_some());
        h.split = true;
        assert!(h.sites().is_none());
    }
}
