//! Render an IteratorArgument as a rewindable generator. Count and iteration
//! must re-evaluate the same checks against the live container, independently.
use super::ArgumentTables;
use super::constructor_arguments::{Arguments, EXPORT, ID, TEXT};
use super::service_conditionals::{self, Conditions};
use crate::values::{Entry, builtin_function, visit};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::ops::Range;

const ROWS: i64 = 256;
const GUARDED: i64 = 512;
const INITIALIZED: i64 = 1024;
const AVAILABLE: i64 = 2048;
const LIMIT: usize = 1 << 20;

fn builtins(sites: i64) -> bool {
    super::argument_builtins(sites)
        && (sites & ROWS == 0
            || (builtin_function(
                r"symfony\component\dependencyinjection\dumper\explode",
                "explode",
            ) && builtin_function(
                r"symfony\component\dependencyinjection\dumper\implode",
                "implode",
            ) && builtin_function(
                r"symfony\component\dependencyinjection\dumper\sprintf",
                "sprintf",
            )))
        && (sites & GUARDED == 0 || super::block_builtins())
        && (sites & (INITIALIZED | AVAILABLE) == 0
            || builtin_function(
                r"symfony\component\dependencyinjection\array_values",
                "array_values",
            ))
}

struct Generator {
    code: Arguments,
    fixed: usize,
    guards: Vec<Range<usize>>,
}

impl Generator {
    fn new(count: usize) -> Option<Self> {
        let mut code = Arguments::default();
        code.bytes.try_reserve(96 + count * 80).ok()?;
        code.sites = ROWS;
        code.raw(b"new RewindableGenerator(function () use ($container) {")?;
        Some(Self {
            code,
            fixed: 0,
            guards: Vec::new(),
        })
    }

    fn begin(&mut self, checks: &Conditions<'_>, array: bool) -> Option<bool> {
        let sites = checks.sites(array);
        let out = &mut self.code;
        if sites & service_conditionals::INITIALIZED != 0 {
            out.sites |= INITIALIZED;
        }
        if sites & service_conditionals::AVAILABLE != 0 {
            out.sites |= AVAILABLE;
        }
        if sites & service_conditionals::EXPORT != 0 {
            out.sites |= EXPORT | ID;
        }
        if !checks.impossible() && checks.len() == 0 {
            self.fixed += 1;
            out.raw(b"\n            yield ")?;
            return Some(false);
        }
        out.sites |= GUARDED;
        out.raw(b"\n            if (")?;
        let start = out.bytes.len();
        if checks.impossible() {
            out.raw(b"false")?;
        } else {
            checks.emit(|part| {
                if out.bytes.len() != start {
                    out.raw(b" && ")?;
                }
                out.raw(part)
            })?;
        }
        self.guards.push(start..out.bytes.len());
        out.raw(b") {\n                yield ")?;
        Some(true)
    }

    fn row(
        &mut self,
        tables: &ArgumentTables<'_>,
        exports: &mut Zval,
        row: Entry<'_>,
    ) -> Option<()> {
        let value = row.value;
        let mut checks = Conditions::default();
        tables.calls.condition(value, &mut checks, 0)?;
        let guarded = self.begin(&checks, value.is_array())?;
        let out = &mut self.code;
        let start = out.bytes.len();
        if let Some(key) = row.key {
            out.sites |= TEXT;
            tables.export_into(
                exports,
                &mut out.sites,
                &mut out.bytes,
                key.as_bytes(),
                true,
            )?;
        } else {
            out.integer(row.index as i64)?;
        }
        out.raw(b" => ")?;
        if let Some(text) = value.zend_str() {
            out.visit(0)?;
            out.sites |= TEXT;
            tables.export_into(
                exports,
                &mut out.sites,
                &mut out.bytes,
                text.as_bytes(),
                true,
            )?;
        } else if value.is_object() {
            out.visit(0)?;
            let mut mode = 0;
            let mut typed = false;
            // SAFETY: The live iterator owns this exact reference, already
            // validated by the conditional scan. No PHP callback can run.
            let id =
                unsafe { super::symfony_zend_reference_id(value, &mut mode, &mut typed).as_ref()? };
            tables.reference_argument::<false>(mode, id, out, Some(exports))?;
        } else {
            tables.argument::<false>(value, out, 0)?;
        }
        // Keep PHP's per-line indentation for multiline expressions.
        if out.bytes[start..].contains(&b'\n') {
            return None;
        }
        out.raw(if guarded { b";\n            }" } else { b";" })?;
        (out.bytes.len() <= LIMIT).then_some(())
    }

