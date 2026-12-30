use ext_php_rs::ffi::{IS_ARRAY, IS_NULL, MAY_BE_ANY, zend_property_info};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};

use crate::registry::copy;
use crate::serializer::{find, getter};
use crate::values::{Layout, declared_field, lookup_string, private_offset, slot, visit};
use ext_php_rs::zend::ClassEntry;
use std::cell::Cell;

const PATH: &str = r"Symfony\Component\PropertyAccess\PropertyPath";
const ACCESS: &str = r"Symfony\Component\PropertyInfo\PropertyReadInfo";

const ACCESSOR: &[u8] = b"Symfony\\Component\\PropertyAccess\\PropertyAccessor";

thread_local! {
    static PATH_LAYOUT: Cell<Layout<1>> = const { Cell::new(Layout::EMPTY) };
    static ACCESS_LAYOUT: Cell<Layout<3>> = const { Cell::new(Layout::EMPTY) };
    // The class of the last accessor, and the offsets of the fields below.
    static ACCESSOR_FIELDS: Cell<(*const ClassEntry, [usize; 3])> =
        const { Cell::new((std::ptr::null(), [0; 3])) };
    // What the methods of the last accesses return.
    static METHODS: Table = const { [const { Cell::new(Name::EMPTY) }; 64] };
    // The last paths that need PHP code, with one of the answers below.
    static REFUSED: Table = const { [const { Cell::new(Name::EMPTY) }; 64] };
    // The same for the paths written in PHP files, which live until the end of
    // the request.
    static LITERALS: [Cell<Literal>; 64] = const { [const { Cell::new(Literal::EMPTY) }; 64] };
}

pub(crate) fn reset() {
    PATH_LAYOUT.set(Layout::EMPTY);
    ACCESS_LAYOUT.set(Layout::EMPTY);
    ACCESSOR_FIELDS.set((std::ptr::null(), [0; 3]));
    for table in [&METHODS, &REFUSED] {
        table.with(|names| {
            for name in names {
                name.set(Name::EMPTY);
            }
        });
    }
    LITERALS.with(|literals| {
        for literal in literals {
            literal.set(Literal::EMPTY);
        }
    });
}

const FIELDS: [&str; 3] = ["readPropertyCache", "ignoreInvalidIndices", "wildcardReads"];

/// Only PHP can follow this path.
const PATH_IN_PHP: i64 = 0;
/// The path is a name for `readProperty()`.
const NAME_IN_PHP: i64 = 1;
/// The last name of the path is for `readProperty()`.
const LAST_IN_PHP: i64 = 2;

/// What was found for a name in a class, which does not change until the end
/// of the request.
#[derive(Clone, Copy)]
struct Name {
    class: *const ClassEntry,
    length: usize,
    name: [u8; Self::LONGEST],
    found: i64,
}

type Table = [Cell<Name>; 64];

impl Name {
    const LONGEST: usize = 32;
    const EMPTY: Self = Self {
        class: std::ptr::null(),
        length: 0,
        name: [0; Self::LONGEST],
        found: 0,
    };

    /// The place of a name, unless it is too long.
    fn place<'a>(
        table: &'a Table,
        class: *const ClassEntry,
        name: &[u8],
    ) -> Option<&'a Cell<Self>> {
        let last = *name.last()?;
        (name.len() <= Self::LONGEST).then(|| {
            let index = (class.addr() >> 5) ^ usize::from(last) ^ (name.len() << 3);
            &table[index % table.len()]
        })
    }

    fn get(place: &Cell<Self>, class: *const ClassEntry, name: &[u8]) -> Option<i64> {
        // SAFETY: Nothing writes to the table during this read.
        let known = unsafe { &*place.as_ptr() };
        (std::ptr::eq(known.class, class) && known.name.get(..known.length)? == name)
            .then_some(known.found)
    }

    fn set(place: &Cell<Self>, class: *const ClassEntry, text: &[u8], found: i64) {
        let mut name = [0; Self::LONGEST];
        name[..text.len()].copy_from_slice(text);
        place.set(Self {
            class,
            length: text.len(),
            name,
            found,
        });
    }
}

