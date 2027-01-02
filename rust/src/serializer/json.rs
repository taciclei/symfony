//! Write objects as JSON without the arrays that the normalizer returns.
//!
//! PHP normalizes a whole value before json_encode() reads it. The objects of a
//! result can run code then, so they are encoded last, and an error is only
//! reported once all the values have been read.
use super::getter::Property;
use super::{
    ARRAY, Choice, DEPTH, KINDS, LAZY, Nested, Run, SERIALIZER, call, date, date_defaults,
    find_bytes, kind, options, traversable,
};
use crate::json_streamer::encode::{
    Encoder, is_json_exception, is_list, precision, stops_at_key, write_long,
};
use crate::registry::{caught, copy, insert};
use crate::values::{Entry, Layout, packed, visit};
use ext_php_rs::boxed::ZBox;
use ext_php_rs::exception::{PhpException, PhpResult, throw_object};
use ext_php_rs::ffi::{IS_FALSE, IS_NULL, IS_TRUE, zend_fetch_function_str, zend_function};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;
use std::cell::Cell;
use std::collections::HashSet;
use std::ffi::{CStr, c_char};
use std::rc::Rc;

mod text;
use text::Style;

const CHAIN: &str = r"Symfony\Component\Serializer\Encoder\ChainEncoder";
const ENCODER: &str = r"Symfony\Component\Serializer\Encoder\JsonEncoder";
const ENCODE: &str = r"Symfony\Component\Serializer\Encoder\JsonEncode";
const FAILURE: &str = r"Symfony\Component\Serializer\Exception\NotEncodableValueException";
const OPTIONS: &[u8] = b"json_encode_options";
/// The levels that json_encode() accepts by default.
const LEVELS: i64 = 512;
const ZERO_FRACTION: i64 = 1 << 10;
const THROW: i64 = 1 << 22;
/// The error of an infinite number, after which json_encode() goes on.
const INFINITE: i64 = 7;
/// The type of a class that PHP code declares.
const USER_CLASS: c_char = 2;

type Path = (
    Cell<Layout<1>>,
    Cell<Layout<2>>,
    Cell<Layout<0>>,
    Cell<*const ClassEntry>,
    Cell<(*const ZendObject, u32, bool)>,
);

thread_local! {
    static ENCODERS: Cell<(Layout<1>, Layout<2>, Layout<2>, Layout<1>)> =
        const { Cell::new((Layout::EMPTY, Layout::EMPTY, Layout::EMPTY, Layout::EMPTY)) };
    // The serializer, its chain of encoders and the encoder of JSON.
    // Then the class of another encoder, which accepts normalized values, and
    // the last serializer whose encoders PHP must ask, and whether it always must.
    static PATH: Path = const {
        (
            Cell::new(Layout::EMPTY),
            Cell::new(Layout::EMPTY),
            Cell::new(Layout::EMPTY),
            Cell::new(std::ptr::null()),
            Cell::new((std::ptr::null(), 0, false)),
        )
    };
}

pub(super) fn reset() {
    ENCODERS.set((Layout::EMPTY, Layout::EMPTY, Layout::EMPTY, Layout::EMPTY));
    PATH.with(|(serializer, chain, encoder, other, asked)| {
        serializer.set(Layout::EMPTY);
        chain.set(Layout::EMPTY);
        encoder.set(Layout::EMPTY);
        other.set(std::ptr::null());
        asked.set((std::ptr::null(), 0, false));
    });
}

unsafe extern "C" {
    fn zend_call_known_function(
        function: *mut zend_function,
        object: *mut ZendObject,
        class: *mut ClassEntry,
        result: *mut Zval,
        count: u32,
        arguments: *mut Zval,
        names: *mut ZendHashTable,
    );
    fn zend_exception_set_previous(exception: *mut ZendObject, previous: *mut ZendObject);
}

/// Whether the names of a plan can be written one after the other: null if some
/// have a path or are the same, true if they need no escape.
pub(super) fn names(names: &[Zval]) -> Zval {
    let mut seen = HashSet::new();
    let mut plain = true;
    for (index, name) in names.iter().enumerate() {
        let Some(name) = name.zend_str().map(ZendStr::as_bytes) else {
            return Zval::null();
        };
        // Most classes have too few names for a set.
        let new = if names.len() > 16 {
            seen.insert(name)
        } else {
            names[..index].iter().all(|other| {
                other
                    .zend_str()
                    .is_none_or(|other| other.as_bytes() != name)
            })
        };
        if !new || std::str::from_utf8(name).is_err() {
            return Zval::null();
        }
        plain &= text::is_plain(name);
    }
    Zval::from(plain)
}

