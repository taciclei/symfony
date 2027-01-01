//! Find the route of a request, and write the URL of a route.

use std::collections::HashMap;
use std::fmt::Write;

use http::Method;
use regex::{Regex, RegexBuilder};

use crate::error::Error;
use crate::input::{lossy, percent_decode};
use crate::parameters::UrlParameters;

/// `RouteCompiler::SEPARATORS`
const SEPARATORS: &str = "/,;.:-_~+*=@|";

/// A path with its name, its methods and the requirements of its parameters.
pub(crate) struct Definition {
    pub(crate) name: &'static str,
    pub(crate) path: &'static str,
    pub(crate) methods: Vec<Method>,
    pub(crate) requirements: Vec<(&'static str, &'static str)>,
}

enum Token {
    Text(String),
    Variable {
        /// The separator before the variable, or nothing.
        prefix: String,
        name: &'static str,
        accepts: Regex,
    },
}

struct Compiled {
    name: &'static str,
    methods: Vec<Method>,
    tokens: Vec<Token>,
    /// The text before the first parameter, which rules most routes out.
    prefix: &'static str,
    /// None if the path has no parameter.
    regex: Option<Regex>,
    trailing_slash: bool,
    trailing_variable: bool,
}

impl Compiled {
    fn allows(&self, method: &Method) -> bool {
        self.methods.is_empty() || self.methods.contains(method)
    }
}

pub(crate) enum Match {
    Found {
        route: usize,
        parameters: Vec<String>,
    },
    /// The same path with or without its last slash has a route.
    Redirect(String),
    NotFound,
    MethodNotAllowed(Vec<Method>),
}

/// The routes of the application.
#[derive(Default)]
pub struct Router {
    routes: Vec<Compiled>,
    names: HashMap<&'static str, usize>,
    /// The routes without parameters, by path without the last slash.
    fixed: HashMap<&'static str, Vec<usize>>,
    variable: Vec<usize>,
}

impl Router {
    /// # Panics
    ///
    /// If the path or a requirement is wrong, or if the name is already known.
    pub(crate) fn add(&mut self, definition: Definition) {
        let index = self.routes.len();
        let (name, path) = (definition.name, definition.path);
        assert!(path.starts_with('/'), "The path {path} must start with /.");
        assert!(
            self.names.insert(name, index).is_none(),
            "Two routes have the name {name}."
        );
        let route = compile(definition);
        if route.regex.is_some() {
            self.variable.push(index);
        } else {
            self.fixed.entry(trimmed(path)).or_default().push(index);
        }
        self.routes.push(route);
    }

