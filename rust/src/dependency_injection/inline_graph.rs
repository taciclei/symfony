//! Account for inlined services in first-visit order. Only the first
//! path to a service decides whether its references are constructor calls.

const MAX_ITEMS: usize = 64;

#[repr(C)]
pub(super) struct Definition<T> {
    value: T,
    identity: usize,
    count: i64,
}

#[repr(C)]
pub(super) struct Call<T> {
    id: T,
    count: i64,
    behavior: i64,
    constructor: bool,
}

pub(super) struct Graph<T> {
    pub(super) definitions: Vec<Definition<T>>,
    pub(super) calls: Vec<Call<T>>,
}

impl<T: Copy> Graph<T> {
    pub(super) fn new() -> Self {
        Self {
            definitions: Vec::new(),
            calls: Vec::new(),
        }
    }

    // Mark before visiting children so a back edge only changes the count.
    pub(super) fn enter(&mut self, value: T, identity: usize) -> Option<bool> {
        if let Some(node) = self.definitions.iter_mut().find(|d| d.identity == identity) {
            node.count += 1;
            return Some(false);
        }
        if self.definitions.len() == MAX_ITEMS {
            return None;
        }
        self.definitions.push(Definition {
            value,
            identity,
            count: 1,
        });
        Some(true)
    }

    pub(super) fn reference(
        &mut self,
        id: T,
        behavior: i64,
        constructor: bool,
        same: impl Fn(T, T) -> bool,
        may_merge: impl FnOnce() -> bool,
    ) -> Option<()> {
        if let Some(call) = self.calls.iter_mut().find(|c| same(c.id, id)) {
            if !may_merge() {
                return None;
            }
            call.count += 1;
            call.behavior = call.behavior.min(behavior);
        } else {
            if self.calls.len() == MAX_ITEMS {
                return None;
            }
            self.calls.push(Call {
                id,
                count: 1,
                behavior,
                constructor,
            });
        }
        Some(())
    }

    pub(super) fn single(&self) -> bool {
        matches!(self.definitions.as_slice(), [Definition { count: 1, .. }])
            && self.calls.is_empty()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn cycles_and_sharing_count_edges_without_revisiting_children() {
        let mut graph = Graph::new();
        assert_eq!(graph.enter("same", 1), Some(true));
        assert!(graph.single());
        assert_eq!(graph.enter("same", 1), Some(false));
        assert!(!graph.single());
        assert_eq!(graph.enter("same", 2), Some(true));
        assert_eq!(graph.enter("same", 1), Some(false));
        assert_eq!(graph.definitions[0].count, 3);
        assert_eq!(graph.definitions[1].count, 1);
    }

    #[test]
    fn keep_the_first_phase_and_minimum_behavior_per_binary_id() {
        let mut graph = Graph::new();
        for (id, mode, phase) in [
            ("0", 4, false),
            ("00", 2, true),
            ("0\0", 5, true),
            ("0", -1, true),
        ] {
            graph
                .reference(id, mode, phase, |a, b| a == b, || true)
                .unwrap();
        }
        assert_eq!(graph.calls.len(), 3);
        let first = &graph.calls[0];
        assert_eq!(
            (first.count, first.behavior, first.constructor),
            (2, -1, false)
        );
        assert_eq!(graph.calls[2].id, "0\0");
    }

    #[test]
    fn unbound_minimum_defers_only_on_duplicate_references() {
        let mut graph = Graph::new();
        for i in 0..MAX_ITEMS {
            assert_eq!(graph.enter(i, i), Some(true));
            graph
                .reference(i, 1, true, |a, b| a == b, || false)
                .unwrap();
        }
        assert!(graph.enter(0, MAX_ITEMS).is_none());
        assert!(
            graph
                .reference(MAX_ITEMS, 2, true, |a, b| a == b, || true)
                .is_none()
        );
        assert!(
            graph
                .reference(0, 0, true, |a, b| a == b, || false)
                .is_none()
        );
        assert_eq!(graph.calls[0].count, 1);
    }
}
