//! Builds and searches the items of an `AcceptHeader`.

use super::{ITEM, SCAN, quality};
use crate::registry::pending_exception;
use crate::values::builtin_function;
use ext_php_rs::convert::IntoZval;
use ext_php_rs::ffi::{
    ZEND_ACC_PRIVATE, ZEND_ACC_STATIC, zend_class_entry, zend_hash_str_find, zend_property_info,
};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, Zval};
use ext_php_rs::zend::ClassEntry;
use std::borrow::Cow;
use std::cmp::Ordering;

unsafe extern "C" {
    fn object_init_ex(object: *mut Zval, class: *mut ClassEntry) -> std::ffi::c_int;
    fn symfony_zend_accept_ready() -> bool;
    fn symfony_zend_accept_mark(used: u8);
}

const CLASS: &str = r"Symfony\Component\HttpFoundation\AcceptHeaderItem";
const BYTES: usize = 8192;
const ITEMS: usize = 128;

/// One item of the header, with its attributes in their original order.
struct Item<'a> {
    name: &'a str,
    weight: u16,
    attributes: Vec<(String, Cow<'a, str>)>,
}

impl<'a> Item<'a> {
    fn read(input: &mut &'a str) -> Option<Self> {
        let name = super::media::token(input)?;
        // PHP turns a numeric key into an integer.
        if matches!(name.as_bytes()[0], b'0'..=b'9' | b'-' | b'+') {
            return None;
        }
        let mut item = Self {
            name,
            weight: 1000,
            attributes: Vec::new(),
        };
        while let Some(rest) = input.strip_prefix(';') {
            *input = rest.trim_start_matches([' ', '\t']);
            let key = super::media::token(input)?;
            // PHP turns an attribute without a value into the text "1".
            let text = match input.strip_prefix('=') {
                Some(rest) => {
                    *input = rest.trim_start_matches([' ', '\t']);
                    super::media::value(input)?
                }
                None => Cow::Borrowed("1"),
            };
            if key.eq_ignore_ascii_case("q") {
                item.weight = quality(&text)?;
                continue;
            }
            // Numeric names become integers in PHP.
            if !key.as_bytes()[0].is_ascii_alphabetic() {
                return None;
            }
            let key = key.to_ascii_lowercase();
            match item.attributes.iter_mut().find(|(name, _)| *name == key) {
                Some((_, value)) => *value = text,
                None => item.attributes.push((key, text)),
            }
        }
        Some(item)
    }

    /// The same key as `AcceptHeader::getCanonicalKey()`.
    fn key(&self, used: &mut u8) -> Cow<'a, str> {
        if self.attributes.is_empty() {
            return Cow::Borrowed(self.name);
        }
        *used |= super::PARAMETER;
        let mut sorted: Vec<_> = self.attributes.iter().collect();
        sorted.sort_by(|(a, _), (b, _)| a.cmp(b));
        let mut key = self.name.to_owned();
        for (name, value) in sorted {
            key.push(';');
            key.push_str(name);
            key.push('=');
            super::media::append_value(&mut key, value, used);
        }
        Cow::Owned(key)
    }
}

fn parse(mut input: &str) -> Option<Vec<Item<'_>>> {
    if input.len() > BYTES {
        return None;
    }
    input = input.trim_matches([' ', '\t']);
    let mut items = Vec::new();
    for _ in 0..ITEMS {
        items.push(Item::read(&mut input)?);
        if input.is_empty() {
            return Some(items);
        }
        input = input.strip_prefix(',')?.trim_start_matches([' ', '\t']);
    }
    None
}

/// Where the class keeps its four private properties.
struct Layout {
    class: &'static zend_class_entry,
    value: usize,
    quality: usize,
    index: usize,
    attributes: usize,
}

