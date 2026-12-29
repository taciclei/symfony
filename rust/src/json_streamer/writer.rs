//! Runs the steps of a generated stream writer, up to the next chunk. The steps
//! call the same PHP methods as the PHP code, in the same order.
use super::encode::{Encoder, call, is_list, string, write_long, write_string};
use super::plan::{Condition, Json, Key, Kind, PADDING, Plan, Routine, Source, Step, parse};
use crate::registry::{copy, pending_exception};
use crate::serializer::find_bytes;
use crate::values::visit;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{
    Bucket, IS_UNDEF, ZEND_ACC_PUBLIC, ZEND_ACC_STATIC, ext_php_rs_zend_string_release,
    zend_function, zend_hash_str_find, zend_lookup_class_ex, zend_property_info,
};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, PhpRef, ZendHashTable, ZendIterator, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;
use std::cell::{Cell, RefCell};
use std::collections::HashMap;
use std::ffi::{CStr, c_char, c_int};
use std::rc::Rc;

unsafe extern "C" {
    fn symfony_zend_public_slot(value: *const Zval, name: *const ZendStr) -> *const Zval;
    fn symfony_zend_call_public(
        receiver: *const Zval,
        name: *const c_char,
        length: usize,
        count: u32,
        arguments: *mut Zval,
        result: *mut Zval,
    ) -> bool;
    fn symfony_zend_reference_entries(
        array: *const ZendHashTable,
        mixed: *mut *const Bucket,
    ) -> *const Zval;
    pub(crate) fn php_format_date_obj(
        format: *const c_char,
        length: usize,
        date: *const Date,
    ) -> *mut ZendStr;
    fn php_date_get_interface_ce() -> *const ClassEntry;
    fn php_stat(path: *const ZendStr, field: c_int, value: *mut Zval);
    fn zend_zval_value_name(value: *const Zval) -> *const c_char;
    fn zend_error(kind: c_int, format: *const c_char, ...);
}

/// The start of php_date_obj.
#[repr(C)]
pub(crate) struct Date {
    pub(crate) time: *const u8,
}

const FS_INODE: c_int = 1;
const FS_MTIME: c_int = 6;
const E_WARNING: c_int = 2;
const NO_AUTOLOAD: u32 = 0x80;
const CHUNK: usize = 8192;
/// The memory that a plan keeps between two chunks.
const MAX_SPARE: usize = 1 << 16;
pub(crate) const RFC3339: &[u8] = b"Y-m-d\\TH:i:sP";
/// The next generated files stay in PHP.
const MAX_PLANS: usize = 4096;

const FAILURE: &str = r"Symfony\Component\JsonStreamer\Exception\NotEncodableValueException";
const UNEXPECTED: &str = r"Symfony\Component\JsonStreamer\Exception\UnexpectedValueException";
const OWNER: &[u8] = b"_current_object";
const UID: &[u8] = br"Symfony\Component\Uid\AbstractUid";

struct Loaded {
    plan: Plan,
    /// Taken by a writer while it runs.
    memory: Cell<Option<Box<Memory>>>,
}

/// What the writers of a plan share during a request, whose classes and names it
/// refers to.
struct Memory {
    /// The offset is zero if the property needs PHP code.
    slots: Vec<(*const ClassEntry, usize)>,
    names: Vec<Zval>,
    services: Vec<Zval>,
    owner: Zval,
    /// Whether its known transformers, or all of them, can be read once.
    container: (*const ClassEntry, bool, bool),
    forms: Vec<(*const ClassEntry, Form)>,
    classes: Vec<*const ClassEntry>,
    buffer: Vec<u8>,
    encoded: Vec<u8>,
    key: Vec<u8>,
    // These four are empty between two calls.
    frames: Vec<Frame>,
    values: Vec<Zval>,
    flags: Vec<bool>,
    loops: Vec<Loop>,
}

/// Forget the classes at the end of a request.
pub(crate) fn reset() {
    PLANS.with_borrow(|plans| {
        for loaded in &plans.known {
            loaded.memory.take();
        }
    });
}

/// The component replaces a file, and never changes it.
#[derive(Clone, Copy, PartialEq, Eq)]
struct Version {
    inode: i64,
    modified: i64,
}

#[derive(Default)]
struct Plans {
    // A replaced plan stays, since a writer can still use it.
    known: Vec<Rc<Loaded>>,
    files: HashMap<Vec<u8>, (Version, Option<usize>)>,
}

thread_local! {
    static PLANS: RefCell<Plans> = RefCell::new(Plans::default());
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Service {
    Date,
    Uuid,
    Ulid,
    Other,
}

/// How the known transformers write the objects of a class.
#[derive(Clone, Copy)]
enum Form {
    Date,
    Uuid(usize),
    Ulid(usize),
    Other,
}

struct Frame {
    routine: usize,
    step: usize,
    depth: i64,
    loops: usize,
    values: usize,
    flags: usize,
    /// The key of the next chunk, as each PHP generator counts its own.
    chunk: i64,
}

/// An array and the position of its next entry, or an iterator of the engine.
struct Loop {
    source: Zval,
    position: usize,
}

/// The options that were read, until PHP code can change them.
#[derive(Default)]
struct Settings {
    /// Whether the null properties are written.
    null: Option<bool>,
    canonical: Option<bool>,
    /// Whether the format of the dates is the default one, or a given one, if
    /// Rust knows it.
    date: Option<Option<bool>>,
}

struct Writer<'a> {
    plan: &'a Plan,
    transformers: &'a Zval,
    options: &'a Zval,
    stable: bool,
    fixed: bool,
    settings: Settings,
    encoder: Encoder,
    /// The first value of the last frame.
    base: usize,
    services: Vec<Option<(Zval, Service)>>,
    memory: Box<Memory>,
    /// The saved frames below those of the memory, or null.
    below: Zval,
}