/// A path that is always at the same address, and its answer.
#[derive(Clone, Copy)]
struct Literal {
    class: *const ClassEntry,
    text: *const ZendStr,
    answer: i64,
}

impl Literal {
    const EMPTY: Self = Self {
        class: std::ptr::null(),
        text: std::ptr::null(),
        answer: 0,
    };

    #[inline(always)]
    fn place(class: *const ClassEntry, text: *const ZendStr) -> usize {
        ((class.addr() >> 5) ^ (text.addr() >> 3)) % 64
    }

    #[inline(always)]
    fn get(class: *const ClassEntry, text: *const ZendStr) -> Option<i64> {
        let known = LITERALS.with(|literals| literals[Self::place(class, text)].get());
        (std::ptr::eq(known.class, class) && std::ptr::eq(known.text, text)).then_some(known.answer)
    }

    fn set(class: *const ClassEntry, text: &ZendStr, answer: i64) {
        const INTERNED: u32 = 1 << 6;
        // SAFETY: Every string has its flags.
        if unsafe { text.gc.u.type_info } & INTERNED == 0 {
            return;
        }
        LITERALS.with(|literals| {
            literals[Self::place(class, text)].set(Self {
                class,
                text,
                answer,
            });
        });
    }
}

/// Borrow the property behind a method that does nothing else.
fn returned<'a>(
    object: &'a Zval,
    name: &ZendStr,
    access: &Zval,
    never: &mut bool,
) -> Option<&'a Zval> {
    let class = object.object()?.ce.cast_const();
    let name = name.as_bytes();
    let reading = METHODS.with(|table| {
        let place = Name::place(table, class, name)?;
        Name::get(place, class, name).or_else(|| {
            let reading = getter::examine(object, access).unwrap_or(-1);
            Name::set(place, class, name, reading);
            Some(reading)
        })
    })?;
    *never = reading < 0;
    (!*never).then(|| getter::read(object, reading)).flatten()
}

/// Whether only PHP code gives the value of a property: a hook, or `__get()`
/// for one that the class does not declare.
fn computed(object: &Zval, name: &ZendStr) -> bool {
    let class = object.object().and_then(|object| {
        // SAFETY: A live object keeps its class.
        unsafe { object.ce.as_ref() }
    });
    class.is_some_and(|class| {
        find(&class.properties_info, name)
            // SAFETY: This table of a class only has the descriptors of its properties.
            .and_then(|info| unsafe { info.value.ptr.cast::<zend_property_info>().as_ref() })
            .is_none_or(|info| !info.hooks.is_null())
    })
}

unsafe extern "C" {
    fn symfony_zend_public_slot(value: *const Zval, name: *const ZendStr) -> *const Zval;
}

/// Read a public property that PropertyAccessor already resolved, or the
/// property behind a getter that only returns it. Other accessors, hooks, lazy
/// objects and uninitialized properties are left to PHP. This tells when it is
/// never possible for the class of the object.
fn property<'a>(
    object: &'a Zval,
    name: &Zval,
    cache: &ZendHashTable,
    never: &mut bool,
) -> Option<&'a Zval> {
    // SAFETY: A live object keeps its class and the name of that class.
    let class = unsafe { &*(*object.object()?.ce).name };
    let class = find(cache, class)?.array()?;
    let access = lookup_string(class, name)?;
    // The accessor has no way to read this name.
    *never = access.is_null();
    let [kind, name, visibility] = ACCESS_LAYOUT.with(|layout| {
        Layout::read(
            layout,
            access,
            ACCESS.as_bytes(),
            ["type", "name", "visibility"],
        )
    })?;
    match kind.zend_str()?.as_bytes() {
        b"property" if visibility.zend_str()?.as_bytes() == b"public" => {
            let name = name.zend_str()?;
            // SAFETY: The object owns the slot. No PHP code runs before the copy.
            let value = unsafe { symfony_zend_public_slot(object, name).as_ref() };
            *never = value.is_none() && computed(object, name);
            value
        }
        b"method" => returned(object, name.zend_str()?, access, never),
        _ => {
            *never = true;
            None
        }
    }
}

