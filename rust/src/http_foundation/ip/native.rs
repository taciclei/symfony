//! Check one plain subnet without calling PHP. The caller falls back to the
//! scoped callbacks for any other value, before the cache has changed.
use std::net::{Ipv4Addr, Ipv6Addr};

use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::zend_class_entry;
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::ExecutorGlobals;

use super::subnet::{prefix, split};
use crate::values::builtin_function;

unsafe extern "C" {
    fn symfony_zend_ip_cache() -> *mut Zval;
    fn zend_class_init_statics(class: *mut zend_class_entry);
}

#[derive(Clone, Copy)]
pub(super) enum Host {
    V4(u32),
    V6(u128),
}

impl Host {
    // Rust accepts no spelling that PHP's filter rejects. An address it
    // cannot read still reaches filter_var() and ip2long() or inet_pton().
    pub(super) fn v4(address: &[u8]) -> Option<Self> {
        Some(Self::V4(parse4(address)?))
    }

    pub(super) fn v6(address: &[u8]) -> Option<Self> {
        Some(Self::V6(parse6(address)?))
    }

    // The callbacks resolve these names in the IpUtils namespace.
    pub(super) fn codecs(self) -> bool {
        builtin_function(r"symfony\component\httpfoundation\filter_var", "filter_var")
            && match self {
                Self::V4(_) => {
                    builtin_function(r"symfony\component\httpfoundation\ip2long", "ip2long")
                }
                Self::V6(_) => {
                    builtin_function(r"symfony\component\httpfoundation\inet_pton", "inet_pton")
                        && builtin_function(r"symfony\component\httpfoundation\unpack", "unpack")
                        && builtin_function(
                            r"symfony\component\httpfoundation\extension_loaded",
                            "extension_loaded",
                        )
                }
            }
    }

    fn suffix(self) -> &'static [u8] {
        match self {
            Self::V4(_) => b"-v4",
            Self::V6(_) => b"-v6",
        }
    }

    // None delegates an unusual spelling, including a null byte.
    fn matches(self, range: &[u8]) -> Option<bool> {
        let (address, mask) = split(range);
        if !address
            .iter()
            .all(|byte| byte.is_ascii_hexdigit() || matches!(byte, b'.' | b':'))
        {
            return None;
        }
        let colon = address.contains(&b':');
        match self {
            Self::V4(host) => {
                if colon {
                    return Some(false);
                }
                let network = parse4(address)?;
                let length = match mask {
                    None => 32,
                    Some(mask) => match prefix(mask, 32) {
                        Some(length) => length,
                        None => return Some(false),
                    },
                };
                Some(same(host.into(), network.into(), 32, length))
            }
            Self::V6(host) => {
                if !colon {
                    return Some(false);
                }
                let network = parse6(address)?;
                let length = match mask {
                    None => 128,
                    Some(b"0") => return Some(true),
                    Some(mask) => match prefix(mask, 128).filter(|length| *length > 0) {
                        Some(length) => length,
                        None => return Some(false),
                    },
                };
                Some(same(host, network, 128, length))
            }
        }
    }
}

fn parse4(address: &[u8]) -> Option<u32> {
    let address: Ipv4Addr = std::str::from_utf8(address).ok()?.parse().ok()?;
    Some(address.into())
}

fn parse6(address: &[u8]) -> Option<u128> {
    let address: Ipv6Addr = std::str::from_utf8(address).ok()?.parse().ok()?;
    Some(address.into())
}

fn same(left: u128, right: u128, width: u16, length: u16) -> bool {
    length == 0 || (left ^ right) >> (width - length) == 0
}

// IpUtils moves a hit to the end of its cache and prunes only above 1,000
// entries. Leave pruning, references and other stored values to PHP.
pub(super) fn check(host: Host, request: &[u8], range: &Zval) -> Option<bool> {
    let range = range.dereference().zend_str()?.as_bytes();
    // SAFETY: Zend returns the live static property of the loaded class, or
    // null. No PHP code can run before this function returns.
    let slot = unsafe { symfony_zend_ip_cache().as_mut()? };
    if !slot.is_array() {
        return None;
    }
    let mut key = Vec::with_capacity(request.len() + range.len() + 4);
    key.extend_from_slice(request);
    key.push(b'-');
    key.extend_from_slice(range);
    key.extend_from_slice(host.suffix());
    let key = ZendStr::new(&key, false);
    let (stored, count) = {
        let cache = slot.array()?;
        (
            cache
                .get(&*key)
                .map(|value| value.is_bool().then(|| value.is_true())),
            cache.len(),
        )
    };
    let result = match stored {
        Some(value) => value?,
        None if count > 1000 => return None,
        None => host.matches(range)?,
    };
    // Zend separates a shared array before the write.
    let cache = crate::listener_array(slot).ok()?;
    if stored.is_some() {
        cache.remove(&*key);
    }
    cache.insert(&*key, result).ok()?;
    Some(result)
}

