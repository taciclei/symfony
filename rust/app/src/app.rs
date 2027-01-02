//! The application: its routes, its listeners and what a request goes through.

use std::io::Write;
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::pin::{Pin, pin};
use std::sync::Arc;
use std::task::Poll;
use std::time::Duration;

use http::header::{ALLOW, HeaderValue, LOCATION};
use http::{Method, StatusCode};

use crate::error::Error;
use crate::extract::FromRequest;
use crate::request::Request;
use crate::response::{IntoResponse, Response};
use crate::router::{Definition, Match, Router};
use crate::security::AccessToken;

pub type BoxFuture<T> = Pin<Box<dyn Future<Output = T> + Send>>;

/// What the arguments of a controller are made from.
pub struct Services<S> {
    pub(crate) state: Arc<S>,
    pub(crate) router: Arc<Router>,
}

/// An `async fn` whose arguments implement [`FromRequest`], four at most, and
/// whose result implements [`IntoResponse`].
pub trait Controller<S, Arguments>: Send + Sync + 'static {
    fn call(&self, request: &Request, services: &Services<S>)
    -> BoxFuture<Result<Response, Error>>;

    /// What can fail before the first request.
    fn prepare(&self);
}

macro_rules! controllers {
    ($(($($argument:ident),*))*) => {$(
        #[allow(non_snake_case, unused_variables)]
        impl<S, F, R, $($argument),*> Controller<S, ($($argument,)*)> for F
        where
            F: Fn($($argument),*) -> R + Send + Sync + 'static,
            R: Future<Output: IntoResponse> + Send + 'static,
            $($argument: FromRequest<S>,)*
        {
            fn call(&self, request: &Request, services: &Services<S>) -> BoxFuture<Result<Response, Error>> {
                $(
                    let $argument = match $argument::from_request(request, services) {
                        Ok(argument) => argument,
                        Err(error) => return Box::pin(std::future::ready(Err(error))),
                    };
                )*
                let response = self($($argument),*);
                Box::pin(async move { response.await.into_response() })
            }

            fn prepare(&self) {
                $($argument::prepare();)*
            }
        }
    )*};
}

controllers!(()(A)(A, B)(A, B, C)(A, B, C, D));

type Call<S> =
    Box<dyn Fn(&Request, &Services<S>) -> BoxFuture<Result<Response, Error>> + Send + Sync>;

/// A path and its controller, like the attribute `#[Route]`.
pub struct Route<S> {
    definition: Definition,
    call: Call<S>,
    groups: &'static [&'static str],
}

macro_rules! methods {
    ($($name:ident $method:ident),*) => {$(
        pub fn $name<A: 'static>(
            name: &'static str,
            path: &'static str,
            controller: impl Controller<S, A>,
        ) -> Self {
            Self::new(name, path, &[Method::$method], controller)
        }
    )*};
}

impl<S: 'static> Route<S> {
    /// Without methods, the route accepts all of them. `GET` also gives `HEAD`.
    ///
    /// # Panics
    ///
    /// If a constraint of an argument is wrong.
    pub fn new<A: 'static>(
        name: &'static str,
        path: &'static str,
        methods: &[Method],
        controller: impl Controller<S, A>,
    ) -> Self {
        controller.prepare();
        Self {
            definition: Definition {
                name,
                path,
                methods: methods.to_vec(),
                requirements: Vec::new(),
                defaults: Vec::new(),
            },
            call: Box::new(move |request, services| controller.call(request, services)),
            groups: &[],
        }
    }

    methods!(get GET, post POST, put PUT, patch PATCH, delete DELETE);

    /// The expression that a parameter of the path must match.
    #[must_use]
    pub fn requirement(mut self, parameter: &'static str, expression: &'static str) -> Self {
        self.definition.requirements.push((parameter, expression));
        self
    }

    /// The value of a parameter that the path does not have: with 1 for `page`,
    /// `/posts/{page}` also accepts `/posts`. Only the last parameters can be left
    /// out. A generated URL leaves out the ones that have this value, unless the
    /// path writes `{!page}`.
    #[must_use]
    pub fn default(mut self, parameter: &'static str, value: impl ToString) -> Self {
        let value = Some(value.to_string());
        self.definition.defaults.push((parameter, value));
        self
    }

    /// A parameter whose default value is null: the controller needs an `Option`.
    #[must_use]
    pub fn optional(mut self, parameter: &'static str) -> Self {
        self.definition.defaults.push((parameter, None));
        self
    }

    /// The validation groups of `MapRequestPayload` and `MapQueryString` in the
    /// controller, instead of "Default": `#[MapRequestPayload(validationGroups: ..)]`.
    /// See [`Groups`](crate::validator::Groups).
    ///
    /// # Panics
    ///
    /// If a group is there twice.
    #[must_use]
    pub fn validation_groups(mut self, groups: &'static [&'static str]) -> Self {
        for (index, group) in groups.iter().enumerate() {
            assert!(
                !groups[..index].contains(group),
                "The group {group} is there twice."
            );
        }
        self.groups = groups;
        self
    }
}