/// Where a path leads without running any PHP code.
enum End<'a> {
    Value(&'a Zval),
    /// The values that a wildcard found.
    List(Zval),
    /// The array has no such key, which is not an error.
    Missing,
    /// PHP reads this last name.
    Last(&'a Zval, Zval),
}

/// What an accessor knows and accepts.
struct Rules<'a> {
    cache: &'a ZendHashTable,
    /// A missing key gives null.
    keys_can_miss: bool,
    /// `[*]` gives all the items.
    wildcards: bool,
}

/// Whether the next segment of a path is a key, its name and where it ends.
/// Escapes, optional segments and mistakes are left to PHP.
fn segment(text: &str, position: usize) -> Option<(bool, &str, usize)> {
    let bytes = text.as_bytes();
    let first = position == 0;
    let index = bytes[position] == b'[';
    if !first && !index && bytes[position] != b'.' {
        return None;
    }
    let start = position + usize::from(index || !first);
    let end = bytes[start..]
        .iter()
        .position(|byte| match byte {
            b']' => index,
            b'.' | b'[' => !index,
            _ => false,
        })
        .map(|length| start + length);
    let end = if index {
        end?
    } else {
        end.unwrap_or(text.len())
    };
    let name = &text[start..end];
    let plain = !name.is_empty()
        && !name
            .bytes()
            .any(|byte| matches!(byte, b'\\' | b'?' | b']' | b'\n'));
    plain.then_some((index, name, end + usize::from(index)))
}

impl Rules<'_> {
    /// Follow "name.name[key]" from this position. This tells when PHP must
    /// always follow the path for the class of the object.
    fn follow<'a>(
        &self,
        root: &'a Zval,
        text: &str,
        mut rest: usize,
        never: &mut bool,
    ) -> Option<End<'a>> {
        let mut value = Some(root);
        while rest < text.len() {
            let Some((index, name, end)) = segment(text, rest) else {
                *never = true;
                return None;
            };
            rest = end;
            if index && name == "*" && self.wildcards {
                return self.expand(value?, text, rest, never).map(End::List);
            }
            let mut key = Zval::new();
            key.set_string(name, false).ok()?;
            value = if index {
                // PHP continues with an empty array after a missing key.
                let found = match value {
                    Some(value) => {
                        // An object gives the value of a key.
                        *never |= value.is_object();
                        lookup_string(value.array()?, &key)
                    }
                    None => None,
                };
                if found.is_none() && !self.keys_can_miss {
                    return None;
                }
                found
            } else {
                let object = value?;
                match property(object, &key, self.cache, never) {
                    None if object.is_object() && rest == text.len() => {
                        return Some(End::Last(object, key));
                    }
                    None => return None,
                    found => found,
                }
            }
            .map(Zval::dereference);
        }
        (rest > 0).then_some(value.map_or(End::Missing, End::Value))
    }

    /// Follow the rest of the path from each item of an array.
    fn expand(&self, items: &Zval, text: &str, rest: usize, never: &mut bool) -> Option<Zval> {
        let items = items.array()?;
        let mut end = rest;
        // PHP reports a mistake in the path even without items.
        while items.is_empty() && end < text.len() {
            end = segment(text, end)?.2;
        }
        let mut values = ZendHashTable::with_capacity(u32::try_from(items.len()).ok()?);
        let complete = visit(items, |entry| {
            let item = entry.value.dereference();
            let value = if rest == text.len() {
                Some(copy(item))
            } else {
                match self.follow(item, text, rest, never) {
                    Some(End::Value(value)) => Some(copy(value)),
                    Some(End::List(values)) => Some(values),
                    Some(End::Missing) => Some(Zval::null()),
                    Some(End::Last(..)) | None => None,
                }
            };
            value.is_some_and(|value| values.push(value).is_ok())
        });
        let mut result = Zval::new();
        result.set_hashtable(values);
        complete.then_some(result)
    }
}

