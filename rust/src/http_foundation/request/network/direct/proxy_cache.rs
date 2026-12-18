use super::{authority, boolean, integer, port_number, request_header, secure};
use crate::http_foundation::request::request_headers;
use crate::registry::copy;
use crate::values::declared_field;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::net::Ipv4Addr;

unsafe extern "C" {
    fn symfony_zend_recent_ip(key: *const u8, length: usize, previous: u32) -> i32;
}

// Only reuse a decision already made by IpUtils for this address and rule.
// Multiple ranges, mapped IPv6 and every LRU change use the original calls.
pub(super) fn trusted(parameters: &ZendHashTable, rules: &ZendHashTable) -> Option<bool> {
    if rules.len() != 1 {
        return None;
    }
    let ip = parameters
        .get("REMOTE_ADDR")?
        .dereference()
        .zend_str()?
        .as_bytes();
    recent_ip(ip, rules, 0)
}

fn recent_ip(ip: &[u8], rules: &ZendHashTable, previous: u32) -> Option<bool> {
    let rule = rules.get_index(0)?.dereference().zend_str()?.as_bytes();
    if ip.len() > 15 || rule.len() > 32 || !ip.iter().all(|c| c.is_ascii_digit() || *c == b'.') {
        return None;
    }
    let mut key = [0; 15 + 1 + 32 + 3];
    let len = ip.len() + 1 + rule.len() + 3;
    key[..ip.len()].copy_from_slice(ip);
    key[ip.len()] = b'-';
    key[ip.len() + 1..len - 3].copy_from_slice(rule);
    key[len - 3..len].copy_from_slice(b"-v4");
    // SAFETY: The initialized key stays live through the synchronous
    // comparison. Zend returns a scalar and retains no pointer.
    match unsafe { symfony_zend_recent_ip(key.as_ptr(), len, previous) } {
        0 => Some(false),
        1 => Some(true),
        _ => None,
    }
}

// A single plain Forwarded element. Quoted host:port is supported. Preserve
// the full HeaderUtils grammar for escapes, duplicates and chains.
#[derive(Default)]
struct Forwarded<'a> {
    host: Option<&'a str>,
    proto: Option<&'a str>,
    client: Option<&'a str>,
}

impl<'a> Forwarded<'a> {
    fn parse(raw: &'a str) -> Option<Self> {
        if raw.len() > 512 || !super::prepare::ordinary_pcre() {
            return None;
        }
        let mut result = Self::default();
        for pair in raw.split(';') {
            let (name, value) = pair.trim_matches(' ').split_once('=')?;
            let value = match value.strip_prefix('"') {
                Some(rest) => rest.strip_suffix('"')?,
                None => value,
            };
            if value.is_empty()
                || !value
                    .bytes()
                    .all(|c| c.is_ascii_alphanumeric() || b".-_:[]".contains(&c))
            {
                return None;
            }
            let slot = match name {
                "host" => &mut result.host,
                "proto" => &mut result.proto,
                "for" => &mut result.client,
                _ => return None,
            };
            if slot.replace(value).is_some() {
                return None;
            }
        }
        Some(result)
    }
}

struct Proxy<'a> {
    request: &'a Zval,
    server: &'a ZendHashTable,
    rules: &'a ZendHashTable,
    values: Zval,
    changed: bool,
    mask: i64,
    forwarded: &'a str,
}

fn header<'a>(request: &'a Zval, name: &'static str) -> Option<&'a str> {
    match request_header(request, name)? {
        Some(value) if !value.is_null() => value.str(),
        _ if request_headers(request)?.get(name).is_none() => Some(""),
        _ => None,
    }
}

