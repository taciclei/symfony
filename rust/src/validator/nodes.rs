//! Validate the known properties of an object whose other parts need PHP.
//! PHP keeps the class, the unknown properties and the order of both.
use super::constraints::{self, Known};
use super::violations::{Failure, Path, Step};
use super::{
    CASCADE, CONSTRAINTS, ENCODINGS, FOR_OBJECT, FOR_PROPERTY, Groups, PROXIES, Proof, Refusal,
    STARTED, USELESS, WAITING, class_metadata, created_validators, find, first_object,
    forget_reads, has_initializers, leave_encoding, loaded_class, loaded_metadata,
    property_metadata, property_value, standard_functions, standard_property_reads,
    symfony_zend_is_lazy, validator_parts,
};
use crate::registry::{copy, pending_exception};
use crate::values::{Layout, lookup_string, packed, visit};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;
use std::cell::Cell;

const CONTEXT: &[u8] = br"Symfony\Component\Validator\Context\ExecutionContext";
const BUILDER: &str = r"Symfony\Component\Validator\Violation\ConstraintViolationBuilder";
/// The references to a context that only the validator and its calls have.
const REFERENCES: u32 = 4;
/// IS_OBJ_WEAKLY_REFERENCED
const WEAK: u32 = 1 << 7;

unsafe extern "C" {
    fn symfony_zend_assign_key(array: *mut Zval, key: *mut Zval, value: *mut Zval);
}

thread_local! {
    static CONTEXT_LAYOUT: Cell<Layout<15>> = const { Cell::new(Layout::EMPTY) };
}

pub(super) fn reset() {
    CONTEXT_LAYOUT.set(Layout::EMPTY);
}

/// What a context remembers, to skip what PHP has already validated.
#[derive(Clone, Copy)]
pub(super) struct Memory<'a> {
    pub(super) objects: &'a ZendHashTable,
    pub(super) constraints: &'a ZendHashTable,
}

/// What Rust adds to this memory if PHP can read it later.
#[derive(Default)]
pub(super) struct Marks {
    objects: Vec<Zval>,
    constraints: Vec<Zval>,
    /// The first constraint of the current property.
    current: usize,
    owner: Owner,
    /// The arguments of the last setNode() and setConstraint().
    node: Last,
}

#[derive(Clone)]
struct Last {
    value: *const Zval,
    object: *const ZendObject,
    metadata: *const Zval,
    constraint: *const Zval,
    path: Vec<u8>,
}

impl Default for Last {
    fn default() -> Self {
        Self {
            value: std::ptr::null(),
            object: std::ptr::null(),
            metadata: std::ptr::null(),
            constraint: std::ptr::null(),
            path: Vec::new(),
        }
    }
}

impl Marks {
    /// `ExecutionContext::setNode()`
    #[cold]
    pub(super) fn set_node(
        &mut self,
        value: &Zval,
        object: &ZendObject,
        metadata: &Zval,
        path: Option<&Path>,
    ) {
        self.node.value = if value.is_null() {
            std::ptr::null()
        } else {
            value
        };
        self.node.object = object;
        self.node.metadata = metadata;
        self.node.path.clear();
        if let Some(path) = path {
            path.write(&mut self.node.path, 0);
        }
    }

    #[cold]
    pub(super) fn add_object(&mut self, object: &Zval) {
        self.objects.push(copy(object));
    }

    #[cold]
    pub(super) fn set_property(&mut self, object: &ZendObject, name: &ZendStr) -> Option<()> {
        self.owner = Owner::new(object, name)?;
        self.current = self.constraints.len();
        Some(())
    }

    /// None if PHP has already applied this constraint.
    #[cold]
    pub(super) fn add_constraint(
        &mut self,
        constraint: &Zval,
        group: Option<&[u8]>,
        memory: Option<Memory>,
    ) -> Option<()> {
        let key = self.owner.key(constraint, &self.node.path, group)?;
        if memory.is_some_and(|memory| lookup_string(memory.constraints, &key).is_some()) {
            return None;
        }
        let known = |other: &Zval| {
            other.zend_str().map(ZendStr::as_bytes) == key.zend_str().map(ZendStr::as_bytes)
        };
        if !self.constraints[self.current..].iter().any(known) {
            self.node.constraint = constraint;
            self.constraints.push(key);
        }
        Some(())
    }
}

