//! Collect matching autoconfiguration rules in their registration order.
//! Positions belong to one immutable PHP array and never cross a call.

/// Avoid allocating for the common case of a handful of interfaces.
#[derive(Default)]
pub(super) struct Matches {
    local: [u32; 8],
    extra: Vec<u32>,
    used: usize,
}

impl Matches {
    pub(super) fn push(&mut self, position: u32) {
        if self.used < self.local.len() {
            self.local[self.used] = position;
        } else {
            if self.extra.is_empty() {
                self.extra.reserve(self.local.len() * 2);
                self.extra.extend_from_slice(&self.local);
            }
            self.extra.push(position);
        }
        self.used += 1;
    }

    /// A rule discovered under two names is applied once. Distinct rules for
    /// aliases of the same interface have different positions and both remain.
    pub(super) fn ordered(&mut self) -> &[u32] {
        let slots = if self.used <= self.local.len() {
            &mut self.local[..self.used]
        } else {
            &mut self.extra[..]
        };
        slots.sort_unstable();
        let mut count = 0;
        for i in 0..slots.len() {
            if count == 0 || slots[count - 1] != slots[i] {
                slots[count] = slots[i];
                count += 1;
            }
        }
        self.used = count;
        if count <= self.local.len() && !self.extra.is_empty() {
            self.local[..count].copy_from_slice(&self.extra[..count]);
            self.extra.clear();
        } else {
            self.extra.truncate(count);
        }
        if self.used <= self.local.len() {
            &self.local[..self.used]
        } else {
            &self.extra
        }
    }
}

/// PHP lowercases ASCII in type names and leaves all other bytes alone.
pub(super) struct Names {
    local: [u8; 192],
    extra: Vec<u8>,
}

impl Names {
    pub(super) fn new() -> Self {
        Self {
            local: [0; 192],
            extra: Vec::new(),
        }
    }

    pub(super) fn fold<'a>(&'a mut self, name: &'a [u8]) -> &'a [u8] {
        let Some(first) = name.iter().position(u8::is_ascii_uppercase) else {
            return name;
        };
        let buffer = if name.len() <= self.local.len() {
            &mut self.local[..name.len()]
        } else {
            self.extra.resize(name.len(), 0);
            &mut self.extra[..]
        };
        buffer[..first].copy_from_slice(&name[..first]);
        for (to, from) in buffer[first..].iter_mut().zip(&name[first..]) {
            *to = from.to_ascii_lowercase();
        }
        buffer
    }
}

/// Build the same ascending order as PHP's stable uasort(). The caller visits
/// it backwards, so later rules win ties. Leave the tags and their objects
/// with PHP and only sort the depth and original position.
pub(super) fn order_tags(ranks: &mut [u64], mut depth: impl FnMut(usize) -> Option<u32>) -> bool {
    for (index, rank) in ranks.iter_mut().enumerate() {
        let Some(level) = depth(index) else {
            return false;
        };
        let Ok(position) = u32::try_from(index) else {
            return false;
        };
        *rank = (u64::from(level) << 32) | u64::from(position);
    }
    ranks.sort_unstable();
    true
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn registration_order_survives_multiple_discovery_paths() {
        let mut matches = Matches::default();
        assert!(matches.ordered().is_empty());
        for id in [9, 3, 2, 6, 3, 2, 0, 7] {
            matches.push(id);
        }
        assert_eq!(matches.ordered(), [0, 2, 3, 6, 7, 9]);
    }

    #[test]
    fn duplicates_crossing_inline_capacity_are_removed() {
        let mut matches = Matches::default();
        for id in (0..64).rev() {
            matches.push(id % 4);
        }
        assert_eq!(matches.ordered(), [0, 1, 2, 3]);
        for id in 0..10 {
            matches.push(id);
        }
        assert_eq!(matches.ordered(), [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);
    }

    #[test]
    fn long_order_and_repeated_reads_agree_with_the_registration_map() {
        let mut matches = Matches::default();
        let mut expected = std::collections::BTreeSet::new();
        for id in (0..128).map(|i| (i * 31) % 71) {
            matches.push(id);
            expected.insert(id);
            if id % 5 == 0 {
                assert!(
                    matches
                        .ordered()
                        .iter()
                        .copied()
                        .eq(expected.iter().copied())
                );
            }
        }
        assert!(matches.ordered().iter().copied().eq(expected));
    }

    #[test]
    fn lowercase_names_are_borrowed() {
        let mut names = Names::new();
        let name = b"already\\lower\xff";
        assert_eq!(names.fold(name).as_ptr(), name.as_ptr());
        assert_eq!(names.fold(b"Vendor\\Name\xff\0AC"), b"vendor\\name\xff\0ac");
    }

    #[test]
    fn scratch_space_does_not_leak_a_previous_name() {
        let mut names = Names::new();
        for len in [0, 1, 191, 192, 193, 381, 205, 4] {
            let input = vec![b'R'; len];
            assert_eq!(names.fold(&input), vec![b'r'; len]);
        }
    }

    #[test]
    fn tags_follow_specificity_then_reverse_registration_order() {
        let mut ranks = [0; 6];
        let depths = [1, 2, 0, 1, 2, 2];
        assert!(order_tags(&mut ranks, |i| Some(depths[i])));
        let order: Vec<_> = ranks.iter().rev().map(|&r| r as u32).collect();
        assert_eq!(order, [5, 4, 1, 3, 0, 2]);
    }

    #[test]
    fn a_missing_type_stops_at_the_first_unavailable_depth() {
        let mut ranks = [0; 3];
        assert!(!order_tags(&mut ranks, |i| [Some(1), None][i]));
        assert!(order_tags(&mut [], |_| unreachable!()));
    }

    #[test]
    fn large_tag_groups_have_the_same_order_as_a_stable_sort() {
        let mut ranks = [0; 89];
        let depths = std::array::from_fn::<u32, 89, _>(|i| (i as u32 * 7) % 11);
        let mut expected: Vec<_> = (0..depths.len()).collect();
        expected.sort_by_key(|&i| depths[i]);
        assert!(order_tags(&mut ranks, |i| Some(depths[i])));
        assert!(ranks.iter().map(|&r| r as u32 as usize).eq(expected));
    }
}