impl Layout {
    fn find() -> Option<Self> {
        let class = ClassEntry::try_find(CLASS)?;
        let offset = |name: &str| {
            // SAFETY: The class owns the descriptors of its properties.
            let info = unsafe {
                zend_hash_str_find(&class.properties_info, name.as_ptr().cast(), name.len())
                    .as_ref()?
                    .value
                    .ptr
                    .cast::<zend_property_info>()
                    .as_ref()?
            };
            (info.flags & (ZEND_ACC_PRIVATE | ZEND_ACC_STATIC) == ZEND_ACC_PRIVATE
                && info.hooks.is_null())
            .then_some(info.offset as usize)
        };
        Some(Self {
            class,
            value: offset("value")?,
            quality: offset("quality")?,
            index: offset("index")?,
            attributes: offset("attributes")?,
        })
    }

    fn slot<'a>(&self, object: &'a ZendObject, offset: usize) -> &'a Zval {
        // SAFETY: The offsets belong to the exact class of the object.
        unsafe {
            &*std::ptr::from_ref(object)
                .cast::<u8>()
                .add(offset)
                .cast::<Zval>()
        }
    }

    fn create(&self, item: &Item, index: usize) -> PhpResult<Zval> {
        let mut object = Zval::null();
        // SAFETY: The result is a valid empty value.
        unsafe { object_init_ex(&mut object, std::ptr::from_ref(self.class).cast_mut()) };
        pending_exception()?;
        let Some(target) = object.object_mut().map(std::ptr::from_mut) else {
            return Ok(object);
        };
        let write = |offset: usize, value: Zval| {
            // SAFETY: Only this function knows the new object. The offset belongs
            // to its class, and each value has the type of its property.
            unsafe { *target.byte_add(offset).cast::<Zval>() = value };
        };
        write(self.value, item.name.into_zval(false)?);
        write(
            self.quality,
            (f64::from(item.weight) / 1000.0).into_zval(false)?,
        );
        write(self.index, (index as i64).into_zval(false)?);
        if !item.attributes.is_empty() {
            let mut attributes = ZendHashTable::with_capacity(item.attributes.len() as u32);
            for (name, value) in &item.attributes {
                attributes.insert(name.as_str(), value.as_ref())?;
            }
            let mut value = Zval::null();
            value.set_hashtable(attributes);
            write(self.attributes, value);
        }
        Ok(object)
    }

    fn read<'a>(&self, item: &'a Zval) -> Option<Known<'a>> {
        let object = item.dereference().object()?;
        if !std::ptr::eq(object.ce, self.class) {
            return None;
        }
        Some(Known {
            value: self.slot(object, self.value).str()?,
            quality: self.slot(object, self.quality).double()?,
            index: self.slot(object, self.index).long()?,
            attributes: self.slot(object, self.attributes).array()?,
        })
    }
}

/// An item that PHP or Rust created earlier.
struct Known<'a> {
    value: &'a str,
    quality: f64,
    index: i64,
    attributes: &'a ZendHashTable,
}

impl Known<'_> {
    /// Whether the value asked for has every attribute of this item. An unusual
    /// attribute leaves the answer to PHP.
    fn covers(&self, query: &Item) -> Option<bool> {
        for (name, value) in self.attributes.iter() {
            let name = match &name {
                ext_php_rs::types::ArrayKey::Long(_) => return None,
                name => name.to_string(),
            };
            let value = value.str()?;
            if name.bytes().any(|byte| byte.is_ascii_uppercase()) || name == "q" {
                return None;
            }
            let found = query.attributes.iter().find(|(known, _)| *known == name);
            if !found.is_some_and(|(_, known)| known.eq_ignore_ascii_case(value)) {
                return Some(false);
            }
        }
        Some(true)
    }

    fn matches(&self, query: &Item) -> Option<bool> {
        if matches!(self.value, "*" | "*/*") {
            return self.covers(query);
        }
        let same = match (self.value.split_once('/'), query.name.split_once('/')) {
            (Some((kind, subtype)), Some((asked, detail))) => {
                (kind == "*" || kind.eq_ignore_ascii_case(asked))
                    && (subtype == "*" || subtype.eq_ignore_ascii_case(detail))
            }
            (None, None) => query.name != "*" && self.value.eq_ignore_ascii_case(query.name),
            _ => false,
        };
        if same {
            self.covers(query)
        } else {
            Some(false)
        }
    }

    fn specificity(&self, query: &Item) -> usize {
        let base = match self.value.split_once('/') {
            None if !query.name.contains('/') => {
                if self.value == "*" {
                    1000
                } else {
                    2000
                }
            }
            Some((_, subtype)) if subtype != "*" => 3000,
            Some((kind, _)) if kind != "*" => 2000,
            None if self.value != "*" => 2000,
            _ => 1000,
        };
        base + self.attributes.len()
    }
}

