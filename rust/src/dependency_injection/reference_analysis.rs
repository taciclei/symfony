//! Plan dependency edges in AnalyzeServiceReferencesPass order. Each nested
//! definition inherits the enclosing construction phase, while laziness
//! applies only to the argument list of a deferred callable.

#[derive(Default, Clone, Copy, Debug, PartialEq, Eq)]
pub(super) struct Scope {
    constructor: bool,
    factory: bool,
    lazy: bool,
    multi: bool,
}

#[repr(C)]
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) struct Flags {
    pub lazy: bool,
    pub weak: bool,
    pub constructor: bool,
    pub multi: bool,
}

/// Most consumers depend on one other service. Keep that edge inline and
/// move it into the ordered buffer only when the second one arrives.
pub(super) enum Batch<T> {
    Inline(Option<T>),
    Many(Vec<T>),
}

impl<T> Batch<T> {
    pub fn push(&mut self, item: T) {
        match self {
            Self::Inline(first @ None) => *first = Some(item),
            Self::Inline(first) => {
                let mut entries = Vec::with_capacity(4);
                entries.extend(first.take());
                entries.push(item);
                *self = Self::Many(entries);
            }
            Self::Many(entries) => entries.push(item),
        }
    }

    pub fn as_slice(&self) -> &[T] {
        match self {
            Self::Inline(first) => first.as_slice(),
            Self::Many(entries) => entries,
        }
    }
}

#[repr(C)]
pub(super) struct Edge<'a, T> {
    pub id: &'a T,
    pub definition: &'a T,
    pub reference: &'a T,
    pub flags: Flags,
}

/// Nodes belong to the live graph. A handle must survive insertions into
/// its index, including growth between the source and the last destination.
pub(super) trait Graph<T> {
    type Node: Copy;

    fn accepts(&self, id: &T, value: &T) -> bool;
    fn node(&mut self, id: &T, value: &T) -> Self::Node;
    fn append(&mut self, source: Self::Node, target: Self::Node, edge: &Edge<'_, T>);
}

/// Reject a conflict before publishing even the source. A PHP replacement
/// can drop the last reference to a value or run an overridden method.
/// All destinations were resolved against the same definition snapshot.
pub(super) fn connect<T>(
    graph: &mut impl Graph<T>,
    id: &T,
    root: &T,
    edges: &[Edge<'_, T>],
) -> bool {
    if edges.is_empty() {
        return true;
    }
    if !graph.accepts(id, root) || !edges.iter().all(|e| graph.accepts(e.id, e.definition)) {
        return false;
    }
    let source = graph.node(id, root);
    for edge in edges {
        let target = graph.node(edge.id, edge.definition);
        graph.append(source, target, edge);
    }
    true
}

pub(super) struct Definition<'a, T> {
    pub factory: &'a T,
    pub arguments: &'a T,
    pub properties: &'a T,
    pub calls: &'a [T],
    pub configurator: &'a T,
    pub deferred: bool,
}

impl Scope {
    pub fn argument(self, iterator: bool) -> Self {
        Self {
            lazy: !iterator || !self.factory,
            multi: self.multi || iterator,
            ..self
        }
    }

    pub fn flags(self, behavior: i64, proxy: bool) -> Flags {
        Flags {
            lazy: self.lazy || proxy,
            weak: behavior == 4, // IGNORE_ON_UNINITIALIZED_REFERENCE
            constructor: self.constructor,
            multi: self.multi,
        }
    }

