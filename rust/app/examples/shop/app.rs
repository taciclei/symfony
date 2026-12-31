//! The same API as `tests/symfony/app.php`, which is written with Symfony.

use std::sync::Arc;

use serde::Serialize;
use symfony_app::http::StatusCode;
use symfony_app::http::header::LOCATION;
use symfony_app::validator::{Choice, Count, Email, Length, NotBlank, Positive, Range, Valid};
use symfony_app::{
    AccessToken, App, Error, Json, MapQueryString, MapRequestPayload, Path, Response, Route, State,
    Urls, User, hash_equals, payload,
};

#[derive(Serialize)]
struct Money {
    amount: i64,
    currency: &'static str,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Product {
    active: bool,
    id: i64,
    name: String,
    price: Money,
    created_at: &'static str,
    tags: [&'static str; 2],
}

pub struct Products;

impl Products {
    fn get(&self, id: i64) -> Option<Product> {
        (id <= 1000).then(|| Self::make(id))
    }

    /// Nothing if the numbers are too large for the identifiers and the prices.
    fn page(&self, filter: &Filter) -> Option<Vec<Product>> {
        let last = filter.page.checked_mul(filter.limit)?;
        last.checked_mul(100)?;
        Some((last - filter.limit + 1..=last).map(Self::make).collect())
    }

    fn make(id: i64) -> Product {
        Product {
            active: true,
            id,
            name: format!("Produit {id}"),
            price: Money {
                amount: id * 100,
                currency: "EUR",
            },
            created_at: "2026-01-01T00:00:00+00:00",
            tags: ["neuf", "promo"],
        }
    }
}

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
    State(products): State<Products>,
    urls: Urls,
    MapQueryString(filter): MapQueryString<Filter>,
) -> Result<Json<Page>, Error> {
    let error = || Error::http(StatusCode::INTERNAL_SERVER_ERROR);
    let items = products.page(&filter).ok_or_else(error)?;
    let next = [
        ("page", &(filter.page + 1) as _),
        ("sort", &filter.sort as _),
    ];
    Ok(Json(Page {
        items,
        next: urls.generate("api_products", &next)?,
    }))
}

async fn show(
    State(products): State<Products>,
    Path(id): Path<i64>,
) -> Result<Json<Product>, Error> {
    products.get(id).map(Json).ok_or_else(Error::not_found)
}

#[derive(Serialize)]
struct Created {
    id: i64,
    lines: usize,
}

async fn order(
    urls: Urls,
    MapRequestPayload(order): MapRequestPayload<Order>,
) -> Result<Response, Error> {
    let created = Created {
        id: 7,
        lines: order.lines.len(),
    };
    Response::json(&created)?
        .with_status(StatusCode::CREATED)
        .with_header(
            LOCATION,
            &urls.generate("api_product", &[("id", &created.id)])?,
        )
}

async fn user(_: Arc<Products>, token: String) -> Result<Option<User>, Error> {
    Ok(if hash_equals("jeton-essai", &token) {
        Some(User::new("ada", &["ROLE_API"]))
    } else if hash_equals("jeton-lecteur", &token) {
        Some(User::new("bob", &["ROLE_USER"]))
    } else {
        None
    })
}

pub fn app() -> App<Products> {
    App::new(Products)
        .firewall(AccessToken::new("/api", user).role("ROLE_API"))
        .route(Route::get("api_products", "/api/products", list))
        .route(Route::get("api_product", "/api/products/{id}", show).requirement("id", r"\d+"))
        .route(Route::post("api_order", "/api/orders", order))
}
