//! The answers of the original Symfony, in responses.json, to the requests of
//! cases.json. `symfony/record.php` writes them from `symfony/app.php`.

#[path = "../examples/shop/app.rs"]
mod shop;

use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};
use symfony_app::http::header::{HeaderName, HeaderValue};
use symfony_app::http::{Method, StatusCode};
use symfony_app::validator::{self as assert, *};
use symfony_app::{
    App, BackedEnum, DateTimeImmutable, Error, Json, MapQueryString, MapRequestPayload, Path,
    Request, Response, Route, Urls, Uuid, backed_enum, payload,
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

backed_enum! {
    enum Status: string {
        Draft = "draft",
        Live = "live",
    }
}

backed_enum! {
    enum Level: int {
        Low = 1,
        Zero = 0,
        Below = -2,
    }
}

payload! {
    /// The types that JSON does not have.
    #[derive(Serialize)]
    struct Event {
        id: Uuid,
        at: DateTimeImmutable,
        status: Status,
        #[assert(NotNull)]
        end: Option<DateTimeImmutable> = DateTimeImmutable::parse("2026-01-01"),
        parent: Option<Uuid>,
        level: Option<Level>,
        states: Vec<Status> = Vec::new(),
        days: Vec<DateTimeImmutable> = Vec::new(),
        links: Option<Vec<Uuid>>,
        #[assert(NotBlank)]
        other: Level = Level::Low,
    }
}

payload! {
    /// The constraints that Sample does not have.
    #[derive(Serialize)]
    struct Rules {
        #[assert(NotNull)]
        set: Option<String> = Some("a".into()),
        #[assert(Regex::new("/^[a-z&&]+$/"))]
        word: String = "a".into(),
        #[assert(Regex::new(r"/^\w[^\W\d]\/?$/iu"))]
        wide: String = "ab".into(),
        #[assert(Regex::not(r"#<script|\$#i"))]
        clean: Option<String>,
        #[assert(Url::new())]
        url: String = String::new(),
        #[assert(Url::new().protocols(&["ftp", "https"]).relative_protocol(true).require_tld(false))]
        link: Option<String>,
        #[assert(assert::Uuid::new())]
        uuid: String = String::new(),
        #[assert(assert::Uuid::versions(&[4, 8]))]
        random: String = String::new(),
        #[assert(assert::Uuid::time_based())]
        dated: String = String::new(),
        #[assert(assert::Uuid::loose())]
        loose: Option<String>,
        #[assert(GreaterThan::new(0), LessThan::new(10))]
        count: i64 = 1,
        #[assert(GreaterThanOrEqual::new(0.5), LessThanOrEqual::new(2))]
        ratio: f64 = 1.0,
        #[assert(GreaterThanOrEqual::new(-3), LessThanOrEqual::new(3.5))]
        offset: Option<i64>,
    }
}

payload! {
    /// The comparisons, and the texts with a date or an address.
    #[derive(Serialize)]
    #[serde(rename_all = "camelCase")]
    struct Bounds {
        #[assert(GreaterThan::new("2026-01-01"))]
        after: Option<DateTimeImmutable>,
        #[assert(GreaterThanOrEqual::new("2026-01-01T12:00:00+02:00"), LessThanOrEqual::new("2026-12-31 23:59:59.5"))]
        within: Option<DateTimeImmutable>,
        #[assert(LessThan::new("today"))]
        past: Option<DateTimeImmutable>,
        #[assert(GreaterThan::new("now"))]
        future: Option<DateTimeImmutable>,
        #[assert(EqualTo::new("2026-05-01 09:30"), NotEqualTo::new("2026-05-01"))]
        exact: Option<DateTimeImmutable>,
        #[assert(NotEqualTo::new("2026-05-01"))]
        other: Option<DateTimeImmutable>,
        #[assert(Range::between("1500-02-01", "2026-06-30"))]
        period: Option<DateTimeImmutable>,
        #[assert(GreaterThan::new("b"))]
        word: Option<String>,
        #[assert(LessThanOrEqual::new("10"))]
        version: Option<String>,
        #[assert(EqualTo::new("1.0"))]
        same: Option<String>,
        #[assert(NotEqualTo::new("1e1"), GreaterThanOrEqual::new(""), LessThan::new("~"))]
        different: Option<String>,
        #[assert(EqualTo::new(3))]
        three: Option<i64>,
        #[serialized_name("notFive")]
        #[assert(NotEqualTo::new(5), PositiveOrZero)]
        not_five: Option<i64>,
        #[assert(DivisibleBy::new(4), NegativeOrZero)]
        fourth: Option<i64>,
        #[assert(DivisibleBy::new(0.1))]
        step: Option<i64>,
        #[assert(DivisibleBy::new(0.1), NotEqualTo::new(0.5))]
        tenth: Option<f64>,
        #[assert(DivisibleBy::new(3), EqualTo::new(6), Negative)]
        third: Option<f64>,
        #[assert(IsTrue)]
        accepted: Option<bool>,
        #[assert(IsFalse)]
        refused: Option<bool>,
        #[assert(Date)]
        date: String = String::new(),
        #[assert(Time::new())]
        time: String = String::new(),
        #[assert(Time::without_seconds())]
        minutes: Option<String>,
        #[assert(DateTime::new())]
        moment: String = String::new(),
        #[assert(DateTime::format(r"j/n/Y \a\t G:i"))]
        written: Option<String>,
        #[assert(Ip::new())]
        ip: String = String::new(),
        #[assert(Ip::v6())]
        ipv6: Option<String>,
        #[serialized_name("anyIp")]
        #[assert(Ip::all())]
        any_ip: Option<String>,
        #[serialized_name("publicIp")]
        #[assert(Ip::all().only_public())]
        public_ip: Option<String>,
    }
}

payload! {
    /// The constraints of the values of a list.
    #[derive(Serialize)]
    struct Lists {
        #[assert(Unique, All((NotBlank, Length::max(3))))]
        texts: Vec<String> = Vec::new(),
        #[assert(All(Positive), Unique)]
        integers: Vec<i64> = Vec::new(),
        #[assert(Unique, All(DivisibleBy::new(0.5)))]
        floats: Vec<f64> = Vec::new(),
        #[assert(Unique)]
        booleans: Vec<bool> = Vec::new(),
        #[assert(Unique)]
        states: Vec<Status> = Vec::new(),
        #[assert(Unique, All((GreaterThan::new("2026-01-01"), LessThan::new("2027-01-01"))))]
        days: Vec<DateTimeImmutable> = Vec::new(),
        #[assert(Unique)]
        links: Vec<Uuid> = Vec::new(),
        #[assert(Unique, All((Count::min(1), All(Choice(&["a", "b"])))))]
        groups: Vec<Vec<String>> = Vec::new(),
        #[assert(Unique, Valid)]
        prices: Vec<Money> = Vec::new(),
        #[assert(All(Email))]
        emails: Option<Vec<String>>,
    }
}

payload! {
    #[derive(Serialize)]
    struct Part {
        #[assert(NotBlank)]
        name: String = "a".into(),
        #[assert(Groups(&["create"], Positive))]
        size: i64 = 1,
        #[assert(Groups(&["Default", "update", "create"], Length::max(2)))]
        code: String = String::new(),
        #[assert(Groups(&["Part"], NotBlank))]
        own: String = String::new(),
    }
}

impl Default for Part {
    fn default() -> Self {
        Self {
            name: "a".into(),
            size: 1,
            code: String::new(),
            own: String::new(),
        }
    }
}

payload! {
    /// The validation groups.
    #[derive(Serialize)]
    struct Grouped {
        #[assert(Length::max(3), Groups(&["create"], NotBlank))]
        title: String = String::new(),
        #[assert(Groups(&["create", "update"], Positive), LessThan::new(5))]
        count: i64 = 1,
        #[assert(
            Groups(&["create", "update"], All((NotBlank, Length::max(2)))),
            Groups(&["Default", "update"], Count::min(1))
        )]
        tags: Vec<String> = vec!["a".into()],
        #[assert(Groups(&["create", "update"], All(GreaterThan::new("2026-01-01"))))]
        days: Vec<DateTimeImmutable> = Vec::new(),
        #[assert(Valid, Groups(&["create"], Unique))]
        parts: Vec<Part> = Vec::new(),
        #[assert(Groups(&["update", "create"], Valid), Groups(&["update"], NotNull))]
        main: Option<Part> = Some(Part::default()),
        #[assert(Groups(&["Default"], Valid), NotNull)]
        spare: Option<Part> = Some(Part::default()),
        #[assert(Groups(&["Grouped"], NotBlank))]
        own: Option<String> = Some("a".into()),
    }
}

