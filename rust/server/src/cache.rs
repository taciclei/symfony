//! A shared response cache. It stores only what the application explicitly
//! marks as shareable, so an unmarked page can never reach another user.

use std::collections::{BTreeMap, HashMap};
use std::sync::Mutex;
use std::time::{Duration, Instant};

use hyper::body::Bytes;
use hyper::header::{self, HeaderMap, HeaderName, HeaderValue};
use hyper::{Method, StatusCode, Uri};
use tokio::sync::watch;

#[derive(Clone)]
pub struct Stored {
    pub status: StatusCode,
    pub headers: HeaderMap,
    pub body: Bytes,
    vary: Vec<(HeaderName, Vec<HeaderValue>)>,
    created: Instant,
    age: Duration,
    lifetime: Duration,
    while_revalidate: Duration,
    if_error: Duration,
    // Open while a request replaces this expired page.
    pending: Option<watch::Receiver<bool>>,
    sequence: u64,
}

/// What to do with an expired page.
pub enum Turn {
    /// Replace the page. Send true if the application fails.
    Lead(watch::Sender<bool>),
    /// Another request already replaces it.
    Wait(watch::Receiver<bool>),
}

impl Stored {
    pub fn age(&self) -> Duration {
        self.age + self.created.elapsed()
    }

    /// The application accepts this copy during its replacement.
    pub fn while_revalidate(&self) -> bool {
        self.age() < self.lifetime.saturating_add(self.while_revalidate)
    }

    /// The application accepts this copy instead of an error.
    pub fn if_error(&self) -> bool {
        self.age() < self.lifetime.saturating_add(self.if_error)
    }

    fn is_pending(&self) -> bool {
        let open = |v: &watch::Receiver<bool>| v.has_changed().is_ok_and(|changed| !changed);
        self.pending.as_ref().is_some_and(open)
    }

    fn matches(&self, request: &HeaderMap) -> bool {
        self.vary.iter().all(|(n, v)| *v == selected(request, n))
    }

    fn size(&self) -> usize {
        let headers =
            |(name, value): (&HeaderName, &HeaderValue)| name.as_str().len() + value.len();
        512 + self.body.len() + self.headers.iter().map(headers).sum::<usize>()
    }
}

#[derive(Default)]
struct Entries {
    pages: HashMap<Vec<u8>, Vec<Stored>>,
    // Insertion order, for eviction.
    order: BTreeMap<u64, Vec<u8>>,
    size: usize,
    next: u64,
}

pub struct Cache {
    entries: Mutex<Entries>,
    limit: usize,
}

/// Split Cache-Control on commas outside quotes.
fn directives(headers: &HeaderMap) -> Vec<(String, Option<String>)> {
    let mut result = Vec::new();
    for value in headers.get_all(header::CACHE_CONTROL) {
        let mut quoted = false;
        for part in String::from_utf8_lossy(value.as_bytes()).split(|c| {
            quoted ^= c == '"';
            c == ',' && !quoted
        }) {
            let (name, value) = match part.split_once('=') {
                Some((name, value)) => (name, Some(value.trim().trim_matches('"').to_owned())),
                None => (part, None),
            };
            result.push((name.trim().to_ascii_lowercase(), value));
        }
    }
    result
}

/// None unless the response opts in with "public" or "s-maxage".
fn lifetime(headers: &HeaderMap) -> Option<Duration> {
    let list = directives(headers);
    let has = |name: &str| list.iter().any(|(n, _)| n == name);
    if has("private") || has("no-store") || has("no-cache") {
        return None;
    }
    // An invalid or repeated value must not extend the lifetime.
    let seconds = |name: &str| -> Option<Option<u64>> {
        let mut values = list.iter().filter(|(n, _)| n == name);
        let value = values.next()?.1.as_ref().and_then(|v| v.parse().ok());
        Some(value.filter(|_| values.next().is_none()))
    };
    let seconds = match (seconds("s-maxage"), has("public")) {
        (Some(value), _) => value?,
        (None, true) => seconds("max-age")??,
        (None, false) => return None,
    };
    (seconds > 0).then(|| Duration::from_secs(seconds.min(31_536_000)))
}

/// How long an expired page may still be used, during its replacement and on
/// an error. Only an explicit permission counts.
fn grace(headers: &HeaderMap) -> (Duration, Duration) {
    let list = directives(headers);
    if list
        .iter()
        .any(|(n, _)| n == "must-revalidate" || n == "proxy-revalidate")
    {
        return Default::default();
    }
    let seconds = |name: &str| {
        let mut values = list.iter().filter(|(n, _)| n == name);
        let value = values.next().and_then(|(_, v)| v.as_ref()?.parse().ok());
        let value = value.filter(|_| values.next().is_none()).unwrap_or(0);
        Duration::from_secs(value.min(31_536_000))
    };
    (seconds("stale-while-revalidate"), seconds("stale-if-error"))
}

