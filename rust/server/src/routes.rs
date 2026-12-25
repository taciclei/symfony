//! Routes answered in Rust. Everything else goes to the PHP application.

use std::future::{Future, poll_fn};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::pin::Pin;
use std::sync::Arc;
use std::task::Poll;

use hyper::body::Bytes;
use hyper::header::HeaderMap;
use hyper::{Method, Response, Uri};

type Answer = Pin<Box<dyn Future<Output = Option<Response<Bytes>>> + Send>>;
type Handler = Box<dyn Fn(Call) -> Answer + Send + Sync>;
/// The request, or an answer as returned by a route.
type Checked = Result<Call, Option<Response<Bytes>>>;
type Check = Arc<dyn Fn(Call) -> Pin<Box<dyn Future<Output = Checked> + Send>> + Send + Sync>;

/// A request matched by a route, with its whole body.
pub struct Call {
    pub method: Method,
    pub uri: Uri,
    pub headers: HeaderMap,
    pub body: Bytes,
    /// Address of the client, or of the web server in front.
    pub peer: std::sync::Arc<str>,
    parameters: Vec<(&'static str, String)>,
}

impl Call {
    /// A decoded path parameter. Empty if the route does not declare it.
    pub fn parameter(&self, name: &str) -> &str {
        let found = self.parameters.iter().find(|(key, _)| *key == name);
        found.map_or("", |(_, value)| value)
    }

    /// Pass a value to the route, for example the user found by a check. It
    /// replaces a path parameter of the same name.
    pub fn set_parameter(&mut self, name: &'static str, value: String) {
        self.parameters.retain(|(key, _)| *key != name);
        self.parameters.push((name, value));
    }

