//! What ConstraintViolationBuilder needs for each violation, in the order of PHP.
use super::constraints::{Field, Reason};
use crate::registry::copy;
use crate::values::{Entry, slot, visit};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{ZEND_ACC_ENUM, zend_hash_str_find, zend_property_info};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::Function;

unsafe extern "C" {
    /// `(string) $value`
    fn zval_get_string_func(value: *const Zval) -> *mut ZendStr;
}

/// Where a value is, from the last step to the first one.
#[derive(Clone, Copy)]
pub(super) struct Path<'a> {
    pub(super) parent: Option<&'a Path<'a>>,
    pub(super) step: Step<'a>,
}

#[derive(Clone, Copy)]
pub(super) enum Step<'a> {
    /// The path of the value that Rust validates.
    Start(&'a [u8]),
    Property(&'a ZendStr),
    Key(&'a ZendStr),
    Index(u64),
}

impl Path<'_> {
    /// The path of an item of the value.
    pub(super) fn at<'b>(&'b self, entry: &Entry<'b>) -> Path<'b> {
        Path {
            parent: Some(self),
            step: entry.key.map_or(Step::Index(entry.index), Step::Key),
        }
    }

    /// Append this path to a text that contains it from this position.
    pub(super) fn write(&self, text: &mut Vec<u8>, start: usize) {
        if let Some(parent) = self.parent {
            parent.write(text, start);
        }
        match self.step {
            Step::Start(path) => text.extend_from_slice(path),
            Step::Property(name) => {
                if text.len() > start {
                    text.push(b'.');
                }
                text.extend_from_slice(name.as_bytes());
            }
            Step::Key(key) => {
                text.push(b'[');
                text.extend_from_slice(key.as_bytes());
                text.push(b']');
            }
            Step::Index(index) => {
                text.push(b'[');
                text.extend_from_slice(index.cast_signed().to_string().as_bytes());
                text.push(b']');
            }
        }
    }
}

/// A constraint that a value breaks. The pointers stay valid until PHP code runs.
pub(super) struct Failure {
    constraint: *const Zval,
    /// Null for a property without any value.
    value: *const Zval,
    path: Vec<u8>,
    reason: Reason,
}

impl Failure {
    pub(super) fn new(constraint: &Zval, value: &Zval, path: &Path, reason: Reason) -> Self {
        let mut text = Vec::new();
        path.write(&mut text, 0);
        Self {
            constraint,
            value: if value.is_null() {
                std::ptr::null()
            } else {
                value
            },
            path: text,
            reason,
        }
    }

    /// Whether this is the same constraint on the same property. A nested object
    /// has other slots, even if it has the same class.
    pub(super) fn is_for(&self, constraint: &Zval, value: &Zval) -> bool {
        // SAFETY: No PHP code runs between two constraints of a proof.
        let own = unsafe { &*self.constraint };
        let same_value = if value.is_null() {
            self.value.is_null()
        } else {
            std::ptr::eq(self.value, value)
        };
        same_value
            && match (own.object(), constraint.object()) {
                (Some(own), Some(other)) => std::ptr::eq(own, other),
                _ => false,
            }
    }

    pub(super) fn is_undecided(&self) -> bool {
        matches!(self.reason, Reason::Undecided(_))
    }

    /// The same constraint has already checked this value.
    pub(super) fn repeat(&mut self) {
        if let Reason::Undecided(repeated) = &mut self.reason {
            *repeated = true;
        }
    }

    /// Parse the JSON values and the dates in the order of PHP, which also sets the last error,
    /// and keep the violations.
    pub(super) fn decide(failures: Vec<Self>) -> Option<Vec<Self>> {
        let validate = Function::try_from_function("json_validate")?;
        let mut decided: Vec<Self> = Vec::with_capacity(failures.len());
        for mut failure in failures {
            if let Reason::Undecided(repeated) = failure.reason {
                // SAFETY: No PHP code has run since the proof.
                let (constraint, value) =
                    unsafe { (&*failure.constraint, failure.value.as_ref()?) };
                if repeated && decided.iter().any(|other| other.is_for(constraint, value)) {
                    continue;
                }
                if let Some(format) = option(constraint.object()?, "format") {
                    for code in date_errors(format, value)? {
                        decided.push(Self {
                            reason: Reason::Date(code),
                            path: failure.path.clone(),
                            ..failure
                        });
                    }
                    continue;
                }
                if validate.try_call(vec![value]).ok()?.bool()? {
                    continue;
                }
                failure.reason = Reason::Value("0789c8ad-2d2b-49a4-8356-e2ce63998504");
            }
            decided.push(failure);
        }
        Some(decided)
    }

    /// The constraint, the message, its parameters, the path, the invalid
    /// value, the number for the plural and the code.
    pub(super) fn describe(&self) -> Option<Zval> {
        // SAFETY: Still no PHP code has run.
        let (constraint, value) = unsafe { (&*self.constraint, self.value.as_ref()) };
        let null = Zval::new();
        let value = value.unwrap_or(&null);
        let object = constraint.object()?;
        let option = |name| option(object, name);
        let mut invalid = value;
        let mut plural = Zval::new();
        let mut parameters = Parameters::new();
        let (message, code) = match self.reason {
            Reason::Value(code) => {
                parameters.add("{{ value }}", format(value)?)?;
                ("message", code)
            }
            Reason::Message(message, code) => {
                parameters.add("{{ value }}", format(value)?)?;
                (message, code)
            }
            Reason::Plain(code) => ("message", code),
            Reason::Mask(max) => {
                let mut highest = Zval::new();
                highest.set_long(max);
                parameters.add("{{ min }}", copy(option("netmaskMin")?))?;
                parameters.add("{{ max }}", highest)?;
                (
                    "netmaskRangeViolationMessage",
                    "b9f14a51-acbd-401a-a078-8c6b204ab32f",
                )
            }
            Reason::Date(code) => {
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ format }}", format(option("format")?)?)?;
                ("message", code)
            }
            // The caller decides before it describes.
            Reason::Undecided(_) => return None,
            Reason::Missing(field) | Reason::Extra(field) => {
                let name = match field {
                    // SAFETY: The fields or the value own this key.
                    Field::Text(key) => quoted(unsafe { key.as_ref() }?.as_bytes()),
                    Field::Index(index) => index.to_string().into_bytes(),
                };
                parameters.add("{{ field }}", text(&name))?;
                match self.reason {
                    Reason::Missing(_) => (
                        "missingFieldsMessage",
                        "2fa2158c-2a7f-484b-98aa-975522539ff8",
                    ),
                    _ => ("extraFieldsMessage", "7703c766-b5d5-4cef-ace7-ae0dd82304e9"),
                }
            }
            Reason::Duplicate(item) => {
                // SAFETY: The item belongs to the value.
                let item = unsafe { item.as_ref() }?;
                parameters.add("{{ value }}", format(item)?)?;
                ("message", "7911c98d-b845-4da0-94b7-a8dac36bc55a")
            }
            Reason::Host => {
                parameters.add("{{ value }}", format(value)?)?;
                ("tldMessage", "8a5d387f-0716-46b4-844b-67367faf435a")
            }
            Reason::Ulid(code) => {
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ format }}", copy(option("format")?))?;
                ("message", code)
            }
            Reason::Charset => {
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ charset }}", copy(option("charset")?))?;
                ("charsetMessage", "35e6a710-aa2e-4719-b58e-24b35749b767")
            }
            Reason::Long(size) | Reason::Short(size) => {
                let (min, max) = (option("min")?, option("max")?);
                let long = matches!(self.reason, Reason::Long(_));
                let exact = min.long() == max.long();
                let (limit, name, other, other_name) = if long {
                    (max, "{{ max }}", min, "{{ min }}")
                } else {
                    (min, "{{ min }}", max, "{{ max }}")
                };
                if !other.is_null() {
                    parameters.add(other_name, copy(other))?;
                }
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ limit }}", copy(limit))?;
                parameters.add(name, copy(limit))?;
                parameters.add("{{ value_length }}", integer(size))?;
                plural = copy(limit);
                match (exact, long) {
                    (true, _) => ("exactMessage", "4b6f5c76-22b4-409d-af16-fbe823ba9332"),
                    (_, true) => ("maxMessage", "d94b19cc-114f-4f44-9cc4-4138e80a87b9"),
                    _ => ("minMessage", "9ff3fdc4-b214-49db-8718-39c315e33d45"),
                }
            }
            Reason::Many(size) | Reason::Few(size) => {
                let (min, max) = (option("min")?, option("max")?);
                let many = matches!(self.reason, Reason::Many(_));
                let limit = if many { max } else { min };
                parameters.add("{{ count }}", integer(size))?;
                parameters.add("{{ limit }}", copy(limit))?;
                plural = copy(limit);
                match (min.long() == max.long(), many) {
                    (true, _) => ("exactMessage", "9fe5d43f-3784-4ece-a0e1-473fc02dadbc"),
                    (_, true) => ("maxMessage", "756b1212-697c-468d-a9ad-50dd783bb169"),
                    _ => ("minMessage", "bef8e338-6ae5-4caf-b8e2-50e7b0579e69"),
                }
            }
            Reason::Comparison(code) => {
                let limit = option("value")?;
                let kind = match limit.get_type() {
                    DataType::Long => "int",
                    DataType::Double => "float",
                    DataType::String => "string",
                    _ => "bool",
                };
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ compared_value }}", format(limit)?)?;
                parameters.add("{{ compared_value_type }}", text(kind.as_bytes()))?;
                ("message", code)
            }
            Reason::Outside => {
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ min }}", format(option("min")?)?)?;
                parameters.add("{{ max }}", format(option("max")?)?)?;
                ("notInRangeMessage", "04b91c99-a946-4221-afc5-e65ebac401eb")
            }
            Reason::Low | Reason::High => {
                let (limit, message, code) = if matches!(self.reason, Reason::Low) {
                    ("min", "minMessage", "76454e69-502c-46c5-9643-f447d837c4d5")
                } else {
                    ("max", "maxMessage", "2d28afcb-e32e-45fb-a815-01c431a86a69")
                };
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ limit }}", format(option(limit)?)?)?;
                (message, code)
            }
            Reason::Choice(item) => {
                // SAFETY: The item belongs to the value.
                let item = unsafe { item.as_ref() };
                invalid = item.unwrap_or(value);
                parameters.add("{{ value }}", format(invalid)?)?;
                let choices = join(option("choices")?.array()?, b", ", |choice, text| {
                    write(choice, text)
                })?;
                parameters.add("{{ choices }}", text(&choices))?;
                (
                    if item.is_some() {
                        "multipleMessage"
                    } else {
                        "message"
                    },
                    "8e179f1b-97aa-4560-a02f-2a8b42e49df7",
                )
            }
            Reason::FewChoices | Reason::ManyChoices => {
                let (limit, message, code) = if matches!(self.reason, Reason::FewChoices) {
                    ("min", "minMessage", "11edd7eb-5872-4b6e-9f12-89923999fd0e")
                } else {
                    ("max", "maxMessage", "9bd98e49-211c-433f-8630-fd1c2d0f08c3")
                };
                plural = copy(option(limit)?);
                parameters.add("{{ limit }}", copy(&plural))?;
                (message, code)
            }
            Reason::Type => {
                parameters.add("{{ value }}", format(value)?)?;
                let types = option("type")?;
                let types = match types.array() {
                    Some(types) => text(&join(types, b"|", |name, text| {
                        text.extend_from_slice(name.zend_str()?.as_bytes());
                        Some(())
                    })?),
                    None => copy(types),
                };
                parameters.add("{{ type }}", types)?;
                ("message", "ba785a8c-82cb-4283-967c-3cf342181b40")
            }
            Reason::Pattern => {
                parameters.add("{{ value }}", format(value)?)?;
                parameters.add("{{ pattern }}", copy(option("pattern")?))?;
                ("message", "de1e3db3-5ed4-4941-aae4-59f3667cc3a3")
            }
        };
        let message = option(message)?;
        if !message.is_string() {
            return None;
        }
        list([
            copy(constraint),
            copy(message),
            parameters.into_zval(),
            text(&self.path),
            copy(invalid),
            plural,
            text(code.as_bytes()),
        ])
    }
}

