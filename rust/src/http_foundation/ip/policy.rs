use crate::values::{builtin_function, visit_back};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::net::{Ipv4Addr, Ipv6Addr};

unsafe extern "C" {
    fn symfony_zend_ip_cache() -> *mut Zval;
    static symfony_zend_ipv6: bool;
}

// Containment is a pure function of an address and a rule. None means that
// PHP must decide: a rule that needs a conversion, or a spelling whose
// outcome depends on the C library.
//
// Rust accepts the same textual addresses as FILTER_VALIDATE_IP: four decimal
// bytes without leading zeros, or RFC 4291 groups without a zone.
fn parse4(raw: &[u8]) -> Option<u32> {
    let address: Ipv4Addr = std::str::from_utf8(raw).ok()?.parse().ok()?;
    Some(address.to_bits())
}

fn parse6(raw: &[u8]) -> Option<u128> {
    let address: Ipv6Addr = std::str::from_utf8(raw).ok()?.parse().ok()?;
    Some(address.to_bits())
}

// The value of ctype_digit() followed by an integer cast, within the limit.
fn prefix(value: &[u8], limit: u32) -> Option<u32> {
    if value.is_empty() || !value.iter().all(u8::is_ascii_digit) {
        return None;
    }
    let length = value.iter().fold(0, |length, digit| {
        (length * 10 + u32::from(digit - b'0')).min(limit + 1)
    });
    (length <= limit).then_some(length)
}

fn split(rule: &[u8]) -> (&[u8], Option<&[u8]>) {
    match rule.iter().position(|&byte| byte == b'/') {
        Some(index) => (&rule[..index], Some(&rule[index + 1..])),
        None => (rule, None),
    }
}

fn contains4(address: Option<u32>, rule: &[u8]) -> Option<bool> {
    let Some(address) = address else {
        return Some(false);
    };
    let (network, mask) = split(rule);
    let length = match mask {
        None => 32,
        // Only the exact spelling "0" validates the network with the filter.
        Some(b"0") => return Some(parse4(network).is_some()),
        Some(mask) => match prefix(mask, 32) {
            Some(length) => length,
            None => return Some(false),
        },
    };
    let Some(network) = parse4(network) else {
        // ip2long() follows the C library, which stops at a null byte and
        // accepts leading zeros on some platforms.
        let numeric = network
            .iter()
            .all(|&byte| matches!(byte, b'0'..=b'9' | b'.'));
        return (network.is_empty() || !numeric && !network.contains(&0)).then_some(false);
    };
    // A shift by the full width denotes a zero length prefix.
    Some((address ^ network).checked_shr(32 - length).unwrap_or(0) == 0)
}

fn contains6(address: Option<u128>, rule: &[u8]) -> bool {
    let Some(address) = address else {
        return false;
    };
    let (network, mask) = split(rule);
    let Some(network) = parse6(network) else {
        return false;
    };
    let length = match mask {
        None => 128,
        // Only the exact spelling "0" selects every IPv6 address.
        Some(b"0") => return true,
        Some(mask) => match prefix(mask, 128) {
            None | Some(0) => return false,
            Some(length) => length,
        },
    };
    (address ^ network) >> (128 - length) == 0
}

pub(crate) fn valid(raw: &[u8]) -> bool {
    parse4(raw).is_some() || parse6(raw).is_some()
}

// Any namespaced replacement keeps the complete PHP implementation. A
// polyfill may provide the ctype function.
#[unsafe(no_mangle)]
extern "C" fn symfony_ip_builtins() -> bool {
    macro_rules! standard {
        ($($name:literal)*) => {
            $(builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name))&&*
        };
    }
    standard!("filter_var" "inet_pton" "inet_ntop" "ip2long" "unpack" "substr" "substr_count"
        "substr_compare" "str_contains" "explode" "ceil")
        && !crate::values::function_exists(r"symfony\component\httpfoundation\ctype_digit")
}

#[derive(Clone, Copy, PartialEq)]
pub(crate) enum Family {
    Any,
    V4,
    V6,
}

// One visit to an entry of IpUtils::$checkedIps.
struct Visit<'a> {
    address: Address<'a>,
    rule: &'a [u8],
    suffix: &'static [u8; 3],
    result: bool,
}

#[derive(Clone, Copy)]
enum Address<'a> {
    Given(&'a [u8]),
    // The host embedded in an IPv4-mapped address, as inet_ntop() spells it.
    Mapped([u8; 15], usize),
}