/// The encoder that a chain gives JSON to, like `getEncoder()`.
#[inline]
fn chosen<'a>(encoders: &'a Zval, formats: &Zval) -> Option<&'a Zval> {
    let encoders = encoders.array()?;
    let Some(index) = find_bytes(formats.array()?, b"json") else {
        return choose(encoders);
    };
    encoders
        .get_index(index.long()?)
        .map(Zval::dereference)
        .or_else(|| choose(encoders))
}

/// PHP asks the encoders in order, unless their classes tell the answer.
#[inline(never)]
fn choose(encoders: &ZendHashTable) -> Option<&Zval> {
    let mut encoder = None;
    visit(encoders, |entry| {
        let value = entry.value.dereference();
        // SAFETY: A live object keeps its class, and the class its name.
        let name = value
            .object()
            .and_then(|object| unsafe { (*object.ce).name.as_ref() })
            .map_or(&[][..], ZendStr::as_bytes);
        if name == ENCODER.as_bytes() {
            encoder = Some(value);
        }
        name.strip_prefix(br"Symfony\Component\Serializer\Encoder\")
            .is_some_and(|name| matches!(name, b"XmlEncoder" | b"CsvEncoder" | b"YamlEncoder"))
    });
    encoder
}

/// Whether `needsNormalization()` only looks at the class of this encoder.
fn plain(class: &ClassEntry) -> bool {
    const AWARE: &[u8] = br"Symfony\Component\Serializer\Encoder\NormalizationAwareInterface";
    const TRACEABLE: &[u8] = br"Symfony\Component\Serializer\Debug\TraceableEncoder";
    let named = |class: &ClassEntry, name| {
        // SAFETY: A class keeps its name.
        unsafe { class.name.as_ref() }.is_some_and(|known| known.as_bytes() == name)
    };
    // SAFETY: The engine linked the parents and the interfaces of the class
    // of a live object.
    unsafe {
        let interfaces: &[*mut ClassEntry] = match class.num_interfaces as usize {
            0 => &[],
            count => std::slice::from_raw_parts(class.__bindgen_anon_3.interfaces, count),
        };
        !interfaces
            .iter()
            .any(|interface| interface.as_ref().is_none_or(|known| named(known, AWARE)))
            && !std::iter::successors(Some(class), |class| class.__bindgen_anon_1.parent.as_ref())
                .any(|class| named(class, TRACEABLE))
    }
}

/// What an exact serializer knows about its encoder of JSON: true for an exact
/// JsonEncoder, false for another one that accepts normalized values. PHP asks
/// the encoders whose answer depends on the context each time, or null.
fn encodes(serializer: &Zval) -> Zval {
    let read = || {
        PATH.with(|(serializers, chains, exact, other, asked)| {
            let object = serializer.object()?;
            // Another serializer at the same place only loses time.
            let identity = (std::ptr::from_ref(object), object.handle, true);
            if asked.get() == identity {
                return None;
            }
            let [chain] =
                Layout::read(serializers, serializer, SERIALIZER.as_bytes(), ["encoder"])?;
            let [encoders, formats] = Layout::read(
                chains,
                chain,
                CHAIN.as_bytes(),
                ["encoders", "encoderByFormat"],
            )?;
            // A lazy serializer has no encoders yet.
            encoders.array()?;
            let known = chosen(encoders, formats).and_then(|encoder| {
                let class = encoder.object()?.ce.cast_const();
                if std::ptr::eq(other.get(), class) {
                    return Some(false);
                }
                if Layout::read(exact, encoder, ENCODER.as_bytes(), []).is_some() {
                    return Some(true);
                }
                // SAFETY: A live object keeps its class.
                plain(unsafe { class.as_ref()? }).then(|| {
                    other.set(class);
                    false
                })
            });
            if known.is_none() {
                // PHP can remember its choice after the first call only.
                let (place, handle, _) = identity;
                let (known_place, known_handle, _) = asked.get();
                let again = std::ptr::eq(place, known_place) && handle == known_handle;
                asked.set((place, handle, again));
            }
            known
        })
    };
    let mut result = Zval::null();
    if let Some(known) = read() {
        result.set_bool(known);
    }
    result
}

crate::frameless::frameless!(
    ENCODES,
    c"symfony_rust_encodes_json",
    1 << IS_TRUE | 1 << IS_FALSE | 1 << IS_NULL,
    encodes,
    serializer: c"serializer"
);

/// Declare the functions that opcache calls without a frame.
pub(super) fn register_direct() -> i32 {
    ENCODES.register()
}

/// The options of json_encode(), if only the classes of Symfony encode the
/// value and Rust knows these options.
fn flags(serializer: &Zval, context: &ZendHashTable) -> Option<i64> {
    ENCODERS.with(|layouts| {
        let mut known = layouts.get();
        fn read<'a, const N: usize>(
            layout: &mut Layout<N>,
            object: &'a Zval,
            class: &str,
            names: [&'static str; N],
        ) -> Option<[&'a Zval; N]> {
            if let Some(slots) = layout.read_known(object) {
                return Some(slots);
            }
            let cell = Cell::new(*layout);
            let slots = Layout::read(&cell, object, class.as_bytes(), names)?;
            *layout = cell.get();
            Some(slots)
        }
        let [chain] = read(&mut known.0, serializer, SERIALIZER, ["encoder"])?;
        let [encoders, formats] =
            read(&mut known.1, chain, CHAIN, ["encoders", "encoderByFormat"])?;
        let encoder = chosen(encoders, formats)?;
        let [defaults, encode] = read(
            &mut known.2,
            encoder,
            ENCODER,
            ["defaultContext", "encodingImpl"],
        )?;
        let [last] = read(&mut known.3, encode, ENCODE, ["defaultContext"])?;
        layouts.set(known);
        let given = find_bytes(context, OPTIONS).or_else(|| find_bytes(defaults.array()?, OPTIONS));
        let options = match given {
            Some(options) if !options.is_null() => options,
            _ => find_bytes(last.array()?, OPTIONS)?,
        }
        .long()?;
        (options & !(text::FLAGS | ZERO_FRACTION | THROW) == 0).then_some(options)
    })
}

/// What json_encode() would do at a place of the text.
enum Event {
    /// The number of this length depends on a setting.
    Number(f64, usize),
    /// PHP encodes this value, with the levels that it can have.
    Value(Zval, i64),
    /// The same for the values of an array, one after the other. Their commas
    /// are in the text.
    Values(ZBox<ZendHashTable>, i64),
    /// An error, and a value that has the same one.
    Error(Zval),
}

struct Writer<'a> {
    run: &'a mut Run,
    style: Style,
    flags: i64,
    text: Vec<u8>,
    numbers: Encoder,
    events: Vec<(usize, Event)>,
    /// Whether json_encode() stops before the end of the text.
    stopped: bool,
    /// The arrays and objects around the current value.
    level: i64,
    /// The classes of the items of a list.
    classes: Vec<(*const ClassEntry, usize, Known)>,
    /// The memory for the values of the next objects.
    spare: Vec<Vec<(usize, Zval)>>,
}