// checkIp() and the methods it calls resolve these in their namespace.
macro_rules! standard {
    ($($name:literal)*) => {
        true $(&& builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name))*
    };
}

fn check4_functions() -> bool {
    standard!("filter_var" "str_contains" "explode" "ctype_digit" "ip2long" "substr_compare")
}

// The table of static properties is created at its first use in a request.
fn cache() -> Option<&'static mut Zval> {
    // SAFETY: Zend returns the live static property of the loaded class.
    unsafe { symfony_zend_ip_cache().as_mut() }.or_else(|| {
        let globals = ExecutorGlobals::get();
        let class = globals
            .class_table()?
            .get(r"symfony\component\httpfoundation\iputils")?;
        // SAFETY: The class table owns this entry. The default is a literal.
        unsafe {
            zend_class_init_statics(class.ptr()?);
            symfony_zend_ip_cache().as_mut()
        }
    })
}

// No codec reads this text as an address, with or without a mask. Leading
// zeros and null bytes depend on the platform.
fn never(range: &[u8]) -> bool {
    let (address, _) = split(range);
    !address.iter().any(|byte| matches!(byte, 0 | b':'))
        && (address.iter().filter(|byte| **byte == b'.').count() != 3
            || !address
                .iter()
                .all(|byte| matches!(byte, b'0'..=b'9' | b'.')))
}

// Zend's codecs read leading zeros and null bytes differently on each
// platform. Find them, and other types, before any decision.
fn unusual(range: &Zval) -> bool {
    range.dereference().zend_str().is_none_or(|range| {
        let mut start = true;
        let range = range.as_bytes();
        range.iter().enumerate().any(|(index, byte)| {
            let zero =
                start && *byte == b'0' && range.get(index + 1).is_some_and(u8::is_ascii_digit);
            start = *byte == b'.';
            zero || *byte == 0
        })
    })
}

struct Plan<'a> {
    cached: &'a ZendHashTable,
    ranges: &'a Zval,
    steps: Vec<(ZBox<ZendStr>, bool)>,
    misses: usize,
    ipv6: bool,
}

impl Plan<'_> {
    // Read one cached decision or compute it, without any write.
    fn step(
        &mut self,
        request: &[u8],
        host: Option<Host>,
        range: &[u8],
        suffix: &[u8],
    ) -> Option<bool> {
        let mut buffer = [0; 128];
        let mut length = 0;
        for part in [request, b"-", range, suffix] {
            let end = length + part.len();
            buffer.get_mut(length..end)?.copy_from_slice(part);
            length = end;
        }
        let key = ZendStr::new(&buffer[..length], false);
        let matched = if let Some(value) = self.cached.get(ArrayKey::ZendString(&key)) {
            value.is_bool().then(|| value.is_true())?
        } else {
            self.misses += 1;
            if self.misses == 1
                && match self.ranges.array() {
                    Some(list) => list.iter().any(|(_, range)| unusual(range)),
                    None => unusual(self.ranges),
                }
            {
                return None;
            }
            let matched = match host {
                Some(host) if !never(range) => host.matches(range)?,
                None if !never(request) => return None,
                _ => false,
            };
            // Leave pruning to PHP.
            if self.cached.len() + self.misses > 1001 || self.misses == 1 && !check4_functions() {
                return None;
            }
            matched
        };
        self.steps.push((key, matched));
        Some(matched)
    }

    // Whether the cache already ends with these decisions, in this order.
    fn last(&self) -> bool {
        if self.steps.is_empty() {
            return true;
        }
        let used = self.cached.nNumUsed as usize;
        // SAFETY: A string key was found, so the table has nNumUsed buckets.
        let entries =
            unsafe { std::slice::from_raw_parts(self.cached.__bindgen_anon_1.arData, used) };
        let mut live = entries
            .iter()
            .rev()
            .filter(|entry| entry.val.get_type() != DataType::Undef);
        self.steps.iter().rev().all(|(key, _)| {
            live.next()
                // SAFETY: The table owns the key of each live bucket.
                .and_then(|entry| unsafe { entry.key.as_ref() })
                .is_some_and(|name| name.as_bytes() == key.as_bytes())
        })
    }

    fn range(
        &mut self,
        request: &[u8],
        host: Option<Host>,
        mapped: Option<Ipv4Addr>,
        range: &Zval,
    ) -> Option<bool> {
        let range = range.dereference().zend_str()?.as_bytes();
        if !self.ipv6 {
            return self.step(request, host, range, b"-v4");
        }
        Some(
            self.step(request, host, range, b"-v6")?
                || match mapped {
                    Some(address) if !range.contains(&b':') => self.step(
                        address.to_string().as_bytes(),
                        Some(Host::V4(address.into())),
                        range,
                        b"-v4",
                    )?,
                    _ => false,
                },
        )
    }
}

