#![doc = include_str!("../README.md")]
#![forbid(unsafe_code)]

mod app;
mod backed_enum;
mod date;
mod document;
mod error;
mod expression;
mod extract;
mod input;
mod json;
mod limits;
mod parameters;
mod patient;
mod payload;
mod request;
mod response;
mod router;
mod security;
mod server;
mod unread;
mod uuid;
pub mod validator;

pub use app::{App, BoxFuture, Controller, Route, Services};
pub use backed_enum::{BackedEnum, Backing};
pub use date::DateTimeImmutable;
pub use error::Error;
pub use extract::{
    CurrentUser, FromRequest, MapQueryString, MapRequestPayload, Path, PathValue, PathValues,
    State, Urls,
};
pub use http;
pub use input::{Input, List, Map};
pub use json::{JsonError, to_json};
pub use parameters::UrlParameters;
pub use payload::{Kind, Payload, Reader};
pub use request::{Request, User};
pub use response::{IntoResponse, Json, Response};
pub use router::Router;
pub use security::{AccessToken, hash_equals};
pub use server::Limits;
pub use uuid::Uuid;

/// What the macros need, not for the applications.
#[doc(hidden)]
pub mod __private {
    pub use crate::payload::{Constraints, Fields, constraint};
    pub use serde::{Serialize, Serializer};
}
