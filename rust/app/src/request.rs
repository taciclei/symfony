//! What a client asks.

use std::sync::Arc;

use bytes::Bytes;
use http::header::HeaderName;
use http::{HeaderMap, Method};

use crate::input::{lossy, percent_decode};
use crate::limits::Share;

/// Who sent the request, from its token.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct User {
    pub identifier: String,
    pub roles: Vec<String>,
}

impl User {
    pub fn new(identifier: impl Into<String>, roles: &[&str]) -> Self {
        Self {
            identifier: identifier.into(),
            roles: roles.iter().map(ToString::to_string).collect(),
        }
    }
}

#[derive(Clone, Debug)]
pub struct Request {
    pub method: Method,
    /// The decoded path, that the router and the firewall both read.
    pub path: String,
    /// The query string, still encoded, without its "?".
    pub query: String,
    pub headers: HeaderMap,
    pub body: Bytes,
    /// The path as the client wrote it, for a redirection.
    pub(crate) encoded_path: String,
    pub(crate) route: Option<&'static str>,
    pub(crate) parameters: Vec<Option<String>>,
    /// The validation groups of the route.
    pub(crate) groups: &'static [&'static str],
    pub(crate) user: Option<User>,
    /// The memory of the values of the body and of the query string, until the
    /// request ends.
    pub(crate) values: Option<Arc<Share>>,
}

impl Request {
    /// The URI is a path with its query string, if any.
    pub fn new(method: Method, uri: &str) -> Self {
        let uri = uri.split('#').next().unwrap_or_default();
        let (path, query) = uri.split_once('?').unwrap_or((uri, ""));
        Self {
            method,
            path: lossy(percent_decode(path.as_bytes())),
            encoded_path: path.to_owned(),
            query: query.to_owned(),
            headers: HeaderMap::new(),
            body: Bytes::new(),
            route: None,
            parameters: Vec::new(),
            groups: &[],
            user: None,
            values: None,
        }
    }

    /// The name of the route, once it is known.
    pub fn route(&self) -> Option<&'static str> {
        self.route
    }

    /// The user, once the token is checked.
    pub fn user(&self) -> Option<&User> {
        self.user.as_ref()
    }

    pub(crate) fn header(&self, name: HeaderName) -> &str {
        let value = self.headers.get(name);
        value
            .and_then(|value| value.to_str().ok())
            .unwrap_or_default()
    }
}
