//! Check one plain subnet without calling PHP. The caller falls back to the
//! scoped callbacks for any other value, before the cache has changed.
use std::net::{Ipv4Addr, Ipv6Addr};

use ext_php_rs::types::{ZendStr, Zval};

use super::subnet::{prefix, split};
use crate::values::builtin_function;

unsafe extern "C" {
    fn symfony_zend_ip_cache() -> *mut Zval;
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