// Null leaves the call to PHP. Nothing has run then, and reading again a
// property that contains null has no effect.
#[php_function]
pub fn symfony_rust_read_path(root: &Zval, path: &Zval, cache: &Zval) -> Option<Zval> {
    let path = path.dereference();
    let path = if path.is_string() {
        path
    } else {
        declared_field(path, PATH, "pathAsString")?
    };
    let rules = Rules {
        cache: cache.dereference().array()?,
        keys_can_miss: false,
        wildcards: false,
    };
    // The accessor can expand the wildcards.
    let text = path.str().filter(|text| !text.contains('*'))?;
    match rules.follow(root.dereference(), text, 0, &mut false)? {
        End::Value(value) => Some(copy(value)),
        _ => None,
    }
}

/// The names that an accessor already resolved, and its options. The class of
/// the accessor can extend `PropertyAccessor`.
#[inline]
fn resolved(accessor: &Zval) -> Option<Rules<'_>> {
    let object = accessor.object()?;
    let (class, mut offsets) = ACCESSOR_FIELDS.get();
    if !std::ptr::eq(object.ce, class) {
        offsets = locate(object)?;
    }
    // SAFETY: The offsets belong to this class. A lazy object has undefined
    // slots, which are not arrays.
    let [cache, keys_can_miss, wildcards] = offsets.map(|offset| unsafe { slot(object, offset) });
    Some(Rules {
        cache: cache.array()?,
        keys_can_miss: keys_can_miss.bool() == Some(true),
        wildcards: wildcards.bool() != Some(false),
    })
}

#[cold]
fn locate(object: &ZendObject) -> Option<[usize; 3]> {
    // SAFETY: A live object keeps its class, and each class its parent and its
    // name.
    let offsets = unsafe {
        let class = object.ce.as_ref()?;
        let mut owner = class;
        while owner.name.as_ref()?.as_bytes() != ACCESSOR {
            owner = owner.__bindgen_anon_1.parent.as_ref()?;
        }
        let mut offsets = [0; 3];
        for (offset, name) in offsets.iter_mut().zip(FIELDS) {
            *offset = private_offset(class, owner, name)?;
        }
        offsets
    };
    ACCESSOR_FIELDS.set((object.ce, offsets));
    Some(offsets)
}

fn is_root(object: &ZendObject, root: &Zval) -> bool {
    root.object().is_some_and(|root| std::ptr::eq(root, object))
}

/// Whether a class is `stdClass` or extends it.
fn standard(class: *const ClassEntry) -> bool {
    let standard: *const ClassEntry = ext_php_rs::zend::ce::stdclass();
    // SAFETY: A live object keeps its class, and each class its parent.
    std::iter::successors(unsafe { class.as_ref() }, |class| unsafe {
        class.__bindgen_anon_1.parent.as_ref()
    })
    .any(|class| std::ptr::eq(class, standard))
}

/// Borrow a dynamic property of a `stdClass`, once the accessor knows that
/// nothing else gives its value.
fn dynamic<'a>(accessor: &Zval, root: &'a Zval, path: &Zval) -> Option<&'a Zval> {
    let object = root.object()?;
    // PHP does not find a name that starts like a mangled one.
    let name = path
        .zend_str()
        .filter(|name| name.as_bytes().first() != Some(&0))?;
    // SAFETY: A live object keeps its class, and the class its name. The
    // object owns its table, and no PHP code runs before the copy.
    let (class, properties) = unsafe { (object.ce.as_ref()?.name.as_ref()?, object.properties) };
    if !find(find(resolved(accessor)?.cache, class)?.array()?, name)?.is_null() {
        return None;
    }
    // SAFETY: See above.
    find(unsafe { properties.as_ref()? }, name)
}

/// The text of a path, unless a class extends `PropertyPath`.
#[inline(always)]
fn text(path: &Zval) -> Option<&Zval> {
    if path.is_string() {
        return Some(path);
    }
    let [text] =
        PATH_LAYOUT.with(|layout| Layout::read(layout, path, PATH.as_bytes(), ["pathAsString"]))?;
    Some(text)
}

