//! Depth-first traversal of Symfony's service reference graph.
//! A node is indexed by its position in the current graph, never by a
//! converted PHP string. A completed destination and an active path entry
//! are independent of the set of lazy destinations retained between passes.

pub(super) struct Node<'a, E> {
    pub edges: &'a [E],
    pub leaf: bool,
    pub deferred: bool,
}

#[derive(Clone, Copy)]
pub(super) struct Edge {
    pub target: usize,
    pub concrete: bool,
}

#[derive(Default, Debug)]
pub(super) struct Visit {
    pub checked: Vec<usize>,
    pub deferred: Vec<usize>,
    pub path: Vec<usize>,
    pub cycle: Option<usize>,
    pub searched: bool,
    pub popped: bool,
}

#[derive(Default, Clone, Copy)]
struct State {
    position: Option<usize>,
    checked: bool,
}

impl Visit {
    fn pop(&mut self, states: &mut [State]) {
        self.popped = true;
        // The PHP pass pops after a first deferred edge as well, even
        // though that branch never pushes the destination onto the path.
        if let Some(index) = self.path.pop() {
            states[index].position = None;
        }
    }
}

pub(super) fn walk<E>(
    nodes: &mut [Node<'_, E>],
    read: impl Fn(&E) -> Option<Edge>,
) -> Option<Visit> {
    // Keep short graphs on the stack. In particular, a deferred edge
    // does not need a stack of parents or a list of completed services.
    let mut local = [State::default(); 4];
    let mut large;
    let mut visit = Visit::default();
    let states = if nodes.len() <= local.len() {
        &mut local[..nodes.len()]
    } else {
        visit.checked.reserve_exact(nodes.len());
        large = vec![State::default(); nodes.len()];
        large.as_mut_slice()
    };
    let mut frames = Vec::new();
    for root in 0..nodes.len() {
        if let Some(last) = visit.path.pop() {
            states[last].position = None;
        }
        states[root].position = Some(0);
        visit.path.push(root);
        // Every destination reached from a completed node is already
        // checked or deferred. The final root still determines currentPath.
        if states[root].checked || nodes[root].edges.is_empty() {
            continue;
        }
        let (mut parent, mut next) = (root, 0);
        loop {
            let Some(raw) = nodes[parent].edges.get(next) else {
                let Some(resume) = frames.pop() else { break };
                states[parent].checked = true;
                visit.checked.push(parent);
                visit.pop(states);
                (parent, next) = resume;
                continue;
            };
            next += 1;
            let Edge { target, concrete } = read(raw)?;
            let state = states.get_mut(target)?;
            if state.checked {
                continue;
            }
            let node = &mut nodes[target];
            if node.deferred && (!node.leaf || !concrete) {
                continue;
            }
            if node.leaf && !concrete {
                node.deferred = true;
                visit.deferred.push(target);
                visit.pop(states);
                continue;
            }

            visit.searched = true;
            let previous = state.position.replace(visit.path.len());
            visit.path.push(target);
            if let Some(start) = previous {
                visit.cycle = Some(start);
                return Some(visit);
            }
            frames.push((parent, next));
            (parent, next) = (target, 0);
        }
    }
    Some(visit)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn edge(target: usize) -> Edge {
        Edge {
            target,
            concrete: true,
        }
    }

    fn lazy(target: usize) -> Edge {
        Edge {
            target,
            concrete: false,
        }
    }

    fn run(input: &[&[Edge]]) -> Visit {
        let mut nodes: Vec<_> = input
            .iter()
            .copied()
            .map(|edges| Node {
                edges,
                leaf: true,
                deferred: false,
            })
            .collect();
        walk(&mut nodes, |edge| Some(*edge)).unwrap()
    }

    #[test]
    fn reports_first_cycle_without_the_initial_prefix() {
        let visit = run(&[&[edge(1), edge(0)], &[edge(2)], &[edge(1)]]);
        assert_eq!(visit.path, [0, 1, 2, 1]);
        assert_eq!(visit.cycle, Some(1));
        assert!(visit.searched && !visit.popped);
    }

    #[test]
    fn postorder_excludes_roots_and_finishes_shared_nodes_once() {
        let visit = run(&[&[edge(1), edge(2)], &[edge(3)], &[edge(3)], &[]]);
        assert_eq!(visit.checked, [3, 1, 2]);
        assert_eq!(visit.path, [3]);
        assert_eq!(visit.cycle, None);
    }

    #[test]
    fn first_deferral_pops_the_path_and_concrete_edges_revisit_it() {
        let visit = run(&[&[lazy(1), lazy(1), edge(1)], &[edge(1)]]);
        assert_eq!(visit.deferred, [1]);
        assert_eq!(visit.path, [1, 1]);
        assert_eq!(visit.cycle, Some(0));
        assert!(visit.searched && visit.popped);
    }

    #[test]
    fn no_value_follows_a_weak_edge_unless_already_deferred() {
        let edges = [lazy(0)];
        let mut nodes = [Node {
            edges: &edges,
            leaf: false,
            deferred: false,
        }];
        let first = walk(&mut nodes, |edge| Some(*edge)).unwrap();
        assert_eq!(first.cycle, Some(0));
        nodes[0].deferred = true;
        let second = walk(&mut nodes, |edge| Some(*edge)).unwrap();
        assert!(!second.searched && !second.popped);
        assert_eq!(second.cycle, None);
    }

    #[test]
    fn unexpected_destinations_or_custom_getters_abort_the_plan() {
        let edges = [edge(1)];
        let mut nodes = [Node {
            edges: &edges,
            leaf: true,
            deferred: false,
        }];
        assert!(walk(&mut nodes, |edge| Some(*edge)).is_none());
        assert!(walk(&mut nodes, |_| None).is_none());
    }

    #[test]
    fn deep_path_needs_no_recursive_calls() {
        let edges: Vec<_> = (1..=32768).map(edge).collect();
        let mut nodes: Vec<_> = edges
            .iter()
            .map(|e| Node {
                edges: std::slice::from_ref(e),
                leaf: true,
                deferred: false,
            })
            .collect();
        nodes.push(Node {
            edges: &[],
            leaf: true,
            deferred: false,
        });
        let visit = walk(&mut nodes, |edge| Some(*edge)).unwrap();
        assert_eq!(visit.checked.len(), edges.len());
        assert_eq!(visit.path, [edges.len()]);
    }
}