/// What does not change from one object of a class to the next.
enum Known {
    Date(Date),
    Plan(Rc<Fields>),
}

struct Date {
    normalizer: Zval,
    /// Its default options, which PHP code can replace.
    defaults: Zval,
    format: Zval,
}

struct Fields {
    plan: Zval,
    properties: Vec<Option<Property>>,
}

impl Fields {
    /// The properties of a plan whose getters have been chosen.
    fn find(object: &ZendObject, plan: Zval) -> Option<Known> {
        let rows = plan.array().and_then(packed)?.as_chunks::<4>().0;
        if rows.iter().any(|row| row[2].bool() == Some(false)) {
            return None;
        }
        let properties = rows
            .iter()
            .map(|row| Property::find(object, &row[0], &row[2]))
            .collect();
        Some(Known::Plan(Rc::new(Self { plan, properties })))
    }
}

impl Date {
    fn write(&self, value: &Zval) -> Option<[u8; date::LENGTH]> {
        let defaults = date_defaults(&self.normalizer)?.array()?;
        std::ptr::eq(defaults, self.defaults.array()?)
            .then(|| date::write(value, &self.format))
            .flatten()
    }
}

fn is_lazy(value: &Zval) -> bool {
    value
        .object()
        .is_none_or(|object| object.extra_flags & LAZY != 0)
}

