//! A circular service becomes visible when its final wither returns.
//! The container must evict it if any later setup step throws.
use super::{constructor_arguments::Arguments, service_setup};

// Binding doExport for a service ID does not bind every service lookup site.
pub(super) const SLOT: i64 = 128;

pub(super) struct Publication<'a> {
    index: usize,
    id: &'a [u8],
    public: bool,
}

impl<'a> Publication<'a> {
    pub(super) fn plan(
        mut withers: impl ExactSizeIterator<Item = bool> + DoubleEndedIterator,
        id: &'a [u8],
        public: bool,
    ) -> Option<Self> {
        let index = withers.rposition(|wither| wither)?;
        Some(Self { index, id, public })
    }

    pub(super) fn at(&self, index: usize) -> bool {
        self.index == index
    }

    pub(super) fn method(&self, out: &mut Arguments, name: &[u8]) -> Option<()> {
        if self.id.len() > 4096 || memchr::memchr2(0, b'\n', self.id).is_some() {
            return None;
        }
        out.sites |= SLOT | service_setup::METHOD;
        out.raw(if self.public {
            b"        $container->services["
        } else {
            b"        $container->privates["
        })?;
        out.quoted(self.id)?;
        out.raw(b"] = $instance = ")?;
        service_setup::receiver(out, b"instance")?;
        out.raw(name)?;
        out.raw(b"(")
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn publish_only_the_last_replacement() {
        let plan = Publication::plan([true, false, true, false].into_iter(), b"a", true).unwrap();
        assert_eq!((0..4).filter(|&i| plan.at(i)).collect::<Vec<_>>(), [2]);
        let mut out = Arguments::default();
        plan.method(&mut out, b"withId").unwrap();
        assert_eq!(
            out.bytes,
            b"        $container->services['a'] = $instance = $instance->withId("
        );
        assert_eq!(out.sites, SLOT | service_setup::METHOD);
    }

    #[test]
    fn setters_alone_do_not_publish() {
        assert!(Publication::plan([false; 5].into_iter(), b"a", true).is_none());
        assert!(Publication::plan(std::iter::empty(), b"a", false).is_none());
    }

    #[test]
    fn private_slot_uses_php_string_escaping() {
        let plan = Publication::plan([true].into_iter(), b"it's\\here", false).unwrap();
        let mut out = Arguments::default();
        plan.method(&mut out, b"with\xff").unwrap();
        assert_eq!(
            out.bytes,
            b"        $container->privates['it\\'s\\\\here'] = $instance = $instance->with\xff("
        );
    }

    #[test]
    fn delegate_non_literal_slots_before_writing() {
        for id in [b"a\0b".as_slice(), b"a\nb", &[b'a'; 4097]] {
            let plan = Publication::plan([true].into_iter(), id, true).unwrap();
            let mut out = Arguments::default();
            assert!(plan.method(&mut out, b"run").is_none());
            assert!(out.bytes.is_empty());
        }
    }
}

#[cfg(test)]
mod binding_tests {
    use super::*;
    #[test]
    fn validation_only_does_not_allocate_a_receiver() {
        let plan = Publication::plan([true].into_iter(), b"a'b\\c", true).unwrap();
        let mut check = Arguments::with_bindings(0);
        plan.method(&mut check, b"withTitle").unwrap();
        assert_eq!(check.missing(), SLOT | service_setup::METHOD);
        assert_eq!(check.bytes.capacity(), 0);
    }
}
