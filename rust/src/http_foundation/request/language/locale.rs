// A normalized ASCII locale fits in "aaa_Ssss_RR". Use a value type so
// combinations and the first match do not require allocating PHP arrays.
#[derive(Clone, Copy)]
pub(super) struct Locale {
    language: [u8; 3],
    script: Option<[u8; 4]>,
    region: Option<[u8; 2]>,
}

impl Locale {
    pub(super) fn parse(raw: &[u8]) -> Option<Self> {
        if raw.len() > 11 {
            return None;
        }
        let mut parts = raw.split(|b| matches!(b, b'_' | b'-'));
        let first = parts.next()?;
        if !(2..=3).contains(&first.len()) || !first.iter().all(u8::is_ascii_alphabetic) {
            return None;
        }
        let mut language = [0; 3];
        language[..first.len()].copy_from_slice(first);
        language.make_ascii_lowercase();
        let mut next = parts.next();
        let script = if let Some(part) = next.filter(|s| s.len() == 4) {
            let mut letters: [u8; 4] = part.try_into().ok()?;
            if !letters.iter().all(u8::is_ascii_alphabetic) {
                return None;
            }
            letters.make_ascii_lowercase();
            letters[0].make_ascii_uppercase();
            next = parts.next();
            Some(letters)
        } else {
            None
        };
        let region = if let Some(part) = next {
            let mut letters: [u8; 2] = part.try_into().ok()?;
            if !letters.iter().all(u8::is_ascii_alphabetic) {
                return None;
            }
            letters.make_ascii_uppercase();
            Some(letters)
        } else {
            None
        };
        parts.next().is_none().then_some(Self {
            language,
            script,
            region,
        })
    }

    pub(super) fn render(self) -> Vec<u8> {
        let mut result = Vec::with_capacity(11);
        let len = if self.language[2] == 0 { 2 } else { 3 };
        result.extend_from_slice(&self.language[..len]);
        if let Some(script) = self.script {
            result.push(b'_');
            result.extend_from_slice(&script);
        }
        if let Some(region) = self.region {
            result.push(b'_');
            result.extend_from_slice(&region);
        }
        result
    }

    // Test a full locale, the script, the region and then the language.
    // The available locale order breaks ties *within* each combination.
    pub(super) fn select(self, available: &[Self]) -> Option<Self> {
        let mut by_script = None;
        let mut by_region = None;
        let mut first = None;
        for &item in available.iter().filter(|v| v.language == self.language) {
            let script = item.script == self.script;
            let region = item.region == self.region;
            // "fr_FR" is not a prefix of "fr_Latn_FR".
            if (self.script.is_none() && self.region.is_none())
                || (script && (self.region.is_none() || region))
            {
                return Some(item);
            }
            if self.script.is_some() && script {
                by_script.get_or_insert(item);
            }
            if self.region.is_some() && item.script.is_none() && region {
                by_region.get_or_insert(item);
            }
            first.get_or_insert(item);
        }
        by_script.or(by_region).or(first)
    }
}

#[cfg(test)]
mod tests {
    use super::Locale;

    fn locale(input: &str) -> Locale {
        Locale::parse(input.as_bytes()).unwrap()
    }

    #[test]
    fn normalized_locales_round_trip() {
        for (input, expected) in [
            ("FR", "fr"),
            ("pt-br", "pt_BR"),
            ("ZH_hANT", "zh_Hant"),
            ("SRP-lATn_rs", "srp_Latn_RS"),
        ] {
            let bytes = locale(input).render();
            assert_eq!(bytes, expected.as_bytes());
            assert_eq!(Locale::parse(&bytes).unwrap().render(), bytes);
        }
    }

    #[test]
    fn unsupported_forms_defer_to_the_scoped_reader() {
        for input in [
            "",
            "*",
            "f",
            "en-",
            "en-419",
            "a\0",
            "é",
            "en-AA-x",
            "zh-Hant-HK-extra",
        ] {
            assert!(Locale::parse(input.as_bytes()).is_none(), "{input:?}");
        }
    }

    #[test]
    fn full_match_precedes_script_then_region_then_language() {
        let preferred = locale("zh-Hant-HK");
        let choices = ["zh_CN", "zh_HK", "zh_Hant_TW", "zh_Hant_HK"].map(locale);
        for len in 1..=choices.len() {
            let selected = preferred.select(&choices[..len]).unwrap();
            assert_eq!(selected.render(), choices[len - 1].render());
        }
        assert!(preferred.select(&[locale("fr")]).is_none());
    }

    #[test]
    fn ties_preserve_order_and_region_does_not_skip_a_script() {
        let choices = ["fr_CA", "fr_Latn_FR", "fr_Latn_BE"].map(locale);
        for (input, expected) in [
            ("fr", "fr_CA"),
            ("fr_FR", "fr_CA"),
            ("fr_Latn", "fr_Latn_FR"),
        ] {
            let selected = locale(input).select(&choices).unwrap();
            assert_eq!(selected.render(), expected.as_bytes());
        }
    }
}
