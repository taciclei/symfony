//! Keep the first and last file registration in each run of framework
//! passes. The first fixes resource order and the last refreshes metadata.
//! A pass outside the component starts a new run on both sides.

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Pass {
    External,
    Ordinary,
    Recursive,
}

const INTERFACE: u8 = 1;
const PARENT: u8 = 2;

pub(super) fn classify(class: &str, parent: Option<&str>) -> Pass {
    let Some(short) = class.strip_prefix(r"Symfony\Component\DependencyInjection\Compiler\") else {
        return Pass::External;
    };
    if short.contains('\\') || !short.ends_with("Pass") {
        return Pass::External;
    }
    match parent {
        None => Pass::Ordinary,
        Some(r"Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass") => {
            Pass::Recursive
        }
        _ => Pass::External,
    }
}

/// A previous visit is only redundant once a later one is known to exist.
#[derive(Default)]
struct Visits {
    first: Option<usize>,
    last: Option<usize>,
}

impl Visits {
    fn record(&mut self, index: usize, output: &mut [u8], bit: u8) {
        if let Some(previous) = self.last.replace(index)
            && self.first != Some(previous)
        {
            output[previous] |= bit;
        }
        self.first.get_or_insert(index);
    }
}

pub(super) fn plan(passes: impl Iterator<Item = Option<Pass>>) -> Option<Vec<u8>> {
    let mut interfaces = Visits::default();
    let mut parents = Visits::default();
    let mut masks = Vec::new();
    for pass in passes {
        let index = masks.len();
        masks.push(0);
        let pass = pass?;
        if pass == Pass::External {
            interfaces = Visits::default();
            parents = Visits::default();
            continue;
        }
        interfaces.record(index, &mut masks, INTERFACE);
        if pass == Pass::Recursive {
            parents.record(index, &mut masks, PARENT);
        }
    }
    Some(masks)
}

#[cfg(test)]
mod tests {
    use super::Pass::{External, Ordinary, Recursive};
    use super::*;

    #[test]
    fn keeps_the_first_and_last_of_each_type_independently() {
        let passes = [
            Ordinary, Recursive, Ordinary, Recursive, Recursive, Ordinary,
        ];
        assert_eq!(
            plan(passes.into_iter().map(Some)),
            Some(vec![0, 1, 1, 3, 1, 0])
        );
        assert_eq!(plan([Some(Ordinary), None].into_iter()), None);
    }

    #[test]
    fn checks_every_short_sequence_including_application_passes() {
        for len in 0..=7 {
            for mut code in 0..3_usize.pow(len) {
                let passes: Vec<_> = (0..len)
                    .map(|_| {
                        let pass = [Ordinary, Recursive, External][code % 3];
                        code /= 3;
                        pass
                    })
                    .collect();
                let masks = plan(passes.iter().copied().map(Some)).unwrap();
                for (i, &p) in passes.iter().enumerate() {
                    let mut expected = 0;
                    if p != External {
                        let mut left = passes[..i].iter().rev().take_while(|&&v| v != External);
                        let mut right = passes[i + 1..].iter().take_while(|&&v| v != External);
                        if left.clone().next().is_some() && right.clone().next().is_some() {
                            expected |= INTERFACE;
                        }
                        if p == Recursive
                            && left.any(|&v| v == Recursive)
                            && right.any(|&v| v == Recursive)
                        {
                            expected |= PARENT;
                        }
                    }
                    assert_eq!(masks[i], expected, "{passes:?} index {i}");
                }
            }
        }
    }

    #[test]
    fn custom_names_and_custom_parents_break_runs() {
        let name = r"Symfony\Component\DependencyInjection\Compiler\CheckDefinitionValidityPass";
        assert_eq!(classify(name, None), Ordinary);
        assert_eq!(classify(name, Some("Custom")), External);
        assert_eq!(classify("App\\CustomPass", None), External);
        assert_eq!(
            classify(
                r"Symfony\Component\DependencyInjection\Compiler\Nested\CustomPass",
                None
            ),
            External
        );
    }
}