fn class_name(class: *const ClassEntry) -> &'static [u8] {
    // SAFETY: The class of a live object keeps its name during the request, and
    // every caller only compares it.
    unsafe {
        class
            .as_ref()
            .and_then(|class| class.name.as_ref())
            .map_or(b"", |name| name.as_bytes())
    }
}

/// Copy a part of the text of a plan, which has some padding.
fn write_blocks(output: &mut Vec<u8>, text: &[u8], start: usize, end: usize) {
    const BLOCK: usize = PADDING.len();
    assert!(start <= end && end + BLOCK <= text.len());
    let length = end - start;
    output.reserve(length + BLOCK);
    // SAFETY: Each block starts before the end, so the padding and the reserved
    // memory contain what it copies after the end.
    unsafe {
        let source = text.as_ptr().add(start).cast::<[u8; BLOCK]>();
        let target = output.as_mut_ptr().add(output.len()).cast::<[u8; BLOCK]>();
        for block in 0..length.div_ceil(BLOCK) {
            target
                .add(block)
                .write_unaligned(source.add(block).read_unaligned());
        }
        output.set_len(output.len() + length);
    }
}

fn throw(class: &str, message: String) -> PhpException {
    ClassEntry::try_find(class).map_or_else(
        || PhpException::from("Missing exception class."),
        |class| PhpException::new(message, 0, class),
    )
}

fn method<const N: usize>(
    receiver: &Zval,
    name: &CStr,
    mut arguments: [Zval; N],
) -> PhpResult<Zval> {
    let text = name.to_str().unwrap_or_default();
    if !receiver.is_object() {
        // SAFETY: The engine returns a static name.
        let kind = unsafe { CStr::from_ptr(zend_zval_value_name(receiver)) };
        return Err(PhpException::new(
            format!(
                "Call to a member function {text}() on {}",
                kind.to_string_lossy()
            ),
            0,
            ext_php_rs::zend::ce::error(),
        ));
    }
    let mut result = Zval::null();
    // SAFETY: The owned arguments and the receiver stay rooted during the call.
    let called = unsafe {
        symfony_zend_call_public(
            receiver,
            name.as_ptr(),
            name.count_bytes(),
            N as u32,
            arguments.as_mut_ptr(),
            &raw mut result,
        )
    };
    if !called {
        result =
            receiver.try_call_method(text, arguments.iter().map(|value| value as _).collect())?;
    }
    pending_exception()?;
    Ok(result)
}

fn as_iterator(value: &Zval) -> Option<*mut ZendIterator> {
    let object = value.object()?;
    (class_name(object.ce) == b"__iterator_wrapper")
        .then(|| std::ptr::from_ref(object).cast_mut().cast())
}

/// The offset of a public property without hooks.
fn public_offset(class: *const ClassEntry, name: &[u8]) -> Option<usize> {
    // SAFETY: A live object keeps its class, which keeps its descriptors.
    unsafe {
        let info = zend_hash_str_find(&(*class).properties_info, name.as_ptr().cast(), name.len())
            .as_ref()?
            .value
            .ptr
            .cast::<zend_property_info>()
            .as_ref()?;
        (info.flags & (ZEND_ACC_PUBLIC | ZEND_ACC_STATIC) == ZEND_ACC_PUBLIC
            && info.hooks.is_null())
        .then_some(info.offset as usize)
    }
}

fn uid_form(class: &ClassEntry) -> Option<Form> {
    let mut parent = Some(class);
    let base = loop {
        let class = parent?;
        match class_name(class) {
            br"Symfony\Component\Uid\Uuid" => break Form::Uuid as fn(usize) -> Form,
            br"Symfony\Component\Uid\Ulid" => break Form::Ulid,
            _ => parent = class.parent(),
        }
    };
    // SAFETY: The class keeps its methods and its descriptors.
    unsafe {
        let text = zend_hash_str_find(&class.function_table, c"__tostring".as_ptr(), 10)
            .as_ref()?
            .value
            .ptr
            .cast::<zend_function>()
            .as_ref()?;
        let info = zend_hash_str_find(&class.properties_info, c"uid".as_ptr(), 3)
            .as_ref()?
            .value
            .ptr
            .cast::<zend_property_info>()
            .as_ref()?;
        (class_name(text.common.scope) == UID
            && info.flags & ZEND_ACC_STATIC == 0
            && info.hooks.is_null())
        .then(|| base(info.offset as usize))
    }
}

fn form(class: &ClassEntry) -> Form {
    // SAFETY: The date extension always exists, with its interface.
    let is_date =
        unsafe { php_date_get_interface_ce().as_ref() }.is_some_and(|date| class.instance_of(date));
    if !is_date {
        return uid_form(class).unwrap_or(Form::Other);
    }
    // SAFETY: The class keeps its methods. Only the kind of one is read.
    let native = unsafe {
        zend_hash_str_find(&class.function_table, c"format".as_ptr(), 6)
            .as_ref()
            .and_then(|method| method.value.ptr.cast::<zend_function>().as_ref())
            .is_some_and(|method| {
                u32::from(method.type_) == ext_php_rs::ffi::ZEND_INTERNAL_FUNCTION
            })
    };
    if native { Form::Date } else { Form::Other }
}

