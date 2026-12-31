//! The first dispatch of an event by the compiled dispatcher.
//!
//! PHP builds one wrapper per listener. Each wrapper fetches its service,
//! replaces itself and calls the listener. Here the listeners are fetched
//! and called in one pass, and the resolved list is stored at the end.

use std::cell::{Cell, RefCell};
use std::mem::{MaybeUninit, offset_of};
use std::ptr;
use std::rc::Rc;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{ZEND_ACC_STATIC, zend_function, zend_hash_str_find, zend_property_info};
use ext_php_rs::types::{ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::ClassEntry;

use super::{
    execution_observed, lazy, symfony_zend_event_callable, symfony_zend_event_invoke,
    symfony_zend_event_stopped,
};
use crate::registry::{array, contains, copy, get, insert, pending_exception, remove};
use crate::values::{lookup_string, visit};

const DISPATCHER: &[u8] = br"Symfony\Component\EventDispatcher\CompiledEventDispatcher";
const PROPERTIES: [&str; 5] = [
    "services",
    "optimized",
    "dispatcher",
    "locator",
    "listeners",
];

const MARKER: i64 = i64::MIN;

/// Where the class of a dispatcher keeps its properties.
type Layout = (*const ClassEntry, [usize; PROPERTIES.len()]);

thread_local! {
    // The first dispatches in progress. A fiber can end them in any order. A
    // fatal error drops their frames, but shutdown functions still read this.
    static ACTIVE: RefCell<Vec<Rc<State>>> = const { RefCell::new(Vec::new()) };
    // An unused state, with an empty list.
    static SPARE: Cell<Option<Rc<State>>> = const { Cell::new(None) };
    static GENERATION: Cell<i64> = const { Cell::new(0) };
    static FAILED: Cell<*const ZendStr> = const { Cell::new(ptr::null()) };
    static LAYOUT: Cell<Option<Layout>> = const { Cell::new(None) };
}

/// A fatal error leaves the states of its request. Zend frees their values
/// with its heap. Classes live as long as the request.
pub(crate) fn reset() {
    ACTIVE.take().into_iter().for_each(std::mem::forget);
    FAILED.set(ptr::null());
    LAYOUT.set(None);
}

#[cold]
fn layout(class: *const ClassEntry) -> Option<Layout> {
    // SAFETY: A live class owns its name and its property descriptors.
    unsafe {
        if (*class).name.as_ref()?.as_bytes() != DISPATCHER {
            return None;
        }
        let mut offsets = [0; PROPERTIES.len()];
        for (offset, name) in offsets.iter_mut().zip(PROPERTIES) {
            let value =
                zend_hash_str_find(&(*class).properties_info, name.as_ptr().cast(), name.len());
            let info = value
                .as_ref()?
                .value
                .ptr
                .cast::<zend_property_info>()
                .as_ref()?;
            *offset = info.offset as usize;
            if !info.hooks.is_null()
                || info.flags & ZEND_ACC_STATIC != 0
                || *offset < offset_of!(ZendObject, properties_table)
            {
                return None;
            }
        }
        Some((class, offsets))
    }
}

/// Fills the slots in the order of `PROPERTIES`.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_compiled_layout(
    receiver: *mut ZendObject,
    slots: &mut [MaybeUninit<*mut Zval>; PROPERTIES.len()],
) -> bool {
    // SAFETY: Zend roots the receiver, which is not lazy. The offsets come
    // from its own class.
    unsafe {
        let class = (*receiver).ce;
        let known = LAYOUT
            .get()
            .filter(|known| ptr::eq(known.0, class))
            .or_else(|| layout(class));
        let Some((_, offsets)) = known else {
            return false;
        };
        LAYOUT.set(known);
        for (slot, offset) in slots.iter_mut().zip(offsets) {
            slot.write(receiver.byte_add(offset).cast());
        }
    }
    true
}

unsafe extern "C" {
    fn symfony_zend_event_closure(listener: &Zval, result: &mut Zval) -> bool;
    fn symfony_zend_compiled_wrappers(
        receiver: *const Zval,
        name: *const Zval,
        result: *mut Zval,
    ) -> bool;
    fn symfony_zend_compiled_fetch(locator: *mut Zval, id: *mut Zval, result: *mut Zval) -> bool;
}

// Mirrors symfony_compiled_slots in zend_bridge.c. A callback may change
// any property, so no borrow of a slot lasts across a call.
#[repr(C)]
struct Slots {
    services: *mut Zval,
    optimized: *mut Zval,
    dispatcher: *const Zval,
    locator: *const Zval,
}

