//! The errors of a controller, and the responses that Symfony gives them.

use http::header::{CONTENT_TYPE, HeaderName, HeaderValue, VARY};
use http::{HeaderMap, StatusCode};
use serde::ser::SerializeMap;
use serde::{Serialize, Serializer};

use crate::json::to_plain_json;
use crate::response::Response;
use crate::validator::Violation;

/// What a controller, an extractor or a listener returns instead of a response.
///
/// Any other error becomes one with the "?" operator. Its answer has the status
/// 500, without its message.
#[derive(Debug)]
pub struct Error {
    status: StatusCode,
    headers: HeaderMap,
    violations: Vec<Violation>,
    source: Option<Box<dyn std::error::Error + Send + Sync>>,
}

impl Error {
    /// `new HttpException($status)`
    pub fn http(status: StatusCode) -> Self {
        Self {
            status,
            headers: HeaderMap::new(),
            violations: Vec::new(),
            source: None,
        }
    }

    /// `$this->createNotFoundException()`
    pub fn not_found() -> Self {
        Self::http(StatusCode::NOT_FOUND)
    }

    /// `$this->createAccessDeniedException()`
    pub fn access_denied() -> Self {
        Self::http(StatusCode::FORBIDDEN)
    }

    /// `new ValidationFailedException($value, $violations)`
    pub fn validation(status: StatusCode, violations: Vec<Violation>) -> Self {
        Self {
            violations,
            ..Self::http(status)
        }
    }

    #[must_use]
    pub fn with_header(mut self, name: HeaderName, value: HeaderValue) -> Self {
        self.headers.insert(name, value);
        self
    }

    pub fn status(&self) -> StatusCode {
        self.status
    }

    pub(crate) fn is_validation(&self) -> bool {
        !self.violations.is_empty()
    }

    /// The error behind a status 500.
    pub fn source(&self) -> Option<&(dyn std::error::Error + Send + Sync)> {
        self.source.as_deref()
    }

    pub(crate) fn into_response(self) -> Response {
        let validation = self.is_validation();
        let messages = self.violations.iter().map(|violation| {
            let message = violation.message();
            match &*violation.property_path {
                "" => message,
                path => format!("{path}: {message}"),
            }
        });
        let detail = if validation {
            messages.collect::<Vec<_>>().join("\n")
        } else {
            text(self.status).to_owned()
        };
        let problem = Problem {
            r#type: if validation {
                "https://symfony.com/errors/validation"
            } else {
                "https://tools.ietf.org/html/rfc2616#section-10"
            },
            title: if validation {
                "Validation Failed"
            } else {
                "An error occurred"
            },
            status: self.status.as_u16(),
            detail,
            violations: &self.violations,
        };
        let mut response = Response::new(to_plain_json(&problem).unwrap_or_default());
        response.status = self.status;
        response.headers = self.headers;
        let json = HeaderValue::from_static("application/problem+json");
        response.headers.insert(CONTENT_TYPE, json);
        let vary = HeaderValue::from_static("Accept");
        response.headers.insert(VARY, vary);
        response
    }
}

impl<E: std::error::Error + Send + Sync + 'static> From<E> for Error {
    fn from(error: E) -> Self {
        Self {
            source: Some(Box::new(error)),
            ..Self::http(StatusCode::INTERNAL_SERVER_ERROR)
        }
    }
}

/// `Response::$statusTexts`
fn text(status: StatusCode) -> &'static str {
    match status.as_u16() {
        413 => "Content Too Large",
        422 => "Unprocessable Content",
        _ => status
            .canonical_reason()
            .unwrap_or("Whoops, looks like something went wrong."),
    }
}

#[derive(Serialize)]
struct Problem<'a> {
    r#type: &'static str,
    title: &'static str,
    status: u16,
    detail: String,
    #[serde(skip_serializing_if = "<[_]>::is_empty")]
    violations: &'a [Violation],
}

impl Serialize for Violation {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        struct Parameters<'a>(&'a Violation);

        impl Serialize for Parameters<'_> {
            fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
                let parameters = &self.0.parameters;
                if parameters.is_empty() {
                    // An empty array of PHP is a list.
                    return serializer.collect_seq::<[(); 0]>([]);
                }
                serializer.collect_map(parameters.iter().map(|(name, value)| (name, value)))
            }
        }

        let mut map = serializer.serialize_map(None)?;
        map.serialize_entry("propertyPath", &self.property_path)?;
        map.serialize_entry("title", &self.message())?;
        map.serialize_entry("template", self.template)?;
        map.serialize_entry("parameters", &Parameters(self))?;
        if let Some(code) = self.code {
            map.serialize_entry("type", &format_args!("urn:uuid:{code}"))?;
        }
        map.end()
    }
}