impl<'a> Writer<'a> {
    fn new(loaded: &'a Loaded, transformers: &'a Zval, options: &'a Zval) -> Self {
        let plan = &loaded.plan;
        let mut memory = loaded.memory.take().unwrap_or_else(|| {
            let names =
                |names: &[String]| names.iter().map(|name| string(name.as_bytes())).collect();
            Box::new(Memory {
                slots: vec![(std::ptr::null(), 0); plan.properties.len()],
                names: names(&plan.properties),
                services: names(&plan.services),
                owner: string(OWNER),
                container: (std::ptr::null(), false, false),
                classes: vec![std::ptr::null(); plan.classes.len()],
                forms: Vec::new(),
                buffer: Vec::new(),
                encoded: Vec::new(),
                key: Vec::new(),
                frames: Vec::new(),
                values: Vec::new(),
                flags: Vec::new(),
                loops: Vec::new(),
            })
        });
        if let Some(object) = transformers.object()
            && !std::ptr::eq(memory.container.0, object.ce)
        {
            let class = class_name(object.ce);
            // This container always gives the same transformers. A locator can
            // create them again, which only matters for those that Rust does not
            // know.
            memory.container = if class
                .starts_with(b"Psr\\Container\\ContainerInterface@anonymous\0")
                && memchr::memmem::find(class, b"/JsonStreamWriter.php:").is_some()
            {
                (object.ce, true, true)
            } else {
                let name = br"Symfony\Component\DependencyInjection\Argument\ServiceLocator";
                (object.ce, class == name, false)
            };
        }
        let (_, stable, fixed) = memory.container;
        Self {
            plan,
            transformers,
            options,
            stable,
            fixed,
            settings: Settings::default(),
            encoder: Encoder::default(),
            base: 0,
            services: (0..plan.services.len()).map(|_| None).collect(),
            memory,
            below: Zval::null(),
        }
    }

    fn enter(&mut self, routine: usize, data: Zval, depth: i64) {
        let Routine { values, flags, .. } = self.plan.routines[routine];
        self.memory.frames.push(Frame {
            routine,
            step: 0,
            depth,
            loops: self.memory.loops.len(),
            values: self.memory.values.len(),
            flags: self.memory.flags.len(),
            chunk: 0,
        });
        self.base = self.memory.values.len();
        self.memory.values.push(data);
        self.memory
            .values
            .resize_with(self.memory.values.len() + values - 1, Zval::null);
        self.memory
            .flags
            .resize(self.memory.flags.len() + flags, false);
    }

    /// PHP code can change the settings that are read once.
    fn forget(&mut self) {
        self.settings = Settings::default();
        self.encoder.precision = None;
    }