fn ready() -> bool {
    // SAFETY: Reads the settings and functions of the active request.
    unsafe { symfony_zend_accept_ready() }
}

fn mark(used: u8) {
    // SAFETY: Changes two bytes of the active request.
    unsafe { symfony_zend_accept_mark(used) };
}

/// The items of a header by canonical key, or null for a header that PHP must
/// read.
#[php_function]
pub fn symfony_rust_accept_items(header: &Zval) -> PhpResult<Option<Zval>> {
    let Some(items) = header.str().filter(|_| ready()).and_then(parse) else {
        return Ok(None);
    };
    let Some(layout) = Layout::find() else {
        return Ok(None);
    };
    let mut used = SCAN | ITEM;
    let mut result = ZendHashTable::with_capacity(items.len() as u32);
    for (index, item) in items.iter().enumerate() {
        let key = item.key(&mut used);
        let object = layout.create(item, index)?;
        result.insert(key.as_ref(), object)?;
    }
    mark(used);
    let mut output = Zval::null();
    output.set_hashtable(result);
    Ok(Some(output))
}

/// The best item for a value, false when there is none, or null when PHP must
/// search.
#[php_function]
pub fn symfony_rust_accept_find(items: &ZendHashTable, value: &Zval) -> PhpResult<Option<Zval>> {
    macro_rules! standard {
        ($($name:literal),+) => {
            $(builtin_function(concat!(r"symfony\component\httpfoundation\", $name), $name))&&+
        };
    }
    if !ready() || !standard!("array_filter", "usort", "explode", "reset") {
        return Ok(None);
    }
    // Bytes that are not UTF-8 stay with PHP.
    Ok(value.str().and_then(|value| find(items, value)))
}

fn find(items: &ZendHashTable, value: &str) -> Option<Zval> {
    let parsed = parse(value)?;
    let [query] = parsed.as_slice() else {
        return None;
    };
    let layout = Layout::find()?;
    let mut used = SCAN | ITEM;
    let key = query.key(&mut used);
    if let Some(item) = items.get(key.as_ref()) {
        layout.read(item)?;
        mark(used);
        return Some(item.dereference().shallow_clone());
    }
    let mut best: Option<(usize, Known, &Zval)> = None;
    for item in items.values() {
        let known = layout.read(item)?;
        if !known.matches(query)? {
            continue;
        }
        let rank = known.specificity(query);
        let better = best.as_ref().is_none_or(|(top, other, _)| {
            rank.cmp(top)
                .then(
                    known
                        .quality
                        .partial_cmp(&other.quality)
                        .unwrap_or(Ordering::Equal),
                )
                .then(other.index.cmp(&known.index))
                .is_gt()
        });
        if better {
            best = Some((rank, known, item));
        }
    }
    mark(used);
    Some(match best {
        Some((_, _, item)) => item.dereference().shallow_clone(),
        None => {
            let mut none = Zval::null();
            none.set_bool(false);
            none
        }
    })
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_accept_items))
        .function(wrap_function!(symfony_rust_accept_find))
}