// Decide a whole checkIp() call. None leaves the cache untouched and lets
// PHP repeat the call, so every decision precedes the first write. PHP
// calls this only when its own codec supports IPv6.
#[php_function]
pub fn symfony_rust_ip_match(request: &Zval, ranges: &Zval) -> Option<bool> {
    let request = request.zend_str()?.as_bytes();
    let ipv6 = request.iter().filter(|byte| **byte == b':').count() > 1;
    if !standard!("substr_count") {
        return None;
    }
    let (host, mapped) = if ipv6 {
        let address = parse6(request)?;
        // The search for a mapped host uses these even on a cached decision.
        if !standard!("filter_var" "inet_pton" "substr" "inet_ntop" "str_contains" "unpack" "ceil")
        {
            return None;
        }
        let mapped = Ipv6Addr::from(address).to_ipv4_mapped();
        (Some(Host::V6(address)), mapped)
    } else {
        (Host::v4(request), None)
    };
    let slot = cache()?;
    if !slot.is_array() {
        return None;
    }
    let mut plan = Plan {
        cached: slot.array()?,
        ranges,
        steps: Vec::new(),
        misses: 0,
        ipv6,
    };
    let mut matched = false;
    if let Some(list) = ranges.array() {
        for (_, range) in list.iter() {
            matched = plan.range(request, host, mapped, range)?;
            if matched {
                break;
            }
        }
    } else {
        matched = plan.range(request, host, mapped, ranges)?;
    }
    let in_place = plan.misses == 0 && plan.last();
    let steps = plan.steps;
    if !in_place {
        let cache = crate::listener_array(slot).ok()?;
        for (key, matched) in steps {
            // The suffix keeps the key out of PHP's numeric conversion.
            let key = ArrayKey::ZendString(&key);
            if cache.get(key.clone()).is_some() {
                cache.remove(key.clone());
            }
            cache.insert(key, matched).ok()?;
        }
    }
    Some(matched)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_ip_match))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn v4(range: &str) -> Option<bool> {
        Host::v4(b"10.1.2.3").unwrap().matches(range.as_bytes())
    }

    fn v6(range: &str) -> Option<bool> {
        Host::v6(b"2001:db8::1").unwrap().matches(range.as_bytes())
    }

    #[test]
    fn text_that_no_codec_reads() {
        for range in ["", "/8", "localhost", "10.0.0/8", "10.0.0.x", " 10.0.0.1"] {
            assert!(never(range.as_bytes()), "{range:?}");
        }
        for range in ["10.0.0.1", "010.0.0.1/8", "10.0.0.1\0", "::1", "a:1"] {
            assert!(!never(range.as_bytes()), "{range:?}");
        }
    }

    #[test]
    fn ipv4_ranges_follow_the_php_mask_rules() {
        for range in [
            "10.1.2.3",
            "10.0.0.0/8",
            "10.1.2.2/31",
            "192.0.2.1/0",
            "192.0.2.1/00",
        ] {
            assert_eq!(v4(range), Some(true), "{range}");
        }
        for range in [
            "10.1.2.2",
            "11.0.0.0/8",
            "10.1.2.3/33",
            "10.1.2.3/",
            "10.1.2.3/+8",
            "::1",
            "::/0",
            "fc00::/7",
            "10.1.2.3/8/8",
        ] {
            assert_eq!(v4(range), Some(false), "{range}");
        }
    }

    #[test]
    fn ipv6_ranges_reject_every_zero_mask_except_a_single_digit() {
        for range in [
            "2001:db8::1",
            "2001:db8::/32",
            "ffff::/0",
            "2001:db8::1/0128",
        ] {
            assert_eq!(v6(range), Some(true), "{range}");
        }
        for range in [
            "2001:db8::2",
            "2001:db9::/32",
            "::/00",
            "::/129",
            "10.0.0.0/8",
            "10.0.0.0/0",
        ] {
            assert_eq!(v6(range), Some(false), "{range}");
        }
    }

    #[test]
    fn unusual_addresses_keep_the_php_codecs() {
        for range in [
            "",
            "/8",
            "10.0.0/8",
            "010.0.0.0/8",
            "host",
            "10.1.2.3\0",
            " 10.1.2.3",
        ] {
            assert_eq!(v4(range), None, "{range:?}");
        }
        for range in [":", "1:2/8", "fe80::1%en0", "::\0"] {
            assert_eq!(v6(range), None, "{range:?}");
        }
        assert!(Host::v4(b"1.2.3.4:80").is_none());
        assert!(Host::v6(b"1:2:3:4:5:6:7:8:9").is_none());
    }
}