    fn option(&self, name: &[u8]) -> Option<&'a Zval> {
        let options = self.options.array().filter(|options| !options.is_empty())?;
        find_bytes(options, name).filter(|value| !value.is_null())
    }

    fn writes_null(&mut self) -> bool {
        self.settings.null.unwrap_or_else(|| {
            let option = self.option(b"include_null_properties");
            *self
                .settings
                .null
                .insert(option.is_some_and(Zval::coerce_to_bool))
        })
    }

    fn is_canonical(&mut self) -> bool {
        self.settings.canonical.unwrap_or_else(|| {
            let option = self.option(b"uid_format");
            *self
                .settings
                .canonical
                .insert(option.is_none_or(|format| format.str() == Some("canonical")))
        })
    }

    /// The format of the dates, or nothing if their transformer is needed.
    fn date_format(&mut self) -> Option<&'a [u8]> {
        let format = |writer: &Self| writer.option(b"date_time_format");
        let default = self.settings.date.unwrap_or_else(|| {
            let zone = self.option(b"date_time_timezone");
            *self
                .settings
                .date
                .insert(if zone.is_some_and(Zval::coerce_to_bool) {
                    None
                } else {
                    format(self).map_or(Some(true), |format| format.is_string().then_some(false))
                })
        })?;
        if default {
            return Some(RFC3339);
        }
        format(self)?.zend_str().map(|format| format.as_bytes())
    }

    /// Read a property without running PHP code. The value stays valid until
    /// PHP code runs.
    #[inline(always)]
    fn slot(&mut self, value: &Zval, property: usize) -> Option<*const Zval> {
        let object = value.object()?;
        let (class, offset) = self.memory.slots[property];
        if !std::ptr::eq(object.ce, class) {
            return self.find_slot(value, property);
        }
        if offset == 0 {
            return None;
        }
        // SAFETY: The offset belongs to this exact class. A lazy or
        // uninitialized object has undefined slots.
        let value = unsafe { crate::values::slot(object, offset) };
        (!is_undefined(value)).then_some(std::ptr::from_ref(value))
    }

    #[cold]
    fn find_slot(&mut self, value: &Zval, property: usize) -> Option<*const Zval> {
        let class = value.object()?.ce;
        let name = self.memory.names[property].zend_str()?;
        let Some(offset) = public_offset(class, name.as_bytes()) else {
            self.memory.slots[property] = (class, 0);
            return None;
        };
        // SAFETY: The object owns the slot, and the caller keeps the object.
        let slot = unsafe { symfony_zend_public_slot(value, name).as_ref()? };
        self.memory.slots[property] = (class, offset);
        Some(slot)
    }

    /// Read a property as PHP does.
    #[cold]
    fn read(&mut self, object: &Zval, property: usize) -> PhpResult<Zval> {
        let name = self.memory.names[property]
            .zend_str()
            .ok_or_else(|| PhpException::from("Missing property name."))?;
        let Some(owner) = object.object() else {
            // SAFETY: Both arguments are live texts for the two %s.
            unsafe {
                zend_error(
                    E_WARNING,
                    c"Attempt to read property \"%s\" on %s".as_ptr(),
                    name.val.as_ptr(),
                    zend_zval_value_name(object),
                );
            }
            pending_exception()?;
            return Ok(Zval::null());
        };
        let mut result = Zval::new();
        // SAFETY: The caller owns the object. The handler returns a live value,
        // which is copied at once, or stores its result.
        let value = unsafe {
            let read = (*owner.handlers)
                .read_property
                .ok_or_else(|| PhpException::from("Missing property reader."))?;
            read(
                std::ptr::from_ref(owner).cast_mut(),
                std::ptr::from_ref(name).cast_mut(),
                0,
                std::ptr::null_mut(),
                &raw mut result,
            )
            .as_ref()
            .map(copy)
        };
        self.forget();
        pending_exception()?;
        Ok(value.unwrap_or_else(Zval::null))
    }

    fn local(&self, value: usize) -> *const Zval {
        std::ptr::from_ref(self.memory.values[self.base + value].dereference())
    }

    /// A value that needs no PHP code.
    #[inline(always)]
    fn peek(&mut self, source: &Source) -> Option<*const Zval> {
        match source {
            Source::Local(value) => Some(self.local(*value)),
            Source::Field(object, property) => {
                let object = self.local(*object);
                // SAFETY: No PHP code runs until the value is copied or written.
                self.slot(unsafe { &*object }, *property)
            }
            Source::Property(object, property) => self.peek_property(object, *property),
            _ => None,
        }
    }

    fn peek_property(&mut self, object: &Source, property: usize) -> Option<*const Zval> {
        let object = self.peek(object)?;
        // SAFETY: No PHP code runs until the value is copied or written.
        self.slot(unsafe { &*object }, property)
    }

    fn value(&mut self, source: &Source) -> PhpResult<Zval> {
        if let Some(value) = self.peek(source) {
            // SAFETY: No PHP code ran since the value was found.
            return Ok(copy(unsafe { &*value }));
        }
        match source {
            Source::Field(object, property) => {
                // SAFETY: The value is copied, since a hook can replace it.
                let object = copy(unsafe { &*self.local(*object) });
                self.read(&object, *property)
            }
            Source::Property(object, property) => {
                let object = self.value(object)?;
                if let Some(value) = self.slot(&object, *property) {
                    // SAFETY: The object is owned here, and so is its slot.
                    return Ok(copy(unsafe { &*value }));
                }
                self.read(&object, *property)
            }
            Source::Transformed {
                service,
                value,
                owner,
            } => {
                let (service, _) = self.service(*service)?;
                self.transform(&service, value, owner.as_deref())
            }
            Source::Local(_) | Source::Null => Ok(Zval::null()),
        }
    }

    fn service(&mut self, index: usize) -> PhpResult<(Zval, Service)> {
        if let Some((service, kind)) = &self.services[index] {
            return Ok((copy(service), *kind));
        }
        let name = copy(&self.memory.services[index]);
        let service = method(self.transformers, c"get", [name])?;
        self.forget();
        let service = copy(&service);
        let class = service
            .object()
            .map_or(b"".as_slice(), |object| class_name(object.ce));
        let kind = match class {
            br"Symfony\Component\JsonStreamer\Transformer\DateTimeValueObjectTransformer" => {
                Service::Date
            }
            br"Symfony\Component\JsonStreamer\Transformer\UuidValueObjectTransformer" => {
                Service::Uuid
            }
            br"Symfony\Component\JsonStreamer\Transformer\UlidValueObjectTransformer" => {
                Service::Ulid
            }
            _ => Service::Other,
        };
        if self.fixed || self.stable && kind != Service::Other {
            self.services[index] = Some((copy(&service), kind));
        }
        Ok((service, kind))
    }

    fn transform(
        &mut self,
        service: &Zval,
        value: &Source,
        owner: Option<&Source>,
    ) -> PhpResult<Zval> {
        if !service.is_object() {
            return method(service, c"transform", []);
        }
        let value = self.value(value)?;
        let mut arguments = copy(self.options);
        if let Some(owner) = owner {
            let mut options = ZendHashTable::new();
            let owner = self.value(owner)?;
            let key = self.memory.owner.zend_str();
            options.insert(ArrayKey::from(key.ok_or("Missing key.")?), owner)?;
            let mut error = Ok(());
            visit(
                self.options.array().unwrap_or(&ZendHashTable::new()),
                |entry| {
                    let value = copy(entry.value);
                    error = match entry.key {
                        Some(key) if key.as_bytes() == OWNER => Ok(()),
                        Some(key) => options.insert(ArrayKey::from(key), value),
                        None => options.insert_at_index(entry.index.cast_signed(), value),
                    };
                    error.is_ok()
                },
            );
            error?;
            arguments.set_hashtable(options);
        }
        let result = method(service, c"transform", [value, arguments]);
        self.forget();
        result.map(|result| copy(&result))
    }

    /// Write an object as its transformer does, if both are known.
    fn known(&mut self, service: Service, value: &Zval) -> bool {
        let Some(object) = value.object() else {
            return false;
        };
        let class: *const ClassEntry = object.ce;
        let form = match self
            .memory
            .forms
            .iter()
            .find(|(known, _)| std::ptr::eq(*known, class))
        {
            Some((_, form)) => *form,
            None => {
                // SAFETY: A live object keeps its class.
                let form = form(unsafe { &*class });
                self.memory.forms.push((class, form));
                form
            }
        };
        match (service, form) {
            (Service::Uuid, Form::Uuid(offset)) | (Service::Ulid, Form::Ulid(offset))
                if self.is_canonical() =>
            {
                // SAFETY: The offset belongs to this exact class.
                let uid = unsafe { crate::values::slot(object, offset) };
                uid.is_string() && self.encoder.scalar(&mut self.memory.buffer, uid)
            }
            (Service::Date, Form::Date) => self
                .date_format()
                .is_some_and(|format| self.date(object, format)),
            _ => false,
        }
    }

    fn date(&mut self, object: &ZendObject, format: &[u8]) -> bool {
        // SAFETY: The offset of the handlers leads to the date of the object.
        // The engine returns an owned text, which is released once copied.
        unsafe {
            let date = std::ptr::from_ref(object)
                .byte_sub((*object.handlers).offset as usize)
                .cast::<Date>();
            if (*date).time.is_null() {
                return false;
            }
            let Some(text) =
                php_format_date_obj(format.as_ptr().cast(), format.len(), date).as_mut()
            else {
                return false;
            };
            let written = write_string(&mut self.memory.buffer, text.as_bytes());
            ext_php_rs_zend_string_release(text);
            written
        }
    }

    fn json(&mut self, json: &Json, depth: i64) -> PhpResult {
        if !json.object
            && let Some(value) = self.peek(&json.source)
        {
            // SAFETY: No PHP code ran since the value was found.
            let value = unsafe { &*value };
            if self.encoder.scalar(&mut self.memory.buffer, value) {
                return Ok(());
            }
            if !value.is_array() && !value.is_object() {
                return Err(Encoder::error(value));
            }
        }
        let value = if let Source::Transformed {
            service,
            value: source,
            owner,
        } = &json.source
        {
            let (service, kind) = self.service(*service)?;
            if kind != Service::Other
                && owner.is_none()
                && let Some(value) = self.peek(source)
                // SAFETY: The known transformers run no PHP code.
                && self.known(kind, unsafe { &*value })
            {
                return Ok(());
            }
            self.transform(&service, source, owner.as_deref())?
        } else {
            self.value(&json.source)?
        };
        if json.object && !value.is_array() {
            // PHP refuses this argument.
            call("array_is_list", vec![&value])?;
        }
        let object = json.object && value.array().is_some_and(is_list);
        let result = self.encoder.value(
            &mut self.memory.buffer,
            &value,
            depth,
            (json.force, object),
            &json.plain,
        );
        if std::mem::take(&mut self.encoder.called) {
            self.forget();
        }
        result
    }

    fn instance(&mut self, value: &Zval, class: usize) -> bool {
        let Some(object) = value.object() else {
            return false;
        };
        if self.memory.classes[class].is_null() {
            let mut name = ZendStr::new(&self.plan.classes[class], false);
            // SAFETY: The lookup only reads the name, and loads no class.
            self.memory.classes[class] =
                unsafe { zend_lookup_class_ex(&raw mut *name, std::ptr::null_mut(), NO_AUTOLOAD) };
        }
        // SAFETY: Both classes live until the end of the request.
        unsafe {
            self.memory.classes[class]
                .as_ref()
                .is_some_and(|class| (*object.ce).instance_of(class))
        }
    }

    fn check(&mut self, condition: &Condition, depth: i64) -> bool {
        // SAFETY: These checks run no PHP code.
        let value = |writer: &Self, value: usize| unsafe { &*writer.local(value) };
        match condition {
            Condition::WrittenNull(local) => value(self, *local).is_null() && self.writes_null(),
            Condition::NotNull(local) => !value(self, *local).is_null(),
            Condition::Null(local) => value(self, *local).is_null(),
            Condition::Bool(local, expected) => value(self, *local).bool() == Some(*expected),
            Condition::Always => true,
            Condition::Instance(local, class) => {
                let value = value(self, *local);
                self.instance(value, *class)
            }
            Condition::Is(local, kind) => {
                let value = value(self, *local);
                match kind {
                    Kind::Array => value.is_array(),
                    Kind::Bool => value.is_bool(),
                    Kind::Float => value.is_double(),
                    Kind::Int => value.is_long(),
                    Kind::Iterable => value.is_array() || value.is_traversable(),
                    Kind::Object => value.is_object(),
                    Kind::Text => value.is_string(),
                }
            }
            Condition::List(local) => value(self, *local).array().is_some_and(is_list),
            Condition::Depth(added, limit) => depth + added >= *limit,
            Condition::DeepCollection(limit) => {
                depth >= *limit && matches!(self.memory.encoded.first(), Some(b'[' | b'{'))
            }
            Condition::Full => self.memory.buffer.len() >= CHUNK,
            Condition::NotEmpty => !self.memory.buffer.is_empty(),
        }
    }

    /// Start a loop as foreach does.
    fn iterate(&mut self, source: &Source) -> PhpResult {
        let mut source = self.value(source)?;
        if let Some(object) = source.object() {
            let class = object.get_class_entry();
            if class.get_iterator.is_some() {
                let iterator = class
                    .get_iterator(&mut source, false)
                    .map(std::ptr::from_mut);
                self.forget();
                let mut owned = Zval::new();
                if let Some(iterator) = iterator {
                    // SAFETY: The caller owns the new iterator, an object of the
                    // engine. The zval takes over its only reference.
                    unsafe {
                        owned.set_object(&mut (*iterator).std);
                        (*iterator).std.gc.refcount -= 1;
                    }
                }
                pending_exception()?;
                source = owned;
            } else {
                source = call("get_object_vars", vec![&source])?;
                self.forget();
            }
        } else if !source.is_array() {
            // SAFETY: The argument is a static text for %s.
            unsafe {
                zend_error(
                    E_WARNING,
                    c"foreach() argument must be of type array|object, %s given".as_ptr(),
                    zend_zval_value_name(&raw const source),
                );
            }
            self.forget();
            pending_exception()?;
            source = Zval::new_array();
        }
        self.memory.loops.push(Loop {
            source,
            position: 0,
        });
        Ok(())
    }

    /// The next entry of the last loop, or false at its end.
    fn next(&mut self, value: usize, key: Key) -> PhpResult<bool> {
        let Some(last) = self.memory.loops.last_mut() else {
            return Ok(false);
        };
        let position = last.position;
        last.position += 1;
        if let Some(array) = last.source.array() {
            let count = array.nNumUsed as usize;
            let mut mixed = std::ptr::null();
            // SAFETY: The loop owns the array, whose layout gives nNumUsed
            // entries. The entry is copied before the next PHP code.
            let (name, index, item) = unsafe {
                let packed = symfony_zend_reference_entries(array, &raw mut mixed);
                let mut position = position;
                loop {
                    if position >= count {
                        return Ok(false);
                    }
                    let (name, index, item) = if packed.is_null() {
                        let entry = &*mixed.add(position);
                        (entry.key.as_ref(), entry.h, &entry.val)
                    } else {
                        (None, position as u64, &*packed.add(position))
                    };
                    position += 1;
                    if !is_undefined(item) {
                        last.position = position;
                        break (name, index, item);
                    }
                }
            };
            let old = std::mem::replace(&mut self.memory.values[self.base + value], copy(item));
            match (key, name) {
                (Key::Unused, _) => {}
                (_, Some(name)) => {
                    if !self.write_text(name.as_bytes(), key) {
                        let name = string(name.as_bytes());
                        self.write_key(&name, key)?;
                    }
                }
                (_, None) => self.write_index(index.cast_signed(), key),
            }
            return self.release(old).map(|()| true);
        }
        let iterator =
            as_iterator(&last.source).ok_or_else(|| PhpException::from("Missing iterator."))?;
        self.forget();
        // SAFETY: The loop owns the iterator. Its functions are those that
        // foreach calls, in the same order.
        let entry = unsafe {
            let iterator = &mut *iterator;
            let functions = &*iterator.funcs;
            iterator.index = position as u64;
            if position == 0 {
                if functions.rewind.is_some() && !iterator.rewind() || !iterator.valid() {
                    pending_exception()?;
                    return Ok(false);
                }
            } else if !iterator.move_forward() || !iterator.valid() {
                pending_exception()?;
                return Ok(false);
            }
            let item = functions
                .get_current_data
                .and_then(|current| current(iterator).as_ref())
                .map(copy);
            pending_exception()?;
            let Some(item) = item else {
                return Ok(false);
            };
            let mut name = Zval::new();
            if key != Key::Unused {
                match functions.get_current_key {
                    Some(read) => read(iterator, &raw mut name),
                    None => name.set_long(position as i64),
                }
                pending_exception()?;
            }
            (item, copy(&name))
        };
        let old = std::mem::replace(&mut self.memory.values[self.base + value], entry.0);
        self.release(old)?;
        if key != Key::Unused {
            self.write_key(&entry.1, key)?;
        }
        Ok(true)
    }

    /// Drop a value, whose destructor can run PHP code.
    fn release(&mut self, value: Zval) -> PhpResult {
        if value.is_object() {
            drop(value);
            return pending_exception();
        }
        // SAFETY: Every zval has flags, which are empty if nothing is to be freed.
        if unsafe { value.u1.v.type_flags } == 0 {
            std::mem::forget(value);
        }
        Ok(())
    }

    /// Whether the keys of the last loop are written, with their quotes or not.
    fn members(&self, key: Key) -> Option<bool> {
        match key {
            Key::Unused => None,
            Key::Text => Some(false),
            Key::Member(flag) => {
                let base = self.memory.frames.last().map_or(0, |frame| frame.flags);
                (!self.memory.flags[base + flag]).then_some(true)
            }
        }
    }

    fn write_index(&mut self, index: i64, key: Key) {
        self.memory.key.clear();
        if let Some(quotes) = self.members(key) {
            let output = &mut self.memory.key;
            output.extend_from_slice(if quotes { b"\"" } else { b"" });
            write_long(output, index);
            output.extend_from_slice(if quotes { b"\":" } else { b"" });
        }
    }

    fn write_text(&mut self, name: &[u8], key: Key) -> bool {
        self.memory.key.clear();
        let Some(quotes) = self.members(key) else {
            return true;
        };
        let output = &mut self.memory.key;
        if !write_string(output, name) {
            return false;
        }
        if quotes {
            output.push(b':');
        } else {
            output.pop();
            output.remove(0);
        }
        true
    }

    /// The keys of iterators have any type.
    fn write_key(&mut self, name: &Zval, key: Key) -> PhpResult {
        if let Some(index) = name.long() {
            self.write_index(index, key);
            return Ok(());
        }
        self.memory.key.clear();
        let Some(quotes) = self.members(key) else {
            return Ok(());
        };
        let mut text = Vec::new();
        self.encoder
            .value(&mut text, name, 512, (false, false), &Cell::new(true))?;
        // Without its first and last bytes, which are the quotes of a string.
        let text = text.get(1..text.len() - 1).unwrap_or_default();
        let output = &mut self.memory.key;
        output.extend_from_slice(if quotes { b"\"" } else { b"" });
        output.extend_from_slice(text);
        output.extend_from_slice(if quotes { b"\":" } else { b"" });
        Ok(())
    }

    /// Run up to the next chunk, and return its key.
    fn run(&mut self) -> PhpResult<Option<i64>> {
        let plan = self.plan;
        loop {
            let Some(frame) = self.memory.frames.last() else {
                if self.resume()? {
                    continue;
                }
                return Ok(None);
            };
            let steps = &plan.routines[frame.routine].steps[..];
            let (depth, flags) = (frame.depth, frame.flags);
            let mut next = frame.step;
            self.base = frame.values;
            loop {
                let step = &steps[next];
                next += 1;
                match step {
                    Step::Text(start, end) => {
                        write_blocks(&mut self.memory.buffer, plan.text.as_bytes(), *start, *end);
                    }
                    Step::Separator(flag) => {
                        if self.memory.flags[flags + flag] {
                            self.memory.buffer.push(b',');
                        }
                    }
                    Step::SetFlag(flag, value) => self.memory.flags[flags + flag] = *value,
                    Step::Json(json) => self.json(json, json.depth)?,
                    Step::Bool(source) => {
                        let value = self.value(source)?.coerce_to_bool();
                        let text: &[u8] = if value { b"true" } else { b"false" };
                        self.memory.buffer.extend_from_slice(text);
                    }
                    Step::Encode(json) => {
                        let memory = &mut *self.memory;
                        memory.encoded.clear();
                        std::mem::swap(&mut memory.buffer, &mut memory.encoded);
                        let result = self.json(json, (json.depth - depth).max(1));
                        let memory = &mut *self.memory;
                        std::mem::swap(&mut memory.buffer, &mut memory.encoded);
                        result?;
                    }
                    Step::Encoded => {
                        let memory = &mut *self.memory;
                        memory.buffer.extend_from_slice(&memory.encoded);
                    }
                    Step::Key => {
                        let memory = &mut *self.memory;
                        memory.buffer.extend_from_slice(&memory.key);
                    }
                    Step::Bracket(flag, list, object) => {
                        let list = if self.memory.flags[flags + flag] {
                            list
                        } else {
                            object
                        };
                        self.memory.buffer.push(*list);
                    }
                    Step::Assign(target, source, ends) => {
                        let value = match self.peek(source) {
                            Some(value) => {
                                // SAFETY: No PHP code ran since the value was found.
                                let value = unsafe { &*value };
                                if value.is_null()
                                    && let Some((_, empty)) = ends
                                    && self.memory.values[self.base + target].is_null()
                                    && !self.writes_null()
                                {
                                    next = *empty;
                                    continue;
                                }
                                copy(value)
                            }
                            None => self.value(source)?,
                        };
                        if let Some((filled, empty)) = ends {
                            if !value.is_null() {
                                next = *filled;
                            } else if !self.writes_null() {
                                next = *empty;
                            }
                        }
                        let old =
                            std::mem::replace(&mut self.memory.values[self.base + target], value);
                        self.release(old)?;
                    }
                    Step::SetList(flag, value) => {
                        // SAFETY: This check runs no PHP code.
                        let value = unsafe { &*self.local(*value) };
                        self.memory.flags[flags + flag] = value.array().is_none_or(is_list);
                    }
                    Step::Unless(condition, target) => {
                        if !self.check(condition, depth) {
                            next = *target;
                        }
                    }
                    Step::Jump(target) => next = *target,
                    Step::Loop(source) => self.iterate(source)?,
                    Step::Next { value, key, end } => {
                        if !self.next(*value, *key)? {
                            self.memory.loops.pop();
                            pending_exception()?;
                            next = *end;
                        }
                    }
                    Step::Call {
                        routine,
                        source,
                        relative,
                        depth: added,
                    } => {
                        let value = self.value(source)?;
                        self.stop(next);
                        self.enter(*routine, value, if *relative { depth } else { 0 } + added);
                        break;
                    }
                    Step::TooDeep => {
                        return Err(throw(FAILURE, "Maximum stack depth exceeded".into()));
                    }
                    Step::Unexpected(source) => {
                        let value = self.value(source)?;
                        let kind = call("get_debug_type", vec![&value])?;
                        let kind = kind.string().unwrap_or_default();
                        return Err(throw(UNEXPECTED, format!("Unexpected \"{kind}\" value.")));
                    }
                    Step::Yield => return Ok(self.stop(next)),
                    Step::End => {
                        self.memory.values.truncate(self.base);
                        self.memory.flags.truncate(flags);
                        self.memory.frames.pop();
                        pending_exception()?;
                        break;
                    }
                }
            }
        }
    }

    /// Leave the last frame at this step, and return the key of its next chunk.
    fn stop(&mut self, step: usize) -> Option<i64> {
        let frame = self.memory.frames.last_mut()?;
        frame.step = step;
        Some(frame.chunk)
    }

    /// Whether the last chunk was the end of the document.
    fn is_done(&self) -> bool {
        self.below.is_null()
            && matches!(&self.memory.frames[..], [frame]
            if self.plan.routines[frame.routine].steps[frame.step] == Step::End)
    }

    /// Keep the position in PHP arrays, where PHP finds the values. Each frame
    /// has its own array, which ends with the one of the frame below. So the next
    /// chunk only reads and writes the frames that it uses.
    fn save(&mut self) -> PhpResult<Zval> {
        let memory = &mut *self.memory;
        if let Some(frame) = memory.frames.last_mut() {
            frame.chunk += 1;
        }
        let mut loops = memory.loops.drain(..);
        let mut values = memory.values.drain(..);
        for (index, frame) in memory.frames.iter().enumerate() {
            let Routine {
                values: count,
                flags,
                ..
            } = self.plan.routines[frame.routine];
            let used = memory
                .frames
                .get(index + 1)
                .map_or(frame.loops + loops.len(), |next| next.loops)
                - frame.loops;
            let numbers = &mut memory.key;
            numbers.clear();
            let mut add = |number: usize| numbers.extend_from_slice(&number.to_ne_bytes());
            add(frame.routine);
            add(frame.step);
            add(frame.depth.cast_unsigned() as usize);
            add(frame.chunk.cast_unsigned() as usize);
            for flag in &memory.flags[frame.flags..][..flags] {
                add(usize::from(*flag));
            }
            for last in &loops.as_slice()[..used] {
                add(last.position);
            }
            let mut state = ZendHashTable::new();
            state.push(string(numbers))?;
            // PHP frees them in this order when the reader stops.
            for last in loops.by_ref().take(used) {
                state.push(last.source)?;
            }
            for value in values.by_ref().take(count) {
                state.push(value)?;
            }
            state.push(std::mem::replace(&mut self.below, Zval::null()))?;
            self.below.set_hashtable(state);
        }
        Ok(std::mem::replace(&mut self.below, Zval::null()))
    }

    /// Read the next saved frame, if there is one.
    fn resume(&mut self) -> PhpResult<bool> {
        let state = std::mem::replace(&mut self.below, Zval::null());
        if state.is_null() {
            return Ok(false);
        }
        self.restore(&state)
            .map(|()| true)
            .ok_or_else(|| PhpException::from("Invalid stream writer state."))
    }

    fn restore(&mut self, state: &Zval) -> Option<()> {
        let mut state = state.array()?.values();
        let mut numbers = state
            .next()?
            .zend_str()?
            .as_bytes()
            .as_chunks()
            .0
            .iter()
            .map(|bytes| usize::from_ne_bytes(*bytes));
        let routine = numbers.next()?;
        let step = numbers.next()?;
        if step >= self.plan.routines.get(routine)?.steps.len() {
            return None;
        }
        self.enter(routine, Zval::null(), numbers.next()? as i64);
        let frame = self.memory.frames.last_mut()?;
        frame.step = step;
        frame.chunk = numbers.next()? as i64;
        for flag in &mut self.memory.flags {
            *flag = numbers.next()? != 0;
        }
        for position in numbers {
            let source = state.next()?;
            if !source.is_array() && as_iterator(source).is_none() {
                return None;
            }
            self.memory.loops.push(Loop {
                source: source.shallow_clone(),
                position,
            });
        }
        for value in &mut self.memory.values {
            *value = state.next()?.shallow_clone();
        }
        self.below = state.next()?.shallow_clone();
        Some(())
    }
}