payload! {
    /// The name of a route and its parameters.
    struct Target {
        route: String,
        names: Vec<String> = Vec::new(),
        values: Vec<String> = Vec::new(),
    }
}

async fn grouped(MapRequestPayload(grouped): MapRequestPayload<Grouped>) -> Json<Grouped> {
    Json(grouped)
}

async fn url(
    urls: Urls,
    MapRequestPayload(target): MapRequestPayload<Target>,
) -> Result<Json<String>, Error> {
    let names = target.names.iter().map(String::as_str);
    let parameters: Vec<_> = names.zip(&target.values).collect();
    Ok(Json(urls.generate(&target.route, &parameters[..])?))
}

async fn id(
    urls: Urls,
    Path((id, status, level)): Path<(Uuid, Status, Level)>,
) -> Result<Json<(Uuid, Status, Level, String)>, Error> {
    let parameters = (
        ("id", id),
        ("status", status.backing()),
        ("level", level.backing()),
        ("page", 2),
    );
    let url = urls.generate("id", parameters)?;
    Ok(Json((id, status, level, url)))
}

#[derive(Serialize)]
struct Word {
    word: String,
    url: String,
}

async fn word(urls: Urls, Path(word): Path<String>) -> Result<Json<Word>, Error> {
    let url = urls.generate("word", [("word", &word), ("q", &word)])?;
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
        .route(Route::post(
            "event",
            "/check/event",
            async |MapRequestPayload(event): MapRequestPayload<Event>| Json(event),
        ))
        .route(Route::get(
            "event_query",
            "/check/event",
            async |MapQueryString(event): MapQueryString<Event>| Json(event),
        ))
        .route(Route::post(
            "rules",
            "/check/rules",
            async |MapRequestPayload(rules): MapRequestPayload<Rules>| Json(rules),
        ))
        .route(Route::get(
            "rules_query",
            "/check/rules",
            async |MapQueryString(rules): MapQueryString<Rules>| Json(rules),
        ))
        .route(Route::post(
            "bounds",
            "/check/bounds",
            async |MapRequestPayload(bounds): MapRequestPayload<Bounds>| Json(bounds),
        ))
        .route(Route::get(
            "bounds_query",
            "/check/bounds",
            async |MapQueryString(bounds): MapQueryString<Bounds>| Json(bounds),
        ))
        .route(Route::post(
            "lists",
            "/check/lists",
            async |MapRequestPayload(lists): MapRequestPayload<Lists>| Json(lists),
        ))
        .route(Route::post("groups", "/check/groups", grouped))
        .route(
            Route::post("groups_create", "/check/groups/create", grouped)
                .validation_groups(&["create"]),
        )
        .route(
            Route::get(
                "groups_query",
                "/check/groups/create",
                async |MapQueryString(grouped): MapQueryString<Grouped>| Json(grouped),
            )
            .validation_groups(&["create"]),
        )
        .route(
            Route::post("groups_update", "/check/groups/update", grouped)
                .validation_groups(&["update", "Default", "create"]),
        )
        .route(
            Route::post("groups_all", "/check/groups/all", grouped)
                .validation_groups(&["Default", "create", "update", "Grouped", "none"]),
        )
        .route(
            Route::post("groups_own", "/check/groups/own", grouped).validation_groups(&["Grouped"]),
        )
        .route(
            Route::get(
                "posts",
                "/check/posts/{page}",
                async |Path(page): Path<i64>| Json(page),
            )
            .requirement("page", r"\d+")
            .default("page", 1),
        )
        .route(Route::put(
            "post",
            "/check/posts/{slug}",
            async |Path(slug): Path<String>| Json(slug),
        ))
        .route(
            Route::get(
                "archive",
                "/check/archive/{year}/{month}/{status}",
                async |Path(date): Path<(i64, Option<i64>, Option<Status>)>| Json(date),
            )
            .default("year", 2026)
            .optional("month")
            .optional("status"),
        )
        .route(
            Route::get(
                "file",
                "/check/files/{name}.{format}",
                async |Path(file): Path<(String, String)>| Json(file),
            )
            .default("format", "json"),
        )
        .route(
            Route::get(
                "important",
                "/check/important/{!page}",
                async |Path(page): Path<i64>| Json(page),
            )
            .default("page", 1),
        )
        .route(
            Route::get(
                "middle",
                "/check/middle/{first}/x/{second}",
                async |Path(texts): Path<(String, String)>| Json(texts),
            )
            .default("first", "a")
            .default("second", "b"),
        )
        .route(
            Route::get(
                "free",
                "/check/free/{text}",
                async |Path(text): Path<String>| Json(text),
            )
            .requirement("text", ".*")
            .default("text", "none"),
        )
        .route(Route::post("urls", "/check/urls", url))
        .route(Route::get(
            "item",
            "/check/items/{number}",
            async |Path(number): Path<i64>| Json(number),
        ))
        .route(Route::put(
            "item_put",
            "/check/items/{number}",
            async |Path(number): Path<i64>| Json(("put", number)),
        ))
        .route(Route::patch(
            "item_patch",
            "/check/items/{number}",
            async |Path(number): Path<i64>| Json(("patch", number)),
        ))
        .route(Route::delete(
            "item_delete",
            "/check/items/{number}",
            async |Path(_): Path<i64>| Response::new("").with_status(StatusCode::NO_CONTENT),
        ))
        .route(Route::get("id", "/check/ids/{id}/{status}/{level}", id))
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
    compare(include_str!("cases.json"), include_str!("responses.json")).await;
}

/// `symfony/compare.py` runs this test, and gives the names of the two files.
#[tokio::test]
#[ignore = "this needs PHP"]
async fn random_answers_are_the_ones_of_symfony() {
    let read = |name| std::fs::read_to_string(std::env::var(name).unwrap()).unwrap();
    compare(&read("CASES"), &read("RESPONSES")).await;
}

async fn compare(cases: &str, answers: &str) {
    let cases: BTreeMap<String, Case> = serde_json::from_str(cases).unwrap();
    let mut answers: BTreeMap<String, Answer> = serde_json::from_str(answers).unwrap();
    assert_eq!(cases.len(), answers.len());
    let app = app();
    let mut wrong = 0;
    for (name, case) in cases {
        let mut expected = answers.remove(&name).unwrap();
        adapt(&name, &case, &mut expected);
        let head = case.method == "HEAD";
        let sent = case.body.clone();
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
            eprintln!("{name}\n  {sent}\n  expected {expected:?}\n  actual   {actual:?}");
        }
    }
    assert_eq!(wrong, 0, "Different answers");
}