impl Slots {
    // Zend keeps the dispatcher and its property table alive for the whole
    // call. Every borrow ends before a callback.
    unsafe fn services<'a>(&self) -> &'a mut Zval {
        // SAFETY: The caller ends this borrow before a callback.
        unsafe { dereference(self.services) }
    }

    unsafe fn optimized<'a>(&self) -> &'a mut Zval {
        // SAFETY: The caller ends this borrow before a callback.
        unsafe { dereference(self.optimized) }
    }

    // shutdown() empties the services. A number at a key that no service has
    // tells whether that happened, even if the services were fetched again.
    fn generation(&self) -> Option<i64> {
        // SAFETY: The borrow ends with this lookup.
        unsafe { self.services() }
            .array()?
            .get_index(MARKER)?
            .long()
    }

    fn mark(&self) -> PhpResult<i64> {
        if let Some(generation) = self.generation() {
            return Ok(generation);
        }
        let generation = GENERATION.get() + 1;
        GENERATION.set(generation);
        // SAFETY: The borrow ends with this insertion.
        crate::listener_array(unsafe { self.services() })?.insert_at_index(MARKER, generation)?;
        Ok(generation)
    }
}

unsafe fn dereference<'a>(slot: *mut Zval) -> &'a mut Zval {
    // SAFETY: The caller provides an initialized property slot.
    unsafe {
        if (*slot).is_reference() {
            return (*slot).dereference_mut();
        }
        &mut *slot
    }
}

type Row<'a> = (&'a Zval, &'a Zval);

// Generators and incomplete rows keep the PHP iteration.
fn rows(groups: &ZendHashTable) -> Option<Vec<Row<'_>>> {
    let mut rows = Vec::new();
    visit(groups, |group| {
        group.value.dereference().array().is_some_and(|listeners| {
            visit(listeners, |entry| {
                let Some([id, method]) = entry
                    .value
                    .dereference()
                    .array()
                    .and_then(crate::values::packed)
                else {
                    return false;
                };
                let (id, method) = (id.dereference(), method.dereference());
                rows.push((id, method));
                id.is_string() && method.is_string()
            })
        })
    })
    .then_some(rows)
}

fn service(slots: &Slots, id: &Zval) -> PhpResult<Zval> {
    // SAFETY: See Slots. The locator handle is owned during its call.
    unsafe {
        if let Some(service) = get(slots.services(), id)?.filter(|value| !value.is_null()) {
            return Ok(service);
        }
        let mut locator = copy(&*slots.locator);
        let (mut argument, mut service) = (copy(id), Zval::null());
        if !symfony_zend_compiled_fetch(&mut locator, &mut argument, &mut service) {
            return Err(PhpException::from("Missing service locator."));
        }
        pending_exception()?;
        if service.is_reference() {
            service = copy(&service);
        }
        insert(slots.services(), id, copy(&service))?;
        Ok(service)
    }
}

/// What a nested dispatch of the same event shares with the one in progress.
struct State {
    // Only compared. The generation tells whether this object is still alive.
    receiver: *const ZendObject,
    name: Zval,
    generation: i64,
    resolved: RefCell<Vec<Zval>>,
    // The list in the property is up to date, or was dropped by shutdown().
    released: Cell<bool>,
    // The list in the property holds every listener.
    complete: Cell<bool>,
}

struct Pass<'a> {
    slots: &'a Slots,
    state: &'a State,
    arguments: *mut Zval,
    // Another dispatch of this event stores the list.
    nested: bool,
}

fn depth() -> usize {
    ACTIVE.with_borrow(Vec::len)
}

/// The dispatch of the same event that has not stored its list yet.
fn outer(slots: &Slots, arguments: *mut Zval) -> Option<Rc<State>> {
    if depth() == 0 {
        return None;
    }
    let generation = slots.generation()?;
    // SAFETY: Zend roots the three arguments for the whole call.
    let (receiver, name) = unsafe { (receiver(arguments), &*arguments.add(1)) };
    ACTIVE.with_borrow(|active| {
        active
            .iter()
            .rev()
            .find(|state| {
                !state.released.get()
                    && state.generation == generation
                    && state.receiver == receiver
                    && state.name.is_identical(name)
            })
            .cloned()
    })
}

unsafe fn receiver(arguments: *mut Zval) -> *const ZendObject {
    // SAFETY: The caller provides the three arguments of a listener.
    unsafe {
        (*arguments.add(2))
            .object()
            .map_or(ptr::null(), ptr::from_ref)
    }
}

