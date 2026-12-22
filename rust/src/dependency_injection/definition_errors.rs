//! DefinitionErrorExceptionPass associates each nested error and each
//! outgoing reference with the outermost service. Only incoming edges
//! decide whether that service can fail at runtime.

use super::{
    DefinitionScan, ScanMode, retention_slot, symfony_zend_last_root,
    symfony_zend_reference_available, symfony_zend_retention_target,
};
use ext_php_rs::{
    flags::DataType,
    types::{ZendHashTable, Zval},
};
use std::cell::Cell;

const MAX_SLOTS: usize = 1 << 20;

#[derive(Clone, Copy)]
struct Source {
    id: usize,
    deferred: bool,
}

#[derive(Clone, Copy, Default)]
enum State {
    #[default]
    Unknown,
    Runtime,
    Compile,
}

// A chain has one incoming edge per service. Keep that edge inline
// and allocate a list only for a second distinct consumer.
#[derive(Clone)]
enum Sources {
    Empty,
    Single(Source),
    Multiple(Vec<Source>),
}

impl Sources {
    fn entries(&self) -> &[Source] {
        match self {
            Self::Empty => &[],
            Self::Single(source) => std::slice::from_ref(source),
            Self::Multiple(sources) => sources,
        }
    }

    fn insert(&mut self, edge: Source) {
        match self {
            Self::Empty => *self = Self::Single(edge),
            Self::Single(first) if first.id == edge.id => first.deferred &= edge.deferred,
            Self::Single(first) => *self = Self::Multiple(vec![*first, edge]),
            Self::Multiple(sources) => match sources.last_mut() {
                Some(last) if last.id == edge.id => last.deferred &= edge.deferred,
                _ => sources.push(edge),
            },
        }
    }
}

/// Roots arrive in registration order, so all occurrences of a source
/// for the same target are consecutive, even across nested definitions.
struct Incoming {
    rows: Vec<Sources>,
}

impl Incoming {
    fn new(count: usize) -> Self {
        Self {
            rows: vec![Sources::Empty; count],
        }
    }

    fn record(&mut self, source: usize, target: usize, behavior: i64) {
        if source == target {
            return;
        }
        // RUNTIME_EXCEPTION_ON_INVALID_REFERENCE and IGNORE_ON_UNINITIALIZED_REFERENCE.
        let deferred = matches!(behavior, 0 | 4);
        self.rows[target].insert(Source {
            id: source,
            deferred,
        });
    }

    fn first_blocking<T>(&self, errors: Vec<(usize, T)>) -> Option<(usize, T)> {
        if errors.is_empty() {
            return None;
        }
        let mut state = vec![State::Unknown; self.rows.len()];
        let mut stack = Vec::new();
        for (root, error) in errors {
            // Symfony marks a node as runtime before visiting its sources.
            // A cycle sees that provisional value. Even a deferred edge
            // must visit its source because later errors share the cache.
            if matches!(state[root], State::Unknown) {
                state[root] = if self.rows[root].entries().is_empty() {
                    State::Compile
                } else {
                    State::Runtime
                };
                stack.push((root, 0));
            }
            while let Some((id, next)) = stack.last_mut() {
                let row = self.rows[*id].entries();
                let Some(source) = row.get(*next) else {
                    stack.pop();
                    continue;
                };
                match state[source.id] {
                    State::Unknown => {
                        if self.rows[source.id].entries().is_empty() {
                            state[source.id] = State::Compile;
                        } else {
                            state[source.id] = State::Runtime;
                            stack.push((source.id, 0));
                        }
                    }
                    State::Compile if !source.deferred => {
                        state[*id] = State::Compile;
                        stack.pop();
                    }
                    _ => *next += 1,
                }
            }
            if matches!(state[root], State::Compile) {
                return Some((root, error));
            }
        }
        None
    }
}

unsafe extern "C" {
    fn symfony_zend_definition_issue(value: &Zval) -> i32;
    fn symfony_zend_simple_errors(value: &Zval) -> bool;
}

pub(super) fn inspect(value: &Zval, issue: &Cell<Option<Zval>>) -> Option<()> {
    // SAFETY: DefinitionScan already verified the ordinary initialized object.
    match unsafe { symfony_zend_definition_issue(value) } {
        0 => Some(()),
        1 => {
            // The last nested error replaces the previous value without
            // changing the insertion order of its outer service.
            issue.set(Some(value.shallow_clone()));
            Some(())
        }
        _ => None,
    }
}