impl Proxy<'_> {
    fn forwarded_field(&self, kind: i64) -> Option<Option<&str>> {
        let parsed = Forwarded::parse(self.forwarded)?;
        Some(match kind {
            2 => parsed.client,
            4 => parsed.host,
            8 => parsed.proto,
            16 => match parsed.host {
                Some(host) if !host.ends_with(']') => Some(host.rsplit_once(':')?.1),
                Some(_) => return None,
                None => None,
            },
            _ => return None,
        })
    }

    fn initial(&self, kind: i64, name: &'static str, field: &str) -> Option<Zval> {
        let headers = request_headers(self.request)?;
        let explicit = self.mask & kind != 0 && headers.get(name).is_some();
        let forwarded = self.mask & 1 != 0 && headers.get("forwarded").is_some();
        let mut list = Zval::new_array();
        let value = match (explicit, forwarded) {
            // Run Symfony's conflict resolution with all its state changes.
            (true, true) => return None,
            (true, false) if !field.contains(',') => {
                Some(field.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0b']))
            }
            (true, false) => return None,
            (false, true) => self.forwarded_field(kind)?,
            (false, false) => None,
        };
        if let Some(value) = value {
            if kind == 2 {
                // For a single canonical client followed by the trusted peer,
                // both existing IpUtils hits must leave the LRU order intact.
                // All other chains use normalizeAndFilterClientIps().
                value.parse::<Ipv4Addr>().ok()?;
                recent_ip(value.as_bytes(), self.rules, 1)?;
            }
            let item = if kind == 16 {
                super::prepare::string(format!("0.0.0.0:{value}").as_bytes())
            } else {
                super::prepare::string(value.as_bytes())
            };
            crate::listener_array(&mut list).ok()?.push(item).ok()?;
        }
        Some(list)
    }

    // The global mask and Forwarded text participate in every key. Build
    // missing entries on a copy, then publish only after complete success.
    fn list(&mut self, kind: i64, name: &'static str, address: &str) -> Option<Zval> {
        let field = if self.mask & kind != 0 {
            header(self.request, name)?
        } else {
            ""
        };
        let key = format!("{kind}\0{field}\0{address}\0{}", self.forwarded);
        if let Some(hit) = self.values.array()?.get(key.as_str()) {
            return hit.is_array().then(|| copy(hit));
        }
        let value = self.initial(kind, name, field)?;
        // Preserve Zend's refcount flags when separating the immutable
        // default array, otherwise a later clone could share live writes.
        crate::listener_array(&mut self.values)
            .ok()?
            .insert(key.as_str(), copy(&value))
            .ok()?;
        self.changed = true;
        Some(value)
    }

    fn first(&mut self, kind: i64, name: &'static str) -> Option<Option<Zval>> {
        let list = self.list(kind, name, "")?;
        let items = list.array()?;
        if items.is_empty() {
            return Some(None);
        }
        let value = items.get_index(0)?.dereference();
        value.is_string().then(|| Some(copy(value)))
    }

    fn secure(&mut self) -> Option<bool> {
        if let Some(proto) = self.first(8, "x-forwarded-proto")? {
            let text = proto.zend_str()?.as_bytes();
            return Some(
                text.eq_ignore_ascii_case(b"https")
                    || text.eq_ignore_ascii_case(b"on")
                    || text.eq_ignore_ascii_case(b"ssl")
                    || text == b"1",
            );
        }
        secure(self.server)
    }

    fn host(&mut self) -> Option<Zval> {
        if let Some(host) = self.first(4, "x-forwarded-host")? {
            return Some(host);
        }
        request_header(self.request, "host")?.map(copy)
    }

    fn port(&mut self) -> Option<i32> {
        let host = match self.first(16, "x-forwarded-port")? {
            Some(port) => port,
            None => self.host()?,
        };
        if !host.coerce_to_bool() {
            return None;
        }
        port_number(host.zend_str()?.as_bytes(), || self.secure())
    }

    fn clients(&mut self, only_first: bool) -> Option<Zval> {
        let address = self.server.get("REMOTE_ADDR")?.dereference().str()?;
        let values = self.list(2, "x-forwarded-for", address)?;
        let first = values.array()?.get_index(0)?.dereference();
        if !first.is_string() && !first.is_null() {
            return None;
        }
        Some(if only_first { copy(first) } else { values })
    }
}

pub(super) fn read(
    request: &Zval,
    server: &ZendHashTable,
    key: &[u8],
    rules: &ZendHashTable,
    mask: i64,
    unrestricted: bool,
    updated: &mut Zval,
) -> Option<Zval> {
    if key == b"trusted" {
        return Some(boolean(true));
    }
    let mut proxy = Proxy {
        request,
        server,
        mask,
        rules,
        changed: false,
        values: copy(declared_field(
            request,
            r"Symfony\Component\HttpFoundation\Request",
            "trustedValuesCache",
        )?),
        forwarded: header(request, "forwarded")?,
    };
    let value = match key {
        b"secure" => boolean(proxy.secure()?),
        b"scheme" => super::prepare::string(if proxy.secure()? { b"https" } else { b"http" }),
        b"client" | b"clients" => proxy.clients(key == b"client")?,
        b"port" => integer(proxy.port()?),
        b"host" if unrestricted => authority(&proxy.host()?, key, false, None)?,
        b"httpHost" | b"origin" if unrestricted => {
            let secure = proxy.secure()?;
            let port = proxy.port()?;
            authority(&proxy.host()?, key, secure, Some(port))?
        }
        _ => return None,
    };
    if proxy.changed {
        *updated = proxy.values;
    }
    Some(value)
}