/// The codes of the violations of DateTimeValidator. The class of PHP also
/// remembers these errors for the application.
fn date_errors(format: &Zval, value: &Zval) -> Option<Vec<&'static str>> {
    const FORMAT: &str = "1a9da513-2640-4f84-9b6a-4d99dcddc628";
    if value.zend_str()?.as_bytes().contains(&0) {
        return Some(vec![FORMAT]);
    }
    let class = "DateTimeImmutable";
    drop(
        Function::try_from_method(class, "createFromFormat")?
            .try_call(vec![format, value])
            .ok()?,
    );
    let errors = Function::try_from_method(class, "getLastErrors")?
        .try_call(vec![])
        .ok()?;
    let Some(errors) = errors.array() else {
        return Some(Vec::new());
    };
    if errors.get("error_count")?.long()? > 0 {
        return Some(vec![FORMAT]);
    }
    let trailing = format.zend_str()?.as_bytes().ends_with(b"+");
    let warnings = errors.get("warnings")?.array()?;
    Some(
        warnings
            .values()
            .filter_map(|warning| match warning.str() {
                Some("Trailing data") if trailing => None,
                Some("The parsed date was invalid") => Some("d52afa47-620d-4d99-9f08-f4d85b36e33c"),
                Some("The parsed time was invalid") => Some("5e797c9d-74f7-4098-baa3-94390c447b27"),
                _ => Some(FORMAT),
            })
            .collect(),
    )
}