/// `RecursiveContextualValidator::generateCacheKey()` for a constraint.
struct Owner {
    handle: u32,
    class: *const ZendStr,
    name: *const ZendStr,
}

impl Default for Owner {
    fn default() -> Self {
        Self {
            handle: 0,
            class: std::ptr::null(),
            name: std::ptr::null(),
        }
    }
}

impl Owner {
    fn new(object: &ZendObject, name: &ZendStr) -> Option<Self> {
        Some(Self {
            handle: object.handle,
            // SAFETY: A live object keeps its class.
            class: unsafe { object.ce.as_ref()?.name },
            name,
        })
    }

    fn key(&self, constraint: &Zval, path: &[u8], group: Option<&[u8]>) -> Option<Zval> {
        // SAFETY: No PHP code has run since the visit of the object.
        let (class, name) = unsafe { (self.class.as_ref()?, self.name.as_ref()?) };
        let mut key = Vec::with_capacity(128);
        let digits = |number: u32, key: &mut Vec<u8>| {
            key.extend_from_slice(number.to_string().as_bytes());
        };
        digits(self.handle, &mut key);
        key.push(b':');
        key.extend_from_slice(class.as_bytes());
        key.push(b':');
        key.extend_from_slice(name.as_bytes());
        key.push(b':');
        digits(constraint.object()?.handle, &mut key);
        key.push(0);
        key.extend_from_slice(path);
        key.extend_from_slice(group.unwrap_or_default());
        let mut value = Zval::new();
        value.set_zend_string(ZendStr::new(&key, false));
        Some(value)
    }
}

struct Node<'a> {
    context: &'a Zval,
    object: &'a Zval,
    metadata: &'a Zval,
    path: &'a Zval,
    groups: &'a Zval,
}

/// The consecutive properties that Rust has validated.
struct Run {
    /// The first property that remains.
    stop: usize,
    end: bool,
    /// Whether Rust can go on from there.
    again: bool,
    violations: Vec<Zval>,
    marks: Option<Marks>,
    /// The objects to initialize before a second proof.
    visited: Option<Vec<Zval>>,
}

fn context_parts(context: &Zval) -> Option<[&Zval; 15]> {
    CONTEXT_LAYOUT.with(|cache| {
        Layout::read(
            cache,
            context,
            CONTEXT,
            [
                "validator",
                "root",
                "translator",
                "translationDomain",
                "violations",
                "validatedObjects",
                "validatedConstraints",
                "initializedObjects",
                "cachedObjectsRefs",
                "value",
                "object",
                "metadata",
                "propertyPath",
                "group",
                "constraint",
            ],
        )
    })
}

/// The metadata of each property, in the order of getConstrainedProperties().
fn properties(members: &ZendHashTable) -> Option<Vec<&[Zval]>> {
    let mut list = Vec::with_capacity(members.len());
    visit(members, |entry| {
        entry
            .value
            .dereference()
            .array()
            .and_then(packed)
            .filter(|_| entry.key.is_some())
            .map(|metadata| list.push(metadata))
            .is_some()
    })
    .then_some(list)
}

/// Whether Rust knows each constraint of a property, before it reads any value.
fn is_known(known: &mut Vec<Known>, metadata: &[Zval], groups: Groups) -> Option<usize> {
    let mut count = 0;
    metadata
        .iter()
        .all(|metadata| {
            !Refusal::is_waiting(metadata)
                && property_metadata(metadata).is_some_and(|[_, constraints, ..]| {
                    groups
                        .select(constraints, |constraint, _| {
                            count += 1;
                            constraints::is_known(known, constraint.dereference())
                        })
                        .unwrap_or(false)
                })
        })
        .then_some(count)
}

/// Whether PHP also validates the objects in this property.
fn has_objects(object: &ZendObject, metadata: &[Zval]) -> bool {
    let null = Zval::new();
    metadata.iter().any(|metadata| {
        property_metadata(metadata).is_some_and(|[name, _, cascading, ..]| {
            cascading
                .long()
                .is_some_and(|cascading| cascading & CASCADE != 0)
                && property_value(object, name, &null).is_some_and(|value| {
                    value.is_object() || value.array().is_some_and(|values| !values.is_empty())
                })
        })
    })
}

