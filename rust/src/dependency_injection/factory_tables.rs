//! Constructor tables share one definition scan and one name reservation order.
//! A cold service may appear before a hot one, but its name must be allocated
//! after every method and deprecated alias, including in a split container.

use super::{container_maps, factory_maps::FactoryMap, service_ids::Table};

const SYNTHETIC: &[u8] = b"        $this->syntheticIds = [\n";
const METHODS: &[u8] = b"        $this->methodMap = [\n";
const FILES: &[u8] = b"        $this->fileMap = [\n";
const END: &[u8] = b"        ];\n";

pub(super) fn render<'a, T>(
    definitions: impl Iterator<Item = Option<(T, &'a [u8], u8)>>,
    aliases: impl Iterator<Item = Option<(T, bool)>>,
    split: bool,
    mut append: impl FnMut(&mut Vec<u8>, T, bool) -> Option<()>,
) -> Option<Vec<u8>> {
    let mut synthetic = Vec::new();
    let mut methods = Vec::new();
    let mut files = Vec::new();
    let selection = if split {
        FactoryMap::Hot
    } else {
        FactoryMap::Inline
    };
    let mut method = |id| {
        if methods.is_empty() {
            methods.extend_from_slice(METHODS);
        }
        append(&mut methods, id, false)
    };
    for row in definitions {
        let (id, key, flags) = row?;
        if selection.selected(flags)? {
            method(id)?;
        } else if split && FactoryMap::Files.selected(flags)? {
            files.push(id);
        } else if Table::Synthetic.includes(flags & 3, key)? {
            if synthetic.is_empty() {
                synthetic.extend_from_slice(SYNTHETIC);
            }
            container_maps::flag(&mut synthetic, key, false)?;
        }
    }
    for row in aliases {
        let (id, deprecated) = row?;
        if deprecated {
            method(id)?;
        }
    }
    if !methods.is_empty() {
        methods.extend_from_slice(END);
    }
    // Usually there are no synthetic IDs. Reuse the method buffer directly.
    let mut code = if synthetic.is_empty() {
        methods
    } else {
        synthetic.extend_from_slice(END);
        synthetic.extend_from_slice(&methods);
        synthetic
    };
    if !files.is_empty() {
        code.extend_from_slice(FILES);
        for id in files {
            append(&mut code, id, true)?;
        }
        code.extend_from_slice(END);
    }
    Some(code)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn row(id: &'static str, flags: u8) -> (&'static str, &'static [u8], u8) {
        (id, id.as_bytes(), flags)
    }

    #[test]
    fn split_reserves_aliases_before_files_and_keeps_insertion_order() {
        let defs = [
            row("cold", 2),
            row("hot", 6),
            row("old", 14),
            row("private", 0),
            row("external", 3),
        ];
        let aliases = [("visible", false), ("alias", true)];
        let mut order = Vec::new();
        let actual = render(
            defs.into_iter().map(Some),
            aliases.into_iter().map(Some),
            true,
            |out, id, file| {
                order.push((id, file));
                container_maps::append(out, id.as_bytes(), b"getItemService")
            },
        )
        .unwrap();
        assert_eq!(
            order,
            [
                ("hot", false),
                ("alias", false),
                ("cold", true),
                ("old", true)
            ]
        );
        assert_eq!(actual,concat!(
            "        $this->syntheticIds = [\n            'external' => true,\n        ];\n",
            "        $this->methodMap = [\n            'hot' => 'getItemService',\n            'alias' => 'getItemService',\n        ];\n",
            "        $this->fileMap = [\n            'cold' => 'getItemService',\n            'old' => 'getItemService',\n        ];\n",
        ).as_bytes());
    }

    #[test]
    fn inline_ignores_hot_tags_and_omits_empty_tables() {
        let defs = [
            row("service_container", 3),
            row("private", 0),
            row("first", 2),
            row("second", 6),
        ];
        let actual = render(
            defs.into_iter().map(Some),
            std::iter::empty(),
            false,
            |out, id, file| {
                assert!(!file);
                out.extend_from_slice(id.as_bytes());
                Some(())
            },
        )
        .unwrap();
        assert_eq!(
            actual,
            b"        $this->methodMap = [\nfirstsecond        ];\n"
        );
        assert_eq!(
            render(
                [Some(row("service_container", 3))].into_iter(),
                std::iter::empty(),
                true,
                |_, _, _| None
            ),
            Some(vec![])
        );
    }

    #[test]
    fn late_failure_discards_all_sections() {
        let defs = [Some(row("a", 2)), Some(row("b", 6))];
        assert_eq!(
            render(defs.into_iter(), [None].into_iter(), true, |_, _, _| Some(
                ()
            )),
            None
        );
        assert_eq!(
            render(defs.into_iter(), std::iter::empty(), true, |_, _, file| {
                (!file).then_some(())
            }),
            None
        );
        assert_eq!(
            render(
                [Some(row("custom", 255))].into_iter(),
                std::iter::empty(),
                true,
                |_, _, _| Some(())
            ),
            None
        );
    }
}
