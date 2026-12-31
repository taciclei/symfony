#![doc = include_str!("../README.md")]
#![forbid(unsafe_code)]

mod app;
mod error;
mod extract;
mod input;
mod json;
mod patient;
mod payload;
mod request;
mod response;
mod router;
mod security;
mod server;
pub mod validator;

pub use app::{App, BoxFuture, Controller, Route, Services};
pub use error::Error;
pub use extract::{
    CurrentUser, FromRequest, MapQueryString, MapRequestPayload, Path, PathValue, PathValues,
    State, Urls,
};
pub use http;
pub use input::Input;
pub use json::{JsonError, to_json};
pub use payload::{Payload, Reader};
pub use request::{Request, User};
pub use response::{IntoResponse, Json, Response};
pub use router::Router;
pub use security::{AccessToken, hash_equals};

/// What `payload!` needs, not for the applications.
#[doc(hidden)]
pub mod __private {
    pub use crate::payload::{Fields, validate};
}