    pub(crate) fn name(&self, route: usize) -> Option<&'static str> {
        self.routes.get(route).map(|route| route.name)
    }

    pub(crate) fn find(&self, method: &Method, path: &str, encoded: &str) -> Match {
        let path = if path.is_empty() { "/" } else { path };
        // The expressions of Symfony never match a path that is not UTF-8.
        if path.contains(char::REPLACEMENT_CHARACTER)
            && String::from_utf8(percent_decode(encoded.as_bytes())).is_err()
        {
            return Match::NotFound;
        }
        let mut allowed = Vec::new();
        if let Some((route, parameters)) = self.search(method, path, &mut allowed) {
            return Match::Found { route, parameters };
        }
        if !allowed.is_empty() {
            return Match::MethodNotAllowed(allowed);
        }
        let other = match encoded.trim_end_matches('/') {
            "" => return Match::NotFound,
            trimmed if trimmed == encoded => format!("{encoded}/"),
            trimmed => trimmed.to_owned(),
        };
        if matches!(*method, Method::GET | Method::HEAD)
            && self
                .search(
                    method,
                    &lossy(percent_decode(other.as_bytes())),
                    &mut allowed,
                )
                .is_some()
        {
            return Match::Redirect(other);
        }
        Match::NotFound
    }

    /// `CompiledUrlMatcherTrait::doMatch()`
    fn search(
        &self,
        method: &Method,
        path: &str,
        allowed: &mut Vec<Method>,
    ) -> Option<(usize, Vec<String>)> {
        // Browsers resolve these segments before they send a request.
        if path.contains("/.") && path.split('/').any(|part| matches!(part, "." | "..")) {
            return None;
        }
        let short = trimmed(path);
        let method = match *method {
            Method::HEAD => &Method::GET,
            _ => method,
        };
        let fixed = self.fixed.get(short).map_or(&[][..], Vec::as_slice);
        // The first route wins, with or without parameters.
        let mut fixed = fixed.iter().copied().peekable();
        let mut variable = self.variable.iter().copied().peekable();
        while let Some(index) = match (fixed.peek(), variable.peek()) {
            (Some(left), Some(right)) if left < right => fixed.next(),
            (Some(_), None) => fixed.next(),
            _ => variable.next(),
        } {
            let route = &self.routes[index];
            let mut parameters = Vec::new();
            let mut keeps_slash = false;
            if let Some(regex) = &route.regex {
                if !path.starts_with(route.prefix) {
                    continue;
                }
                let Some(mut captures) = regex.captures(path) else {
                    continue;
                };
                if route.trailing_variable && short != path {
                    keeps_slash = true;
                    let last = captures.iter().last().flatten();
                    let last = last.map_or("", |text| text.as_str());
                    if !path.ends_with("//")
                        && (route.trailing_slash || !last.ends_with('/'))
                        && let Some(other) = regex.captures(short)
                    {
                        if route.trailing_slash {
                            captures = other;
                        } else {
                            keeps_slash = false;
                        }
                    }
                }
                let values = captures.iter().skip(1).flatten();
                parameters.extend(values.map(|value| value.as_str().to_owned()));
            } else if short != path && path.ends_with("//") {
                continue;
            }
            if path != "/" && !keeps_slash && route.trailing_slash == (short == path) {
                if *method == Method::GET && route.allows(method) && short != "/" {
                    allowed.clear();
                    return None;
                }
                continue;
            }
            if route.allows(method) {
                return Some((index, parameters));
            }
            for method in &route.methods {
                if !allowed.contains(method) {
                    allowed.push(method.clone());
                }
            }
        }
        None
    }

    /// `$this->generateUrl($name, $parameters)`: the parameters that are not in
    /// the path go to the query string.
    pub fn generate(&self, name: &str, parameters: impl UrlParameters) -> Result<String, Error> {
        let mut all = Vec::new();
        parameters.each(&mut |name, value| all.push((name, value)));
        let parameters = all;
        let error = |message: &str| {
            let message = format!("Cannot generate the URL of the route \"{name}\": {message}");
            Error::from(std::io::Error::other(message))
        };
        let route = self.names.get(name).map(|index| &self.routes[*index]);
        let route = route.ok_or_else(|| error("it does not exist."))?;
        let mut used = vec![false; parameters.len()];
        let mut url = String::new();
        for token in route.tokens.iter().rev() {
            match token {
                Token::Text(text) => url.insert_str(0, text),
                Token::Variable {
                    prefix,
                    name,
                    accepts,
                } => {
                    let position = parameters.iter().position(|(known, _)| known == name);
                    let position = position
                        .ok_or_else(|| error(&format!("the parameter \"{name}\" is missing.")))?;
                    used[position] = true;
                    let value = parameters[position].1.to_string();
                    let decoded = value.replace("%2F", "/");
                    if !accepts.is_match(&decoded)
                        || symfony_shared::adds_dots(prefix, &decoded, &url)
                    {
                        return Err(error(&format!("\"{value}\" is not a valid \"{name}\".")));
                    }
                    url.insert_str(0, &value);
                    url.insert_str(0, prefix);
                }
            }
        }
        let path = symfony_shared::encode_path(&url).unwrap_or_default();
        let mut url = String::from_utf8_lossy(&path).into_owned();
        let mut query = String::new();
        for ((name, value), used) in parameters.iter().zip(used) {
            if !used {
                query.push(if query.is_empty() { '?' } else { '&' });
                encode(&mut query, name);
                query.push('=');
                encode(&mut query, &value.to_string());
            }
        }
        let query = symfony_shared::restore_query(&query).unwrap_or_default();
        url.push_str(&String::from_utf8_lossy(&query));
        Ok(url)
    }
}

/// `rawurlencode()`
fn encode(output: &mut String, text: &str) {
    for byte in text.bytes() {
        if byte.is_ascii_alphanumeric() || b"-._~".contains(&byte) {
            output.push(char::from(byte));
        } else {
            let _ = write!(output, "%{byte:02X}");
        }
    }
}

/// The path without its last slashes, or "/".
fn trimmed(path: &str) -> &str {
    match path.trim_end_matches('/') {
        "" => "/",
        path => path,
    }
}