    fn finish(mut self) -> Option<Vec<u8>> {
        let out = &mut self.code;
        out.raw(b"\n        }, ")?;
        if !self.guards.is_empty() {
            out.raw(b"fn () => ")?;
        }
        out.raw(itoa::Buffer::new().format(self.fixed).as_bytes())?;
        // Reuse exactly the bytes of each guard without a second scan of the
        // references. Only the generated PHP evaluates the predicates.
        for guard in self.guards {
            out.raw(b" + (int) (")?;
            if out.bytes.len() + guard.len() >= LIMIT {
                return None;
            }
            out.bytes.extend_from_within(guard);
            out.raw(b")")?;
        }
        out.raw(b")")?;
        (self.code.bytes.len() <= LIMIT).then_some(self.code.bytes)
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_iterator_dump(
    out: &mut Zval,
    tables: &ArgumentTables<'_>,
    values: &ZendHashTable,
    exports: &mut Zval,
    bound: i64,
) {
    let Some(mut generator) = Generator::new(values.nNumOfElements as usize) else {
        return;
    };
    if !visit(values, |row| generator.row(tables, exports, row).is_some()) {
        return;
    }
    let sites = generator.code.sites;
    // SAFETY: This only inspects the request's PCRE settings.
    if sites & TEXT != 0 && !unsafe { super::symfony_zend_pcre_defaults() } {
        return;
    }
    let missing = sites & !bound;
    if missing != 0 {
        if builtins(missing) {
            out.set_long(missing);
        }
    } else if let Some(code) = generator.finish() {
        out.set_zend_string(ZendStr::new(&code, false));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn unconditional_rows_use_a_constant_count() {
        let mut g = Generator::new(1).unwrap();
        assert!(!g.begin(&Conditions::default(), false).unwrap());
        g.code.raw(b"0 => NULL;").unwrap();
        assert_eq!(g.finish().unwrap(), b"new RewindableGenerator(function () use ($container) {\n            yield 0 => NULL;\n        }, 1)");
    }

    #[test]
    fn repeated_checks_and_impossible_rows_keep_their_positions() {
        let mut g = Generator::new(3).unwrap();
        let mut checks = Conditions::default();
        checks.push(b"x", false, None).unwrap();
        checks.push(b"y", true, Some(false)).unwrap();
        for _ in 0..2 {
            assert!(g.begin(&checks, true).unwrap());
            g.code.raw(b"0 => [];\n            }").unwrap();
        }
        checks.push(b"missing", true, None).unwrap();
        assert!(g.begin(&checks, true).unwrap());
        let php = g.finish().unwrap();
        let guard = "isset($container->privates['y']) && $container->has('x')";
        let count = format!("fn () => 0 + (int) ({guard}) + (int) ({guard}) + (int) (false))");
        assert!(php.ends_with(count.as_bytes()));
    }

    #[test]
    fn the_size_limit_includes_the_count_expression() {
        let mut g = Generator::new(1).unwrap();
        let mut checks = Conditions::default();
        checks.push(b"x", false, None).unwrap();
        g.begin(&checks, false).unwrap();
        g.code.bytes.resize(LIMIT - 44, b' ');
        assert!(g.finish().is_none());
    }
}