impl Visit<'_> {
    fn address(&self) -> &[u8] {
        match &self.address {
            Address::Given(raw) => raw,
            Address::Mapped(text, length) => &text[..*length],
        }
    }

    fn is_key(&self, key: &[u8]) -> bool {
        let address = self.address();
        key.len() == address.len() + 1 + self.rule.len() + 3
            && key.starts_with(address)
            && key[address.len()] == b'-'
            && key[address.len() + 1..].starts_with(self.rule)
            && key.ends_with(self.suffix)
    }

    fn write_key(&self, key: &mut Vec<u8>) {
        key.clear();
        for part in [self.address(), b"-", self.rule, self.suffix] {
            key.extend_from_slice(part);
        }
    }
}

// The decisions of consecutive IpUtils calls, collected without touching its
// cache. finish() then applies the same LRU changes as these calls.
//
// Every visit moves its entry to the end, so the final order only depends on
// the last visit of each entry. PHP can repeat a declined sequence from its
// start and reach the state it would have reached alone.
#[derive(Default)]
pub(crate) struct Checks<'a>(Vec<Visit<'a>>);

impl<'a> Checks<'a> {
    fn visit(
        &mut self,
        address: Address<'a>,
        rule: &'a [u8],
        suffix: &'static [u8; 3],
        result: bool,
    ) -> bool {
        self.0.push(Visit {
            address,
            rule,
            suffix,
            result,
        });
        result
    }

    // IpUtils::checkIp(), or a single checkIp4() or checkIp6() call.
    pub(crate) fn listed(
        &mut self,
        raw: &'a [u8],
        rules: impl IntoIterator<Item = &'a Zval>,
        family: Family,
    ) -> Option<bool> {
        let given = Address::Given(raw);
        // The protocol comes from the number of colons, before any validation.
        if family == Family::V4
            || family == Family::Any && raw.iter().filter(|&&byte| byte == b':').count() <= 1
        {
            let address = parse4(raw);
            for rule in rules {
                let rule = rule.dereference().zend_str()?.as_bytes();
                if self.visit(given, rule, b"-v4", contains4(address, rule)?) {
                    return Some(true);
                }
            }
            return Some(false);
        }
        // SAFETY: Reads a compile-time option of PHP.
        if !unsafe { symfony_zend_ipv6 } {
            return None;
        }
        let address = parse6(raw);
        // An IPv4-mapped address is also checked as the host it embeds.
        let mapped = address
            .filter(|bits| family == Family::Any && bits >> 32 == 0xffff)
            .map(|bits| {
                let text = Ipv4Addr::from_bits(bits as u32).to_string();
                let mut buffer = [0; 15];
                buffer[..text.len()].copy_from_slice(text.as_bytes());
                (bits as u32, Address::Mapped(buffer, text.len()))
            });
        for rule in rules {
            let rule = rule.dereference().zend_str()?.as_bytes();
            if self.visit(given, rule, b"-v6", contains6(address, rule)) {
                return Some(true);
            }
            if let Some((bits, host)) = mapped
                && !rule.contains(&b':')
                && self.visit(host, rule, b"-v4", contains4(Some(bits), rule)?)
            {
                return Some(true);
            }
        }
        Some(false)
    }

    pub(crate) fn finish(self) -> Option<()> {
        if self.0.is_empty() {
            return Some(());
        }
        // SAFETY: Zend returns the live static property of IpUtils. No PHP code
        // runs before this function returns, so the slot stays exclusive.
        let slot = unsafe { symfony_zend_ip_cache().as_mut() }?;
        if self.is_recent(slot.array()?) {
            return Some(());
        }
        let mut key = Vec::with_capacity(64);
        for visit in &self.0 {
            visit.write_key(&mut key);
            let key = ZendStr::new(&key, false);
            let cache = slot.array()?;
            match cache.get(&*key) {
                // Another value or a reference keeps PHP's own semantics.
                Some(value) if value.bool() != Some(visit.result) => return None,
                Some(_) => {}
                None if cache.len() > 1000 => prune(slot)?,
                None => {}
            }
            let cache = crate::listener_array(slot).ok()?;
            cache.remove(&*key);
            cache.insert(&*key, visit.result).ok()?;
        }
        Some(())
    }

