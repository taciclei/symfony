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
