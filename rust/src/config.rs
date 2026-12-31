use crate::values::{Entry, builtin_function, string_slot as config_slot, visit};
use ext_php_rs::ffi::zend_hash_str_find;
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

mod arrays;
mod class_files;
mod defaults;
mod directory;
mod keys;
mod normalization;
mod tracking;

fn composer_initializer(name: &[u8]) -> bool {
    name.starts_with(b"ComposerAutoloaderInit")
}

#[unsafe(no_mangle)]
extern "C" fn symfony_composer_candidates(out: &mut Zval, classes: &ZendHashTable) {
    if !builtin_function(
        r"symfony\component\config\resource\get_declared_classes",
        "get_declared_classes",
    ) || !builtin_function(
        r"symfony\component\config\resource\str_starts_with",
        "str_starts_with",
    ) {
        return;
    }
    let Some(names) = crate::values::packed(classes) else {
        return;
    };
    let mut matches = None;
    for value in names {
        let Some(name) = value.zend_str() else {
            return;
        };
        if composer_initializer(name.as_bytes())
            && matches
                .get_or_insert_with(|| ZendHashTable::with_capacity(1))
                .push(crate::registry::copy(value))
                .is_err()
        {
            return;
        }
    }
    // With no match PHP must still bind str_starts_with on the first C.
    if let Some(table) = matches {
        out.set_hashtable(table);
    }
}

unsafe extern "C" {
    fn symfony_zend_cached_match(pattern: *const Zval, data: *const u8, length: usize) -> i32;
    fn symfony_zend_isset_path(table: *const ZendHashTable, data: *const u8, length: usize)
    -> bool;
    fn symfony_zend_add_path(out: *mut Zval, data: *const u8, length: usize, time: *const i64);
}

/// Apply a pattern that PHP already compiled. A failed match, as with invalid
/// UTF-8, excludes the entry like in PHP.
fn matches(pattern: &Zval, subject: &[u8]) -> Option<bool> {
    if pattern.is_null() {
        return Some(true);
    }
    // SAFETY: The pattern and the subject outlive this call, which copies
    // the subject and invokes no userland code.
    match unsafe { symfony_zend_cached_match(pattern, subject.as_ptr(), subject.len()) } {
        0 => Some(false),
        1 => Some(true),
        _ => None,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_directory_builtins() -> bool {
    [
        (r"symfony\component\config\resource\filemtime", "filemtime"),
        (r"symfony\component\config\resource\is_file", "is_file"),
        (
            r"symfony\component\config\resource\preg_match",
            "preg_match",
        ),
    ]
    .into_iter()
    .all(|(local, global)| builtin_function(local, global))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_directory_times(
    out: &mut Zval,
    root: &ZendStr,
    pattern: &Zval,
    since: Option<&i64>,
) -> bool {
    let keep = |name: &[u8]| matches(pattern, name);
    let Some(found) = directory::times(root.as_bytes(), since.copied(), keep) else {
        return false;
    };
    for (path, time) in found {
        // SAFETY: C supplied a new array and copies the key and the number.
        unsafe { symfony_zend_add_path(out, path.as_ptr(), path.len(), &raw const time) };
    }
    true
}

#[unsafe(no_mangle)]
extern "C" fn symfony_directory_files(
    out: &mut Zval,
    root: &ZendStr,
    pattern: &Zval,
    skip: usize,
    excluded: &ZendHashTable,
) -> bool {
    // SAFETY: The lookup reads the table and the key for this call only.
    let excluded =
        |path: &[u8]| unsafe { symfony_zend_isset_path(excluded, path.as_ptr(), path.len()) };
    let keep = |path: &[u8]| matches(pattern, path.get(skip..)?);
    let Some(found) = directory::files(root.as_bytes(), excluded, keep) else {
        return false;
    };
    for path in found {
        // SAFETY: C supplied a new array and copies the path.
        unsafe { symfony_zend_add_path(out, path.as_ptr(), path.len(), std::ptr::null()) };
    }
    true
}

unsafe extern "C" {
    fn symfony_zend_config_add(
        output: *mut ZendHashTable,
        key: *const ZendStr,
        index: u64,
        value: *const Zval,
    );
    fn symfony_zend_config_has(
        table: *const ZendHashTable,
        key: *const ZendStr,
        index: u64,
    ) -> bool;
    fn symfony_zend_header_insert(
        output: *mut ZendHashTable,
        source: *mut ZendStr,
        key: *const u8,
        length: usize,
        value: *const Zval,
        as_list: bool,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_builtin(group: bool) -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\config\definition\", $name),
                $name,
            )
        };
    }
    if group {
        standard!("array_diff_key") && standard!("array_intersect_key")
    } else {
        standard!("str_contains") && standard!("str_replace")
    }
}

impl Entry<'_> {
    fn add(&self, out: &mut ZendHashTable) {
        // SAFETY: The source retains both key and value until Zend copies them.
        unsafe {
            symfony_zend_config_add(
                out,
                self.key.map_or(std::ptr::null(), std::ptr::from_ref),
                self.index,
                self.value.dereference(),
            )
        }
    }
    fn sibling(&self, children: &ZendHashTable) -> bool {
        // SAFETY: Only a lookup. All input arrays remain rooted.
        unsafe {
            symfony_zend_config_has(
                children,
                self.key.map_or(std::ptr::null(), std::ptr::from_ref),
                self.index,
            )
        }
    }
}