    pub fn visit<'a, T>(
        self,
        definition: Definition<'a, T>,
        root: bool,
        constructor_only: bool,
        mut wither: impl FnMut(&T) -> Option<bool>,
        mut visit: impl FnMut(&'a T, Self) -> Option<()>,
    ) -> Option<()> {
        let outer = Self {
            lazy: false,
            ..self
        };
        let init = Self {
            constructor: self.constructor || root,
            ..outer
        };
        visit(
            definition.factory,
            Self {
                factory: true,
                ..init
            },
        )?;
        visit(
            definition.arguments,
            Self {
                lazy: definition.deferred,
                ..init
            },
        )?;

        // A wither replaces the instance. All preceding calls and property
        // writes participate in the construction of the final instance.
        let mut split = 0;
        for (index, call) in definition.calls.iter().enumerate() {
            if wither(call)? {
                split = index + 1;
            }
        }
        if split > 0 || !constructor_only {
            visit(definition.properties, if split > 0 { init } else { outer })?;
        }
        for call in &definition.calls[..split] {
            visit(call, init)?;
        }
        if !constructor_only {
            for call in &definition.calls[split..] {
                visit(call, outer)?;
            }
            visit(definition.configurator, outer)?;
        }
        Some(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn an_inline_edge_keeps_its_position_after_growth() {
        let mut batch = Batch::Inline(None);
        assert!(batch.as_slice().is_empty());
        for n in 0..64 {
            batch.push(n);
            assert_eq!(batch.as_slice(), (0..=n).collect::<Vec<_>>());
        }
    }

    #[derive(Default)]
    struct Connections {
        nodes: Vec<(u8, u8)>,
        links: Vec<(usize, usize, u8, Flags)>,
    }

    impl Graph<u8> for Connections {
        type Node = usize;

        fn accepts(&self, id: &u8, value: &u8) -> bool {
            self.nodes.iter().all(|(key, v)| key != id || v == value)
        }

        fn node(&mut self, id: &u8, value: &u8) -> usize {
            if let Some(index) = self.nodes.iter().position(|(key, _)| key == id) {
                return index;
            }
            self.nodes.push((*id, *value));
            self.nodes.len() - 1
        }

        fn append(&mut self, source: usize, target: usize, edge: &Edge<'_, u8>) {
            self.links
                .push((source, target, *edge.reference, edge.flags));
        }
    }

    fn link(id: &'static u8, value: &'static u8, reference: &'static u8) -> Edge<'static, u8> {
        Edge {
            id,
            definition: value,
            reference,
            flags: Scope::default()
                .argument(true)
                .flags(i64::from(*reference), false),
        }
    }

    #[test]
    fn duplicate_and_self_edges_share_nodes_but_keep_independent_flags() {
        let mut graph = Connections::default();
        let edges = [link(&7, &8, &1), link(&0, &2, &3), link(&7, &8, &4)];
        assert!(connect(&mut graph, &0, &2, &edges));
        assert_eq!(graph.nodes, [(0, 2), (7, 8)]);
        assert_eq!(
            graph.links,
            [
                (0, 1, 1, edges[0].flags),
                (0, 0, 3, edges[1].flags),
                (0, 1, 4, edges[2].flags)
            ]
        );
        assert!(graph.links[2].3.weak);
        assert!(!graph.links[0].3.weak);
    }

    #[test]
    fn a_late_conflict_leaves_the_whole_root_to_php() {
        let mut graph = Connections::default();
        graph.node(&4, &8);
        let edges = [link(&1, &2, &1), link(&4, &9, &1)];
        assert!(!connect(&mut graph, &0, &2, &edges));
        assert!(!connect(&mut graph, &4, &0, &edges[..1]));
        assert_eq!(graph.nodes, [(4, 8)]);
        assert!(graph.links.is_empty());
    }

    #[test]
    fn no_resolved_destinations_means_no_source() {
        let mut graph = Connections::default();
        assert!(connect(&mut graph, &0, &2, &[]));
        assert!(graph.nodes.is_empty());
    }

    fn fields() -> Definition<'static, u8> {
        Definition {
            factory: &0,
            arguments: &1,
            properties: &2,
            calls: &[3, 4, 5, 6],
            configurator: &7,
            deferred: true,
        }
    }

    #[test]
    fn last_wither_splits_the_ordered_calls() {
        for only in [false, true] {
            for mask in 0..16 {
                let mut order = Vec::new();
                let mut last = 0;
                for i in 3..=6 {
                    if mask & (1 << (i - 3)) != 0 {
                        last = i;
                    }
                }
                let end = if only { last.max(1) } else { 7 };
                Scope::default()
                    .visit(
                        fields(),
                        true,
                        only,
                        |&i| Some(mask & (1 << (i - 3)) != 0),
                        |&i, scope| {
                            assert_eq!(scope.factory, i == 0);
                            assert_eq!(scope.lazy, i == 1);
                            assert_eq!(scope.constructor, i <= last.max(1));
                            order.push(i);
                            Some(())
                        },
                    )
                    .unwrap();
                assert_eq!(order, (0..=end).collect::<Vec<_>>());
            }
        }
    }

    #[test]
    fn iterators_in_factories_are_eager_and_keep_multiplicity() {
        let factory = Scope {
            factory: true,
            ..Scope::default()
        };
        let iter = factory.argument(true);
        assert_eq!(
            iter.flags(4, false),
            Flags {
                lazy: false,
                weak: true,
                constructor: false,
                multi: true
            }
        );
        assert!(iter.argument(false).flags(1, false).lazy);
        assert!(iter.argument(false).flags(1, false).multi);
        assert!(iter.flags(1, true).lazy);
        assert!(!iter.flags(3, true).weak);
        assert!(Scope::default().argument(true).flags(2, false).lazy);
    }

    #[test]
    fn inline_definitions_restore_enclosing_phase() {
        for constructor in [false, true] {
            let scope = Scope {
                constructor,
                factory: true,
                ..Scope::default()
            }
            .argument(false);
            scope
                .visit(
                    fields(),
                    false,
                    false,
                    |_| Some(false),
                    |&i, part| {
                        assert_eq!(part.constructor, constructor);
                        assert_eq!(part.lazy, i == 1);
                        assert!(part.factory);
                        Some(())
                    },
                )
                .unwrap();
        }
    }

    #[test]
    fn unsupported_fields_stop_the_plan() {
        let mut count = 0;
        let result = Scope::default().visit(
            fields(),
            true,
            false,
            |_| None,
            |_, _| {
                count += 1;
                Some(())
            },
        );
        assert_eq!(result, None);
        assert_eq!(count, 2);
    }
}