/// Everything that can change the generated URLs is part of the key.
pub fn key(uri: &Uri, headers: &HeaderMap) -> Vec<u8> {
    let mut key = uri
        .path_and_query()
        .map_or("/", |v| v.as_str())
        .as_bytes()
        .to_vec();
    let mut add = |name: &str| {
        for value in headers.get_all(name) {
            key.push(0);
            key.extend_from_slice(name.as_bytes());
            key.push(b':');
            key.extend_from_slice(value.as_bytes());
        }
    };
    for name in [
        "host",
        "forwarded",
        "x-forwarded-host",
        "x-forwarded-port",
        "x-forwarded-prefix",
        "x-forwarded-proto",
    ] {
        add(name);
    }
    key
}

pub fn readable(method: &Method, headers: &HeaderMap) -> bool {
    matches!(*method, Method::GET | Method::HEAD)
        && !headers.contains_key(header::AUTHORIZATION)
        && !headers.contains_key(header::RANGE)
}

fn selected(headers: &HeaderMap, name: &HeaderName) -> Vec<HeaderValue> {
    headers.get_all(name).iter().cloned().collect()
}

impl Cache {
    pub fn new(limit: usize) -> Self {
        Self {
            entries: Mutex::default(),
            limit,
        }
    }

    fn entries(&self) -> std::sync::MutexGuard<'_, Entries> {
        self.entries.lock().unwrap_or_else(|e| e.into_inner())
    }

    pub fn get(&self, key: &[u8], request: &HeaderMap) -> Option<Stored> {
        let entries = self.entries();
        entries
            .pages
            .get(key)?
            .iter()
            .find(|page| page.age() < page.lifetime && page.matches(request))
            .cloned()
    }

    /// Like get(), but also returns an expired page with the turn of this
    /// request. An unknown page returns None: it may be private, and requests
    /// for private pages must not wait for each other.
    pub fn claim(&self, key: &[u8], request: &HeaderMap) -> Option<(Stored, Option<Turn>)> {
        let mut entries = self.entries();
        let pages = entries.pages.get_mut(key)?;
        let mut expired = None;
        for page in pages.iter_mut().filter(|page| page.matches(request)) {
            if page.age() < page.lifetime {
                return Some((page.clone(), None));
            }
            expired = Some(page);
        }
        let page = expired?;
        let turn = match &page.pending {
            Some(pending) if page.is_pending() => Turn::Wait(pending.clone()),
            _ => {
                let (sender, receiver) = watch::channel(false);
                page.pending = Some(receiver);
                Turn::Lead(sender)
            }
        };
        Some((page.clone(), Some(turn)))
    }

    /// Call only for a GET request accepted by readable(). With "replaces",
    /// keep the response only if that page was not removed in the meantime.
    pub fn put(
        &self,
        key: &[u8],
        request: &HeaderMap,
        status: StatusCode,
        headers: &HeaderMap,
        body: &Bytes,
        replaces: Option<&Stored>,
    ) {
        if !matches!(status.as_u16(), 200 | 301 | 404 | 410)
            || headers.contains_key(header::SET_COOKIE)
        {
            return;
        }
        let Some(lifetime) = lifetime(headers) else {
            return;
        };
        let mut vary = Vec::new();
        for value in headers.get_all(header::VARY) {
            for name in String::from_utf8_lossy(value.as_bytes()).split(',') {
                // "*" is not a valid name here and disables the cache.
                let name = name.trim();
                if name == "*" {
                    return;
                }
                let Ok(name) = HeaderName::from_bytes(name.as_bytes()) else {
                    return;
                };
                vary.push((name.clone(), selected(request, &name)));
            }
        }
        let age = headers
            .get(header::AGE)
            .and_then(|v| v.to_str().ok()?.parse().ok())
            .map_or(Duration::ZERO, Duration::from_secs);
        let (while_revalidate, if_error) = grace(headers);
        let mut entries = self.entries();
        if let Some(old) = replaces
            && !entries
                .pages
                .get(key)
                .is_some_and(|pages| pages.iter().any(|p| p.sequence == old.sequence))
        {
            return;
        }
        let page = Stored {
            status,
            headers: headers.clone(),
            body: body.clone(),
            vary,
            created: Instant::now(),
            age,
            lifetime,
            while_revalidate,
            if_error,
            pending: None,
            sequence: entries.next,
        };
        let size = page.size() + key.len();
        if size > self.limit / 8 {
            return;
        }
        entries.next += 1;
        entries.remove_if(key, |old| {
            old.vary == page.vary || !(old.while_revalidate() || old.if_error() || old.is_pending())
        });
        entries.order.insert(page.sequence, key.to_vec());
        entries.size += size;
        entries.pages.entry(key.to_vec()).or_default().push(page);
        while entries.size > self.limit {
            let Some((sequence, key)) = entries.order.pop_first() else {
                break;
            };
            entries.remove_if(&key, |old| old.sequence == sequence);
        }
    }

    /// Remove one page, for example when its address became private.
    pub fn remove(&self, key: &[u8], page: &Stored) {
        self.entries()
            .remove_if(key, |old| old.sequence == page.sequence);
    }

    pub fn forget(&self, key: &[u8]) {
        self.entries().remove_if(key, |_| true);
    }
}