fn is_undefined(value: &Zval) -> bool {
    // SAFETY: Every zval has a type.
    unsafe { u32::from(value.u1.v.type_) == IS_UNDEF }
}

/// Whether a plan is faster than its PHP code. Each call of Rust has a cost, and
/// so have the calls of the transformers that are in PHP.
fn is_useful(plan: &Plan) -> bool {
    let known = [
        "DateTimeInterface",
        r"Symfony\Component\Uid\Uuid",
        r"Symfony\Component\Uid\Ulid",
    ];
    let steps = plan.routines.iter().flat_map(|routine| &routine.steps);
    let gain: i32 = steps
        .map(|step| match step {
            Step::Json(Json { source, .. }) | Step::Encode(Json { source, .. }) => match source {
                Source::Transformed { owner: Some(_), .. } => -2,
                Source::Transformed { service, .. } => {
                    i32::from(known.contains(&plan.services[*service].as_str()))
                }
                _ => 1,
            },
            Step::Bool(_) => 1,
            Step::Loop(_) => 4,
            _ => 0,
        })
        .sum();
    gain > 3
}

fn load(path: &ZendStr) -> Option<usize> {
    // PHP has just checked that this file exists, and keeps its description.
    let describe = |field| {
        let mut value = Zval::null();
        // SAFETY: The path is live, and the engine only writes the value.
        unsafe { php_stat(path, field, &raw mut value) };
        value.long()
    };
    let version = Version {
        inode: describe(FS_INODE)?,
        modified: describe(FS_MTIME)?,
    };
    PLANS.with_borrow_mut(|plans| {
        if let Some((known, plan)) = plans.files.get(path.as_bytes())
            && *known == version
        {
            return *plan;
        }
        let plan = (plans.known.len() < MAX_PLANS)
            .then(|| std::fs::read_to_string(path.as_str().ok()?).ok())
            .flatten()
            .and_then(|code| parse(&code))
            .filter(is_useful)
            .map(|plan| {
                plans.known.push(Rc::new(Loaded {
                    plan,
                    memory: Cell::new(None),
                }));
                plans.known.len() - 1
            });
        plans
            .files
            .insert(path.as_bytes().to_vec(), (version, plan));
        plan
    })
}

