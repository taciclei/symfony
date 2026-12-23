use super::{authority, boolean, integer, port_number, request_header, secure};
use crate::http_foundation::ip::policy::{Checks, Family, valid};
use crate::http_foundation::request::request_headers;
use crate::registry::copy;
use crate::values::declared_field;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::borrow::Cow;

// None leaves an unusual address or rule to IpUtils.
pub(super) fn trusted(parameters: &ZendHashTable, rules: &ZendHashTable) -> Option<bool> {
    let address = match parameters.get("REMOTE_ADDR") {
        Some(address) => address.dereference().zend_str()?.as_bytes(),
        None => b"",
    };
    let mut checks = Checks::default();
    let result = checks.listed(address, rules.values(), Family::Any)?;
    checks.finish()?;
    Some(result)
}

// Request::normalizeAndFilterClientIps() for a peer that is already trusted.
// The caller has excluded local subrequests, which also trust 127.0.0.1.
fn clients<'a>(
    chain: &[&'a [u8]],
    peer: &'a [u8],
    rules: &'a ZendHashTable,
    checks: &mut Checks<'a>,
) -> Option<Vec<Vec<u8>>> {
    if chain.is_empty() {
        return Some(vec![]);
    }
    let mut accepted = vec![];
    let mut fallback = None;
    for &raw in chain.iter().chain([&peer]) {
        let address = if let Some(inner) = raw.strip_prefix(b"[") {
            // Without a closing bracket, PHP drops the final byte.
            let end = inner.iter().position(|&byte| byte == b']');
            &inner[..end.unwrap_or(inner.len().saturating_sub(1))]
        } else if raw.iter().skip(1).any(|&byte| byte == b'.')
            && !raw.starts_with(b".")
            && raw.iter().filter(|&&byte| byte == b':').count() == 1
        {
            &raw[..raw.iter().position(|&byte| byte == b':')?]
        } else {
            raw
        };
        if !valid(address) {
            continue;
        }
        if checks.listed(address, rules.values(), Family::Any)? {
            fallback.get_or_insert(address);
        } else {
            accepted.push(address.to_vec());
        }
    }
    accepted.reverse();
    if accepted.is_empty() {
        // The trusted peer always supplies this address.
        accepted.push(fallback?.to_vec());
    }
    Some(accepted)
}

// Plain Forwarded elements, one per proxy. Quoted host:port is supported.
// Preserve the full HeaderUtils grammar for escapes, duplicate parameters
// and parameters without a value.
#[derive(Default)]
struct Forwarded<'a> {
    host: Option<&'a str>,
    proto: Option<&'a str>,
    client: Option<&'a str>,
    by: Option<&'a str>,
}

impl<'a> Forwarded<'a> {
    fn parse(raw: &'a str) -> Option<Vec<Self>> {
        if raw.len() > 512 || !super::prepare::ordinary_pcre() {
            return None;
        }
        raw.split(',').map(Self::element).collect()
    }

    fn element(raw: &'a str) -> Option<Self> {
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
            // HeaderUtils::combine() lowercases the names.
            let slot = match name.to_ascii_lowercase().as_str() {
                "host" => &mut result.host,
                "proto" => &mut result.proto,
                "for" => &mut result.client,
                "by" => &mut result.by,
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
    fn forwarded_values(&mut self, kind: i64) -> Option<Vec<Cow<'_, [u8]>>> {
        if self.mask & 1 == 0 || request_headers(self.request)?.get("forwarded").is_none() {
            return Some(vec![]);
        }
        let mut values = vec![];
        for element in Forwarded::parse(self.forwarded)? {
            let field = match kind {
                2 => element.client,
                4 | 16 => element.host,
                8 => element.proto,
                // Forwarded has no parameter for a path prefix.
                _ => None,
            };
            let Some(field) = field else { continue };
            values.push(if kind != 16 {
                Cow::Borrowed(field.as_bytes())
            } else if let Some(port) = field.rfind(':').filter(|_| !field.ends_with(']')) {
                format!("0.0.0.0{}", &field[port..]).into_bytes().into()
            } else if self.secure()? {
                Cow::Borrowed(&b"0.0.0.0:443"[..])
            } else {
                Cow::Borrowed(&b"0.0.0.0:80"[..])
            });
        }
        Some(values)
    }

    fn explicit_values(&self, kind: i64, name: &'static str, field: &str) -> Option<Vec<Vec<u8>>> {
        if self.mask & kind == 0 || request_headers(self.request)?.get(name).is_none() {
            return Some(vec![]);
        }
        let prefix: &[u8] = if kind == 16 { b"0.0.0.0:" } else { b"" };
        Some(
            field
                .split(',')
                .map(|item| {
                    let item = item.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0b']);
                    [prefix, item.as_bytes()].concat()
                })
                .collect(),
        )
    }

    fn initial(
        &mut self,
        kind: i64,
        name: &'static str,
        field: &str,
        address: &str,
    ) -> Option<Zval> {
        let rules = self.rules;
        let explicit = self.explicit_values(kind, name, field)?;
        let forwarded = self.forwarded_values(kind)?;
        let (explicit, forwarded) = if kind == 2 {
            let mut checks = Checks::default();
            let mut filter =
                |chain: Vec<_>| clients(&chain, address.as_bytes(), rules, &mut checks);
            let filtered = (
                filter(explicit.iter().map(Vec::as_slice).collect())?,
                filter(forwarded.iter().map(AsRef::as_ref).collect())?,
            );
            checks.finish()?;
            filtered
        } else {
            (
                explicit,
                forwarded.into_iter().map(Cow::into_owned).collect(),
            )
        };
        // Run Symfony's conflict resolution with all its state changes.
        if !explicit.is_empty() && !forwarded.is_empty() && explicit != forwarded {
            return None;
        }
        let mut list = Zval::new_array();
        for value in if explicit.is_empty() {
            forwarded
        } else {
            explicit
        } {
            crate::listener_array(&mut list)
                .ok()?
                .push(super::prepare::string(&value))
                .ok()?;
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
        let value = self.initial(kind, name, field, address)?;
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
        let peer = self.server.get("REMOTE_ADDR")?.dereference();
        let mut values = self.list(2, "x-forwarded-for", peer.str()?)?;
        if values.array()?.is_empty() {
            // No trusted header names a client.
            crate::listener_array(&mut values)
                .ok()?
                .push(copy(peer))
                .ok()?;
        }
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
        b"prefix" => {
            // PHP validates a prefix. Only report that there is none.
            let list = proxy.list(32, "x-forwarded-prefix", "")?;
            list.array()?.is_empty().then(|| boolean(false))?
        }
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
