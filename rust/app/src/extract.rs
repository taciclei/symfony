//! What a controller can ask for in its arguments.

use std::ops::Deref;
use std::sync::Arc;

use http::StatusCode;
use http::header::CONTENT_TYPE;

use crate::app::{Services, log};
use crate::document::Document;
use crate::error::Error;
use crate::input::Input;
use crate::payload::{Payload, Reader, integer};
use crate::request::{Request, User};
use crate::router::Router;
use crate::validator::{Path as Place, ValidationGroups};

/// An argument of a controller, like an argument value resolver.
pub trait FromRequest<S>: Sized {
    fn from_request(request: &Request, services: &Services<S>) -> Result<Self, Error>;

    /// What can fail when the application starts, instead of at each request.
    fn prepare() {}
}

/// The state given to the application: its services and its configuration.
pub struct State<S>(pub Arc<S>);

impl<S> Deref for State<S> {
    type Target = S;

    fn deref(&self) -> &S {
        &self.0
    }
}

impl<S> FromRequest<S> for State<S> {
    fn from_request(_: &Request, services: &Services<S>) -> Result<Self, Error> {
        Ok(Self(services.state.clone()))
    }
}

/// The routes, to generate URLs.
pub struct Urls(Arc<Router>);

impl Deref for Urls {
    type Target = Router;

    fn deref(&self) -> &Router {
        &self.0
    }
}

impl<S> FromRequest<S> for Urls {
    fn from_request(_: &Request, services: &Services<S>) -> Result<Self, Error> {
        Ok(Self(services.router.clone()))
    }
}

/// The user of the token. A route without a token refuses this argument.
pub struct CurrentUser(pub User);

impl<S> FromRequest<S> for CurrentUser {
    fn from_request(request: &Request, _: &Services<S>) -> Result<Self, Error> {
        let user = request.user.clone();
        user.map(Self).ok_or_else(Error::access_denied)
    }
}

/// The parameters of the path, in their order: `Path<i64>` for one of them,
/// `Path<(String, i64)>` for two, four at most. A value of another type is a 404.
/// An `Option` is for a parameter whose default value is null.
pub struct Path<T>(pub T);

pub trait PathValue: Sized {
    fn parse(text: &str) -> Option<Self>;

    /// The value of a parameter that the path leaves out, with
    /// [`Route::optional()`](crate::Route::optional), or None if the type has no null.
    fn null() -> Option<Self> {
        None
    }
}

impl<T: PathValue> PathValue for Option<T> {
    fn parse(text: &str) -> Option<Self> {
        T::parse(text).map(Some)
    }

    fn null() -> Option<Self> {
        Some(None)
    }
}

impl PathValue for i64 {
    fn parse(text: &str) -> Option<Self> {
        integer(text)
    }
}

impl PathValue for String {
    fn parse(text: &str) -> Option<Self> {
        Some(text.to_owned())
    }
}

pub trait PathValues: Sized {
    /// None if the route has another number of parameters, or a null for a type
    /// that has none.
    fn parse(parameters: &[Option<String>]) -> Option<Option<Self>>;
}

fn path_value<T: PathValue>(text: &Option<String>) -> Option<Option<T>> {
    match text {
        Some(text) => Some(T::parse(text)),
        None => T::null().map(Some),
    }
}

impl<T: PathValue> PathValues for T {
    fn parse(parameters: &[Option<String>]) -> Option<Option<Self>> {
        match parameters {
            [value] => path_value(value),
            _ => None,
        }
    }
}

macro_rules! path_values {
    ($(($($name:ident),*))*) => {$(
        #[allow(non_snake_case)]
        impl<$($name: PathValue),*> PathValues for ($($name,)*) {
            fn parse(parameters: &[Option<String>]) -> Option<Option<Self>> {
                let [$($name),*] = parameters else {
                    return None;
                };
                $(let $name = path_value::<$name>($name)?;)*
                Some((|| Some(($($name?,)*)))())
            }
        }
    )*};
}

path_values!((A, B)(A, B, C)(A, B, C, D));

impl<S, T: PathValues> FromRequest<S> for Path<T> {
    fn from_request(request: &Request, _: &Services<S>) -> Result<Self, Error> {
        match T::parse(&request.parameters) {
            Some(value) => value.map(Self).ok_or_else(Error::not_found),
            None => Err(Error::from(std::io::Error::other(
                "The controller expects other parameters in the path",
            ))),
        }
    }
}

/// `#[MapQueryString]`: the query string as an object, or a 404.
pub struct MapQueryString<T>(pub T);

impl<S, T: Payload> FromRequest<S> for MapQueryString<T> {
    fn from_request(request: &Request, _: &Services<S>) -> Result<Self, Error> {
        let input = Input::from_form(&request.query).unwrap_or_else(Input::empty);
        read(input, true, StatusCode::NOT_FOUND, request).map(Self)
    }

    fn prepare() {
        T::prepare();
    }
}

/// `#[MapRequestPayload]`: the JSON or the form of the body as an object, a 415
/// for another format, a 400 if it cannot be read, or a 422 if it is not valid.
pub struct MapRequestPayload<T>(pub T);

impl<S, T: Payload> FromRequest<S> for MapRequestPayload<T> {
    fn from_request(request: &Request, _: &Services<S>) -> Result<Self, Error> {
        let content_type = request.header(CONTENT_TYPE);
        let content_type = content_type.split(';').next().unwrap_or_default().trim();
        let refused = StatusCode::UNPROCESSABLE_ENTITY;
        let wrong = || Error::http(StatusCode::BAD_REQUEST);
        match content_type {
            "application/x-www-form-urlencoded" => {
                let form = std::str::from_utf8(&request.body).ok();
                // A form without variables is a request without a body.
                let input = form.and_then(Input::from_form).ok_or_else(wrong)?;
                read(input, true, refused, request).map(Self)
            }
            _ if is_json(content_type) => {
                let document = Document::new(&request.body).ok_or_else(wrong)?;
                read(document.root(), false, refused, request).map(Self)
            }
            _ => Err(Error::http(StatusCode::UNSUPPORTED_MEDIA_TYPE)),
        }
    }

    fn prepare() {
        T::prepare();
    }
}

fn is_json(content_type: &str) -> bool {
    let name = content_type.strip_prefix("application/");
    name.is_some_and(|name| matches!(name, "json" | "x-json") || name.ends_with("+json"))
}

fn read<T: Payload>(
    input: Input<'_>,
    converts: bool,
    refused: StatusCode,
    request: &Request,
) -> Result<T, Error> {
    let mut reader = Reader::new(converts, request.values.clone());
    let value = T::read(input, Place::Root, &mut reader);
    if let Some(status) = reader.full() {
        log("[error] The values of a request take too much memory");
        return Err(Error::http(status));
    }
    let mut violations = reader.violations;
    if let Some(value) = value {
        // The constraints only see an object whose types are right.
        let groups = ValidationGroups::new(request.groups);
        value.validate(Place::Root, groups, &mut violations);
        if violations.is_empty() {
            return Ok(value);
        }
    }
    Err(Error::validation(refused, violations))
}