fn select(definitions: &ZendHashTable) -> Option<Zval> {
    let len = definitions.nNumUsed as usize;
    if len > MAX_SLOTS {
        return None;
    }
    let mut graph = None;
    let mut issues = Vec::new();
    let mut last = usize::MAX;
    let mut remaining = MAX_SLOTS;
    for source in 0..len {
        let root = retention_slot(definitions, source)?;
        if matches!(root.get_type(), DataType::Undef) {
            continue;
        }
        // SAFETY: This live slot is owned by the input throughout the scan.
        match unsafe { symfony_zend_reference_available(root) } {
            0 => continue,
            1 => last = source,
            _ => return None,
        }
        let issue = Cell::new(None);
        let mut scan = DefinitionScan {
            mode: ScanMode::Errors(&issue),
            reference: |id: &Zval, behavior| {
                // SAFETY: The checked string belongs to the reference.
                // Zend applies PHP's integer-key rules to the original map.
                let target = unsafe { symfony_zend_retention_target(definitions, id) };
                // Only existing services can own an error or a reference.
                if target < len && target != source {
                    graph
                        .get_or_insert_with(|| Incoming::new(len))
                        .record(source, target, behavior);
                }
                Some(())
            },
            remaining: remaining.min(65_536),
        };
        let before = scan.remaining;
        scan.definition(root, 0)?;
        remaining -= before - scan.remaining;
        if let Some(error) = issue.take() {
            issues.push((source, error));
        }
    }
    let mut result = Zval::null();
    // SAFETY: This is a visible key of the borrowed table or the sentinel.
    unsafe { symfony_zend_last_root(&mut result, definitions, last) };
    let blocking = match graph {
        Some(graph) => graph.first_blocking(issues),
        None => issues.into_iter().next(),
    };
    if let Some((source, error)) = blocking {
        // A lazy message or a custom reset() can re-enter the pass and
        // inspect its PHP arrays. Delegate before calling any user code.
        // SAFETY: The retained exact definition owns the errors property.
        if !unsafe { symfony_zend_simple_errors(&error) }
            || !crate::values::builtin_function(
                r"symfony\component\dependencyinjection\compiler\reset",
                "reset",
            )
        {
            return None;
        }
        let mut id = Zval::null();
        // SAFETY: The error's source is a live root in the same snapshot.
        unsafe { symfony_zend_last_root(&mut id, definitions, source) };
        let mut plan = ZendHashTable::with_capacity(3);
        plan.push(result).ok()?;
        plan.push(id).ok()?;
        plan.push(error).ok()?;
        result = Zval::null();
        result.set_hashtable(plan);
    }
    Some(result)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_definition_errors(out: &mut Zval, definitions: &ZendHashTable) {
    if let Some(result) = select(definitions) {
        *out = result;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn reference(id: usize, rows: &[Sources], visited: &mut [Option<bool>]) -> bool {
        if rows[id].entries().is_empty() {
            return false;
        }
        if let Some(result) = visited[id] {
            return result;
        }
        visited[id] = Some(true);
        for source in rows[id].entries() {
            let runtime = reference(source.id, rows, visited);
            visited[source.id] = Some(runtime);
            if !runtime && !source.deferred {
                return false;
            }
        }
        true
    }

    #[test]
    fn all_four_service_graphs_follow_ordered_php_recursion() {
        // Include cycles, missing sources and different first error positions.
        for mut code in 0..3usize.pow(12) {
            let mut graph = Incoming::new(4);
            for source in 0..4 {
                for target in 0..4 {
                    if source != target {
                        let kind = code % 3;
                        if kind != 0 {
                            graph.record(source, target, i64::from(kind == 2));
                        }
                        code /= 3;
                    }
                }
            }
            let mut visited = [None; 4];
            let expected = (0..4).find(|&id| !reference(id, &graph.rows, &mut visited));
            let actual = graph.first_blocking((0..4).map(|id| (id, ())).collect());
            assert_eq!(actual.map(|(id, ())| id), expected);
        }
    }

    #[test]
    fn strict_source_wins_even_if_weak_references_are_added_later() {
        for modes in [[0, 1, 4], [1, 4, 0], [4, 0, 2]] {
            let mut graph = Incoming::new(2);
            for mode in modes {
                graph.record(0, 1, mode);
            }
            graph.record(0, 0, 4);
            assert_eq!(graph.rows[1].entries().len(), 1);
            assert_eq!(
                graph.first_blocking(vec![(1, "broken")]),
                Some((1, "broken"))
            );
        }
    }

    #[test]
    fn only_runtime_and_uninitialized_edges_defer_errors() {
        for mode in -1..=5 {
            let mut graph = Incoming::new(2);
            graph.record(1, 0, mode);
            assert_eq!(
                graph.first_blocking(vec![(0, ())]).is_none(),
                matches!(mode, 0 | 4)
            );
        }
    }

    #[test]
    fn deep_chains_do_not_consume_the_native_call_stack() {
        let mut graph = Incoming::new(65_536);
        for source in 1..65_536 {
            graph.record(source, source - 1, 1);
        }
        assert_eq!(graph.first_blocking(vec![(0, "first")]), Some((0, "first")));
        graph.record(0, 65_535, 1);
        assert_eq!(
            graph.first_blocking(vec![(0, "first"), (1, "second")]),
            None
        );
    }
}