fn insert(source: &ZendHashTable, out: &mut ZendHashTable, entry: &Entry<'_>, candidate: &[u8]) {
    // SAFETY: Zend borrows the candidate bytes only during these calls.
    // Lookup uses the original table, including keys whose value is null.
    unsafe {
        if zend_hash_str_find(source, candidate.as_ptr().cast(), candidate.len()).is_null() {
            symfony_zend_header_insert(
                out,
                std::ptr::null_mut(),
                candidate.as_ptr(),
                candidate.len(),
                entry.value.dereference(),
                false,
            );
        } else {
            entry.add(out);
        }
    }
}

// Return the last namespaced function site that PHP would have called.
// All ordinary names only need the first str_contains call.
#[unsafe(no_mangle)]
extern "C" fn symfony_config_keys(out: &mut ZendHashTable, source: &ZendHashTable) -> u8 {
    use keys::Site;
    let mut site = Site::Plain;
    let mut scratch = [0; 96];
    visit(source, |entry| {
        if let Some(name) = entry.key {
            let name = name.as_bytes();
            let kind = keys::classify(name);
            site = site.max(kind);
            if kind == Site::Replace {
                insert(source, out, &entry, &keys::replacement(name, &mut scratch));
                return true;
            }
        } else if (entry.index as i64) < 0 {
            site = Site::Replace;
            insert(
                source,
                out,
                &entry,
                keys::negative(entry.index as i64).as_bytes(),
            );
            return true;
        }
        entry.add(out);
        true
    });
    site as u8
}