type OnRequest = Box<dyn Fn(&mut Request) -> Result<Option<Response>, Error> + Send + Sync>;
type OnResponse = Box<dyn Fn(&Request, &mut Response) + Send + Sync>;
type OnException = Box<dyn Fn(&Request, &Error) -> Option<Response> + Send + Sync>;

/// The priorities of the listeners of Symfony.
const ROUTER: i32 = 32;
const FIREWALL: i32 = 8;

/// A JSON API. Clone nothing: share it behind an `Arc`, as the server does.
pub struct App<S> {
    services: Services<S>,
    /// The controllers and their validation groups.
    calls: Vec<(Call<S>, &'static [&'static str])>,
    firewalls: Vec<AccessToken<S>>,
    on_request: Vec<(i32, OnRequest)>,
    on_response: Vec<OnResponse>,
    on_exception: Vec<OnException>,
}

impl<S: Send + Sync + 'static> App<S> {
    pub fn new(state: S) -> Self {
        Self {
            services: Services {
                state: Arc::new(state),
                router: Arc::default(),
            },
            calls: Vec::new(),
            firewalls: Vec::new(),
            on_request: Vec::new(),
            on_response: Vec::new(),
            on_exception: Vec::new(),
        }
    }

    /// # Panics
    ///
    /// If the path or a requirement is wrong, or if the name is already used.
    #[must_use]
    pub fn route(mut self, route: Route<S>) -> Self {
        // Nothing else has the routes before the first request.
        let router = Arc::get_mut(&mut self.services.router);
        router
            .expect("The application has started")
            .add(route.definition);
        self.calls.push((route.call, route.groups));
        self
    }

    /// The first firewall that has the prefix of the path checks the request.
    #[must_use]
    pub fn firewall(mut self, firewall: AccessToken<S>) -> Self {
        self.firewalls.push(firewall);
        self
    }

    /// Listen to `kernel.request`. A response ends the request. The router has
    /// the priority 32 and the firewalls have the priority 8.
    #[must_use]
    pub fn on_request(
        mut self,
        priority: i32,
        listener: impl Fn(&mut Request) -> Result<Option<Response>, Error> + Send + Sync + 'static,
    ) -> Self {
        let later = |(other, _): &(i32, OnRequest)| *other < priority;
        let position = self.on_request.iter().position(later);
        let position = position.unwrap_or(self.on_request.len());
        self.on_request
            .insert(position, (priority, Box::new(listener)));
        self
    }

    /// Listen to `kernel.response`, also for the errors.
    #[must_use]
    pub fn on_response(
        mut self,
        listener: impl Fn(&Request, &mut Response) + Send + Sync + 'static,
    ) -> Self {
        self.on_response.push(Box::new(listener));
        self
    }

    /// Listen to `kernel.exception`. The first response replaces the usual one.
    #[must_use]
    pub fn on_exception(
        mut self,
        listener: impl Fn(&Request, &Error) -> Option<Response> + Send + Sync + 'static,
    ) -> Self {
        self.on_exception.push(Box::new(listener));
        self
    }

    /// `HttpKernel::handle()`
    pub async fn handle(&self, mut request: Request) -> Response {
        let result = without_panic(self.respond(&mut request)).await;
        self.finish(&request, result)
    }

    /// The same with a limit for the listeners, the firewall and the controller,
    /// and an error 503 after it.
    pub(crate) async fn handle_within(&self, mut request: Request, limit: Duration) -> Response {
        let response = tokio::time::timeout(limit, without_panic(self.respond(&mut request)));
        let result = response.await.unwrap_or_else(|_| {
            let route = request.route().unwrap_or("no route");
            log(&format!("[error] No response after {limit:?}: {route}"));
            Err(Error::http(StatusCode::SERVICE_UNAVAILABLE))
        });
        self.finish(&request, result)
    }

    pub(crate) fn finish(&self, request: &Request, result: Result<Response, Error>) -> Response {
        let finish = || {
            let mut response = result.unwrap_or_else(|error| self.fail(request, error));
            for listener in &self.on_response {
                listener(request, &mut response);
            }
            response
        };
        // A listener can panic too.
        let response = catch_unwind(AssertUnwindSafe(finish));
        let mut response = response
            .unwrap_or_else(|_| Error::http(StatusCode::INTERNAL_SERVER_ERROR).into_response());
        response.prepare();
        response
    }

    fn fail(&self, request: &Request, error: Error) -> Response {
        let mut listeners = self.on_exception.iter();
        if let Some(response) = listeners.find_map(|listener| listener(request, &error)) {
            return response;
        }
        if let Some(source) = error.source() {
            // Like the default logger of Symfony. The client never sees it.
            log(&format!("[critical] Uncaught error: {source}"));
        }
        let validation = error.is_validation();
        let mut response = error.into_response();
        if validation && let Some(values) = &request.values {
            // It can be much larger than the request.
            match values.keep(std::mem::take(&mut response.body)) {
                Ok(body) => response.body = body,
                Err(status) => {
                    log("[error] The validation errors of the requests take too much memory");
                    return Error::http(status).into_response();
                }
            }
        }
        response
    }

    async fn respond(&self, request: &mut Request) -> Result<Response, Error> {
        if let Some(response) = self.listen(request, |priority| priority > ROUTER)? {
            return Ok(response);
        }
        let mut redirect = None;
        let mut index = 0;
        match self
            .services
            .router
            .find(&request.method, &request.path, &request.encoded_path)
        {
            Match::Found { route, parameters } => {
                index = route;
                request.route = self.services.router.name(route);
                request.parameters = parameters;
            }
            Match::Redirect(path) => redirect = Some(path),
            Match::NotFound => return Err(Error::not_found()),
            Match::MethodNotAllowed(methods) => {
                let methods: Vec<_> = methods.iter().map(Method::as_str).collect();
                let methods = HeaderValue::from_str(&methods.join(", "))?;
                let error = Error::http(StatusCode::METHOD_NOT_ALLOWED);
                return Err(error.with_header(ALLOW, methods));
            }
        }
        let between = |priority| (FIREWALL + 1..=ROUTER).contains(&priority);
        if let Some(response) = self.listen(request, between)? {
            return Ok(response);
        }
        let mut firewalls = self.firewalls.iter();
        if let Some(firewall) = firewalls.find(|firewall| firewall.covers(request))
            && let Some(response) = firewall.check(request, &self.services.state).await?
        {
            return Ok(response);
        }
        if let Some(response) = self.listen(request, |priority| priority <= FIREWALL)? {
            return Ok(response);
        }
        if let Some(path) = redirect {
            return move_to(&path, &request.query);
        }
        let (call, groups) = &self.calls[index];
        request.groups = groups;
        call(request, &self.services).await
    }

    fn listen(
        &self,
        request: &mut Request,
        now: impl Fn(i32) -> bool,
    ) -> Result<Option<Response>, Error> {
        for (_, listener) in self
            .on_request
            .iter()
            .filter(|(priority, _)| now(*priority))
        {
            if let Some(response) = listener(request)? {
                return Ok(Some(response));
            }
        }
        Ok(None)
    }
}

