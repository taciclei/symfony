//! The answers of the original Symfony, in responses.json, to the requests of
//! cases.json. `symfony/record.php` writes them from `symfony/app.php`.

#[path = "../examples/shop/app.rs"]
mod shop;

use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};
use symfony_app::http::header::{HeaderName, HeaderValue};
use symfony_app::http::{Method, StatusCode};
use symfony_app::validator::{Choice, Count, Email, Length, NotBlank, Positive, Range, Valid};
use symfony_app::{
    App, Error, Json, MapQueryString, MapRequestPayload, Path, Request, Response, Route, Urls,
    payload,
};

payload! {
    #[derive(Serialize)]
    struct Money {
        amount: i64,
        currency: String,
    }
}

payload! {
    #[derive(Serialize)]
    struct Holder {
        price: Money,
    }
}

payload! {
    /// The class of the same name in app.php.
    #[derive(Serialize)]
    struct Sample {
        /// A comment of a property.
        #[assert(Length::exactly(3))]
        code: String,
        #[assert(Length::min(2))]
        name: String,
        #[assert(Range::between(0.0, 1.5))]
        ratio: f64,
        active: bool,
        #[assert(Count::between(1, 2))]
        tags: Vec<String>,
        #[assert(NotBlank)]
        title: Option<String> = Some("none".into()),
        #[assert(Positive)]
        rank: Option<i64>,
        #[assert(Length::between(2, 5), Email)]
        short: String = "a@b.c".into(),
        #[assert(Valid)]
        price: Option<Money>,
        #[assert(Count::exactly(2))]
        pair: Option<Vec<i64>>,
        #[assert(Length::max(1))]
        one: String = String::new(),
        #[assert(Choice(&[1, 2]))]
        level: i64 = 1,
    }
}

#[derive(Serialize)]
struct Word {
    word: String,
    url: String,
}

async fn word(urls: Urls, Path(word): Path<String>) -> Result<Json<Word>, Error> {
    let url = urls.generate("word", &[("word", &word), ("q", &word)])?;
    Ok(Json(Word { word, url }))
}

const FLOATS: [f64; 16] = [
    0.1,
    1.0,
    -0.0,
    1e15,
    1e16,
    1.5e17,
    1e21,
    1e-4,
    1.5e-5,
    1e-7,
    123456789.125,
    5e-324,
    1.7976931348623157e308,
    100000.0,
    0.30000000000000004,
    -12.5,
];

fn app() -> App<shop::Products> {
    let methods = [Method::POST, Method::PUT];
    shop::app()
        .route(Route::new(
            "check",
            "/check",
            &methods,
            async |MapRequestPayload(sample): MapRequestPayload<Sample>| Json(sample),
        ))
        .route(Route::post(
            "holder",
            "/check/holder",
            async |MapRequestPayload(holder): MapRequestPayload<Holder>| Json(holder),
        ))
        .route(Route::get(
            "check_query",
            "/check/query",
            async |MapQueryString(sample): MapQueryString<Sample>| Json(sample),
        ))
        .route(
            Route::get(
                "word_file",
                "/check/words/{word}.{extension}",
                async |Path((word, extension)): Path<(String, String)>| Json([extension, word]),
            )
            .requirement("extension", "txt|csv"),
        )
        .route(Route::get("word", "/check/words/{word}", word))
        .route(
            Route::get(
                "path",
                "/check/paths/{path}/end",
                async |Path(path): Path<String>| Json(path),
            )
            .requirement("path", ".+"),
        )
        .route(Route::get("slash", "/check/slash/", async || Json(())))
        .route(Route::get("floats", "/check/floats", async || Json(FLOATS)))
        .route(Route::get("failure", "/check/failure", async || {
            Err::<Response, _>(Error::from(std::io::Error::other("secret")))
        }))
        .route(Route::get("cached", "/check/cached", async || {
            let response = Response::json::<[u8]>(&[])?;
            let name = HeaderName::from_static("cache-control");
            let response = response.with_header(name, "max-age=60")?;
            response.with_header(HeaderName::from_static("etag"), "\"a\"")
        }))
}

