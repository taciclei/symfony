//! The API of `examples/shop`, with a database.

use std::sync::Arc;

use serde::Serialize;
use symfony_app::http::StatusCode;
use symfony_app::http::header::LOCATION;
use symfony_app::validator::{Choice, Count, Email, Length, NotBlank, Positive, Range, Valid};
use symfony_app::{
    AccessToken, App, Error, Json, MapQueryString, MapRequestPayload, Path, Response, Route, State,
    Urls, User, hash_equals, payload,
};

use crate::store::{Product, Store};

payload! {
    struct Filter {
        #[assert(Positive)]
        page: i64 = 1,
        #[assert(Range::between(1, 100))]
        limit: i64 = 30,
        #[assert(Choice(&["name", "price"]))]
        sort: String = "name".into(),
    }
}

payload! {
    struct Line {
        #[assert(NotBlank, Length::max(20))]
        sku: String,
        #[assert(Positive)]
        quantity: i64,
    }
}

payload! {
    struct Order {
        #[assert(NotBlank, Email)]
        email: String,
        #[assert(Valid, Count::min(1))]
        lines: Vec<Line>,
        #[assert(Length::max(200))]
        note: Option<String>,
    }
}

#[derive(Serialize)]
struct Page {
    items: Vec<Product>,
    next: String,
}

async fn list(
    store: State<Store>,
    urls: Urls,
    MapQueryString(filter): MapQueryString<Filter>,
) -> Result<Json<Page>, Error> {
    let by_price = filter.sort == "price";
    let items = store.page(filter.page, filter.limit, by_price).await?;
    // PHP writes 9.2233720368548E+18 after the last integer. Here it is an error.
    let error = || Error::http(StatusCode::INTERNAL_SERVER_ERROR);
    let page = filter.page.checked_add(1).ok_or_else(error)?;
    let next = (("page", page), ("sort", &filter.sort));
    let next = urls.generate("api_products", next)?;
    Ok(Json(Page { items, next }))
}

async fn show(store: State<Store>, Path(id): Path<i64>) -> Result<Json<Product>, Error> {
    let product = store.product(id).await?;
    product.map(Json).ok_or_else(Error::not_found)
}

#[derive(Serialize)]
struct Created {
    id: i64,
    lines: usize,
}

async fn order(
    store: State<Store>,
    urls: Urls,
    MapRequestPayload(order): MapRequestPayload<Order>,
) -> Result<Response, Error> {
    let lines: Vec<_> = order
        .lines
        .into_iter()
        .map(|l| (l.sku, l.quantity))
        .collect();
    let count = lines.len();
    let id = store.order(order.email, order.note, lines).await?;
    Response::json(&Created { id, lines: count })?
        .with_status(StatusCode::CREATED)
        // The shop has no route for an order.
        .with_header(LOCATION, &urls.generate("api_product", ("id", id))?)
}

async fn user(_: Arc<Store>, token: String) -> Result<Option<User>, Error> {
    Ok(hash_equals("jeton-essai", &token).then(|| User::new("ada", &["ROLE_API"])))
}

pub fn app(store: Store) -> App<Store> {
    App::new(store)
        .firewall(AccessToken::new("/api", user).role("ROLE_API"))
        .route(Route::get("api_products", "/api/products", list))
        .route(Route::get("api_product", "/api/products/{id}", show).requirement("id", r"\d+"))
        .route(Route::post("api_order", "/api/orders", order))
}