/// Whether Rust saves more time than its calls take: it needs two constraints,
/// or a nested value.
fn is_useful(
    known: &mut Vec<Known>,
    object: &ZendObject,
    members: &ZendHashTable,
    groups: Groups,
) -> bool {
    let mut count = 0;
    !visit(members, |entry| {
        let Some(metadata) = entry.value.dereference().array().and_then(packed) else {
            return true;
        };
        if let Some(constraints) = is_known(known, metadata, groups) {
            count += constraints;
            if has_objects(object, metadata) {
                count += 2;
            }
        }
        count < 2
    })
}

impl Node<'_> {
    /// None if Rust can validate nothing in this object.
    fn run(&self, start: usize, limit: Option<usize>, initialized: Option<&[Zval]>) -> Option<Run> {
        let mut known = CONSTRAINTS.take();
        let run = self.prove(&mut known, start, limit, initialized);
        CONSTRAINTS.set(known);
        run
    }

    fn prove(
        &self,
        known: &mut Vec<Known>,
        start: usize,
        limit: Option<usize>,
        initialized: Option<&[Zval]>,
    ) -> Option<Run> {
        let [validator, root, translator, _, _, objects, constraints, ..] =
            context_parts(self.context)?;
        let object = self.object.object()?;
        let context = self.context.object()?;
        // SAFETY: These are live objects.
        let (lazy, shared) = unsafe {
            (
                symfony_zend_is_lazy(self.object),
                context.gc.refcount > REFERENCES || context.gc.u.type_info & WEAK != 0,
            )
        };
        if lazy || object.is_traversable() || !standard_property_reads(object) {
            return None;
        }
        let groups = Groups::read(self.groups)?;
        let [members, class_constraints, ..] = class_metadata(self.metadata)?;
        let members = members.array()?;
        let properties = properties(members)?;
        let [_, metadata, validators, initializers] = validator_parts(validator)?;
        let initialize = has_initializers(initializers)?;
        let memory = Memory {
            objects: objects.array()?,
            constraints: constraints.array()?,
        };
        let end = properties.len();
        let mut stop = limit.unwrap_or(end);
        let known_until = (start..stop)
            .find(|&index| is_known(known, properties[index], groups).is_none())
            .unwrap_or(stop);
        if start == 0 && !is_useful(known, object, members, groups) {
            return None;
        }
        // Nothing reads the context after the last property of its root.
        let last = limit.is_none()
            && !initialize
            && !shared
            && known_until == end
            && root.object().is_some_and(|root| std::ptr::eq(root, object))
            && matches!(groups, Groups::Default)
            && Some(memory.constraints.len())
                == match class_constraints.array()?.get("Default") {
                    Some(constraints) => constraints.dereference().array().map(ZendHashTable::len),
                    None => Some(0),
                };
        stop = known_until;
        // PHP initializes the objects after the previous properties.
        let lists = initialize
            && initialized.is_none()
            && start < stop
            && has_objects(object, properties[start]);
        if lists || initialized.is_some() {
            stop = stop.min(start + 1);
        }
        let mut proof = Proof::<true>::new(
            groups,
            loaded_metadata(metadata)?,
            created_validators(validators)?,
            known,
        );
        proof.translator = Some(translator);
        proof.memory = Some(memory);
        proof.marks = (!last).then(Marks::default);
        proof.visited = lists.then(Vec::new);
        proof.initialized = initialized;
        if initialize {
            proof.proxies = PROXIES.map(loaded_class);
        }
        let path = Path {
            parent: None,
            step: Step::Start(self.path.zend_str()?.as_bytes()),
        };
        let mut index = start;
        let mut refused = false;
        let mut node = Last::default();
        while index < stop {
            if initialize && index != start && has_objects(object, properties[index]) {
                break;
            }
            let (failures, functions) = (proof.failures.len(), proof.functions);
            let counts = proof
                .marks
                .as_ref()
                .map(|marks| (marks.objects.len(), marks.constraints.len()));
            proof.open = false;
            proof.current = failures;
            let valid = properties[index]
                .iter()
                .all(|metadata| proof.property(object, metadata, Some(&path), 0).is_some());
            let started = STARTED.get();
            let ready = proof.functions & !standard_functions() == 0;
            let first = proof.pending || (ready && proof.functions & !started != 0);
            if valid && ready && !first {
                Refusal::forget(&WAITING, Refusal::metadata(&properties[index][0]));
                index += 1;
                if let Some(marks) = &proof.marks {
                    node.clone_from(&marks.node);
                }
                continue;
            }
            // PHP validates this property, and binds its functions. Rust can still
            // validate the nested objects, so they make their own first calls.
            if first {
                if ready && valid {
                    STARTED.set(started | proof.own | FOR_OBJECT | FOR_PROPERTY);
                }
                forget_reads(&proof.reads);
            } else {
                Refusal::wait(&properties[index][0], proof.open);
            }
            refused = true;
            proof.visited = None;
            proof.failures.truncate(failures);
            proof.functions = functions;
            if let (Some(marks), Some((objects, constraints))) = (&mut proof.marks, counts) {
                marks.objects.truncate(objects);
                marks.constraints.truncate(constraints);
            }
            break;
        }
        if let Some(marks) = &mut proof.marks {
            marks.node = node;
        }
        if last && index < end {
            // PHP can now read the context.
            drop(proof);
            return self.prove(known, start, Some(index), None);
        }
        let visited = proof.visited.take();
        if index == known_until && index < end && visited.is_none() {
            Refusal::skip(&properties[index][0]);
        }
        let Proof {
            functions,
            failures,
            marks,
            ..
        } = proof;
        let mut violations = Vec::new();
        if visited.is_none() {
            for failure in Failure::decide(failures)? {
                violations.push(failure.describe()?);
            }
            leave_encoding(functions);
        }
        Some(Run {
            stop: index,
            end: index == end,
            again: !refused && index < known_until,
            violations,
            marks,
            visited,
        })
    }

    /// Leave the context as PHP does.
    fn remember(&self, marks: Marks) -> Option<()> {
        let node = &marks.node;
        if node.object.is_null() {
            return Some(());
        }
        let context = self.context.object()?;
        context_parts(self.context)?;
        let offsets = CONTEXT_LAYOUT.get().offsets();
        // SAFETY: The context owns these slots, and nothing borrows them.
        let slot = |index: usize| unsafe {
            std::ptr::from_ref(context)
                .cast_mut()
                .byte_add(offsets[index])
                .cast::<Zval>()
        };
        let mut yes = Zval::new();
        yes.set_bool(true);
        let mut names = ZendHashTable::new();
        let mut group = Zval::new();
        for name in packed(self.groups.array()?)? {
            group = copy(name);
            names.insert(group.str()?, true).ok()?;
        }
        let mut object = Zval::new();
        let mut path = Zval::new();
        path.set_zend_string(ZendStr::new(&node.path, false));
        // SAFETY: No PHP code has run since the proof.
        let (value, metadata, constraint) = unsafe {
            object.set_object(&mut *node.object.cast_mut());
            (
                node.value.as_ref(),
                node.metadata.as_ref()?,
                node.constraint.as_ref(),
            )
        };
        let value = value.map_or_else(Zval::null, copy);
        let mut last = vec![
            (9, value),
            (10, object),
            (11, copy(metadata)),
            (12, path),
            (13, group),
        ];
        last.extend(constraint.map(|constraint| (14, copy(constraint))));
        for (index, value) in &mut last {
            // SAFETY: These are values of the type of the property. The old ones
            // are released at the end, because this can run a destructor.
            unsafe { std::ptr::swap(slot(*index), value) };
        }
        let mut groups = Zval::new();
        groups.set_hashtable(names);
        for mut object in marks.objects {
            let handle = object.object()?.handle;
            let mut id = Zval::new();
            id.set_long(i64::from(handle));
            // SAFETY: The arrays and their keys are live. The storage keeps the
            // object, so that no other one has the same identifier.
            unsafe {
                symfony_zend_assign_key(slot(5), &mut id, &mut groups);
                symfony_zend_assign_key(slot(7), &mut id, &mut yes);
                let storage = (*slot(8)).object()?;
                let mut text = handle.to_string().into_zval(false).ok()?;
                ((*storage.handlers).write_dimension?)(
                    std::ptr::from_ref(storage).cast_mut(),
                    &mut object,
                    &mut text,
                );
            }
        }
        for mut key in marks.constraints {
            // SAFETY: As above.
            unsafe { symfony_zend_assign_key(slot(6), &mut key, &mut yes) };
        }
        Some(())
    }

    fn add(&self, violations: &[Zval]) -> PhpResult {
        if violations.is_empty() {
            return Ok(());
        }
        let Some([_, root, translator, domain, list, ..]) = context_parts(self.context) else {
            return Ok(());
        };
        let class = ClassEntry::try_find(BUILDER).ok_or("The violation builder is missing.")?;
        for violation in violations {
            let Some([constraint, message, parameters, path, invalid, plural, code]) = violation
                .array()
                .and_then(packed)
                .and_then(|parts| <&[Zval; 7]>::try_from(parts).ok())
            else {
                continue;
            };
            let builder = ZendObject::new(class);
            builder.try_call_method(
                "__construct",
                vec![
                    list, constraint, message, parameters, root, path, invalid, translator, domain,
                ],
            )?;
            if !plural.is_null() {
                builder.try_call_method("setPlural", vec![plural])?;
            }
            builder.try_call_method("setCode", vec![code])?;
            builder.try_call_method("addViolation", vec![])?;
            pending_exception()?;
        }
        Ok(())
    }

    fn initialize(&self, objects: &[Zval]) -> PhpResult {
        let initializers = context_parts(self.context)
            .and_then(|[validator, ..]| validator_parts(validator))
            .map(|[.., initializers]| copy(initializers));
        let Some(initializers) = initializers else {
            return Ok(());
        };
        for object in objects {
            for (_, initializer) in initializers.array().into_iter().flatten() {
                if let Some(initializer) = initializer.dereference().object() {
                    initializer.try_call_method("initialize", vec![object])?;
                    pending_exception()?;
                }
            }
        }
        Ok(())
    }
}