/// Read a generated stream writer, or return null to leave it to PHP.
#[php_function]
pub fn symfony_rust_json_stream_plan(path: &Zval) -> Option<i64> {
    load(path.dereference().zend_str()?).and_then(|plan| i64::try_from(plan).ok())
}

fn find(plan: i64) -> PhpResult<Rc<Loaded>> {
    usize::try_from(plan)
        .ok()
        .and_then(|plan| PLANS.with_borrow(|plans| plans.known.get(plan).cloned()))
        .ok_or_else(|| PhpException::from("Unknown stream writer."))
}

/// Run a writer up to its next chunk, and return it with its key and the state
/// of the writer, which is null after the last chunk.
fn chunk(
    plan: i64,
    data: Option<&Zval>,
    transformers: &Zval,
    options: &Zval,
    state: Zval,
) -> PhpResult<Option<(i64, Zval, Zval)>> {
    let loaded = find(plan)?;
    let mut writer = Writer::new(&loaded, transformers.dereference(), options.dereference());
    if let Some(data) = data {
        writer.enter(loaded.plan.routines.len() - 1, copy(data), 0);
    }
    writer.below = state;
    let result = writer.run().and_then(|key| {
        let Some(key) = key else {
            return Ok(None);
        };
        let text = string(&writer.memory.buffer);
        let state = if writer.is_done() {
            Zval::null()
        } else {
            writer.save()?
        };
        Ok(Some((key, text, state)))
    });
    let Writer {
        mut memory, below, ..
    } = writer;
    // PHP leaves the last function first.
    while let Some(frame) = memory.frames.pop() {
        memory.loops.truncate(frame.loops);
        memory.values.truncate(frame.values);
    }
    drop(below);
    memory.flags.clear();
    for text in [&mut memory.buffer, &mut memory.encoded, &mut memory.key] {
        text.clear();
        text.shrink_to(MAX_SPARE);
    }
    loaded.memory.set(Some(memory));
    result
}