impl Writer<'_> {
    /// Write an object whose class is known, or do nothing.
    fn known(&mut self, value: &Zval) -> PhpResult<bool> {
        let class = value
            .object()
            .map_or(std::ptr::null_mut(), |object| object.ce);
        let Some((_, _, known)) = self
            .classes
            .iter()
            .find(|(known, level, _)| std::ptr::eq(*known, class) && *level == self.level_of())
        else {
            return Ok(false);
        };
        match known {
            Known::Date(date) => {
                let text = self
                    .run
                    .own_options()
                    .next()
                    .is_none()
                    .then(|| date.write(value))
                    .flatten();
                if let Some(text) = &text {
                    self.date(text);
                }
                Ok(text.is_some())
            }
            Known::Plan(fields) => {
                let fields = Rc::clone(fields);
                let Some(id) = self.run.enter(value) else {
                    return Ok(false);
                };
                let known: &[_] = if is_lazy(value) {
                    &[]
                } else {
                    &fields.properties
                };
                self.object(value, id, &fields.plan, known)?;
                Ok(true)
            }
        }
    }

    /// Remember the class of an object in a list, unless the serializer asks
    /// a normalizer about each object.
    fn learn(&mut self, value: &Zval, known: impl FnOnce(&ZendObject) -> Option<Known>) {
        if self.run.depth > 0
            && !self.run.asked
            && let Some(object) = value.object()
            && let Some(known) = known(object)
        {
            self.classes.push((object.ce, self.level_of(), known));
        }
    }

    /// The chosen attributes, which the context keeps: the plan of a class
    /// depends on them.
    fn level_of(&self) -> usize {
        let chosen = self.run.options.attributes.as_ref();
        chosen
            .and_then(Zval::array)
            .map_or(0, |chosen| std::ptr::from_ref(chosen).addr())
    }

    fn date(&mut self, text: &[u8; date::LENGTH]) {
        self.text.push(b'"');
        self.text.extend_from_slice(text);
        self.text.push(b'"');
    }

    fn event(&mut self, event: Event) {
        if !self.stopped {
            if self.events.is_empty() {
                self.events.reserve(32);
            }
            self.events.push((self.text.len(), event));
        }
    }

    fn scalar(&mut self, value: &Zval) {
        if let Some(text) = value.zend_str() {
            if !self.style.write(&mut self.text, text.as_bytes()) {
                self.event(Event::Error(copy(value)));
                self.stopped = true;
            }
        } else if let Some(number) = value.long() {
            write_long(&mut self.text, number);
        } else if let Some(number) = value.double() {
            if number.is_finite() {
                let start = self.text.len();
                self.numbers
                    .double(&mut self.text, number, self.flags & ZERO_FRACTION != 0);
                if !self.stopped {
                    let length = self.text.len() - start;
                    self.events.push((start, Event::Number(number, length)));
                }
            } else {
                self.event(Event::Error(copy(value)));
            }
        } else {
            self.text.extend_from_slice(match value.bool() {
                Some(true) => b"true",
                Some(false) => b"false",
                None => b"null",
            });
        }
    }

    fn key(&mut self, key: Option<&ZendStr>, index: u64) {
        if let Some(key) = key {
            if !self.style.write(&mut self.text, key.as_bytes()) {
                let mut name = Zval::new();
                name.set_zend_string(ZendStr::new(key.as_bytes(), false));
                let mut value = Zval::new_array();
                let stops = insert(&mut value, &name, long(0)).is_err() || stops_at_key();
                self.event(Event::Error(value));
                self.stopped |= stops;
            }
        } else {
            self.text.push(b'"');
            write_long(&mut self.text, index.cast_signed());
            self.text.push(b'"');
        }
        self.text.push(b':');
    }

    /// Write the items of an array, each with a comma. An item can be a
    /// reference.
    fn items(
        &mut self,
        array: &ZendHashTable,
        mut write: impl FnMut(&mut Self, &Zval) -> PhpResult,
    ) -> PhpResult {
        if array.is_empty() {
            self.text.extend_from_slice(b"[]");
            return Ok(());
        }
        let list = is_list(array);
        let mut error = Ok(());
        self.level += 1;
        self.text.push(if list { b'[' } else { b'{' });
        visit(array, |Entry { key, index, value }| {
            if !list {
                self.key(key, index);
            }
            error = write(self, value);
            self.text.push(b',');
            error.is_ok()
        });
        self.level -= 1;
        if let Some(last) = self.text.last_mut() {
            *last = if list { b']' } else { b'}' };
        }
        error
    }

    /// Write what a normalizer returned.
    fn result(&mut self, value: Zval) -> PhpResult {
        if !is_fixed(&value, DEPTH) {
            return self.defer(value);
        }
        self.fixed(&value)
    }

    /// Let PHP encode a value at the end.
    fn defer(&mut self, value: Zval) -> PhpResult {
        let levels = LEVELS - self.level;
        let last = self.events.last_mut().filter(|_| !self.stopped);
        if let Some((place, event)) = last
            && self.text.last() == Some(&b',')
        {
            let length = self.text.len() - *place;
            match event {
                Event::Values(values, last) if *last == levels && values.len() == length => {
                    values.push(value)?;
                    return Ok(());
                }
                Event::Value(first, last) if *last == levels && length == 1 => {
                    let mut values = ZendHashTable::with_capacity(8);
                    values.push(std::mem::replace(first, Zval::null()))?;
                    values.push(value)?;
                    *event = Event::Values(values, levels);
                    return Ok(());
                }
                _ => {}
            }
        }
        self.event(Event::Value(value, levels));
        Ok(())
    }

    fn fixed(&mut self, value: &Zval) -> PhpResult {
        match value.array() {
            Some(array) => self.items(array, Self::fixed),
            None => {
                self.scalar(value);
                Ok(())
            }
        }
    }

    /// Normalize a value that the caller holds, and tell whether it is null.
    fn value(&mut self, value: &Zval) -> PhpResult<bool> {
        let result = if let Some(kind) = kind(value) {
            if self.run.deep(value) {
                let result = self.run.php(copy(value))?;
                self.run.direct.check();
                Some(result)
            } else {
                self.run.supported(kind, value)?
            }
        } else {
            if self.known(value)? {
                return Ok(false);
            }
            let result = match self.run.choose(value)? {
                Choice::Date(normalizer, format, text) => {
                    self.date(&text);
                    if self.run.own_options().next().is_none() {
                        self.learn(value, |_| {
                            Some(Known::Date(Date {
                                defaults: copy(date_defaults(&normalizer)?),
                                normalizer,
                                format,
                            }))
                        });
                    }
                    return Ok(false);
                }
                Choice::Result(result) => result,
                Choice::Plan(normalizer) => match self.run.applicable(value)? {
                    Some((id, plan)) => {
                        self.learn(value, |object| Fields::find(object, copy(&plan)));
                        return self.object(value, id, &plan, &[]).map(|()| false);
                    }
                    None => self.run.delegate(&normalizer, copy(value))?,
                },
            };
            self.run.direct.check();
            Some(result)
        };
        if let Some(result) = result {
            let null = result.is_null();
            self.result(result)?;
            return Ok(null);
        }
        let Some(array) = value.array() else {
            self.scalar(value);
            return Ok(value.is_null());
        };
        if array.is_empty() && self.run.empty_as_object() {
            self.text.extend_from_slice(b"{}");
        } else {
            self.run.depth += 1;
            self.items(array, |writer, item| {
                // A reference can lose its value while PHP code runs.
                let reference = item.is_reference();
                let item = copy(item);
                writer.value(&item)?;
                if reference {
                    writer.run.release(item);
                }
                Ok(())
            })?;
            self.run.depth -= 1;
        }
        Ok(false)
    }

    fn object(
        &mut self,
        data: &Zval,
        id: i64,
        plan: &Zval,
        known: &[Option<Property>],
    ) -> PhpResult {
        let rows = plan.array().and_then(packed).unwrap_or_default();
        let Some(plain) = rows.as_chunks::<4>().1.first().and_then(Zval::bool) else {
            let result = self.run.assemble(data, id, rows)?;
            return self.result(result);
        };
        // PHP keeps the values until it has written the last one.
        let mut values = self.spare.pop().unwrap_or_default();
        let counts = self.run.count(rows);
        self.run.read(data, rows, known, &mut values)?;
        self.run.path.push((id, None, Zval::null()));
        self.level += 1;
        self.text.push(b'{');
        let start = self.text.len();
        let rows = rows.as_chunks::<4>().0;
        for (index, value) in &values {
            let row = &rows[*index];
            let before = self.text.len();
            let name = row[1].zend_str().map_or(&b""[..], ZendStr::as_bytes);
            if plain {
                text::write_plain_key(&mut self.text, name);
            } else {
                self.style.write(&mut self.text, name);
                self.text.push(b':');
            }
            let null = if let Some(kind) = kind(value)
                && kind != ARRAY
                && self.run.direct.has(kind)
            {
                self.scalar(value);
                kind == 0
            } else {
                if let Some(last) = self.run.path.last_mut() {
                    last.1 = Some(copy(&row[0]));
                    last.2 = copy(&row[3]);
                }
                let level = self.run.options.descend(&row[0]);
                let null = self.value(value)?;
                self.run.options.restore(level);
                null
            };
            if null && self.run.skips_null() {
                self.text.truncate(before);
            } else {
                self.text.push(b',');
            }
        }
        self.run.path.pop();
        self.run.uncount(counts);
        self.level -= 1;
        let empty = self.text.len() == start;
        if let Some(last) = self.text.last_mut() {
            *last = match (empty, self.run.options.preserve) {
                (true, false) => b'[',
                (true, true) => b'{',
                _ => b'}',
            };
        }
        if empty {
            self.text.push(if self.run.options.preserve {
                b'}'
            } else {
                b']'
            });
        }
        values.clear();
        // The end of a value can run a destructor.
        self.run.direct.check();
        self.spare.push(values);
        Ok(())
    }

    /// Do what json_encode() does after the normalization. The result is the
    /// text, or an array with a value that has the same error.
    fn finish(mut self) -> PhpResult<Zval> {
        let mut result = Zval::new();
        let changed = self
            .events
            .iter()
            .any(|(_, event)| !matches!(event, Event::Number(..)))
            || self
                .numbers
                .precision
                .is_some_and(|used| used != precision());
        if !changed {
            self.succeed();
            result.set_zend_string(ZendStr::new(&self.text, false));
            return Ok(result);
        }
        let mut text = Vec::with_capacity(self.text.len());
        let mut done = 0;
        let mut error = None;
        let mut events = std::mem::take(&mut self.events).into_iter().peekable();
        while let Some((at, event)) = events.next() {
            text.extend_from_slice(&self.text[done..at]);
            done = at;
            match event {
                Event::Number(number, length) => {
                    done += length;
                    self.numbers.precision = None;
                    self.numbers
                        .double(&mut text, number, self.flags & ZERO_FRACTION != 0);
                }
                Event::Value(value, levels) if matches!(events.peek(), Some((_, Event::Value(_, next))) if *next == levels) =>
                {
                    // One call for these values costs less than one for each.
                    let count = events.len() + 1;
                    let mut values =
                        ZendHashTable::with_capacity(u32::try_from(count).unwrap_or(0));
                    values.push(value)?;
                    let mut places = Vec::with_capacity(count);
                    while let Some((place, Event::Value(value, _))) = events.next_if(
                        |(_, event)| matches!(event, Event::Value(_, next) if *next == levels),
                    ) {
                        values.push(value)?;
                        places.push(place);
                    }
                    let mut array = Zval::new();
                    array.set_hashtable(values);
                    match self.encode(array, levels + 1, error.as_ref())? {
                        Some(json) => {
                            let json = json.zend_str().map_or(&b""[..], ZendStr::as_bytes);
                            let mut items = items(json);
                            text.extend_from_slice(items.next().unwrap_or_default());
                            for (place, item) in places.into_iter().zip(items) {
                                text.extend_from_slice(&self.text[done..place]);
                                text.extend_from_slice(item);
                                done = place;
                            }
                        }
                        None => error = Some(infinite()),
                    }
                }
                Event::Values(values, levels) => {
                    done += values.len() - 1;
                    let mut array = Zval::new();
                    array.set_hashtable(values);
                    match self.encode(array, levels + 1, error.as_ref())? {
                        Some(json) => {
                            let json = json.zend_str().map_or(&b""[..], ZendStr::as_bytes);
                            text.extend_from_slice(&json[1..json.len() - 1]);
                        }
                        None => error = Some(infinite()),
                    }
                }
                Event::Value(value, levels) => match self.encode(value, levels, error.as_ref())? {
                    Some(json) => {
                        text.extend_from_slice(json.zend_str().map_or(b"", ZendStr::as_bytes));
                    }
                    None => error = Some(infinite()),
                },
                Event::Error(value) => error = Some(value),
            }
        }
        if let Some(value) = error {
            let mut array = ZendHashTable::new();
            array.push(value)?;
            result.set_hashtable(array);
            return Ok(result);
        }
        text.extend_from_slice(&self.text[done..]);
        self.succeed();
        result.set_zend_string(ZendStr::new(&text, false));
        Ok(result)
    }

    fn succeed(&mut self) {
        if self.flags & THROW == 0 {
            self.numbers.clear_error();
        }
    }

    /// Let PHP encode a value after the errors that it has already found. None
    /// means that the value has an infinite number, after which PHP goes on.
    ///
    /// The code of the value can read the last error, which only changes at the
    /// end. This is why json_encode() throws its own.
    fn encode(&mut self, value: Zval, levels: i64, last: Option<&Zval>) -> PhpResult<Option<Zval>> {
        let json = function(
            c"json_encode",
            [value, long(self.flags | THROW), long(levels)],
        );
        let Some(mut error) = caught()? else {
            return Ok(Some(json));
        };
        let mut thrown = Zval::new();
        thrown.set_object(&mut error);
        drop(error);
        let mut code = 0;
        if is_json_error(&thrown) && is_first_call(&call(&thrown, c"gettrace", [])?) {
            let previous = call(&thrown, c"getprevious", [])?;
            code = call(&thrown, c"getcode", [])?.long().unwrap_or(0);
            if previous.is_null() {
                if code == INFINITE {
                    return Ok(None);
                }
                if self.flags & THROW == 0 {
                    self.report(code)?;
                    let message = call(&thrown, c"getmessage", [])?;
                    return Err(refuse(message, Zval::null()));
                }
            } else if self.flags & THROW == 0 {
                // The code of the value has thrown this one.
                thrown = previous;
            }
        } else if let Some(last) = last {
            if self.flags & THROW == 0 {
                function(c"json_encode", [copy(last), long(self.flags)]);
                return Err(rethrow(thrown));
            }
            // PHP chains the exception to its own error.
            function(c"json_encode", [copy(last), long(self.flags)]);
            if let Some(mut error) = caught()? {
                let mut own = Zval::new();
                own.set_object(&mut error);
                // SAFETY: The engine takes over this reference to the previous
                // exception, which the current one does not have yet.
                unsafe {
                    let mut previous = std::mem::ManuallyDrop::new(thrown);
                    zend_exception_set_previous(
                        std::ptr::from_mut(&mut *error),
                        previous
                            .object_mut()
                            .map_or(std::ptr::null_mut(), std::ptr::from_mut),
                    );
                }
                thrown = own;
            }
            return Err(rethrow(thrown));
        }
        if self.flags & THROW == 0 {
            self.report(code)?;
        }
        Err(rethrow(thrown))
    }

    /// Give json_last_error() a code.
    fn report(&mut self, code: i64) -> PhpResult {
        let mut levels = LEVELS;
        let value = match code {
            // Too many levels.
            1 => {
                levels = 0;
                Zval::new_array()
            }
            5 => {
                let mut text = Zval::new();
                text.set_zend_string(ZendStr::new(b"\xff", false));
                text
            }
            // An object in itself.
            6 => {
                let mut object = ZendObject::new_stdclass();
                let mut value = Zval::new();
                value.set_object(&mut object);
                object.set_property("self", copy(&value))?;
                function(c"json_encode", [value, long(0)]);
                object.set_property("self", Zval::null())?;
                return Ok(());
            }
            INFINITE => infinite(),
            // A resource.
            8 => {
                let text = |text: &[u8]| {
                    let mut value = Zval::new();
                    value.set_zend_string(ZendStr::new(text, false));
                    value
                };
                function(c"fopen", [text(b"php://memory"), text(b"r")])
            }
            // An enumeration without values.
            11 => {
                let mut name = Zval::new();
                name.set_zend_string(ZendStr::new(b"RoundingMode::HalfAwayFromZero", false));
                function(c"constant", [name])
            }
            _ => {
                self.numbers.clear_error();
                return Ok(());
            }
        };
        function(c"json_encode", [value, long(0), long(levels)]);
        Ok(())
    }
}

