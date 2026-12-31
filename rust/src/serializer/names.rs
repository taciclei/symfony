//! The names that an exact `MetadataAwareNameConverter` already resolved.
//! Its cache has one table per class and list of groups. The key contains a
//! hash, which PHP computes again for each attribute.
use super::{find, find_bytes};
use crate::json_streamer::encode::{Encoder, precision};
use crate::registry::copy;
use crate::values::{Layout, visit};
use ext_php_rs::ffi::{IS_ARRAY, IS_FALSE, IS_NULL, IS_STRING};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::cell::{Cell, RefCell};
use std::ffi::{c_char, c_void};

const CONVERTER: &[u8] =
    b"Symfony\\Component\\Serializer\\NameConverter\\MetadataAwareNameConverter";
const DIGEST: usize = 16;

thread_local! {
    static LAYOUT: Cell<Layout<2>> = const { Cell::new(Layout::EMPTY) };
    static KEY: RefCell<Key> = const { RefCell::new(Key::EMPTY) };
}

pub(super) fn reset() {
    LAYOUT.set(Layout::EMPTY);
}

/// The buffers of the last key. The attributes of an object have the same
/// groups, so their hash is computed once.
struct Key {
    text: Vec<u8>,
    hashed: Vec<u8>,
    hash: [u8; DIGEST * 2],
    full: Vec<u8>,
}

impl Key {
    const EMPTY: Self = Self {
        text: Vec::new(),
        hashed: Vec::new(),
        hash: [0; DIGEST * 2],
        full: Vec::new(),
    };

    fn build(
        &mut self,
        class: &[u8],
        groups: Option<&Zval>,
        context: &ZendHashTable,
    ) -> Option<&[u8]> {
        self.text.clear();
        write_groups(&mut self.text, groups)?;
        match find_bytes(context, b"enable_default_groups") {
            Some(flag) if !flag.is_null() => write_value(&mut self.text, flag)?,
            _ => self.text.extend(b"b:0;"),
        }
        if self.text != self.hashed {
            self.hashed.clear();
            self.hash = hash(&self.text)?;
            self.hashed.extend(&self.text);
        }
        self.full.clear();
        self.full.extend(class);
        self.full.extend(self.hash);
        Some(&self.full)
    }
}

/// Write what `serialize()` gives for a value or a list or map of values.
fn write_groups(text: &mut Vec<u8>, groups: Option<&Zval>) -> Option<()> {
    let Some(groups) = groups else {
        text.extend(b"a:0:{}");
        return Some(());
    };
    let Some(groups) = groups.array() else {
        return write_value(text, groups);
    };
    text.extend(b"a:");
    text.extend(itoa::Buffer::new().format(groups.len()).as_bytes());
    text.extend(b":{");
    // serialize() can write a reference as a link to a previous value.
    visit(groups, |entry| {
        match entry.key {
            Some(key) => write_text(text, key.as_bytes()),
            None => write_integer(text, entry.index.cast_signed()),
        }
        write_value(text, entry.value).is_some()
    })
    .then(|| text.push(b'}'))
}

/// Write a value that is neither an array nor an object.
fn write_value(text: &mut Vec<u8>, value: &Zval) -> Option<()> {
    if let Some(name) = value.zend_str() {
        write_text(text, name.as_bytes());
    } else if let Some(number) = value.long() {
        write_integer(text, number);
    } else if let Some(flag) = value.bool() {
        text.extend(if flag { b"b:1;" } else { b"b:0;" });
    } else if value.is_null() {
        text.extend(b"N;");
    } else {
        // Only json_encode() writes the exponents of other numbers in lowercase.
        let number = value
            .double()
            .filter(|number| *number == 0.0 || (1e-4..1e14).contains(&number.abs()))
            .filter(|_| precision() == -1)?;
        text.extend(b"d:");
        Encoder::default().double(text, number, false);
        text.push(b';');
    }
    Some(())
}

fn write_text(output: &mut Vec<u8>, text: &[u8]) {
    output.extend(b"s:");
    output.extend(itoa::Buffer::new().format(text.len()).as_bytes());
    output.extend(b":\"");
    output.extend(text);
    output.extend(b"\";");
}

fn write_integer(output: &mut Vec<u8>, number: i64) {
    output.extend(b"i:");
    output.extend(itoa::Buffer::new().format(number).as_bytes());
    output.push(b';');
}

fn hexadecimal(digest: [u8; DIGEST]) -> [u8; DIGEST * 2] {
    const DIGITS: &[u8; 16] = b"0123456789abcdef";
    let mut text = [0; DIGEST * 2];
    for (digits, byte) in text.as_chunks_mut::<2>().0.iter_mut().zip(digest) {
        digits[0] = DIGITS[usize::from(byte >> 4)];
        digits[1] = DIGITS[usize::from(byte & 15)];
    }
    text
}

/// `php_hash_ops`, whose layout belongs to the module API of PHP.
#[repr(C)]
struct Operations {
    name: *const c_char,
    init: unsafe extern "C" fn(*mut c_void, *mut c_void),
    update: unsafe extern "C" fn(*mut c_void, *const u8, usize),
    finish: unsafe extern "C" fn(*mut u8, *mut c_void),
    others: [*const c_void; 3],
    format: *const c_char,
    digest_size: usize,
    block_size: usize,
    context_size: usize,
}