/// Write the first chunk of a document, whose key is zero. If it is not the last
/// one, it comes with the state of the writer.
#[php_function]
pub fn symfony_rust_json_stream_start(
    plan: i64,
    data: &Zval,
    transformers: &Zval,
    options: &Zval,
) -> PhpResult<Option<Zval>> {
    let Some((_, text, state)) = chunk(plan, Some(data), transformers, options, Zval::null())?
    else {
        return Ok(None);
    };
    if state.is_null() {
        return Ok(Some(text));
    }
    let mut pair = ZendHashTable::new();
    pair.push(text)?;
    pair.push(state)?;
    let mut result = Zval::new();
    result.set_hashtable(pair);
    Ok(Some(result))
}

/// Write the next chunk. The state is null after the last one.
#[php_function]
pub fn symfony_rust_json_stream_chunk(
    plan: i64,
    _data: &Zval,
    transformers: &Zval,
    options: &Zval,
    mut state: PhpRef<'_>,
    mut key: PhpRef<'_>,
) -> PhpResult<Option<Zval>> {
    let previous = std::mem::replace(state.dereference_mut(), Zval::null());
    let Some((index, text, next)) = chunk(plan, None, transformers, options, previous)? else {
        return Ok(None);
    };
    key.dereference_mut().set_long(index);
    *state.dereference_mut() = next;
    Ok(Some(text))
}

/// The start of the message of the encoding errors.
#[php_function]
pub fn symfony_rust_json_stream_error(plan: i64) -> PhpResult<String> {
    find(plan).map(|loaded| loaded.plan.error.clone())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_json_stream_plan))
        .function(wrap_function!(symfony_rust_json_stream_start))
        .function(wrap_function!(symfony_rust_json_stream_chunk))
        .function(wrap_function!(symfony_rust_json_stream_error))
}
