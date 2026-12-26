//! Evaluate the usual JSONPath queries in one call. Every other query, every
//! error and every exceeded limit is left to PHP, which starts again.
use crate::registry::copy;
use crate::values::{builtin_function, visit};
use ext_php_rs::ffi::zend_hash_str_find;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ExecutorGlobals;
use std::cell::RefCell;
use std::cmp::Ordering;
use std::collections::HashMap;
use std::ffi::{c_char, c_int};
use std::rc::Rc;

mod parser;

use parser::{Filter, Operand, Operator, Query, Segment, Selector, Test};

/// JsonCrawler::NODE_BUDGET and JsonCrawler::NODE_BUDGET_PER_VALUE.
const BUDGET: u64 = 100_000;
const BUDGET_PER_VALUE: u64 = 32;
const QUERIES: usize = 64;
/// PHP does not use the native stack for deeper documents, which can be small
/// in a Fiber.
const DEPTH: u32 = 128;
const THROW: i64 = 1 << 22;

thread_local! {
    /// The parsed queries. None stands for a query that PHP evaluates.
    static PARSED: RefCell<HashMap<Vec<u8>, Option<Rc<Query>>>> = RefCell::new(HashMap::new());
}

unsafe extern "C" {
    fn php_json_decode_ex(
        result: *mut Zval,
        json: *const c_char,
        length: usize,
        options: i64,
        depth: i64,
    ) -> c_int;
}

fn parse(query: &[u8]) -> Option<Rc<Query>> {
    PARSED.with_borrow_mut(|parsed| {
        if let Some(query) = parsed.get(query) {
            return query.clone();
        }
        if parsed.len() >= QUERIES {
            parsed.clear();
        }
        let result = parser::parse(query).map(Rc::new);
        parsed.insert(query.to_vec(), result.clone());
        result
    })
}

/// The values of an array or an object. JSON only gives these two containers.
fn children(value: &Zval) -> Option<&ZendHashTable> {
    match value.object() {
        Some(object) => object.get_properties().ok(),
        None => value.array(),
    }
}

/// A value that a comparison reads.
#[derive(Clone, Copy)]
enum Scalar<'a> {
    Nothing,
    Null,
    Bool(bool),
    Integer(i64),
    Float(f64),
    Text(&'a [u8]),
    Container,
}

impl<'a> Scalar<'a> {
    fn read(value: &'a Zval) -> Self {
        if let Some(value) = value.long() {
            Self::Integer(value)
        } else if let Some(value) = value.zend_str() {
            Self::Text(value.as_bytes())
        } else if let Some(value) = value.double() {
            Self::Float(value)
        } else if let Some(value) = value.bool() {
            Self::Bool(value)
        } else if value.is_null() {
            Self::Null
        } else {
            Self::Container
        }
    }

    /// None for two containers, which PHP compares.
    fn equals(self, other: Self) -> Option<bool> {
        Some(match (self, other) {
            (Self::Container, Self::Container) => return None,
            (Self::Nothing, Self::Nothing) | (Self::Null, Self::Null) => true,
            (Self::Bool(left), Self::Bool(right)) => left == right,
            (Self::Text(left), Self::Text(right)) => std::ptr::eq(left, right) || left == right,
            (Self::Integer(left), Self::Integer(right)) => left == right,
            _ => self
                .numbers(other)
                .is_some_and(|(left, right)| left == right),
        })
    }

    fn less(self, other: Self) -> bool {
        match (self, other) {
            (Self::Integer(left), Self::Integer(right)) => left < right,
            (Self::Text(left), Self::Text(right)) => left.cmp(right) == Ordering::Less,
            _ => self
                .numbers(other)
                .is_some_and(|(left, right)| left < right),
        }
    }

    /// PHP converts an integer before it compares it with a float.
    fn numbers(self, other: Self) -> Option<(f64, f64)> {
        let number = |value| match value {
            Self::Integer(value) => Some(value as f64),
            Self::Float(value) => Some(value),
            _ => None,
        };
        Some((number(self)?, number(other)?))
    }
}