fn is_json_error(value: &Zval) -> bool {
    value
        .object()
        .is_some_and(|object| is_json_exception(object.get_class_entry()))
}

/// Throw an exception of json_encode(), or of the code that it calls, as
/// JsonEncode does.
fn rethrow(error: Zval) -> PhpException {
    if is_json_error(&error) {
        return match call(&error, c"getmessage", []) {
            Ok(message) => refuse(message, error),
            Err(error) => error,
        };
    }
    PhpException::from(match throw_object(error) {
        Ok(()) => "",
        Err(_) => "Unable to encode the value.",
    })
}

/// Whether a result only has values that no PHP code can change or follow.
fn is_fixed(value: &Zval, depth: usize) -> bool {
    match value.array() {
        _ if value.is_reference() => false,
        Some(array) => depth > 0 && visit(array, |entry| is_fixed(entry.value, depth - 1)),
        None => value.is_scalar() || value.is_null(),
    }
}

/// The items of a JSON array without spaces between its values.
fn items(json: &[u8]) -> impl Iterator<Item = &[u8]> {
    let mut rest = json.get(1..).unwrap_or_default();
    std::iter::from_fn(move || {
        let mut level = 0;
        let mut index = 0;
        while let Some(byte) = rest.get(index) {
            match byte {
                b'"' => {
                    index += 1;
                    while let Some(found) = memchr::memchr2(b'"', b'\\', rest.get(index..)?) {
                        index += found;
                        if rest[index] == b'"' {
                            break;
                        }
                        index += 2;
                    }
                }
                b'[' | b'{' => level += 1,
                b']' | b'}' | b',' if level == 0 => {
                    let (item, next) = rest.split_at(index);
                    rest = &next[1..];
                    return Some(item);
                }
                b']' | b'}' => level -= 1,
                _ => {}
            }
            index += 1;
        }
        None
    })
}