enum Target {
    Direct(Zval),
    Scoped,
}

impl Pass<'_> {
    fn name(&self) -> &Zval {
        // SAFETY: Zend roots the three arguments for the whole call.
        unsafe { &*self.arguments.add(1) }
    }

    fn sync(&self) {
        if self.slots.generation() != Some(self.state.generation) {
            self.state.released.set(true);
            self.state.complete.set(false);
        }
    }

    fn resolve(&self, index: usize, (id, method): Row<'_>) -> PhpResult<Target> {
        let service = service(self.slots, id)?;
        self.sync();
        if service.is_null() {
            // The wrapper would ask the locator a second time.
            let method = String::from_utf8_lossy(
                method
                    .zend_str()
                    .map(|name| name.as_bytes())
                    .unwrap_or_default(),
            )
            .into_owned();
            return Err(PhpException::new(
                format!("Call to a member function {method}() on null"),
                0,
                ext_php_rs::zend::ce::error(),
            ));
        }
        let mut listener = Zval::new_array();
        let table = crate::listener_array(&mut listener)?;
        table.push(service)?;
        table.push(copy(method))?;
        let mut closure = Zval::null();
        // SAFETY: The pair is rooted here. Zend writes the closure only for
        // a public method and runs no user code.
        if !unsafe { symfony_zend_event_closure(&listener, &mut closure) } {
            return Ok(Target::Scoped);
        }
        let mut run = MaybeUninit::uninit();
        // SAFETY: Zend only inspects the closure and fills the target.
        if !unsafe { symfony_zend_event_callable(&closure, run.as_mut_ptr()) } {
            return Ok(Target::Scoped);
        }
        if self.state.released.get() && !self.state.complete.get() {
            self.publish(index, copy(&closure))?;
        }
        Ok(Target::Direct(closure))
    }

    // A nested dispatch may have kept this listener already.
    fn keep(&self, index: usize, closure: &Zval) {
        let mut resolved = self.state.resolved.borrow_mut();
        if !self.state.released.get() && resolved.len() == index {
            resolved.push(copy(closure));
        }
    }

    // After shutdown() PHP starts a new list at the current position.
    fn publish(&self, index: usize, closure: Zval) -> PhpResult {
        // SAFETY: See Slots.
        let optimized = unsafe { self.slots.optimized() };
        let mut list = get(optimized, self.name())?
            .filter(Zval::is_array)
            .unwrap_or_else(Zval::new_array);
        insert(&mut list, &(index as i64).into_zval(false)?, closure)?;
        insert(optimized, self.name(), list)
    }

    // References, magic methods and errors use the wrappers of PHP.
    fn wrappers(&self) -> PhpResult<Zval> {
        // SAFETY: See Slots.
        let previous = get(unsafe { self.slots.optimized() }, self.name())?;
        let mut list = Zval::null();
        // SAFETY: Zend roots the arguments and initializes the result.
        let built = unsafe {
            symfony_zend_compiled_wrappers(self.arguments.add(2), self.arguments.add(1), &mut list)
        };
        pending_exception()?;
        if !built {
            return Err(PhpException::from("Missing compiled listeners."));
        }
        if self.state.released.get() || previous.is_some() {
            // Only the listeners that ran after shutdown() are stored, and
            // a nested dispatch may already have resolved this list.
            // SAFETY: See Slots.
            let optimized = unsafe { self.slots.optimized() };
            match previous {
                Some(previous) => insert(optimized, self.name(), previous)?,
                None => drop(remove(optimized, self.name())?),
            }
            return Ok(list);
        }
        // SAFETY: Zend roots the three arguments for the whole call.
        let name = unsafe { &*self.arguments.add(1) };
        let resolved = self.state.resolved.take();
        for (position, closure) in resolved.into_iter().enumerate() {
            // SAFETY: See Slots.
            let optimized = unsafe { self.slots.optimized() };
            let mut current = get(optimized, name)?
                .ok_or_else(|| PhpException::from("Missing compiled listeners."))?;
            insert(&mut current, &(position as i64).into_zval(false)?, closure)?;
            insert(optimized, name, current)?;
        }
        self.state.released.set(true);
        Ok(list)
    }

    // The null entry leaves the next dispatch to the wrappers of PHP, so an
    // event stopped each time stays warm. An outer dispatch can write to the
    // list as soon as this one returns, so it needs the wrappers now.
    fn postpone(self) -> PhpResult {
        // SAFETY: See Slots.
        let optimized = unsafe { self.slots.optimized() };
        if self.state.released.get() || contains(optimized, self.name())? {
            return Ok(());
        }
        if self.nested || depth() > 1 {
            return self.wrappers().map(drop);
        }
        insert(optimized, self.name(), Zval::null())
    }

    // An event that fails again, in a long process or a test, runs its wrappers
    // from the next dispatch, since they stay warm. A single failure costs
    // nothing more. The name is only compared, never read.
    fn interrupt(self) -> PhpResult {
        if self.nested {
            return Ok(());
        }
        let name = self.name().zend_str().map_or(ptr::null(), ptr::from_ref);
        if FAILED.replace(name) != name {
            return Ok(());
        }
        // SAFETY: See Slots.
        let optimized = unsafe { self.slots.optimized() };
        if self.state.released.get() || depth() > 1 || contains(optimized, self.name())? {
            return Ok(());
        }
        insert(optimized, self.name(), Zval::null())
    }

    fn finish(self, count: usize) -> PhpResult {
        // SAFETY: See Slots.
        unsafe {
            if self.state.released.get()
                || !(*self.slots.dispatcher).dereference().is_null()
                || self.slots.generation() != Some(self.state.generation)
                || contains(self.slots.optimized(), self.name())?
            {
                return Ok(());
            }
            let mut resolved = self.state.resolved.borrow_mut();
            if resolved.len() != count {
                return Ok(());
            }
            let list = if count == 1 {
                resolved.remove(0)
            } else {
                let mut list = Zval::new_array();
                let table = crate::listener_array(&mut list)?;
                for closure in resolved.drain(..) {
                    table.push(closure)?;
                }
                list
            };
            drop(resolved);
            self.state.released.set(true);
            self.state.complete.set(true);
            insert(self.slots.optimized(), self.name(), list)
        }
    }
}