/// `RouteCompiler::compilePattern()`, for the syntax of the `regex` crate. This
/// crate has no backreferences nor assertions, but its time is always linear.
fn compile(definition: Definition) -> Compiled {
    let Definition { path, .. } = definition;
    let build = |pattern: &str, folded| {
        let mut builder = RegexBuilder::new(pattern);
        builder.dot_matches_new_line(true).case_insensitive(folded);
        builder
            .build()
            .unwrap_or_else(|error| panic!("The path {path} has a wrong requirement: {error}"))
    };
    let mut tokens = Vec::new();
    let mut names = Vec::new();
    let mut pattern = String::from("^");
    let mut rest = path;
    while let Some((before, after)) = rest.split_once('{') {
        let (name, after) = after
            .split_once('}')
            .unwrap_or_else(|| panic!("The path {path} has a \"{{\" without \"}}\"."));
        assert!(
            !name.is_empty() && !names.contains(&name),
            "The path {path} has a parameter without a name, or two with the same one."
        );
        names.push(name);
        pattern.push_str(&regex::escape(before));
        let separated = before.ends_with(|last| SEPARATORS.contains(last));
        let (text, prefix) = before.split_at(before.len() - usize::from(separated));
        if !text.is_empty() {
            tokens.push(Token::Text(text.to_owned()));
        }
        let requirement = definition.requirements.iter().find(|(key, _)| *key == name);
        let requirement = match requirement {
            Some((_, requirement)) => {
                let requirement = requirement.strip_prefix('^').unwrap_or(requirement);
                requirement
                    .strip_suffix('$')
                    .unwrap_or(requirement)
                    .to_owned()
            }
            None => {
                // The next text that separates the parameters is not in them.
                let next = without_parameters(after).chars().next();
                let next = next.filter(|next| *next != '/' && SEPARATORS.contains(*next));
                format!(
                    "[^/{}]+",
                    next.map(|c| format!("\\{c}")).unwrap_or_default()
                )
            }
        };
        pattern.push_str(&format!("({requirement})"));
        tokens.push(Token::Variable {
            prefix: prefix.to_owned(),
            name,
            accepts: build(&format!("^(?:{requirement})$"), true),
        });
        rest = after;
    }
    for (name, _) in &definition.requirements {
        assert!(names.contains(name), "The path {path} has no \"{name}\".");
    }
    if !rest.is_empty() {
        tokens.push(Token::Text(rest.to_owned()));
    }
    let trailing_slash = path != "/" && path.ends_with('/');
    pattern.push_str(&regex::escape(rest.strip_suffix('/').unwrap_or(rest)));
    pattern.push_str("/?$");
    let regex = (!names.is_empty()).then(|| build(&pattern, false));
    assert!(
        regex
            .as_ref()
            .is_none_or(|regex| regex.captures_len() == names.len() + 1),
        "The groups in the requirements of {path} must start with \"(?:\"."
    );
    Compiled {
        name: definition.name,
        methods: definition.methods,
        prefix: path.split('{').next().unwrap_or_default(),
        regex,
        trailing_slash,
        trailing_variable: !names.is_empty() && matches!(rest, "" | "/"),
        tokens,
    }
}

fn without_parameters(path: &str) -> String {
    let mut text = String::new();
    let mut rest = path;
    while let Some((before, after)) = rest.split_once('{') {
        text.push_str(before);
        rest = after.split_once('}').map_or("", |(_, after)| after);
    }
    text + rest
}

#[cfg(test)]
mod tests {
    use super::*;

    fn router(paths: &[(&'static str, &'static str, &[Method])]) -> Router {
        let mut router = Router::default();
        for (name, path, methods) in paths {
            router.add(Definition {
                name,
                path,
                methods: methods.to_vec(),
                requirements: Vec::new(),
            });
        }
        router
    }

    fn found(router: &Router, method: Method, path: &str) -> String {
        match router.find(&method, path, path) {
            Match::Found { route, parameters } => format!("{route} {}", parameters.join(" ")),
            Match::Redirect(path) => format!("-> {path}"),
            Match::NotFound => "404".into(),
            Match::MethodNotAllowed(methods) => format!("405 {methods:?}"),
        }
    }

    #[test]
    fn the_first_route_wins() {
        let router = router(&[
            ("a", "/{any}/new", &[]),
            ("b", "/posts/new", &[]),
            ("c", "/posts/{id}", &[Method::GET]),
            ("d", "/posts/{id}", &[Method::PUT, Method::DELETE]),
            ("e", "/posts/all/", &[Method::GET]),
            ("f", "/{x}{y}", &[Method::PATCH]),
        ]);
        for (method, path, expected) in [
            (Method::GET, "/posts/new", "0 posts"),
            (Method::GET, "/posts/7", "2 7"),
            (Method::HEAD, "/posts/7", "2 7"),
            (Method::DELETE, "/posts/7", "3 7"),
            (Method::POST, "/posts/7", "405 [GET, PUT, DELETE]"),
            (Method::GET, "/posts/7/", "-> /posts/7"),
            (Method::GET, "/posts/all", "2 all"),
            (Method::GET, "/posts/all/", "-> /posts/all"),
            (Method::PATCH, "/abc", "5 ab c"),
            (Method::GET, "", "404"),
        ] {
            assert_eq!(found(&router, method, path), expected, "{path}");
        }
    }

    #[test]
    fn a_wrong_url_is_not_generated() {
        let router = router(&[("a", "/{x}/{y}", &[])]);
        let url = |x: &str, y: &str| router.generate("a", [("x", x), ("y", y)]).ok();
        assert_eq!(url("1", "é"), Some("/1/%C3%A9".into()));
        assert_eq!(url("1", ".."), None);
        assert_eq!(url("1", "a/b"), None);
        assert!(router.generate("a", ("x", 1)).is_err());
        assert!(router.generate("b", ()).is_err());
    }
}