struct Parameters(ZBox<ZendHashTable>);

impl Parameters {
    fn new() -> Self {
        Self(ZendHashTable::with_capacity(8))
    }

    fn into_zval(self) -> Zval {
        let mut result = Zval::new();
        result.set_hashtable(self.0);
        result
    }

    fn add(&mut self, name: &str, value: Zval) -> Option<()> {
        self.0.insert(name, value).ok()
    }
}

pub(super) fn list<const N: usize>(values: [Zval; N]) -> Option<Zval> {
    let mut table = ZendHashTable::with_capacity(u32::try_from(N).ok()?);
    for value in values {
        table.push(value).ok()?;
    }
    let mut result = Zval::new();
    result.set_hashtable(table);
    Some(result)
}

/// Read a public option of a constraint.
pub(super) fn option<'a>(constraint: &'a ZendObject, name: &str) -> Option<&'a Zval> {
    // SAFETY: A live object keeps its class, whose table only has descriptors.
    unsafe {
        let class = constraint.ce.as_ref()?;
        let info = zend_hash_str_find(&class.properties_info, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<zend_property_info>()
            .as_ref()?;
        let value = slot(constraint, info.offset as usize);
        (value.get_type() != DataType::Undef).then(|| value.dereference())
    }
}

fn integer(size: usize) -> Zval {
    let mut value = Zval::new();
    // The size of a value that is in memory.
    value.set_long(size.cast_signed() as i64);
    value
}