    // The entries can stay in place when the cache already ends with them.
    fn is_recent(&self, cache: &ZendHashTable) -> bool {
        let mut expected = self.0.iter().rev().peekable();
        visit_back(cache, |entry| {
            expected
                .next_if(|visit| {
                    entry.key.is_some_and(|key| visit.is_key(key.as_bytes()))
                        && entry.value.bool() == Some(visit.result)
                })
                .is_some()
                && expected.peek().is_some()
        });
        expected.peek().is_none()
    }
}

// IpUtils drops its oldest 500 entries before it stores another one. Leave
// any value with a destructor or a reference to PHP.
#[cold]
fn prune(slot: &mut Zval) -> Option<()> {
    if !slot.array()?.values().all(Zval::is_bool) {
        return None;
    }
    let kept = super::super::headers::builtin(
        "array_slice",
        vec![&slot.shallow_clone(), &500_i64, &Zval::null(), &true],
    )
    .ok()?;
    *slot = kept;
    Some(())
}

// Returns null when PHP has to run the check. Family 4 or 6 selects the
// corresponding method, 0 follows the spelling of the address.
#[php_function]
pub fn symfony_rust_ip_match(request: &Zval, ranges: &Zval, family: i64) -> Option<bool> {
    let raw = request.dereference().zend_str()?.as_bytes();
    let ranges = ranges.dereference();
    let family = match family {
        0 => Family::Any,
        4 => Family::V4,
        6 => Family::V6,
        _ => return None,
    };
    let mut checks = Checks::default();
    let result = match ranges.array() {
        Some(rules) => checks.listed(raw, rules.values(), family)?,
        None => checks.listed(raw, [ranges], family)?,
    };
    checks.finish()?;
    Some(result)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_ip_match))
}

#[cfg(test)]
mod tests {
    use super::{contains4, contains6, parse4, parse6, prefix, valid};

    #[test]
    fn masks_follow_ctype_digit_and_the_integer_cast() {
        for (mask, expected) in [
            (&b"0"[..], Some(0)),
            (b"000", Some(0)),
            (b"00032", Some(32)),
            (b"33", None),
            (b"", None),
            (b"+1", None),
            (b"1e1", None),
            (b" 1", None),
            (b"1\0", None),
            (b"99999999999999999999999999", None),
            (b"99999999999999999999999999x", None),
        ] {
            assert_eq!(prefix(mask, 32), expected);
        }
    }

    #[test]
    fn zero_length_prefixes_differ_between_protocols() {
        let v4 = parse4(b"192.0.2.1");
        assert_eq!(contains4(v4, b"10.0.0.1/0"), Some(true));
        assert_eq!(contains4(v4, b"10.0.0.1/00"), Some(true));
        assert_eq!(contains4(v4, b"bad/0"), Some(false));
        let v6 = parse6(b"2001:db8::1");
        assert!(contains6(v6, b"::1/0"));
        assert!(!contains6(v6, b"::1/00"));
        assert!(contains6(v6, b"2001:db8::/032"));
        assert!(!contains6(v6, b"2001:db8::/129"));
        assert!(contains6(v6, b"2001:db8::1"));
    }

    #[test]
    fn unusual_spellings_leave_the_c_library_decision_to_php() {
        let address = parse4(b"10.0.0.1");
        assert_eq!(contains4(address, b"10.0.0.1\0x"), None);
        assert_eq!(contains4(address, b"10.0.0.1/8\0"), Some(false));
        assert_eq!(contains4(address, b"010.0.0.1/8"), None);
        assert_eq!(contains4(address, b"010.0.0.1/0"), Some(false));
        assert_eq!(contains4(address, b"fc00::/7"), Some(false));
        assert_eq!(contains4(None, b"10.0.0.1\0x"), Some(false));
    }

    #[test]
    fn only_strict_addresses_are_valid() {
        for raw in [
            &b""[..],
            b"127.1",
            b"010.0.0.1",
            b"0x7f.0.0.1",
            b" 1.2.3.4",
            b"1.2.3.4\n",
            b"1.2.3.256",
            b"fe80::1%eth0",
            b"[::1]",
            b":::1",
            b"1:2:3:4:5:6:7:8:9",
            b"::ffff:1.2.3.04",
        ] {
            assert!(!valid(raw), "{raw:?}");
        }
        assert!(valid(b"0.0.0.0") && valid(b"::") && valid(b"1:2:3:4:5:6:7::"));
    }
}