struct Evaluation<'a> {
    document: &'a Zval,
    /// At least what PHP takes from its own budget.
    spent: u64,
    limit: u64,
    /// The document keeps the addresses in these two maps alive.
    lengths: HashMap<*const ZendStr, i64>,
    arrays: HashMap<*const ZendObject, Zval>,
}

impl<'a> Evaluation<'a> {
    fn charge(&mut self, nodes: usize) -> Option<()> {
        self.spent += nodes as u64;
        if self.spent > self.limit {
            if self.limit != BUDGET {
                return None;
            }
            self.limit += BUDGET_PER_VALUE * count(self.document, 0)?;
            if self.spent > self.limit {
                return None;
            }
        }
        Some(())
    }

    fn segments(&mut self, segments: &[Segment], value: &'a Zval) -> Option<Vec<&'a Zval>> {
        let mut current = vec![value];
        for segment in segments {
            let mut next = Vec::new();
            for value in current {
                self.charge(segment.length)?;
                if segment.recursive {
                    let mut nodes = Vec::new();
                    self.descend(value, &mut nodes, 0)?;
                    self.charge(2 * nodes.len())?;
                    for value in nodes {
                        self.charge(segment.length)?;
                        self.select(&segment.selectors, value, &mut next)?;
                    }
                } else {
                    self.select(&segment.selectors, value, &mut next)?;
                }
            }
            current = next;
        }
        Some(current)
    }

    /// The containers in a value, itself included, in the order of PHP.
    fn descend(&mut self, value: &'a Zval, nodes: &mut Vec<&'a Zval>, depth: u32) -> Option<()> {
        let Some(values) = children(value) else {
            return Some(());
        };
        if depth > DEPTH {
            return None;
        }
        nodes.push(value);
        self.charge(values.len())?;
        visit(values, |entry| {
            self.descend(entry.value, nodes, depth + 1).is_some()
        })
        .then_some(())
    }

    fn select(
        &mut self,
        selectors: &[Selector],
        value: &'a Zval,
        nodes: &mut Vec<&'a Zval>,
    ) -> Option<()> {
        let Some(values) = children(value) else {
            return Some(());
        };
        let before = nodes.len();
        let list = value.array();
        self.charge(2 * values.len())?;
        for selector in selectors {
            match selector {
                Selector::Name(name) => {
                    if list.is_none() {
                        nodes.extend(property(values, name));
                    }
                }
                Selector::Index(index) => {
                    if let Some(list) = list {
                        let index = if *index < 0 {
                            *index + list.len() as i64
                        } else {
                            *index
                        };
                        nodes.extend(list.get_index(index));
                    }
                }
                Selector::Wildcard => {
                    visit(values, |entry| {
                        nodes.push(entry.value);
                        true
                    });
                }
                Selector::Slice(start, end, step) => {
                    // PHP charges the children again for each slice of a list.
                    self.charge(values.len())?;
                    if let Some(list) = list {
                        slice(list, *start, *end, *step, nodes);
                    }
                }
                Selector::Filter(filter) => {
                    if !visit(values, |entry| match self.filter(filter, entry.value) {
                        Some(selected) => {
                            if selected {
                                nodes.push(entry.value);
                            }
                            true
                        }
                        None => false,
                    }) {
                        return None;
                    }
                }
            }
        }
        self.charge(nodes.len() - before)
    }

    fn filter(&mut self, filter: &Filter, value: &'a Zval) -> Option<bool> {
        Some(match filter {
            Filter::And(left, right) => self.filter(left, value)? && self.filter(right, value)?,
            Filter::Or(left, right) => self.filter(left, value)? || self.filter(right, value)?,
            Filter::Not(filter) => !self.filter(filter, value)?,
            Filter::Test(test) => {
                let Test {
                    length,
                    left,
                    comparison,
                } = test;
                self.charge(2 + length)?;
                match comparison {
                    None => match left {
                        Operand::Path(segments) => {
                            segments.is_empty()
                                || children(value).is_some()
                                    && !self.segments(segments, value)?.is_empty()
                        }
                        _ => return None,
                    },
                    Some((operator, right)) => {
                        let left = self.operand(left, value)?;
                        let right = self.operand(right, value)?;
                        match operator {
                            Operator::Equal => left.equals(right)?,
                            Operator::Different => !left.equals(right)?,
                            Operator::Less => left.less(right),
                            Operator::Greater => right.less(left),
                            Operator::LessOrEqual => left.less(right) || left.equals(right)?,
                            Operator::GreaterOrEqual => right.less(left) || left.equals(right)?,
                        }
                    }
                }
            }
        })
    }

    fn operand<'b>(&mut self, operand: &'b Operand, value: &'a Zval) -> Option<Scalar<'b>>
    where
        'a: 'b,
    {
        Some(match operand {
            Operand::Null => Scalar::Null,
            Operand::Bool(value) => Scalar::Bool(*value),
            Operand::Integer(value) => Scalar::Integer(*value),
            Operand::Float(value) => Scalar::Float(*value),
            Operand::Text(value) => Scalar::Text(value),
            Operand::Path(segments) => match self.first(segments, value)? {
                Some((value, _)) => Scalar::read(value),
                None => Scalar::Nothing,
            },
            Operand::Count(segments) => {
                Scalar::Integer(self.first(segments, value)?.map_or(0, |(_, count)| count))
            }
            Operand::Length(segments) => match self.first(segments, value)? {
                Some((value, _)) => match value.zend_str() {
                    Some(text) => Scalar::Integer(self.length(text)),
                    None => match children(value) {
                        Some(values) => Scalar::Integer(values.len() as i64),
                        None => Scalar::Nothing,
                    },
                },
                None => Scalar::Nothing,
            },
        })
    }

    /// The first node of a path and the number of its nodes.
    fn first(&mut self, segments: &[Segment], value: &'a Zval) -> Option<Option<(&'a Zval, i64)>> {
        if segments.is_empty() {
            return Some(Some((value, 1)));
        }
        if children(value).is_none() {
            return Some(None);
        }
        let nodes = self.segments(segments, value)?;
        Some(nodes.first().map(|first| (*first, nodes.len() as i64)))
    }

    fn length(&mut self, text: &'a ZendStr) -> i64 {
        // PHP also reads a text once, however often a query visits it.
        *self
            .lengths
            .entry(std::ptr::from_ref(text))
            .or_insert_with(|| characters(text.as_bytes()))
    }

    /// Replace the objects by arrays, as an array cast does. The nodes that
    /// hold the same object share its array, or the memory would multiply.
    fn normalize(&mut self, value: &'a Zval, depth: u32) -> Option<Zval> {
        let Some(values) = children(value) else {
            return Some(copy(value));
        };
        if depth > DEPTH {
            return None;
        }
        let object = value.object().map(std::ptr::from_ref);
        if let Some(array) = object.and_then(|object| self.arrays.get(&object)) {
            return Some(copy(array));
        }
        self.charge(values.len())?;
        if object.is_none() && visit(values, |entry| children(entry.value).is_none()) {
            return Some(copy(value));
        }
        let mut result = ZendHashTable::with_capacity(values.len() as u32);
        if !visit(values, |entry| {
            let Some(value) = self.normalize(entry.value, depth + 1) else {
                return false;
            };
            match entry.key {
                Some(key) if object.is_some() => match integer_key(key.as_bytes()) {
                    Some(index) => result.insert_at_index(index, value).is_ok(),
                    None => insert(&mut result, key.as_bytes(), value),
                },
                Some(_) => false,
                None => result.push(value).is_ok(),
            }
        }) {
            return None;
        }
        let mut array = Zval::new();
        array.set_hashtable(result);
        if let Some(object) = object {
            self.arrays.insert(object, copy(&array));
        }
        Some(array)
    }
}

/// The number of values below a value.
fn count(value: &Zval, depth: u32) -> Option<u64> {
    let Some(values) = children(value) else {
        return Some(0);
    };
    if depth > DEPTH {
        return None;
    }
    let mut total = 0;
    visit(values, |entry| match count(entry.value, depth + 1) {
        Some(count) => {
            total += 1 + count;
            true
        }
        None => false,
    })
    .then_some(total)
}

/// Properties keep numeric names as strings.
fn property<'a>(values: &'a ZendHashTable, name: &[u8]) -> Option<&'a Zval> {
    // SAFETY: The table is live and owns the value. The name has this length.
    unsafe { zend_hash_str_find(values, name.as_ptr().cast(), name.len()).as_ref() }
}