impl Entries {
    fn remove_if(&mut self, key: &[u8], mut test: impl FnMut(&Stored) -> bool) {
        let Some(pages) = self.pages.get_mut(key) else {
            return;
        };
        pages.retain(|page| {
            let remove = test(page);
            if remove {
                self.size -= page.size() + key.len();
                self.order.remove(&page.sequence);
            }
            !remove
        });
        if pages.is_empty() {
            self.pages.remove(key);
        }
    }
}

/// Evaluate the request's validators against a stored 200 response.
pub fn not_modified(request: &HeaderMap, page: &Stored) -> bool {
    if page.status != StatusCode::OK {
        return false;
    }
    if request.contains_key(header::IF_NONE_MATCH) {
        let Some(tag) = page.headers.get(header::ETAG).and_then(|v| v.to_str().ok()) else {
            return false;
        };
        let strong = |tag: &str| tag.trim().trim_start_matches("W/").to_owned();
        return request
            .get_all(header::IF_NONE_MATCH)
            .iter()
            .filter_map(|v| v.to_str().ok())
            .flat_map(|v| v.split(','))
            .any(|v| v.trim() == "*" || strong(v) == strong(tag));
    }
    let date = |headers: &HeaderMap, name| {
        headers
            .get(name)
            .and_then(|v| httpdate::parse_http_date(v.to_str().ok()?).ok())
    };
    date(request, header::IF_MODIFIED_SINCE)
        .zip(date(&page.headers, header::LAST_MODIFIED))
        .is_some_and(|(since, modified)| modified <= since)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn map(rows: &[(&'static str, &'static str)]) -> HeaderMap {
        rows.iter()
            .map(|(n, v)| (HeaderName::from_static(n), HeaderValue::from_static(v)))
            .collect()
    }

    fn put(cache: &Cache, key: &[u8], request: &HeaderMap, response: &HeaderMap) {
        let body = Bytes::from_static(b"page");
        cache.put(key, request, StatusCode::OK, response, &body, None);
    }

    #[test]
    fn only_explicitly_shared_responses_have_a_lifetime() {
        let seconds = |v| lifetime(&map(&[("cache-control", v)])).map(|d| d.as_secs());
        assert_eq!(seconds("public, max-age=60"), Some(60));
        assert_eq!(seconds("max-age=5, S-MaxAge=\"9\""), Some(9));
        for refused in [
            "max-age=60",
            "public",
            "public, max-age=0",
            "public, max-age=x",
            "public, max-age=-1",
            "public, max-age=1, max-age=2",
            "public, max-age=60, s-maxage=0",
            "private, s-maxage=60",
            "public, s-maxage=60, no-cache=\"x, y\"",
            "s-maxage=60, no-store",
            "ext=\"public, s-maxage=60\"",
        ] {
            assert_eq!(seconds(refused), None, "{refused}");
        }
    }

    #[test]
    fn cookies_and_unusable_vary_are_never_stored() {
        for extra in [("set-cookie", "a=b"), ("vary", "*"), ("vary", "a b")] {
            let cache = Cache::new(1 << 20);
            put(
                &cache,
                b"k",
                &map(&[]),
                &map(&[("cache-control", "s-maxage=9"), extra]),
            );
            assert!(cache.get(b"k", &map(&[])).is_none(), "{extra:?}");
        }
    }

    #[test]
    fn vary_keeps_one_page_per_variant() {
        let cache = Cache::new(1 << 20);
        let shared = map(&[("cache-control", "s-maxage=9"), ("vary", "Accept, Cookie")]);
        let (html, json) = (map(&[("accept", "html")]), map(&[("accept", "json")]));
        put(&cache, b"k", &html, &shared);
        assert!(cache.get(b"k", &html).is_some());
        assert!(cache.get(b"k", &json).is_none());
        assert!(
            cache
                .get(b"k", &map(&[("accept", "html"), ("cookie", "a")]))
                .is_none()
        );
        put(&cache, b"k", &json, &shared);
        put(&cache, b"k", &json, &shared);
        assert_eq!(cache.entries().order.len(), 2);
        cache.forget(b"k");
        let entries = cache.entries();
        assert_eq!(
            (entries.size, entries.order.len(), entries.pages.len()),
            (0, 0, 0)
        );
    }

    #[test]
    fn the_oldest_pages_leave_first_within_the_limit() {
        let cache = Cache::new(8192);
        let shared = map(&[("cache-control", "s-maxage=9")]);
        for i in 0..100_u8 {
            put(&cache, &[i], &map(&[]), &shared);
        }
        assert!(cache.entries().size <= 8192);
        assert!(cache.get(&[0], &map(&[])).is_none());
        assert!(cache.get(&[99], &map(&[])).is_some());
        let big = Bytes::from(vec![0; 4096]);
        cache.put(b"big", &map(&[]), StatusCode::OK, &shared, &big, None);
        assert!(cache.get(b"big", &map(&[])).is_none());
    }

    #[test]
    fn a_response_already_too_old_is_not_served() {
        let cache = Cache::new(1 << 20);
        put(
            &cache,
            b"k",
            &map(&[]),
            &map(&[("cache-control", "s-maxage=9"), ("age", "9")]),
        );
        assert!(cache.get(b"k", &map(&[])).is_none());
    }

    #[test]
    fn validators_compare_weakly_and_tags_win_over_dates() {
        let cache = Cache::new(1 << 20);
        let date = "Tue, 01 Dec 2026 00:00:00 GMT";
        let headers = [
            ("cache-control", "s-maxage=9"),
            ("etag", "W/\"a\""),
            ("last-modified", date),
        ];
        put(&cache, b"k", &map(&[]), &map(&headers));
        let page = cache.get(b"k", &map(&[])).unwrap();
        assert!(not_modified(
            &map(&[("if-none-match", "\"b\", \"a\"")]),
            &page
        ));
        assert!(not_modified(&map(&[("if-modified-since", date)]), &page));
        let both = [("if-none-match", "\"b\""), ("if-modified-since", date)];
        assert!(!not_modified(&map(&both), &page));
        assert!(!not_modified(&map(&[]), &page));
    }

    #[test]
    fn the_key_separates_hosts_and_schemes() {
        let uri = Uri::from_static("/a?b");
        let one = key(&uri, &map(&[("host", "x"), ("x-forwarded-proto", "https")]));
        assert_ne!(one, key(&uri, &map(&[("host", "x")])));
        assert_ne!(
            one,
            key(&uri, &map(&[("host", "y"), ("x-forwarded-proto", "https")]))
        );
    }

    #[test]
    fn expired_pages_need_an_explicit_permission() {
        let seconds = |v| {
            let (during, error) = grace(&map(&[("cache-control", v)]));
            (during.as_secs(), error.as_secs())
        };
        assert_eq!(seconds("s-maxage=1"), (0, 0));
        assert_eq!(
            seconds("s-maxage=1, stale-while-revalidate=5, stale-if-error=9"),
            (5, 9)
        );
        assert_eq!(seconds("stale-if-error=9, must-revalidate"), (0, 0));
        assert_eq!(seconds("stale-if-error=9, proxy-revalidate"), (0, 0));
        assert_eq!(seconds("stale-if-error=9, stale-if-error=9"), (0, 0));
        assert_eq!(seconds("stale-while-revalidate=x, stale-if-error"), (0, 0));
    }

    #[test]
    fn one_request_replaces_an_expired_page() {
        let cache = Cache::new(100_000);
        let (none, a, b) = (map(&[]), map(&[("accept", "a")]), map(&[("accept", "b")]));
        // This page is already older than its lifetime.
        let old = map(&[
            ("cache-control", "s-maxage=1"),
            ("age", "2"),
            ("vary", "accept"),
        ]);
        let new = map(&[("cache-control", "s-maxage=60"), ("vary", "accept")]);
        assert!(cache.claim(b"k", &none).is_none());
        put(&cache, b"k", &a, &old);
        let Some((page, Some(Turn::Lead(done)))) = cache.claim(b"k", &a) else {
            panic!("the first request replaces the page");
        };
        assert!(!page.while_revalidate() && !page.if_error());
        let wait = |request| matches!(cache.claim(b"k", request), Some((_, Some(Turn::Wait(_)))));
        assert!(wait(&a));
        // Another variant neither waits nor removes the pending page.
        assert!(cache.claim(b"k", &b).is_none());
        put(&cache, b"k", &b, &new);
        assert!(wait(&a));
        // Without a result, the next request takes over.
        drop(done);
        let Some((page, Some(Turn::Lead(_done)))) = cache.claim(b"k", &a) else {
            panic!("the next request replaces the page");
        };
        // A write in the meantime cancels the replacement.
        cache.forget(b"k");
        let body = Bytes::from_static(b"page");
        cache.put(b"k", &a, StatusCode::OK, &new, &body, Some(&page));
        assert!(cache.get(b"k", &a).is_none());
        assert_eq!(cache.entries().size, 0);
    }
}