#[derive(Deserialize)]
struct Case {
    method: String,
    uri: String,
    headers: BTreeMap<String, String>,
    #[serde(default)]
    body: String,
}

#[derive(Debug, Deserialize, PartialEq)]
struct Answer {
    status: u16,
    headers: BTreeMap<String, String>,
    body: String,
}

fn request(case: Case) -> Request {
    let mut request = Request::new(case.method.parse().unwrap(), &case.uri);
    for (name, value) in case.headers {
        let name: HeaderName = name.parse().unwrap();
        request
            .headers
            .insert(name, HeaderValue::from_str(&value).unwrap());
    }
    request.body = case.body.into();
    request
}

/// What this library does on purpose in another way.
fn adapt(name: &str, case: &Case, answer: &mut Answer) {
    // A message has the name of the structure, which has no namespace.
    answer.body = answer.body.replace(r"Shop\\", "");
    let html = answer.headers.get("content-type");
    let html = html.is_some_and(|value| value.to_lowercase().starts_with("text/html"));
    if html && answer.status == 301 {
        // The target is a path, and the client does not need the page.
        answer.headers.remove("content-type");
        let location = answer.headers.get_mut("location").unwrap();
        *location = location.replace("http://localhost", "");
        answer.body.clear();
    } else if html {
        // Every error is in JSON, even for a client that did not ask for it.
        let status = StatusCode::from_u16(answer.status).unwrap();
        answer
            .headers
            .insert("content-type".into(), "application/problem+json".into());
        answer.body = format!(
            r#"{{"type":"https:\/\/tools.ietf.org\/html\/rfc2616#section-10","title":"An error occurred","status":{},"detail":"{}"}}"#,
            answer.status,
            status.canonical_reason().unwrap()
        );
    }
    // A list forgets the keys that it had in the request.
    let keys: &[(&str, &str)] = match name {
        "order: invalid lines with names" => &[("lines[a]", "lines[0]"), ("lines[5]", "lines[1]")],
        "check: object as list" => &[(r#"{"k":"v"}"#, r#"["v"]"#)],
        "check query: nested keys" => &[(r#"{"3":"c","4":"b"}"#, r#"["c","b"]"#)],
        // serde_json does not tell -0 from -0.0.
        "check: negative zero" => &[("\"ratio\":0,", "\"ratio\":-0,")],
        "check query: odd names" => &[(r#"{"a":"c"}"#, r#"["c"]"#)],
        _ => &[],
    };
    for (from, to) in keys {
        assert!(answer.body.contains(from), "{name}");
        answer.body = answer.body.replace(from, to);
    }
    if case.method == "HEAD" {
        // The server removes the body, and keeps its length.
        answer.body.clear();
    }
}

#[tokio::test]
async fn answers_are_the_ones_of_symfony() {
    let cases: BTreeMap<String, Case> = serde_json::from_str(include_str!("cases.json")).unwrap();
    let mut answers: BTreeMap<String, Answer> =
        serde_json::from_str(include_str!("responses.json")).unwrap();
    assert_eq!(cases.len(), answers.len());
    let app = app();
    let mut wrong = 0;
    for (name, case) in cases {
        let mut expected = answers.remove(&name).unwrap();
        adapt(&name, &case, &mut expected);
        let head = case.method == "HEAD";
        let response = app.handle(request(case)).await;
        let headers = response.headers.iter();
        let headers = headers.map(|(name, value)| {
            let value = value.to_str().unwrap().to_owned();
            (name.to_string(), value)
        });
        let actual = Answer {
            status: response.status.as_u16(),
            headers: headers.collect(),
            body: if head {
                String::new()
            } else {
                String::from_utf8(response.body.to_vec()).unwrap()
            },
        };
        if actual != expected {
            wrong += 1;
            eprintln!("{name}\n  expected {expected:?}\n  actual   {actual:?}");
        }
    }
    assert_eq!(wrong, 0, "Different answers");
}