/// The characters of a text that json_decode() has validated.
fn characters(text: &[u8]) -> i64 {
    text.iter().filter(|byte| **byte & 0xC0 != 0x80).count() as i64
}

/// The arithmetic of JsonCrawler::evaluateBracket().
fn slice<'a>(
    list: &'a ZendHashTable,
    start: Option<i64>,
    end: Option<i64>,
    step: i64,
    nodes: &mut Vec<&'a Zval>,
) {
    let length = list.len() as i64;
    let forward = step > 0;
    let from_end = |index: i64| if index < 0 { length + index } else { index };
    let mut index = match start.map(from_end) {
        None if forward => 0,
        None => length - 1,
        Some(start) if forward && start >= length => return,
        Some(start) => start.min(length - 1).max(if forward { 0 } else { -1 }),
    };
    let end = match end.map(from_end) {
        None if forward => length,
        None => -1,
        Some(end) if forward => end.min(length).max(0),
        Some(end) => end.min(length - 1).max(-1),
    };
    while if forward { index < end } else { index > end } {
        nodes.extend(list.get_index(index));
        index += step;
    }
}

/// The integer that PHP uses for a string key, if it does.
fn integer_key(key: &[u8]) -> Option<i64> {
    let digits = key.strip_prefix(b"-").unwrap_or(key);
    if digits.is_empty() || !digits.iter().all(u8::is_ascii_digit) || key == b"-0" {
        return None;
    }
    if digits[0] == b'0' && digits.len() > 1 {
        return None;
    }
    let index = std::str::from_utf8(key).ok()?.parse().ok()?;
    // PHP keeps the smallest integer as a string.
    (index != i64::MIN).then_some(index)
}

