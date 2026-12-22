//! Before/after constraints preserve the insertion order of each list of
//! predecessors. DFS visits a predecessor immediately before the first item
//! that needs it. PHP retains cycle paths and contradiction diagnostics.

use std::cmp::Reverse;

#[derive(Clone, Copy, PartialEq, Eq)]
enum Visit {
    New,
    Open,
    Done,
}

pub(super) struct Graph {
    predecessors: Vec<Vec<usize>>,
}

impl Graph {
    pub(super) fn new(len: usize) -> Self {
        Self {
            predecessors: vec![Vec::new(); len],
        }
    }

    pub(super) fn link(&mut self, first: usize, second: usize) {
        if first != second {
            self.predecessors[second].push(first);
        }
    }

    /// Keep one cursor per open vertex, including on very deep chains.
    pub(super) fn visit(&self, seed: impl IntoIterator<Item = usize>) -> Option<Vec<usize>> {
        let n = self.predecessors.len();
        let mut state = vec![Visit::New; n];
        let mut order = Vec::with_capacity(n);
        let mut stack = Vec::new();
        for start in seed {
            if state[start] == Visit::Done {
                continue;
            }
            state[start] = Visit::Open;
            stack.push((start, 0usize));
            while let Some((item, cursor)) = stack.last_mut() {
                if let Some(&next) = self.predecessors[*item].get(*cursor) {
                    *cursor += 1;
                    match state[next] {
                        Visit::Done => continue,
                        Visit::Open => return None,
                        Visit::New => {
                            state[next] = Visit::Open;
                            stack.push((next, 0));
                        }
                    }
                } else {
                    state[*item] = Visit::Done;
                    order.push(*item);
                    stack.pop();
                }
            }
        }
        Some(order)
    }

    /// Each edge u -> v requires priority[u] >= priority[v]. Pass upper
    /// bounds forward over the DAG and lower bounds back in reverse order.
    /// A fixed vertex has identical bounds. Free vertices prefer zero.
    pub(super) fn resolve(&self, declared: &[Option<i64>]) -> Option<Vec<(usize, i64)>> {
        let n = self.predecessors.len();
        if n != declared.len() {
            return None;
        }
        let mut bounds: Vec<_> = declared
            .iter()
            .map(|&p| p.map_or((i64::MIN, i64::MAX), |p| (p, p)))
            .collect();
        let mut seed = self.visit(0..n)?;
        for &id in &seed {
            for &pred in &self.predecessors[id] {
                bounds[id].1 = bounds[id].1.min(bounds[pred].1);
            }
        }
        for &id in seed.iter().rev() {
            let low = bounds[id].0;
            for &pred in &self.predecessors[id] {
                bounds[pred].0 = bounds[pred].0.max(low);
            }
        }

        // Validate the final bounds together, before any clamp or sort.
        if bounds.iter().any(|(low, high)| low > high) {
            return None;
        }
        let priority = |id: usize| 0i64.clamp(bounds[id].0, bounds[id].1);
        // Equal effective priorities leave the original seed unchanged.
        // The first traversal already computed its exact DFS order.
        if seed
            .first()
            .is_none_or(|&first| seed.iter().all(|&id| priority(id) == priority(first)))
        {
            return Some(seed.into_iter().map(|id| (id, priority(id))).collect());
        }
        seed.sort_unstable_by_key(|&id| (Reverse(priority(id)), id));
        let ordered = self.visit(seed)?;
        Some(ordered.into_iter().map(|id| (id, priority(id))).collect())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn predecessors_are_emitted_at_first_use_and_only_once() {
        let mut graph = Graph::new(5);
        for (a, b) in [(2, 0), (3, 0), (3, 1), (2, 1), (3, 1), (4, 3), (4, 4)] {
            graph.link(a, b);
        }
        assert_eq!(graph.visit(0..5), Some(vec![2, 4, 3, 0, 1]));
        assert_eq!(graph.visit([1, 0, 2, 3, 4]), Some(vec![4, 3, 2, 1, 0]));
    }

    #[test]
    fn free_items_take_the_closest_feasible_signed_priority() {
        let mut graph = Graph::new(3);
        graph.link(1, 0);
        graph.link(0, 2);
        for (high, low, chosen) in [
            (8, 2, 2),
            (8, -1, 0),
            (-3, -10, -3),
            (i64::MAX, i64::MAX, i64::MAX),
            (i64::MIN, i64::MIN, i64::MIN),
        ] {
            assert_eq!(
                graph.resolve(&[None, Some(high), Some(low)]),
                Some(vec![(1, high), (0, chosen), (2, low)])
            );
        }
        assert_eq!(graph.resolve(&[None, Some(1), Some(2)]), None);
        assert_eq!(graph.resolve(&[Some(2), Some(1), None]), None);
        graph.link(2, 1);
        assert_eq!(graph.resolve(&[None; 3]), None);
        assert_eq!(graph.visit(0..3), None);
    }

    #[test]
    fn priorities_restore_seed_order_among_unrelated_equal_items() {
        let mut graph = Graph::new(4);
        graph.link(1, 3);
        graph.link(2, 3);
        assert_eq!(
            graph.resolve(&[None, None, None, Some(100)]),
            Some(vec![(1, 100), (2, 100), (3, 100), (0, 0)])
        );
    }

    #[test]
    fn long_reverse_chains_do_not_recurse() {
        let n = 20_000;
        let mut graph = Graph::new(n);
        for i in 1..n {
            graph.link(i, i - 1);
        }
        let mut priorities = vec![None; n];
        priorities[n - 1] = Some(-2);
        let ordered = graph.resolve(&priorities).unwrap();
        assert!(ordered.iter().copied().eq((0..n).rev().map(|i| (i, -2))));
    }
}
