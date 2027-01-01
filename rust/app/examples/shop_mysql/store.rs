//! The products and the orders in MariaDB. `benchmarks/symfony/src/MysqlProducts.php`
//! has the same SQL.

use mysql_async::prelude::Queryable;
use mysql_async::{Opts, OptsBuilder, Pool, PoolConstraints, PoolOpts, Row, TxOpts, Value};
use serde::Serialize;
use symfony_app::http::StatusCode;
use symfony_app::{DateTimeImmutable, Error};

macro_rules! products {
    ($end:literal) => {
        concat!(
            "SELECT id, name, amount, currency, created_at, active, ",
            "(SELECT group_concat(name ORDER BY position SEPARATOR ',') FROM tags WHERE product_id = products.id) ",
            "FROM products ",
            $end
        )
    };
}
const ONE: &str = products!("WHERE id = ?");
const BY_NAME: &str = products!("ORDER BY name, id LIMIT ? OFFSET ?");
const BY_PRICE: &str = products!("ORDER BY amount, id LIMIT ? OFFSET ?");
const ORDER: &str = "INSERT INTO orders (email, note) VALUES (?, ?)";
const LINE: &str =
    "INSERT INTO order_lines (order_id, position, sku, quantity) VALUES (?, ?, ?, ?)";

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
    /// `None` if the row does not have the types of the schema.
    fn read(mut row: Row) -> Option<Self> {
        // The dates are in UTC.
        let date = match row.take(4)? {
            Value::Date(year, month, day, hour, minute, second, _) => DateTimeImmutable::parse(
                &format!("{year:04}-{month:02}-{day:02}T{hour:02}:{minute:02}:{second:02}"),
            )?,
            _ => return None,
        };
        let tags: Option<String> = row.take_opt(6)?.ok()?;
        Some(Self {
            id: row.take_opt(0)?.ok()?,
            name: row.take_opt(1)?.ok()?,
            price: Money {
                amount: row.take_opt(2)?.ok()?,
                currency: row.take_opt(3)?.ok()?,
            },
            created_at: date,
            active: row.take_opt(5)?.ok()?,
            tags: tags.map_or_else(Vec::new, |tags| tags.split(',').map(Into::into).collect()),
        })
    }
}

fn internal() -> Error {
    Error::http(StatusCode::INTERNAL_SERVER_ERROR)
}

/// The driver is asynchronous: a connection that waits for the network has no thread.
/// If a request ends during its query, because of the time limit or because the client
/// left, the driver closes the connection, and the server rolls back its transaction.
pub struct Store {
    pool: Pool,
}

impl Store {
    /// The connections open when they are needed, and stay open.
    pub fn open(url: &str, connections: usize) -> Result<Self, mysql_async::Error> {
        let constraints = PoolConstraints::new(connections, connections);
        let pool = PoolOpts::new()
            .with_constraints(constraints.expect("A pool needs a connection"))
            // It would forget the prepared statements, and wait for the server once more.
            .with_reset_connection(false);
        let options = OptsBuilder::from_opts(Opts::from_url(url)?)
            .pool_opts(pool)
            // No Unix socket in the place of the address.
            .prefer_socket(false);
        Ok(Self {
            pool: Pool::new(options),
        })
    }

    pub async fn product(&self, id: i64) -> Result<Option<Product>, Error> {
        let mut connection = self.pool.get_conn().await?;
        let row: Option<Row> = connection.exec_first(ONE, (id,)).await?;
        row.map(|row| Product::read(row).ok_or_else(internal))
            .transpose()
    }

    pub async fn page(&self, page: i64, limit: i64, by_price: bool) -> Result<Vec<Product>, Error> {
        let sql = if by_price { BY_PRICE } else { BY_NAME };
        let offset = (page - 1).checked_mul(limit).ok_or_else(internal)?;
        let mut connection = self.pool.get_conn().await?;
        let rows: Vec<Row> = connection.exec(sql, (limit, offset)).await?;
        // The next request does not wait for the end of this one.
        drop(connection);
        let products = rows.into_iter().map(Product::read);
        products.collect::<Option<_>>().ok_or_else(internal)
    }

    /// Save an order with the codes and the quantities of its lines.
    pub async fn order(
        &self,
        email: String,
        note: Option<String>,
        lines: Vec<(String, i64)>,
    ) -> Result<i64, Error> {
        let mut connection = self.pool.get_conn().await?;
        // The pool rolls back if it is dropped before the commit.
        let mut transaction = connection.start_transaction(TxOpts::default()).await?;
        transaction.exec_drop(ORDER, (email, note)).await?;
        let id = transaction.last_insert_id().ok_or_else(internal)?;
        for (position, (sku, quantity)) in (0_i64..).zip(lines) {
            let parameters = (id, position, sku, quantity);
            transaction.exec_drop(LINE, parameters).await?;
        }
        transaction.commit().await?;
        i64::try_from(id).map_err(|_| internal())
    }
}