fn insert(table: &mut ZendHashTable, key: &[u8], value: Zval) -> bool {
    std::str::from_utf8(key).is_ok_and(|key| table.insert(key, value).is_ok())
}

pub(crate) fn decode(json: &Zval) -> Option<Zval> {
    let json = json.zend_str()?.as_bytes();
    let mut document = Zval::new();
    // SAFETY: The text is live during the call. Decoding creates only arrays,
    // stdClass objects and scalars, and runs no PHP code.
    let decoded =
        unsafe { php_json_decode_ex(&mut document, json.as_ptr().cast(), json.len(), THROW, 512) };
    if decoded != 0 {
        // PHP decodes it again to throw this exception where it is expected.
        drop(ExecutorGlobals::take_exception());
        return None;
    }
    Some(document)
}

fn find(query: &Zval, json: &Zval, functions: bool) -> Option<Zval> {
    let query = parse(query.zend_str()?.as_bytes())?;
    if query.functions && !functions
        || !builtin_function(r"symfony\component\jsonpath\json_decode", "json_decode")
    {
        return None;
    }
    let document = decode(json)?;
    let mut evaluation = Evaluation {
        document: &document,
        spent: 0,
        limit: BUDGET,
        lengths: HashMap::new(),
        arrays: HashMap::new(),
    };
    evaluation.charge(query.length)?;
    let nodes = evaluation.segments(&query.segments, &document)?;
    evaluation.charge(nodes.len())?;
    let mut result = ZendHashTable::with_capacity(nodes.len() as u32);
    for node in nodes {
        result.push(evaluation.normalize(node, 0)?).ok()?;
    }
    let mut list = Zval::new();
    list.set_hashtable(result);
    Some(list)
}

/// Return the nodes, or null if PHP has to evaluate the query.
#[php_function]
pub fn symfony_rust_json_path(query: &Zval, json: &Zval, functions: bool) -> Zval {
    find(query, json, functions).unwrap_or_default()
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_json_path))
}