unsafe extern "C" {
    fn php_hash_fetch_ops(name: *mut ZendStr) -> *const Operations;
}

/// The same `hash('xxh128', $text)` as in PHP.
fn hash(text: &[u8]) -> Option<[u8; DIGEST * 2]> {
    #[repr(C, align(64))]
    struct State([u8; 2048]);

    let mut name = ZendStr::new("xxh128", false);
    let mut digest = [0; DIGEST];
    let mut state = State([0; 2048]);
    let context = (&raw mut state).cast();
    // SAFETY: PHP keeps the description of its algorithms. The buffers have
    // the sizes that this description announces, and no PHP code runs.
    unsafe {
        let operations = php_hash_fetch_ops(&raw mut *name).as_ref()?;
        if operations.digest_size != DIGEST || operations.context_size > size_of::<State>() {
            return None;
        }
        (operations.init)(context, std::ptr::null_mut());
        (operations.update)(context, text.as_ptr(), text.len());
        (operations.finish)(digest.as_mut_ptr(), context);
    }
    Some(hexadecimal(digest))
}

/// What the converter knows about a name.
enum Known {
    /// The name, or false if the fallback converter decides.
    Name(Zval),
    /// The key of the names of this class, without this one.
    Key(Zval),
}

fn known(converter: &Zval, property: &Zval, class: &Zval, context: &Zval) -> Option<Known> {
    {
        let [cache, fallback] = LAYOUT.with(|layout| {
            Layout::read(
                layout,
                converter,
                CONVERTER,
                ["normalizeCache", "fallbackNameConverter"],
            )
        })?;
        let options = context.array()?;
        // PHP serializes the objects.
        let groups = find_bytes(options, b"groups").filter(|groups| !groups.is_null());
        let simple = |value: &Zval| value.is_scalar() || value.is_null();
        let acceptable = groups.is_none_or(|groups| {
            simple(groups)
                || groups
                    .array()
                    .is_some_and(|groups| visit(groups, |group| simple(group.value)))
        });
        if !acceptable {
            return None;
        }
        let property_name = property.zend_str()?;
        let name = KEY.with_borrow_mut(|key| {
            let key = key.build(class.zend_str()?.as_bytes(), groups, options)?;
            let names = find_bytes(cache.array()?, key).and_then(Zval::array);
            match names.and_then(|names| find(names, property_name)) {
                Some(name) => Some(Ok(name)),
                None => {
                    let mut text = Zval::new();
                    text.set_zend_string(ZendStr::new(key, false));
                    Some(Err(text))
                }
            }
        })?;
        let name = match name {
            Ok(name) => name,
            Err(key) => return Some(Known::Key(key)),
        };
        if name.is_string() {
            Some(copy(name))
        } else if name.is_false() && fallback.is_null() {
            Some(copy(property))
        } else {
            name.is_false().then(|| copy(name))
        }
        .map(Known::Name)
    }
}

/// The name of a property that the converter already resolved, or false if
/// its fallback converter decides. Null leaves the call to PHP.
pub(super) fn converted(converter: &Zval, property: &Zval, class: &Zval, context: &Zval) -> Zval {
    match known(converter, property, class, context) {
        Some(Known::Name(name)) => name,
        _ => Zval::null(),
    }
}

/// The same, with the key of the names in an array when PHP must find the name.
fn name_or_key(converter: &Zval, property: &Zval, class: &Zval, context: &Zval) -> Zval {
    match known(converter, property, class, context) {
        Some(Known::Name(name)) => name,
        Some(Known::Key(key)) => {
            let mut table = ZendHashTable::with_capacity(1);
            let mut result = Zval::null();
            if table.push(key).is_ok() {
                result.set_hashtable(table);
            }
            result
        }
        None => Zval::null(),
    }
}

crate::frameless::frameless!(
    CONVERTED,
    c"symfony_rust_converted_name",
    1 << IS_STRING | 1 << IS_FALSE | 1 << IS_NULL,
    converted,
    converter: c"converter",
    property: c"property",
    class: c"class",
    context: c"context"
);

crate::frameless::frameless!(
    NAME_OR_KEY,
    c"symfony_rust_name_or_key",
    1 << IS_STRING | 1 << IS_FALSE | 1 << IS_ARRAY | 1 << IS_NULL,
    name_or_key,
    converter: c"converter",
    property: c"property",
    class: c"class",
    context: c"context"
);

pub(super) fn register() -> i32 {
    match CONVERTED.register() {
        0 => NAME_OR_KEY.register(),
        error => error,
    }
}

#[cfg(test)]
mod tests {
    use super::{hexadecimal, write_integer, write_text};

    #[test]
    fn writes_the_format_of_serialize() {
        let mut text = Vec::new();
        write_text(&mut text, "é".as_bytes());
        write_text(&mut text, b"");
        write_integer(&mut text, -7);
        assert_eq!("s:2:\"é\";s:0:\"\";i:-7;".as_bytes(), text);
    }

    #[test]
    fn writes_each_digit() {
        let digest = std::array::from_fn(|index| u8::try_from(index * 17).unwrap());
        assert_eq!(b"00112233445566778899aabbccddeeff", &hexadecimal(digest));
    }
}