fn text(bytes: &[u8]) -> Zval {
    let mut value = Zval::new();
    value.set_zend_string(ZendStr::new(bytes, false));
    value
}

fn join(
    values: &ZendHashTable,
    separator: &[u8],
    mut write: impl FnMut(&Zval, &mut Vec<u8>) -> Option<()>,
) -> Option<Vec<u8>> {
    let mut text = Vec::new();
    let mut first = true;
    visit(values, |entry| {
        if !std::mem::take(&mut first) {
            text.extend_from_slice(separator);
        }
        write(entry.value.dereference(), &mut text).is_some()
    })
    .then_some(text)
}

/// `ConstraintValidator::formatValue()`
fn format(value: &Zval) -> Option<Zval> {
    let mut bytes = Vec::new();
    write(value, &mut bytes)?;
    Some(text(&bytes))
}

fn quoted(text: &[u8]) -> Vec<u8> {
    [b"\"", text, b"\""].concat()
}

fn write(value: &Zval, text: &mut Vec<u8>) -> Option<()> {
    match value.get_type() {
        DataType::Null => text.extend_from_slice(b"null"),
        DataType::True => text.extend_from_slice(b"true"),
        DataType::False => text.extend_from_slice(b"false"),
        DataType::Array => text.extend_from_slice(b"array"),
        DataType::Long => text.extend_from_slice(value.long()?.to_string().as_bytes()),
        DataType::Double if value.double()?.is_nan() => text.extend_from_slice(b"NAN"),
        DataType::Double => {
            // SAFETY: PHP returns a string that this function owns.
            let number = unsafe { ZBox::from_raw(zval_get_string_func(value)) };
            text.extend_from_slice(number.as_bytes());
        }
        DataType::String => {
            let string = value.zend_str()?.as_bytes();
            text.extend_from_slice(&quoted(string));
        }
        DataType::Object(_) => {
            let object = value.object()?;
            // SAFETY: A live object keeps its class. The first property of the
            // case of an enumeration is its name.
            unsafe {
                if object.ce.as_ref()?.ce_flags & ZEND_ACC_ENUM == 0 {
                    text.extend_from_slice(b"object");
                } else {
                    text.extend_from_slice(object.properties_table[0].zend_str()?.as_bytes());
                }
            }
        }
        _ => return None,
    }
    Some(())
}