/// Redirect to the path of this application that has a route.
fn move_to(path: &str, query: &str) -> Result<Response, Error> {
    let mut location = path.to_owned();
    // These two characters at the start would lead to another host.
    if location.starts_with("//") {
        location.replace_range(1..2, "%2F");
    } else if location.starts_with("/\\") {
        location.replace_range(1..2, "%5C");
    }
    if !query.is_empty() {
        location.push('?');
        location.push_str(query);
    }
    let mut response = Response::new("").with_status(StatusCode::MOVED_PERMANENTLY);
    // A client can send characters that are not ASCII without encoding them.
    let location = HeaderValue::from_bytes(location.as_bytes())?;
    response.headers.insert(LOCATION, location);
    Ok(response)
}

/// Unlike `eprintln!`, do not panic if the output is closed.
pub(crate) fn log(message: &str) {
    let _ = writeln!(std::io::stderr(), "{message}");
}

/// A panic is an error 500 of its request, like an uncaught `\Error` of PHP.
async fn without_panic<T>(future: impl Future<Output = Result<T, Error>>) -> Result<T, Error> {
    let mut future = pin!(future);
    std::future::poll_fn(|context| {
        let poll = catch_unwind(AssertUnwindSafe(|| future.as_mut().poll(context)));
        // The default hook has already written the message of the panic.
        poll.unwrap_or_else(|_| Poll::Ready(Err(Error::http(StatusCode::INTERNAL_SERVER_ERROR))))
    })
    .await
}
