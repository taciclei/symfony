//! The access tokens of a firewall.

use std::hint::black_box;
use std::sync::Arc;

use http::StatusCode;
use http::header::{AUTHORIZATION, CONTENT_TYPE, HeaderValue, WWW_AUTHENTICATE};

use crate::app::BoxFuture;
use crate::error::Error;
use crate::request::{Request, User};
use crate::response::Response;

type Find<S> = Box<dyn Fn(Arc<S>, String) -> BoxFuture<Result<Option<User>, Error>> + Send + Sync>;

/// A stateless firewall: every path with this prefix needs a bearer token.
///
/// It runs after the router, as in Symfony, so an unknown path is a 404 and
/// not a 401.
pub struct AccessToken<S> {
    prefix: &'static str,
    role: Option<&'static str>,
    find: Find<S>,
}

impl<S> AccessToken<S> {
    /// The function returns the user of a token, or nothing if it is wrong. Use
    /// [`hash_equals`] to compare the token with a secret.
    pub fn new<F, R>(prefix: &'static str, find: F) -> Self
    where
        F: Fn(Arc<S>, String) -> R + Send + Sync + 'static,
        R: Future<Output = Result<Option<User>, Error>> + Send + 'static,
    {
        Self {
            prefix,
            role: None,
            find: Box::new(move |state, token| Box::pin(find(state, token))),
        }
    }

    /// Refuse the users without this role, as `access_control` does.
    #[must_use]
    pub fn role(mut self, role: &'static str) -> Self {
        self.role = Some(role);
        self
    }

    pub(crate) fn covers(&self, request: &Request) -> bool {
        request.path.starts_with(self.prefix)
    }

    /// Give the request its user, or return the response that refuses it.
    pub(crate) async fn check(
        &self,
        request: &mut Request,
        state: &Arc<S>,
    ) -> Result<Option<Response>, Error> {
        let Some(token) = bearer(request.header(AUTHORIZATION)) else {
            return Ok(Some(unauthorized(
                "Bearer",
                "Not privileged to request the resource.",
            )));
        };
        let Some(user) = (self.find)(state.clone(), token.to_owned()).await? else {
            return Ok(Some(unauthorized(
                "Bearer error=\"invalid_token\",error_description=\"Invalid credentials.\"",
                "Invalid credentials.",
            )));
        };
        let accepted = self
            .role
            .is_none_or(|role| user.roles.iter().any(|known| known == role));
        request.user = Some(user);
        if accepted {
            Ok(None)
        } else {
            Err(Error::access_denied())
        }
    }
}

/// Compare a secret with the text of a client, in a time that does not tell how
/// many characters are right, as `hash_equals()` does.
pub fn hash_equals(known: &str, given: &str) -> bool {
    let pairs = known.bytes().zip(given.bytes());
    let difference = pairs.fold(0, |all, (known, given)| black_box(all | (known ^ given)));
    known.len() == given.len() && difference == 0
}

/// `HeaderAccessTokenExtractor`
fn bearer(header: &str) -> Option<&str> {
    let token = header.strip_prefix("Bearer")?;
    let start = token.trim_start_matches([' ', '\t']);
    let text = start.trim_end_matches('=');
    let accepted = |byte: u8| byte.is_ascii_alphanumeric() || b"-_+~/.".contains(&byte);
    (start.len() < token.len() && !text.is_empty() && text.bytes().all(accepted)).then_some(start)
}

fn unauthorized(challenge: &'static str, message: &'static str) -> Response {
    let mut response = Response::new(message).with_status(StatusCode::UNAUTHORIZED);
    let headers = &mut response.headers;
    let text = HeaderValue::from_static("text/plain; charset=UTF-8");
    headers.insert(CONTENT_TYPE, text);
    headers.insert(WWW_AUTHENTICATE, HeaderValue::from_static(challenge));
    response
}