    /// The last value of a query parameter, as in PHP. Names with brackets
    /// are not expanded, and a value that is not UTF-8 counts as absent.
    pub fn query(&self, name: &str) -> Option<String> {
        let query = self.uri.query()?;
        let pairs = query
            .rsplit('&')
            .map(|v| v.split_once('=').unwrap_or((v, "")));
        for (key, value) in pairs {
            if decode(key, true).as_deref() == Some(name) {
                return decode(value, true);
            }
        }
        None
    }
}

/// None for text that is not UTF-8. Like PHP, keep a "%" without two digits.
fn decode(text: &str, form: bool) -> Option<String> {
    if !text.contains('%') && !(form && text.contains('+')) {
        return Some(text.to_owned());
    }
    let digit = |b: Option<&u8>| b.and_then(|b| char::from(*b).to_digit(16));
    let bytes = text.as_bytes();
    let mut result = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while let Some(byte) = bytes.get(i) {
        if *byte == b'%'
            && let (Some(high), Some(low)) = (digit(bytes.get(i + 1)), digit(bytes.get(i + 2)))
        {
            result.push((high * 16 + low) as u8);
            i += 3;
            continue;
        }
        result.push(if form && *byte == b'+' { b' ' } else { *byte });
        i += 1;
    }
    String::from_utf8(result).ok()
}

enum Segment {
    Text(&'static str),
    Parameter(&'static str),
}

struct Route {
    method: Method,
    path: &'static str,
    segments: Vec<Segment>,
    handler: Handler,
}

impl Route {
    fn parameters(&self, method: &Method, path: &str) -> Option<Vec<(&'static str, String)>> {
        let head = *method == Method::HEAD && self.method == Method::GET;
        if *method != self.method && !head {
            return None;
        }
        let mut parameters = Vec::new();
        let mut parts = path.strip_prefix('/')?.split('/');
        for segment in &self.segments {
            let part = parts.next()?;
            match segment {
                Segment::Text(text) if part == *text => {}
                Segment::Text(text) if decode(part, false).as_deref() == Some(*text) => {}
                Segment::Text(_) => return None,
                Segment::Parameter(name) => {
                    // Symfony matches the decoded path: "%2F" separates there.
                    let value = decode(part, false).filter(|v| !v.is_empty() && !v.contains('/'));
                    parameters.push((*name, value?));
                }
            }
        }
        parts.next().is_none().then_some(parameters)
    }
}

#[derive(Default)]
pub(crate) struct Routes {
    routes: Vec<Route>,
    // For the routes added from now on.
    checks: Vec<Check>,
}

pub(crate) enum Outcome {
    Answer(Response<Bytes>),
    Php,
    Panicked,
}

impl Routes {
    pub(crate) fn is_empty(&self) -> bool {
        self.routes.is_empty()
    }

    /// Each method and path, for example "GET /stock/{id}".
    pub(crate) fn list(&self) -> impl Iterator<Item = String> {
        self.routes
            .iter()
            .map(|route| format!("{} {}", route.method, route.path))
    }

    pub(crate) fn add<F, A>(&mut self, method: Method, path: &'static str, handler: F)
    where
        F: Fn(Call) -> A + Send + Sync + 'static,
        A: Future<Output = Option<Response<Bytes>>> + Send + 'static,
    {
        let relative = path
            .strip_prefix('/')
            .unwrap_or_else(|| panic!("The route \"{path}\" must start with a slash."));
        let segments = relative
            .split('/')
            .map(|part| {
                let name = part.strip_prefix('{').and_then(|v| v.strip_suffix('}'));
                let text = name.unwrap_or(part);
                assert!(
                    !text.contains(['{', '}']) && name != Some(""),
                    "The route \"{path}\" must use whole segments as parameters."
                );
                name.map_or(Segment::Text(part), Segment::Parameter)
            })
            .collect();
        let handler: Handler = if self.checks.is_empty() {
            Box::new(move |call| Box::pin(handler(call)))
        } else {
            let checks: Arc<[Check]> = self.checks.clone().into();
            let handler = Arc::new(handler);
            Box::new(move |mut call| {
                let (checks, handler) = (checks.clone(), handler.clone());
                Box::pin(async move {
                    for check in checks.iter() {
                        call = match check(call).await {
                            Ok(call) => call,
                            Err(answer) => return answer,
                        };
                    }
                    handler(call).await
                })
            })
        };
        self.routes.push(Route {
            method,
            path,
            segments,
            handler,
        });
    }

    pub(crate) fn check<F, A>(&mut self, check: F)
    where
        F: Fn(Call) -> A + Send + Sync + 'static,
        A: Future<Output = Checked> + Send + 'static,
    {
        self.checks
            .push(Arc::new(move |call| Box::pin(check(call))));
    }

    pub(crate) fn find(&self, method: &Method, path: &str) -> Option<Match<'_>> {
        self.routes.iter().find_map(|route| {
            Some(Match {
                parameters: route.parameters(method, path)?,
                handler: &route.handler,
            })
        })
    }
}

pub(crate) struct Match<'a> {
    parameters: Vec<(&'static str, String)>,
    handler: &'a Handler,
}

impl Match<'_> {
    /// A panic only concerns its own request.
    pub(crate) async fn call(
        self,
        head: &hyper::http::request::Parts,
        body: Bytes,
        peer: std::sync::Arc<str>,
    ) -> Outcome {
        let call = Call {
            method: head.method.clone(),
            uri: head.uri.clone(),
            headers: head.headers.clone(),
            body,
            peer,
            parameters: self.parameters,
        };
        let Ok(mut answer) = catch_unwind(AssertUnwindSafe(|| (self.handler)(call))) else {
            return Outcome::Panicked;
        };
        poll_fn(
            |context| match catch_unwind(AssertUnwindSafe(|| answer.as_mut().poll(context))) {
                Ok(Poll::Pending) => Poll::Pending,
                Ok(Poll::Ready(Some(response))) => Poll::Ready(Outcome::Answer(response)),
                Ok(Poll::Ready(None)) => Poll::Ready(Outcome::Php),
                Err(_) => Poll::Ready(Outcome::Panicked),
            },
        )
        .await
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn matched(path: &'static str, target: &str) -> Option<Vec<String>> {
        let mut routes = Routes::default();
        routes.add(Method::GET, path, async |_| None);
        let found = routes.find(&Method::GET, target)?;
        Some(found.parameters.into_iter().map(|(_, v)| v).collect())
    }

    #[test]
    fn segments_match_the_decoded_path() {
        assert_eq!(matched("/", "/"), Some(vec![]));
        assert_eq!(matched("/a/{id}", "/a/7"), Some(vec!["7".into()]));
        assert_eq!(matched("/a/{id}", "/%61/%C3%A9+"), Some(vec!["é+".into()]));
        assert_eq!(matched("/a/{id}", "/a/50%"), Some(vec!["50%".into()]));
        for other in [
            "/a", "/a/", "/a/7/", "/a/7/b", "/b/7", "/a/1%2F2", "/a/%FF", "*",
        ] {
            assert_eq!(matched("/a/{id}", other), None, "{other}");
        }
    }

    #[test]
    fn the_first_route_wins_for_its_methods() {
        let mut routes = Routes::default();
        routes.add(Method::GET, "/a/{x}", async |_| None);
        routes.add(Method::POST, "/a/b", async |_| None);
        let count = |method: Method| routes.find(&method, "/a/b").map(|m| m.parameters.len());
        assert_eq!(count(Method::GET), Some(1));
        assert_eq!(count(Method::HEAD), Some(1));
        assert_eq!(count(Method::POST), Some(0));
        assert_eq!(count(Method::PUT), None);
    }

    #[test]
    #[should_panic(expected = "whole segments")]
    fn partial_parameters_are_refused() {
        matched("/a-{id}", "/");
    }

    #[test]
    fn query_values_are_decoded() {
        let call = Call {
            method: Method::GET,
            uri: "/?a=1&b=x+y%26&a=2&c&d=%FF".parse().unwrap(),
            headers: HeaderMap::new(),
            body: Bytes::new(),
            peer: "".into(),
            parameters: vec![],
        };
        assert_eq!(call.query("a").as_deref(), Some("2"));
        assert_eq!(call.query("b").as_deref(), Some("x y&"));
        assert_eq!(call.query("c").as_deref(), Some(""));
        assert_eq!((call.query("d"), call.query("e")), (None, None));
        assert_eq!(call.parameter("id"), "");
    }
}
