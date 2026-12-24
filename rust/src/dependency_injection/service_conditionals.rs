//! A setter or iterator entry can depend on both service availability and
//! prior initialization. PHP tests initialization first, in encounter order.
use super::container_maps::quoted;

pub(super) const INITIALIZED: i64 = 1;
pub(super) const AVAILABLE: i64 = 2;
pub(super) const EXPORT: i64 = 4;

#[derive(Default)]
pub(super) struct Conditions<'a> {
    initialized: Vec<(&'a [u8], bool)>,
    available: Vec<&'a [u8]>,
    missing: bool,
    visits: usize,
}

impl<'a> Conditions<'a> {
    pub(super) fn visit(&mut self, depth: u8) -> Option<()> {
        self.visits += 1;
        (self.visits <= 4096 && depth <= 32).then_some(())
    }

    pub(super) fn push(
        &mut self,
        id: &'a [u8],
        initialized: bool,
        public: Option<bool>,
    ) -> Option<()> {
        if self.missing {
            return Some(());
        }
        if id.len() > 4096 || id.contains(&b'\n') || id.contains(&0) {
            return None;
        }
        if initialized {
            let Some(public) = public else {
                self.missing = true;
                return Some(());
            };
            if self.initialized.contains(&(id, public)) {
                return Some(());
            }
            self.initialized.push((id, public));
        } else {
            if public == Some(false) || self.available.contains(&id) {
                return Some(());
            }
            self.available.push(id);
        }
        // Keep the linear duplicate checks small even on adversarial input.
        if self.initialized.len() + self.available.len() > 64 {
            return None;
        }
        Some(())
    }

    pub(super) fn sites(&self, array: bool) -> i64 {
        let mut mask = if array { INITIALIZED } else { 0 };
        if !self.initialized.is_empty() {
            mask |= EXPORT;
        }
        if !self.missing {
            if array {
                mask |= AVAILABLE;
            }
            if !self.available.is_empty() {
                mask |= EXPORT;
            }
        }
        mask
    }

    pub(super) fn impossible(&self) -> bool {
        self.missing
    }

    pub(super) fn len(&self) -> u32 {
        (self.initialized.len() + self.available.len()) as u32
    }

    pub(super) fn emit(&self, mut push: impl FnMut(&[u8]) -> Option<()>) -> Option<()> {
        let mut out = Vec::new();
        for &(id, public) in &self.initialized {
            out.clear();
            out.try_reserve(id.len() * 2 + 48).ok()?;
            out.extend_from_slice(if public {
                b"isset($container->services["
            } else {
                b"isset($container->privates["
            });
            quoted(&mut out, id)?;
            out.extend_from_slice(b"])");
            push(&out)?;
        }
        for id in &self.available {
            out.clear();
            out.try_reserve(id.len() * 2 + 48).ok()?;
            out.extend_from_slice(b"$container->has(");
            quoted(&mut out, id)?;
            out.push(b')');
            push(&out)?;
        }
        Some(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn render(c: &Conditions<'_>) -> Vec<u8> {
        let mut out = Vec::new();
        c.emit(|text| {
            if !out.is_empty() {
                out.extend_from_slice(b" && ");
            }
            out.extend_from_slice(text);
            Some(())
        })
        .unwrap();
        out
    }

    #[test]
    fn groups_by_behavior_and_deduplicates_each_group() {
        let mut c = Conditions::default();
        for _ in 0..2 {
            c.push(b"shop", false, Some(true)).unwrap();
            c.push(b"shop", true, Some(true)).unwrap();
            c.push(b"stock", true, Some(false)).unwrap();
            c.push(b"s'ku", false, None).unwrap();
        }
        assert_eq!(c.sites(true), INITIALIZED | AVAILABLE | EXPORT);
        assert_eq!(render(&c),br"isset($container->services['shop']) && isset($container->privates['stock']) && $container->has('shop') && $container->has('s\'ku')");
    }

    #[test]
    fn a_missing_initialized_service_stops_before_availability() {
        let mut c = Conditions::default();
        c.push(b"sale", false, None).unwrap();
        c.push(b"stock", true, None).unwrap();
        assert_eq!(c.sites(true), INITIALIZED);
        assert!(c.impossible());
    }

    #[test]
    fn an_existing_private_definition_needs_no_availability_check() {
        let mut c = Conditions::default();
        c.push(b"hidden", false, Some(false)).unwrap();
        assert_eq!(c.sites(true), INITIALIZED | AVAILABLE);
        assert_eq!(render(&c), b"");
    }

    #[test]
    fn bounds_and_non_literal_ids_defer_to_php() {
        let mut c = Conditions::default();
        assert!(c.visit(33).is_none());
        assert!(c.push(&[b'a'; 4097], false, None).is_none());
        assert!(c.push(b"a\nb", true, Some(true)).is_none());
        let mut c = Conditions::default();
        for _ in 0..4096 {
            c.visit(1).unwrap();
        }
        assert!(c.visit(1).is_none());
    }
}
