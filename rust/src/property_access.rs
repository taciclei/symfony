use ext_php_rs::ffi::{MAY_BE_ANY, zend_property_info};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};

use crate::registry::copy;
use crate::serializer::{find, getter};
use crate::values::{Layout, declared_field, lookup_string, private_offset, slot};
use ext_php_rs::zend::ClassEntry;
use std::cell::Cell;

const PATH: &str = r"Symfony\Component\PropertyAccess\PropertyPath";
const ACCESS: &str = r"Symfony\Component\PropertyInfo\PropertyReadInfo";

const ACCESSOR: &[u8] = b"Symfony\\Component\\PropertyAccess\\PropertyAccessor";

thread_local! {
    static ACCESS_LAYOUT: Cell<Layout<3>> = const { Cell::new(Layout::EMPTY) };
    // The class of the last accessor, and the offset of its cache.
    static ACCESSOR_CACHE: Cell<(*const ClassEntry, usize)> =
        const { Cell::new((std::ptr::null(), 0)) };
    // What the methods of the last accesses return.
    static METHODS: Table = const { [const { Cell::new(Name::EMPTY) }; 64] };
    // The last paths that only PHP can read, and whether they are a name.
    static REFUSED: Table = const { [const { Cell::new(Name::EMPTY) }; 64] };
}

pub(crate) fn reset() {
    ACCESS_LAYOUT.set(Layout::EMPTY);
    ACCESSOR_CACHE.set((std::ptr::null(), 0));
    for table in [&METHODS, &REFUSED] {
        table.with(|names| {
            for name in names {
                name.set(Name::EMPTY);
            }
        });
    }
}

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

/// Whether a hook gives the value of a property.
fn hooked(object: &Zval, name: &ZendStr) -> bool {
    let class = object.object().and_then(|object| {
        // SAFETY: A live object keeps its class.
        unsafe { object.ce.as_ref() }
    });
    class
        .and_then(|class| find(&class.properties_info, name))
        // SAFETY: This table of a class only has the descriptors of its properties.
        .and_then(|info| unsafe { info.value.ptr.cast::<zend_property_info>().as_ref() })
        .is_some_and(|info| !info.hooks.is_null())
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
            *never = value.is_none() && hooked(object, name);
            value
        }
        b"method" => returned(object, name.zend_str()?, access, never),
        _ => None,
    }
}

/// Follow "name.name[key]" without running any PHP code.
fn read<'a>(
    root: &'a Zval,
    path: &Zval,
    cache: &ZendHashTable,
    never: &mut bool,
) -> Option<&'a Zval> {
    let text = path.str()?;
    let bytes = text.as_bytes();
    let mut value = root;
    let mut rest = 0;
    while rest < bytes.len() {
        let first = rest == 0;
        let index = bytes[rest] == b'[';
        if !first && !index && bytes[rest] != b'.' {
            return None;
        }
        let start = rest + usize::from(index || !first);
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
        // Leave escapes, optional segments, wildcards and mistakes to PHP.
        if end == start
            || bytes[start..end]
                .iter()
                .any(|byte| matches!(byte, b'\\' | b'?' | b'*' | b']' | b'\n'))
        {
            return None;
        }
        rest = end + usize::from(index);
        let mut name = Zval::new();
        name.set_string(&text[start..end], false).ok()?;
        value = if index {
            lookup_string(value.array()?, &name)?
        } else {
            property(value, &name, cache, never)?
        }
        .dereference();
    }
    (rest > 0).then_some(value)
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
    read(
        root.dereference(),
        path,
        cache.dereference().array()?,
        &mut false,
    )
    .map(copy)
}

/// The paths that an accessor already resolved, including one whose class
/// extends `PropertyAccessor`.
fn resolved(accessor: &Zval) -> Option<&ZendHashTable> {
    let object = accessor.object()?;
    let (class, mut offset) = ACCESSOR_CACHE.get();
    if !std::ptr::eq(object.ce, class) {
        // SAFETY: A live object keeps its class, and each class its parent
        // and its name.
        unsafe {
            let class = object.ce.as_ref()?;
            let mut owner = class;
            while owner.name.as_ref()?.as_bytes() != ACCESSOR {
                owner = owner.__bindgen_anon_1.parent.as_ref()?;
            }
            offset = private_offset(class, owner, "readPropertyCache")?;
        }
        ACCESSOR_CACHE.set((object.ce, offset));
    }
    // SAFETY: The offset belongs to this class. A lazy object has undefined
    // slots, which are not arrays.
    unsafe { slot(object, offset) }.array()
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
    if !find(find(resolved(accessor)?, class)?.array()?, name)?.is_null() {
        return None;
    }
    // SAFETY: See above.
    find(unsafe { properties.as_ref()? }, name)
}

/// Read a value like `getValue()`. The object itself means that `readProperty()`
/// must read this name, and the accessor means that PHP must do the whole call.
/// A name can also have the object as its value: reading it again has no
/// effect. A path that leads back to the object is left to PHP.
fn value(accessor: &Zval, root: &Zval, path: &Zval) -> Zval {
    let path = if path.is_string() {
        Some(path)
    } else {
        declared_field(path, PATH, "pathAsString")
    };
    let Some(path) = path else {
        return copy(accessor);
    };
    let bytes = path.zend_str().map_or(&b""[..], ZendStr::as_bytes);
    let class = root
        .object()
        .map_or(std::ptr::null(), |object| object.ce.cast_const());
    let refused = REFUSED.with(|table| Name::get(Name::place(table, class, bytes)?, class, bytes));
    let answer = |simple: bool| copy(if simple { root } else { accessor });
    if let Some(simple) = refused {
        return answer(simple != 0);
    }
    let simple = root.is_object()
        && !bytes
            .iter()
            .any(|byte| matches!(byte, b'.' | b'[' | b'?' | b'\0'));
    // A dynamic property of these classes can have the whole path as its name.
    if std::ptr::eq(class, ext_php_rs::zend::ce::stdclass()) {
        return dynamic(accessor, root, path).map_or_else(|| answer(simple), copy);
    }
    if !simple && standard(class) {
        return answer(simple);
    }
    let mut never = false;
    let value = resolved(accessor).and_then(|cache| {
        if simple {
            property(root, path, cache, &mut never)
        } else {
            read(root, path, cache, &mut never)
        }
    });
    if never {
        REFUSED.with(|table| {
            if let Some(place) = Name::place(table, class, bytes) {
                Name::set(place, class, bytes, i64::from(simple));
            }
        });
    }
    value
        .filter(|value| simple || value.object().is_none_or(|object| !is_root(object, root)))
        .map_or_else(|| answer(simple), copy)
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

pub(crate) fn register_direct() -> i32 {
    VALUE.register()
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_read_path))
}
