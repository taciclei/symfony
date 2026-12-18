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