fn infinite() -> Zval {
    let mut number = Zval::new();
    number.set_double(f64::NAN);
    number
}

fn long(value: i64) -> Zval {
    let mut result = Zval::new();
    result.set_long(value);
    result
}

/// Call a function of PHP. An exception stays in the engine.
fn function<const N: usize>(name: &CStr, mut arguments: [Zval; N]) -> Zval {
    let mut result = Zval::null();
    // SAFETY: The names are the ones of functions that PHP always has.
    // The arguments are owned, and the result starts as a valid value.
    unsafe {
        let function = zend_fetch_function_str(name.as_ptr(), name.count_bytes());
        if !function.is_null() {
            zend_call_known_function(
                function,
                std::ptr::null_mut(),
                std::ptr::null_mut(),
                &raw mut result,
                N as u32,
                arguments.as_mut_ptr(),
                std::ptr::null_mut(),
            );
        }
    }
    result
}

/// Whether json_encode() itself has thrown an exception, not the PHP code that
/// it calls.
fn is_first_call(trace: &Zval) -> bool {
    [(0, "json_encode"), (1, "symfony_rust_serialize_json")]
        .into_iter()
        .all(|(index, name)| {
            trace
                .array()
                .and_then(|trace| trace.get_index(index)?.array())
                .and_then(|frame| find_bytes(frame, b"function")?.str())
                == Some(name)
        })
}