// The wrapper is the first key of out. Build both subarrays in one visit.
#[unsafe(no_mangle)]
extern "C" fn symfony_config_group(
    out: &mut ZendHashTable,
    group: &mut ZendHashTable,
    source: &ZendHashTable,
    children: &ZendHashTable,
) -> bool {
    visit(source, |entry| {
        if entry.value.is_reference() {
            return false;
        }
        if entry.sibling(children) {
            entry.add(out);
        } else {
            entry.add(group);
        }
        true
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_key_site(name: &ZendStr) -> u8 {
    keys::classify(name.as_bytes()) as u8
}

unsafe extern "C" {
    fn symfony_zend_xml_numeric(value: *const ZendHashTable) -> bool;
    fn symfony_zend_xml_write(
        out: *mut Zval,
        source: *const ZendHashTable,
        singular: *const Zval,
        plural: *const Zval,
        action: u8,
    );
    fn symfony_zend_config_find(
        table: *const ZendHashTable,
        key: *const ZendStr,
        index: u64,
    ) -> *const Zval;
    fn symfony_zend_config_enable(table: *mut ZendHashTable);
    fn symfony_zend_config_copy(out: *mut Zval, source: *const ZendHashTable)
    -> *mut ZendHashTable;
}

fn can_discard(value: &Zval) -> bool {
    // A last reference to an object, including one nested in an array,
    // can run application code in the middle of the original PHP loop.
    !value.is_reference() && !value.is_array() && !value.is_object() && !value.is_resource()
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_key_builtin() -> bool {
    builtin_function(r"symfony\component\config\definition\key", "key")
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_xml(
    out: &mut Zval,
    source: &ZendHashTable,
    pairs: &ZendHashTable,
    used_key: &mut bool,
) -> bool {
    use arrays::Xml;
    visit(pairs, |entry| {
        let Some([singular, plural]) = entry.value.array().and_then(crate::values::packed) else {
            return false;
        };
        if !singular.is_string() || !plural.is_string() {
            return false;
        }
        // Each mapping can consume a result produced by the previous one.
        let current = out.array().unwrap_or(source);
        let Some(item) = config_slot(current, singular) else {
            return true;
        };
        if item.is_reference() {
            return false;
        }
        if item.is_null() {
            return true;
        }
        let found = match config_slot(current, plural) {
            Some(value) if value.is_reference() => return false,
            Some(value) if !value.is_null() => {
                if !value.is_array() || !can_discard(item) {
                    return false;
                }
                true
            }
            _ => false,
        };
        let numeric = !found
            && item.array().is_some_and(|values| {
                *used_key = true;
                // SAFETY: key() inspects the current position without advancing it.
                unsafe { symfony_zend_xml_numeric(values) }
            });
        let action = match arrays::xml(found, numeric) {
            Xml::KeepPlural => 0,
            Xml::MoveList => 1,
            Xml::Wrap => 2,
        };
        // SAFETY: The borrow of current ended above. Only the working
        // copy is updated. Zend copies the item before deleting its slot.
        unsafe { symfony_zend_xml_write(out, source, singular, plural, action) };
        true
    })
}

impl Entry<'_> {
    fn find<'a>(&self, table: &'a ZendHashTable) -> Option<&'a Zval> {
        // SAFETY: Both input tables remain immutable until the walk ends.
        unsafe {
            symfony_zend_config_find(
                table,
                self.key.map_or(std::ptr::null(), std::ptr::from_ref),
                self.index,
            )
            .as_ref()
        }
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_merge(
    out: &mut Zval,
    left: &ZendHashTable,
    right: &ZendHashTable,
    children: &ZendHashTable,
    allow_new: bool,
    keep_extra: bool,
    enable: bool,
) -> bool {
    let mode = arrays::Merge {
        allow_new,
        keep_extra,
    };
    if enable && !mode.allow_new {
        return false;
    }
    let mut target = None;
    let raw = std::ptr::from_mut(out);
    let copy = || {
        // SAFETY: Zend creates a separate array rooted in out. The closure
        // runs at most once and neither input changes during traversal.
        unsafe { &mut *symfony_zend_config_copy(raw, left) }
    };
    if !visit(right, |entry| {
        let old = entry.find(left);
        let value = entry.value.dereference();
        let has_child = (old.is_some() || value.is_array()) && entry.sibling(children);
        if !mode.assign(old.is_some(), has_child, value.is_array())
            || old.is_some_and(|v| !can_discard(v))
        {
            return false;
        }
        entry.add(target.get_or_insert_with(copy));
        true
    }) {
        return false;
    }
    if enable {
        // SAFETY: The bridge verified that neither input has an enabled key.
        unsafe { symfony_zend_config_enable(*target.get_or_insert_with(copy)) };
    }
    true
}

#[repr(C)]
#[derive(Default)]
struct Child {
    value: *const Zval,
    declared: bool,
    required: bool,
    allow_empty: bool,
    nullable: bool,
}

unsafe extern "C" {
    fn symfony_zend_config_child(
        entry: *const Zval,
        finalizing: bool,
        present: bool,
        child: *mut Child,
    ) -> u8;
    fn symfony_zend_config_plain_strings() -> bool;
    fn symfony_zend_config_output(
        out: *mut Zval,
        input: *const ZendHashTable,
        size: u32,
    ) -> *mut ZendHashTable;
}

fn config_value(value: &Zval) -> Option<defaults::Value> {
    use defaults::Value;
    Some(if value.is_reference() {
        return None;
    } else if value.is_null() {
        Value::Null
    } else if value.is_bool() {
        Value::Boolean
    } else if value.is_long() {
        Value::Integer
    } else if value.is_double() {
        Value::Float
    } else if let Some(s) = value.zend_str() {
        // SAFETY: Child lookup resolved the owning BaseNode in this request.
        if !unsafe { symfony_zend_config_plain_strings() } {
            return None;
        }
        if s.as_bytes().is_empty() {
            Value::EmptyString
        } else {
            Value::String
        }
    } else if value.is_array() {
        Value::Array
    } else {
        Value::Other
    })
}

fn output<'a>(
    out: &'a mut Zval,
    input: Option<&ZendHashTable>,
    size: u32,
) -> &'a mut ZendHashTable {
    // SAFETY: Called once on first insertion. Zend roots the fresh array
    // in out and copies the input before the first write.
    unsafe {
        &mut *symfony_zend_config_output(
            out,
            input.map_or(std::ptr::null(), std::ptr::from_ref),
            size,
        )
    }
}

fn config_kind(kind: u8) -> Option<defaults::Node> {
    use defaults::Node;
    Some(match kind {
        1 => Node::Variable,
        2 => Node::Scalar,
        3 => Node::Boolean,
        4 => Node::Integer,
        5 => Node::Float,
        6 => Node::Enum,
        7 => Node::Array,
        _ => return None,
    })
}

fn complete(
    out: &mut Zval,
    children: &ZendHashTable,
    input: Option<&ZendHashTable>,
    depth: u8,
) -> bool {
    use defaults::Action;
    // Unusually deep trees and cyclic user definitions use PHP's call stack.
    if depth == 32 {
        return false;
    }
    let mut target: *mut ZendHashTable = std::ptr::null_mut();
    visit(children, |entry| {
        let current = input.and_then(|map| entry.find(map));
        let mut child = Child::default();
        // SAFETY: PHP retains each child. The bridge only reads standard
        // fields, without invoking user methods or initializing lazy objects.
        let Some(kind) = config_kind(unsafe {
            symfony_zend_config_child(entry.value, input.is_some(), current.is_some(), &mut child)
        }) else {
            return false;
        };
        let action = if let Some(value) = current {
            let Some(value) = config_value(value) else {
                return false;
            };
            kind.present(value, child.allow_empty, child.nullable)
        } else {
            kind.missing(child.required, child.declared)
        };
        match action {
            Action::Preserve | Action::Omit => return true,
            Action::Delegate => return false,
            _ => {}
        }
        // SAFETY: The selected property belongs to the child rooted above.
        let field = unsafe { &*child.value };
        if field.is_reference() || matches!(field.get_type(), DataType::Undef) {
            return false;
        }
        let mut nested;
        let value = if action == Action::Descend {
            nested = Zval::new();
            let Some(subtree) = field.array() else {
                return false;
            };
            let original = current.and_then(Zval::array);
            if !complete(&mut nested, subtree, original, depth + 1) {
                return false;
            }
            if !nested.is_array() {
                if original.is_some() {
                    return true;
                }
                output(&mut nested, None, 0);
            }
            &nested
        } else {
            if field.is_object() && crate::registry::is_closure(field) {
                return false;
            }
            field
        };
        if target.is_null() {
            target = output(out, input, children.nNumOfElements);
        }
        // SAFETY: The destination is independent of all inputs. Zend
        // copies the value before the nested result leaves scope.
        unsafe {
            symfony_zend_config_add(
                target,
                entry.key.map_or(std::ptr::null(), std::ptr::from_ref),
                entry.index,
                value,
            )
        };
        true
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_complete(
    out: &mut Zval,
    children: &ZendHashTable,
    input: *const ZendHashTable,
) -> bool {
    // SAFETY: A null input requests defaults. Otherwise PHP owns an array
    // for the duration of the call, including recursive visits.
    complete(out, children, unsafe { input.as_ref() }, 0)
}

unsafe extern "C" {
    fn symfony_zend_config_normalizer(
        child: *const Zval,
        pairs: *mut *const ZendHashTable,
        nullable: *mut bool,
    ) -> u8;
    fn symfony_zend_inherit_append(output: *mut ZendHashTable, value: *const Zval) -> bool;
}

struct Normalizer<'a> {
    kind: defaults::Node,
    pairs: &'a [Zval],
    nullable: bool,
}

impl<'a> Normalizer<'a> {
    fn read(child: &'a Zval) -> Option<Self> {
        let mut pairs = std::ptr::null();
        let mut nullable = false;
        // SAFETY: Standard properties are owned by child. No callback runs
        // until the walk and all of its borrows have ended.
        let kind = config_kind(unsafe {
            symfony_zend_config_normalizer(child, &mut pairs, &mut nullable)
        })?;
        Some(Self {
            kind,
            // SAFETY: A recognized class supplies a live array of equivalences.
            pairs: crate::values::packed(unsafe { &*pairs })?,
            nullable,
        })
    }

    fn apply<'v>(&'v self, input: &'v Zval) -> Option<&'v Zval> {
        // Placeholder resolution precedes equivalences, including when the
        // original string would be replaced by a non-string value.
        let original = config_value(input)?;
        let value = if self.pairs.is_empty() {
            input
        } else {
            normalization::replace(
                input,
                self.pairs.iter().map(|pair| {
                    let [from, to] = crate::values::packed(pair.array()?)? else {
                        return None;
                    };
                    (!from.is_reference() && !to.is_reference()).then_some((from, to))
                }),
                |left, right| {
                    // Recursive arrays must use PHP's comparison and diagnostics.
                    (!(left.is_array() && right.is_array())).then(|| left.is_identical(right))
                },
            )?
        };
        let tag = if std::ptr::eq(input, value) {
            original
        } else {
            config_value(value)?
        };
        (self.kind.present(tag, true, self.nullable) == defaults::Action::Preserve).then_some(value)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_values(
    out: &mut ZendHashTable,
    source: &ZendHashTable,
    children: &ZendHashTable,
    ignore: bool,
    remove: bool,
) -> bool {
    use normalization::Extra;
    let extra = normalization::extra(ignore, remove);
    visit(source, |entry| {
        if let Some(child) = entry.find(children).filter(|v| !v.is_null()) {
            let Some(leaf) = Normalizer::read(child) else {
                return false;
            };
            let Some(value) = leaf.apply(entry.value) else {
                return false;
            };
            Entry { value, ..entry }.add(out);
        } else {
            match extra {
                Extra::Delegate => return false,
                Extra::Drop => return true,
                Extra::Keep => entry.add(out),
            }
        }
        true
    })
}

fn named<'a>(key: &'a Zval, value: &'a Zval) -> Option<Entry<'a>> {
    let (key, index) = if let Some(name) = key.zend_str() {
        (Some(name), 0)
    } else {
        (None, key.long()? as u64)
    };
    Some(Entry { key, index, value })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_prototype_defaults(
    out: &mut ZendHashTable,
    names: &ZendHashTable,
    default: &Zval,
    keyed: bool,
) -> bool {
    visit(names, |entry| {
        if keyed {
            let Some(field) = named(entry.value.dereference(), default) else {
                return false;
            };
            field.add(out);
        } else {
            Entry {
                value: default,
                ..entry
            }
            .add(out);
        }
        true
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_append(
    out: &mut Zval,
    left: &ZendHashTable,
    right: &ZendHashTable,
) -> bool {
    let target = output(out, Some(left), 0);
    visit(right, |entry| {
        // SAFETY: Append to a private copy only. A saturated next index
        // declines the complete operation so PHP raises its own error.
        unsafe { symfony_zend_inherit_append(target, entry.value.dereference()) }
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_prototype_final(prototype: &Zval, source: &ZendHashTable) -> bool {
    let mut child = Child::default();
    // SAFETY: This is a standard leaf retained by the prototype owner.
    let Some(kind) =
        config_kind(unsafe { symfony_zend_config_child(prototype, true, true, &mut child) })
    else {
        return false;
    };
    visit(source, |entry| {
        config_value(entry.value).is_some_and(|tag| {
            kind.present(tag, child.allow_empty, child.nullable) == defaults::Action::Preserve
        })
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_array_keys_builtin() -> bool {
    builtin_function(
        r"symfony\component\config\definition\array_keys",
        "array_keys",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_prototype(
    out: &mut ZendHashTable,
    source: &ZendHashTable,
    prototype: &Zval,
    key: &Zval,
    list: bool,
    remove: bool,
    used_keys: &mut bool,
) -> bool {
    use normalization::Item;
    let Some(leaf) = Normalizer::read(prototype) else {
        return false;
    };
    visit(source, |entry| {
        let mut input = entry.value;
        let mut name = None;
        if !key.is_null()
            && let Some(fields) = input.array()
        {
            name = config_slot(fields, key).filter(|k| !k.is_null());
            if name.is_some() {
                *used_keys = true;
            }
            // SAFETY: Borrow the field from the input row without changing
            // its key attribute or its array cursor.
            let value = unsafe { zend_hash_str_find(fields, c"value".as_ptr(), 5).as_ref() }
                .filter(|_| !remove || key.zend_str().is_none_or(|s| s.as_bytes() != b"value"));
            match normalization::keyed(
                list,
                name.is_some(),
                remove,
                fields.nNumOfElements,
                value.is_some(),
            ) {
                Item::Delegate => return false,
                Item::Original => {}
                Item::Unwrap => {
                    let Some(inner) = value else {
                        return false;
                    };
                    input = inner;
                }
            }
        }
        let Some(value) = leaf.apply(input) else {
            return false;
        };
        if let Some(name) = name {
            if name.is_reference() {
                return false;
            }
            let Some(field) = named(name, value) else {
                return false;
            };
            field.add(out);
        } else {
            Entry { value, ..entry }.add(out);
        }
        true
    }) && source.nNumOfElements == out.nNumOfElements
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_tracking_builtin() -> bool {
    builtin_function(
        r"symfony\component\config\preg_replace_callback",
        "preg_replace_callback",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_tracking(out: &mut Zval, input: &ZendStr) -> u8 {
    match tracking::tracking(input.as_bytes()) {
        None => 0,
        Some(std::borrow::Cow::Borrowed(_)) => 1,
        Some(std::borrow::Cow::Owned(bytes)) => {
            out.set_binary(bytes);
            2
        }
    }
}

unsafe extern "C" {
    fn symfony_zend_config_resource(
        entry: *const Zval,
        skip: *const ZendHashTable,
        check: bool,
        name: *mut *const ZendStr,
    ) -> u8;
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_fresh(
    resources: &ZendHashTable,
    skip: *const ZendHashTable,
    check: bool,
    cache: *const ZendHashTable,
    timestamp: i64,
) -> u8 {
    use tracking::{Resource, Step};
    let mut buffer = None;
    let mut result = 1;
    visit(resources, |entry| {
        let mut name = std::ptr::null();
        // SAFETY: PHP retains the resource and both lookup tables. The bridge
        // reads only declared fields on ordinary objects and never autoloads.
        let resource =
            match unsafe { symfony_zend_config_resource(entry.value, skip, check, &mut name) } {
                1 => return true,
                2 => Resource::File,
                3 => Resource::Exists,
                4 => Resource::Reflection,
                5 => Resource::Class,
                6 => Resource::Composer,
                _ => {
                    result = 0;
                    return false;
                }
            };
        if cache.is_null() {
            result = 0;
            return false;
        }
        let buffer = buffer.get_or_insert_with(|| tracking::CacheKey::new(timestamp));
        // SAFETY: A recognized resource supplies a string owned by the live
        // object or class. Only bytes are copied into the scratch buffer.
        let name = unsafe { &*name };
        let key = buffer.build(resource, name.as_bytes());
        // SAFETY: This is a read-only lookup in the request's PHP cache.
        // Neither the cache entry nor the key escapes the current call.
        let hit = unsafe { zend_hash_str_find(cache, key.as_ptr().cast(), key.len()).as_ref() };
        match tracking::cached(hit.and_then(Zval::bool)) {
            Step::Continue => return true,
            Step::Stale => result = 2,
            Step::Delegate => result = 0,
        }
        false
    });
    result
}

#[cfg(test)]
mod composer_tests {
    use super::composer_initializer;

    #[test]
    fn initializer_prefix_is_case_sensitive_and_accepts_any_suffix() {
        assert!(composer_initializer(b"ComposerAutoloaderInit"));
        assert!(composer_initializer(b"ComposerAutoloaderInit_490"));
        assert!(!composer_initializer(b"composerautoloaderinit_490"));
        assert!(!composer_initializer(br"App\ComposerAutoloaderInit_490"));
        assert!(!composer_initializer(b"ComposerAutoloader"));
    }
}