fn class_of(value: &Zval) -> *const ClassEntry {
    value
        .object()
        .map_or(std::ptr::null(), |object| object.ce.cast_const())
}

fn refusal(class: *const ClassEntry, path: &ZendStr) -> Option<i64> {
    Literal::get(class, path).or_else(|| {
        let bytes = path.as_bytes();
        let answer =
            REFUSED.with(|table| Name::get(Name::place(table, class, bytes)?, class, bytes));
        if let Some(answer) = answer {
            Literal::set(class, path, answer);
        }
        answer
    })
}

fn refuse(class: *const ClassEntry, path: &ZendStr, answer: i64) {
    REFUSED.with(|table| {
        if let Some(place) = Name::place(table, class, path.as_bytes()) {
            Name::set(place, class, path.as_bytes(), answer);
        }
    });
}

/// The value for PHP when it must read the path.
#[inline(always)]
fn refused(accessor: &Zval, root: &Zval, answer: i64) -> Zval {
    copy(if answer == NAME_IN_PHP {
        root
    } else {
        accessor
    })
}

/// Read a value like `getValue()`. The object itself means that `readProperty()`
/// must read this name. The accessor means that `last()` tells what PHP must do.
#[inline(always)]
fn value(accessor: &Zval, root: &Zval, path: &Zval) -> Zval {
    let path = text(path);
    let name = path.and_then(Zval::zend_str);
    match name.and_then(|name| Literal::get(class_of(root), name)) {
        Some(answer) => refused(accessor, root, answer),
        // A new accessor knows no name.
        None if root.is_object()
            && resolved(accessor).is_none_or(|rules| rules.cache.is_empty())
            && name.is_some_and(|name| is_name(name.as_bytes())) =>
        {
            copy(root)
        }
        None => found(accessor, root, path),
    }
}

fn found(accessor: &Zval, root: &Zval, path: Option<&Zval>) -> Zval {
    let Some((path, name)) = path.and_then(|path| Some((path, path.zend_str()?))) else {
        return copy(accessor);
    };
    let class = class_of(root);
    if let Some(answer) = refusal(class, name) {
        return refused(accessor, root, answer);
    }
    let simple = !class.is_null() && is_name(name.as_bytes());
    let answer = || copy(if simple { root } else { accessor });
    // A dynamic property of these classes can have the whole path as its name.
    if std::ptr::eq(class, ext_php_rs::zend::ce::stdclass()) {
        return dynamic(accessor, root, path)
            .map_or_else(answer, |value| given(accessor, root, value));
    }
    if !simple && standard(class) {
        return answer();
    }
    let Some(rules) = resolved(accessor) else {
        return answer();
    };
    let mut never = false;
    let found = if simple {
        property(root, path, rules.cache, &mut never)
    } else {
        match path
            .str()
            .and_then(|text| rules.follow(root, text, 0, &mut never))
        {
            Some(End::Value(value)) => Some(value),
            Some(End::List(values)) => return values,
            Some(End::Missing) => return Zval::null(),
            // The memory below avoids to follow the path twice.
            Some(End::Last(..)) => {
                if never {
                    refuse(class, name, LAST_IN_PHP);
                }
                return copy(accessor);
            }
            None => None,
        }
    };
    let Some(found) = found else {
        if never {
            let answer = if simple { NAME_IN_PHP } else { PATH_IN_PHP };
            refuse(class, name, answer);
        }
        return answer();
    };
    given(accessor, root, found)
}

/// A value for PHP. The object itself would tell something else.
fn given(accessor: &Zval, root: &Zval, value: &Zval) -> Zval {
    copy(
        if value.object().is_some_and(|object| is_root(object, root)) {
            accessor
        } else {
            value
        },
    )
}