fn run(
    slots: &Slots,
    rows: &[Row<'_>],
    arguments: *mut Zval,
    stopped: impl Fn() -> bool,
) -> PhpResult {
    let halted = stopped();
    if halted && depth() == 0 {
        // As in postpone(), without a state to keep.
        // SAFETY: See Slots.
        let (optimized, name) = unsafe { (slots.optimized(), &*arguments.add(1)) };
        if !contains(optimized, name)? {
            insert(optimized, name, Zval::null())?;
        }
        return Ok(());
    }
    let state = state(slots, arguments, rows.len())?;
    ACTIVE.with_borrow_mut(|active| active.push(Rc::clone(&state)));
    let pass = Pass {
        slots,
        state: &state,
        arguments,
        nested: false,
    };
    let result = traverse(pass, rows, &[], halted, stopped);
    ACTIVE.with_borrow_mut(|active| active.retain(|entry| !Rc::ptr_eq(entry, &state)));
    release(state);
    result
}

fn state(slots: &Slots, arguments: *mut Zval, count: usize) -> PhpResult<Rc<State>> {
    let generation = slots.mark()?;
    // SAFETY: Zend roots the three arguments for the whole call.
    let (receiver, name) = unsafe { (receiver(arguments), copy(&*arguments.add(1))) };
    let mut state = SPARE.take().unwrap_or_else(|| {
        Rc::new(State {
            receiver: ptr::null(),
            name: Zval::null(),
            generation: 0,
            resolved: RefCell::default(),
            released: Cell::new(false),
            complete: Cell::new(false),
        })
    });
    if let Some(state) = Rc::get_mut(&mut state) {
        state.receiver = receiver;
        state.name = name;
        state.generation = generation;
        state.resolved.get_mut().reserve(count);
        state.released.set(false);
        state.complete.set(false);
    }
    Ok(state)
}

// A listener can be destroyed here and dispatch again. This state is neither
// active nor spare at that time.
fn release(mut state: Rc<State>) {
    if let Some(values) = Rc::get_mut(&mut state) {
        values.resolved.get_mut().clear();
        values.name = Zval::null();
        SPARE.set(Some(state));
    }
}

fn invoke(closure: &Zval, arguments: *mut Zval) -> bool {
    let mut run = MaybeUninit::uninit();
    // SAFETY: resolve() accepted this closure. The caller owns a handle that
    // keeps it alive during its frame.
    unsafe {
        symfony_zend_event_callable(closure, run.as_mut_ptr())
            && symfony_zend_event_invoke(arguments, run.assume_init_ref())
    }
}

/// `known` holds the first listeners, resolved before this dispatch.
fn traverse(
    pass: Pass<'_>,
    rows: &[Row<'_>],
    known: &[Zval],
    halted: bool,
    stopped: impl Fn() -> bool,
) -> PhpResult {
    let arguments = pass.arguments;
    for (index, &row) in rows.iter().enumerate() {
        if if index == 0 { halted } else { stopped() } {
            return pass.postpone();
        }
        if let Some(closure) = known.get(index) {
            if !invoke(closure, arguments) {
                return Ok(());
            }
            continue;
        }
        if index > 0 {
            pass.sync();
        }
        match pass.resolve(index, row)? {
            Target::Direct(closure) => {
                pass.keep(index, &closure);
                if !invoke(&closure, arguments) {
                    return pass.interrupt();
                }
            }
            Target::Scoped => {
                let list = pass.wrappers()?;
                return follow(&list, index, arguments, stopped);
            }
        }
    }
    pass.finish(rows.len())
}

// Run the wrappers of PHP from this position, which has passed its check.
fn follow(
    list: &Zval,
    first: usize,
    arguments: *mut Zval,
    stopped: impl Fn() -> bool,
) -> PhpResult {
    let list = array(list)?;
    for position in first..list.len() {
        if position > first && stopped() {
            return Ok(());
        }
        let Some(wrapper) = list.get_index(position as i64) else {
            return Ok(());
        };
        if !lazy::invoke(wrapper, arguments) {
            return Ok(());
        }
    }
    Ok(())
}

// A nested dispatch of the same event goes through the listeners that are
// already resolved, as in PHP, and shares the ones it resolves.
fn nested(
    slots: &Slots,
    rows: &[Row<'_>],
    state: &State,
    arguments: *mut Zval,
    stopped: impl Fn() -> bool,
) -> PhpResult {
    let known: Vec<_> = state.resolved.borrow().iter().map(copy).collect();
    let pass = Pass {
        slots,
        state,
        arguments,
        nested: true,
    };
    let halted = stopped();
    traverse(pass, rows, &known, halted, stopped)
}

/// Run the resolved listeners of dispatch(). The result is negative at the end,
/// or the position from which PHP has to continue.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_compiled_resolved(
    listeners: &Zval,
    arguments: *mut Zval,
    check: *mut zend_function,
    offset: u32,
) -> i64 {
    let list = match listeners.dereference() {
        list if list.is_array() => list.array().and_then(crate::values::packed),
        single => Some(std::slice::from_ref(single)),
    };
    for (index, listener) in list.unwrap_or_default().iter().enumerate() {
        let mut run = MaybeUninit::uninit();
        // SAFETY: Zend roots the list and the arguments. Only a custom check
        // has an effect, so it comes after the last refusal.
        unsafe {
            let stopped =
                || !check.is_null() && symfony_zend_event_stopped(arguments, check, offset);
            if offset != 0 && stopped() {
                return -1;
            }
            if !symfony_zend_event_callable(listener.dereference(), run.as_mut_ptr()) {
                return index as i64;
            }
            if (offset == 0 && stopped())
                || !symfony_zend_event_invoke(arguments, run.assume_init_ref())
            {
                return -1;
            }
        }
    }
    if list.is_some() { -1 } else { 0 }
}

/// Returns false only before the first callback.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_compiled_first(
    slots: &Slots,
    map: &Zval,
    arguments: *mut Zval,
    check: *mut zend_function,
    offset: u32,
) -> bool {
    // SAFETY: Zend roots the arguments and the property table. The copied
    // group keeps every borrowed row alive.
    unsafe {
        let name = &*arguments.add(1);
        if execution_observed()
            || !dereference(slots.services).is_array()
            || !dereference(slots.optimized).is_array()
            || !(*slots.dispatcher).dereference().is_null()
        {
            return false;
        }
        // PHP has built the wrappers, or has to build them after a stop.
        if dereference(slots.optimized)
            .array()
            .is_none_or(|lists| lookup_string(lists, name).is_some())
        {
            return false;
        }
        let Some(map) = map.dereference().array() else {
            return false;
        };
        let groups = match lookup_string(map, name) {
            Some(groups) => copy(groups),
            None => Zval::new_array(),
        };
        let Some(rows) = groups.array().and_then(rows) else {
            return false;
        };
        let stopped = || !check.is_null() && symfony_zend_event_stopped(arguments, check, offset);
        let result = if rows.is_empty() {
            insert(slots.optimized(), name, Zval::new_array())
        } else if let Some(state) = outer(slots, arguments) {
            nested(slots, &rows, &state, arguments, stopped)
        } else {
            run(slots, &rows, arguments, stopped)
        };
        if let Err(error) = result
            && pending_exception().is_ok()
        {
            error.throw();
        }
    }
    true
}
