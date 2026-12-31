//! What a controller answers.

use bytes::Bytes;
use http::header::{CACHE_CONTROL, CONTENT_TYPE, EXPIRES, HeaderName, HeaderValue, LAST_MODIFIED};
use http::{HeaderMap, StatusCode};
use serde::Serialize;

use crate::error::Error;
use crate::json::to_json;

#[derive(Clone, Debug)]
pub struct Response {
    pub status: StatusCode,
    pub headers: HeaderMap,
    pub body: Bytes,
}

impl Response {
    pub fn new(body: impl Into<Bytes>) -> Self {
        Self {
            status: StatusCode::OK,
            headers: HeaderMap::new(),
            body: body.into(),
        }
    }

    /// `$this->json($value)`
    pub fn json<T: Serialize + ?Sized>(value: &T) -> Result<Self, Error> {
        let mut response = Self::new(to_json(value)?);
        let json = HeaderValue::from_static("application/json");
        response.headers.insert(CONTENT_TYPE, json);
        Ok(response)
    }

    #[must_use]
    pub fn with_status(mut self, status: StatusCode) -> Self {
        self.status = status;
        self
    }

    /// Fail if the value has a character that a header cannot have.
    pub fn with_header(mut self, name: HeaderName, value: &str) -> Result<Self, Error> {
        self.headers.insert(name, HeaderValue::from_str(value)?);
        Ok(self)
    }

    /// `Response::prepare()`
    pub(crate) fn prepare(&mut self) {
        let empty = matches!(
            self.status,
            StatusCode::NO_CONTENT | StatusCode::NOT_MODIFIED
        );
        if empty || self.status.is_informational() {
            self.body = Bytes::new();
            self.headers.remove(CONTENT_TYPE);
        }
        self.protect();
    }

    /// The default of `ResponseHeaderBag`: a shared cache keeps nothing that
    /// the application did not make public.
    fn protect(&mut self) {
        let value = match self.headers.get(CACHE_CONTROL) {
            // A permanent redirection can be kept, as in RedirectResponse.
            None if self.status == StatusCode::MOVED_PERMANENTLY => return,
            None if self.headers.contains_key(LAST_MODIFIED)
                || self.headers.contains_key(EXPIRES) =>
            {
                HeaderValue::from_static("private, must-revalidate")
            }
            None => HeaderValue::from_static("no-cache, private"),
            Some(value) => {
                let mut value = sorted(value.to_str().unwrap_or_default());
                let has = |name: &str| {
                    let mut directives = value.split(',');
                    directives.any(|directive| {
                        let (directive, _) = directive.split_once('=').unwrap_or((directive, ""));
                        directive.trim().eq_ignore_ascii_case(name)
                    })
                };
                if !(has("public") || has("private") || has("s-maxage")) {
                    value.push_str(", private");
                }
                match HeaderValue::from_str(&value) {
                    Ok(value) => value,
                    Err(_) => HeaderValue::from_static("private"),
                }
            }
        };
        self.headers.insert(CACHE_CONTROL, value);
    }
}

/// The directives in their alphabetical order, as `HeaderBag` writes them.
fn sorted(value: &str) -> String {
    if value.contains('"') {
        // A text between quotes can have a comma.
        return value.to_owned();
    }
    let mut directives: Vec<_> = value.split(',').map(str::trim).collect();
    directives.sort_unstable();
    directives.join(", ")
}

/// What a controller can return.
pub trait IntoResponse {
    fn into_response(self) -> Result<Response, Error>;
}

impl IntoResponse for Response {
    fn into_response(self) -> Result<Response, Error> {
        Ok(self)
    }
}

impl<T: IntoResponse> IntoResponse for Result<T, Error> {
    fn into_response(self) -> Result<Response, Error> {
        self?.into_response()
    }
}

/// A value to write as JSON, with the status 200.
pub struct Json<T>(pub T);

impl<T: Serialize> IntoResponse for Json<T> {
    fn into_response(self) -> Result<Response, Error> {
        Response::json(&self.0)
    }
}