/// The exception that JsonEncode throws.
fn refuse(message: Zval, previous: Zval) -> PhpException {
    let thrown = || {
        let class = ClassEntry::try_find(FAILURE)?;
        let mut error = Zval::new();
        error.set_object(&mut class.new());
        call(&error, c"__construct", [message, long(0), previous]).ok()?;
        throw_object(error).ok()
    };
    PhpException::from(match thrown() {
        Some(()) => "",
        None => "Unable to encode the value.",
    })
}

/// Serialize a value as JSON when its normalizers and its encoder are the ones
/// of Symfony. An array has a value with the error that json_encode() reports.
/// Null leaves the call to PHP, before any user code has run.
#[php_function]
pub fn symfony_rust_serialize_json(
    serializer: &Zval,
    data: &Zval,
    format: &Zval,
    context: &Zval,
) -> PhpResult<Option<Zval>> {
    let ready = || {
        let context_options = context.array()?;
        // Leave the usual refusals to PHP as soon as possible.
        let acceptable = match (data.array(), data.object()) {
            // PHP reads the items of some objects without another call.
            (Some(array), _) => {
                !array.is_empty() && visit(array, |entry| !traversable(entry.value))
            }
            (_, Some(object)) => object.get_class_entry().type_ == USER_CLASS,
            _ => false,
        };
        acceptable.then_some(())?;
        let options = options(context_options);
        if data.is_object() && options.is_none() {
            return None;
        }
        let run = Run::list(serializer, format, context, options)?;
        if data.is_array() && !matches!(run.selected(KINDS[ARRAY]), Some(None)) {
            return None;
        }
        Some((run, flags(serializer, context_options)?))
    };
    let Some((mut run, flags)) = ready() else {
        return Ok(None);
    };
    let Some(_nested) = Nested::open() else {
        return Ok(None);
    };
    let root = if data.is_object() {
        let Some(root) = run.root(data)? else {
            return Ok(None);
        };
        Some(root)
    } else {
        None
    };
    let mut writer = Writer {
        run: &mut run,
        style: Style(flags),
        flags,
        text: Vec::with_capacity(256),
        numbers: Encoder::default(),
        events: Vec::new(),
        stopped: false,
        level: 0,
        classes: Vec::new(),
        spare: Vec::new(),
    };
    match root {
        Some((id, plan)) => writer.object(data, id, &plan, &[])?,
        None => {
            writer.value(data)?;
        }
    }
    writer.finish().map(Some)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_serialize_json))
}

#[cfg(test)]
mod tests {
    use super::items;

    #[test]
    fn items_keep_their_texts() {
        let json = br#"["a,]\"\\",{"k":[1,{"]":2}]},[],3.5,"",null]"#;
        let expected: [&[u8]; 6] = [
            br#""a,]\"\\""#,
            br#"{"k":[1,{"]":2}]}"#,
            b"[]",
            b"3.5",
            b"\"\"",
            b"null",
        ];
        assert_eq!(expected.to_vec(), items(json).collect::<Vec<_>>());
    }
}
