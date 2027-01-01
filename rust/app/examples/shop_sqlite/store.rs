//! The products and the orders in SQLite. `benchmarks/symfony/src/Products.php`
//! has the same SQL. The witness shares this file: only the HTTP part is different.

use std::panic::{AssertUnwindSafe, catch_unwind};
use std::path::Path;
use std::sync::mpsc::{self, Sender};
use std::sync::{Arc, Mutex};

use rusqlite::types::Type;
use rusqlite::{Connection, OptionalExtension, Row, named_params};
use serde::Serialize;
use symfony_app::http::StatusCode;
use symfony_app::{DateTimeImmutable, Error};
use tokio::sync::oneshot;

const SCHEMA: &str = include_str!("schema.sql");
const SETTINGS: &str =
    "PRAGMA synchronous = NORMAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;";

macro_rules! products {
    ($end:literal) => {
        concat!(
            "SELECT id, name, amount, currency, created_at, active, ",
            "(SELECT group_concat(name, ',' ORDER BY position) FROM tags WHERE product_id = products.id) ",
            "FROM products ",
            $end
        )
    };
}
const ONE: &str = products!("WHERE id = :id");
const BY_NAME: &str = products!("ORDER BY name, id LIMIT :limit OFFSET (:page - 1) * :limit");
const BY_PRICE: &str = products!("ORDER BY amount, id LIMIT :limit OFFSET (:page - 1) * :limit");
const ORDER: &str = "INSERT INTO orders (email, note) VALUES (:email, :note)";
const LINE: &str = "INSERT INTO order_lines (order_id, position, sku, quantity) VALUES (:order, :position, :sku, :quantity)";

#[derive(Serialize)]
struct Money {
    amount: i64,
    currency: String,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Product {
    active: bool,
    id: i64,
    name: String,
    price: Money,
    created_at: DateTimeImmutable,
    tags: Vec<String>,
}

impl Product {
    fn read(row: &Row) -> rusqlite::Result<Self> {
        let date = DateTimeImmutable::parse(row.get_ref(4)?.as_str()?);
        let tags: Option<String> = row.get(6)?;
        Ok(Self {
            id: row.get(0)?,
            name: row.get(1)?,
            price: Money {
                amount: row.get(2)?,
                currency: row.get(3)?,
            },
            created_at: date.ok_or_else(|| {
                rusqlite::Error::FromSqlConversionFailure(4, Type::Text, "Invalid date".into())
            })?,
            active: row.get(5)?,
            tags: tags.map_or_else(Vec::new, |tags| tags.split(',').map(Into::into).collect()),
        })
    }
}

type Job = Box<dyn FnOnce(&mut Connection) + Send>;

/// SQLite blocks its thread, so each connection has a thread of its own, and the
/// threads of the network wait for the answers without blocking. The blocking
/// threads of Tokio do the same for any function, and take more processor time.
struct Connections {
    jobs: Sender<Job>,
}

impl Connections {
    fn new(path: &Path, count: usize) -> rusqlite::Result<Self> {
        let (jobs, queue) = mpsc::channel::<Job>();
        let queue = Arc::new(Mutex::new(queue));
        for _ in 0..count {
            let mut connection = Connection::open(path)?;
            connection.execute_batch(SETTINGS)?;
            let queue = queue.clone();
            std::thread::spawn(move || {
                // One thread waits for a query, and the next ones wait for the lock.
                let next = || queue.lock().unwrap().recv();
                // It ends with the store.
                while let Ok(job) = next() {
                    // A panic is an error of its request, and not of the next ones.
                    let _ = catch_unwind(AssertUnwindSafe(|| job(&mut connection)));
                }
            });
        }
        Ok(Self { jobs })
    }

    /// The second argument of the query tells if its request has ended without it,
    /// because of the time limit or because the client left.
    async fn run<T: Send + 'static>(
        &self,
        query: impl FnOnce(&mut Connection, &dyn Fn() -> bool) -> Result<T, Error> + Send + 'static,
    ) -> Result<T, Error> {
        let (sender, answer) = oneshot::channel();
        let job = move |connection: &mut Connection| {
            if !sender.is_closed() {
                let result = query(connection, &|| sender.is_closed());
                drop(sender.send(result));
            }
        };
        // Without a thread, the job is dropped, and the answer is an error.
        drop(self.jobs.send(Box::new(job)));
        answer.await?
    }
}

/// A SQLite database has one writer at a time. The orders wait for their only
/// connection here, and not for a lock of the file.
pub struct Store {
    readers: Connections,
    writer: Connections,
}

impl Store {
    /// Create the database if the file does not exist.
    pub fn open(path: &Path) -> rusqlite::Result<Self> {
        if !path.exists() {
            Connection::open(path)?.execute_batch(SCHEMA)?;
        }
        Ok(Self {
            readers: Connections::new(path, 4)?,
            writer: Connections::new(path, 1)?,
        })
    }

    pub async fn product(&self, id: i64) -> Result<Option<Product>, Error> {
        let query = move |connection: &mut Connection, _: &dyn Fn() -> bool| {
            let mut statement = connection.prepare_cached(ONE)?;
            let product = statement.query_row(named_params! {":id": id}, Product::read);
            Ok(product.optional()?)
        };
        self.readers.run(query).await
    }

    pub async fn page(&self, page: i64, limit: i64, by_price: bool) -> Result<Vec<Product>, Error> {
        let query = move |connection: &mut Connection, _: &dyn Fn() -> bool| {
            let sql = if by_price { BY_PRICE } else { BY_NAME };
            let mut statement = connection.prepare_cached(sql)?;
            let parameters = named_params! {":limit": limit, ":page": page};
            let products = statement.query_map(parameters, Product::read)?;
            Ok(products.collect::<rusqlite::Result<_>>()?)
        };
        self.readers.run(query).await
    }

    /// Save an order with the codes and the quantities of its lines.
    pub async fn order(
        &self,
        email: String,
        note: Option<String>,
        lines: Vec<(String, i64)>,
    ) -> Result<i64, Error> {
        let query = move |connection: &mut Connection, ended: &dyn Fn() -> bool| {
            // It rolls back if it is dropped before the commit.
            let transaction = connection.transaction()?;
            let parameters = named_params! {":email": email, ":note": note};
            transaction.prepare_cached(ORDER)?.execute(parameters)?;
            let id = transaction.last_insert_rowid();
            {
                let mut statement = transaction.prepare_cached(LINE)?;
                for (position, (sku, quantity)) in (0_i64..).zip(&lines) {
                    statement.execute(named_params! {
                        ":order": id, ":position": position, ":sku": sku, ":quantity": quantity,
                    })?;
                }
            }
            // The client has an error 503: it must not find its order later.
            if ended() {
                return Err(Error::http(StatusCode::SERVICE_UNAVAILABLE));
            }
            transaction.commit()?;
            Ok(id)
        };
        self.writer.run(query).await
    }
}
