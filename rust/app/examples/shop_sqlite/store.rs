//! The products and the orders in SQLite. `benchmarks/Products.php` has the same
//! SQL. The witness shares this file: only the HTTP part is different.

use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};

use rusqlite::types::Type;
use rusqlite::{Connection, OptionalExtension, Row, named_params};
use serde::Serialize;
use symfony_app::{DateTimeImmutable, Error};
use tokio::sync::Semaphore;
use tokio::task::spawn_blocking;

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

/// SQLite blocks its thread, so the queries run on the blocking threads of Tokio.
/// The others wait for a connection without a thread.
struct Connections {
    path: PathBuf,
    idle: Mutex<Vec<Connection>>,
    permits: Arc<Semaphore>,
}

impl Connections {
    fn new(path: &Path, limit: usize) -> Arc<Self> {
        Arc::new(Self {
            path: path.into(),
            idle: Mutex::default(),
            permits: Arc::new(Semaphore::new(limit)),
        })
    }

    fn open(&self) -> rusqlite::Result<Connection> {
        let connection = Connection::open(&self.path)?;
        connection.execute_batch(SETTINGS)?;
        Ok(connection)
    }

    async fn run<T: Send + 'static>(
        self: &Arc<Self>,
        query: impl FnOnce(&mut Connection) -> rusqlite::Result<T> + Send + 'static,
    ) -> Result<T, Error> {
        let permit = self.permits.clone().acquire_owned().await?;
        let connections = self.clone();
        // The query continues if the client leaves, so it keeps the permit.
        let task = spawn_blocking(move || {
            let _permit = permit;
            let idle = connections.idle.lock().unwrap().pop();
            let mut connection = idle.map_or_else(|| connections.open(), Ok)?;
            let result = query(&mut connection);
            connections.idle.lock().unwrap().push(connection);
            result
        });
        Ok(task.await??)
    }
}

/// A SQLite database has one writer at a time. The orders wait for their only
/// connection here, and not for a lock of the file.
pub struct Store {
    readers: Arc<Connections>,
    writer: Arc<Connections>,
}

impl Store {
    /// Create the database if the file does not exist.
    pub fn open(path: &Path) -> rusqlite::Result<Self> {
        if !path.exists() {
            Connection::open(path)?.execute_batch(SCHEMA)?;
        }
        Ok(Self {
            readers: Connections::new(path, 4),
            writer: Connections::new(path, 1),
        })
    }

    pub async fn product(&self, id: i64) -> Result<Option<Product>, Error> {
        let query = move |connection: &mut Connection| {
            let mut statement = connection.prepare_cached(ONE)?;
            let product = statement.query_row(named_params! {":id": id}, Product::read);
            product.optional()
        };
        self.readers.run(query).await
    }

    pub async fn page(&self, page: i64, limit: i64, by_price: bool) -> Result<Vec<Product>, Error> {
        let query = move |connection: &mut Connection| {
            let sql = if by_price { BY_PRICE } else { BY_NAME };
            let mut statement = connection.prepare_cached(sql)?;
            let parameters = named_params! {":limit": limit, ":page": page};
            statement.query_map(parameters, Product::read)?.collect()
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
        let query = move |connection: &mut Connection| {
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
            transaction.commit()?;
            Ok(id)
        };
        self.writer.run(query).await
    }
}