/// The text of a path whose class extends `PropertyPath`.
fn extended(path: &Zval) -> Option<Zval> {
    let object = path.object()?;
    // SAFETY: A live object keeps its class, and each class its parent, its
    // methods and its name.
    unsafe {
        let class = object.ce.as_ref()?;
        let mut owner = class;
        while owner.name.as_ref()?.as_bytes() != PATH.as_bytes() {
            owner = owner.__bindgen_anon_1.parent.as_ref()?;
        }
        if std::ptr::eq(class.__tostring, owner.__tostring) {
            let text = slot(object, private_offset(class, owner, "pathAsString")?);
            return text.is_string().then(|| copy(text));
        }
    }
    // An exception stays in the engine.
    crate::serializer::call(path, c"__tostring", []).ok()
}

/// The same as `property_exists()` for an object whose class cannot declare
/// this name.
fn exists(object: &Zval, name: &Zval) -> bool {
    const EXISTS: i32 = 2;
    let (Some(object), Some(name)) = (object.object(), name.zend_str()) else {
        return false;
    };
    // SAFETY: The arguments stay alive. PHP makes the same call, which only
    // runs code to initialize a lazy object.
    unsafe {
        object
            .handlers
            .as_ref()
            .and_then(|handlers| handlers.has_property)
            .is_some_and(|has_property| {
                has_property(
                    std::ptr::from_ref(object).cast_mut(),
                    std::ptr::from_ref(name).cast_mut(),
                    EXISTS,
                    std::ptr::null_mut(),
                ) != 0
            })
    }
}

/// Whether a path of an object is a name for `readProperty()`.
fn is_name(path: &[u8]) -> bool {
    !path.iter().any(|byte| matches!(byte, b'.' | b'[' | b'?'))
}

/// What is left of a path for which `value()` returned the accessor: an object
/// and the name that `readProperty()` must read, or only the value. Null means
/// that PHP must follow the whole path.
fn last(accessor: &Zval, root: &Zval, path: &Zval) -> Zval {
    let read = || {
        let exact = text(path);
        let converted;
        let path = match exact {
            Some(path) => path,
            None if root.is_object() => {
                converted = extended(path)?;
                &converted
            }
            None => return None,
        };
        let name = path.zend_str()?;
        let class = class_of(root);
        if refusal(class, name) == Some(PATH_IN_PHP) {
            return None;
        }
        if !class.is_null() && is_name(name.as_bytes()) {
            // This value is the object itself.
            let known = resolved(accessor)
                .and_then(|rules| property(root, path, rules.cache, &mut false))
                .or_else(|| dynamic(accessor, root, path));
            return Some(match known {
                Some(value) => [Some(copy(value)), None],
                None => [Some(copy(root)), Some(copy(path))],
            });
        }
        if standard(class) {
            return exists(root, path).then(|| [Some(copy(root)), Some(copy(path))]);
        }
        // PHP calls the methods of the other paths.
        exact?;
        match resolved(accessor)?.follow(root, path.str()?, 0, &mut false)? {
            End::Value(value) => Some([Some(copy(value)), None]),
            End::List(values) => Some([Some(values), None]),
            End::Missing => Some([Some(Zval::null()), None]),
            End::Last(object, name) => Some([Some(copy(object)), Some(name)]),
        }
    };
    let Some(values) = read() else {
        return Zval::null();
    };
    let mut table = ZendHashTable::with_capacity(2);
    for value in values.into_iter().flatten() {
        if table.push(value).is_err() {
            return Zval::null();
        }
    }
    let mut result = Zval::new();
    result.set_hashtable(table);
    result
}

crate::frameless::frameless!(
    VALUE,
    c"symfony_rust_read_value",
    MAY_BE_ANY,
    value,
    accessor: c"accessor",
    root: c"root",
    path: c"path"
);
crate::frameless::frameless!(
    LAST,
    c"symfony_rust_read_last",
    1 << IS_ARRAY | 1 << IS_NULL,
    last,
    accessor: c"accessor",
    root: c"root",
    path: c"path"
);

pub(crate) fn register_direct() -> i32 {
    match VALUE.register() {
        0 => LAST.register(),
        error => error,
    }
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_read_path))
}