/// Validate the properties from this position as long as Rust knows them.
/// Return the position of the next one, null after the last property, or false
/// if PHP has to validate all of them.
#[php_function]
pub fn symfony_rust_validate_properties(
    context: &Zval,
    object: &Zval,
    metadata: &Zval,
    path: &Zval,
    groups: &Zval,
    position: i64,
) -> PhpResult<Zval> {
    super::codes::load();
    let node = Node {
        context,
        object,
        metadata,
        path,
        groups,
    };
    let mut start = usize::try_from(position).unwrap_or_default();
    let mut result = Zval::new();
    loop {
        // PHP has run between two calls.
        ENCODINGS.set(true);
        let Some(mut run) = node.run(start, None, None) else {
            if position == 0 && start == 0 {
                result.set_bool(false);
            } else {
                result.set_long(start as i64);
            }
            return Ok(result);
        };
        if let Some(visited) = &run.visited {
            node.initialize(visited)?;
            let Some(second) = node.run(start, None, Some(visited)) else {
                result.set_long(start as i64);
                return Ok(result);
            };
            run = second;
        }
        if let Some(marks) = run.marks {
            node.remember(marks);
        }
        node.add(&run.violations)?;
        if run.end {
            return Ok(result);
        }
        if !run.again {
            result.set_long(run.stop as i64);
            return Ok(result);
        }
        start = run.stop;
    }
}

/// Whether Rust saves time in this object, or in the first one of an array.
pub(super) fn has_properties(validator: &Zval, value: &Zval, groups: &Zval) -> bool {
    let Some(object) = first_object(value) else {
        return false;
    };
    let class = object.ce.cast_const();
    if Refusal::is_skipped(&USELESS, class) {
        return false;
    }
    let check = |known: &mut Vec<Known>| {
        let groups = Groups::read(groups)?;
        let [_, metadata, ..] = validator_parts(validator)?;
        // SAFETY: A live object keeps its class, which owns its name.
        let metadata = unsafe { find(loaded_metadata(metadata)?, class.as_ref()?.name)? };
        let [members, _, sequence, provider, _] = class_metadata(metadata)?;
        if !sequence.is_null() || provider.bool()? {
            return Some(false);
        }
        Some(is_useful(known, object, members.array()?, groups))
    };
    let mut known = CONSTRAINTS.take();
    let found = check(&mut known);
    CONSTRAINTS.set(known);
    if found == Some(false) {
        Refusal::add(&USELESS, class, true);
    }
    found == Some(true)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_validate_properties))
}
