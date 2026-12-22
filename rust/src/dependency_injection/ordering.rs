//! A priority belongs to one compiler phase. Entries in a bucket keep
//! their registration order, including repeated instances of a pass.

#[derive(Clone, Copy, Debug)]
#[repr(C)]
pub(super) struct Group<T> {
    pub(super) priority: i64,
    pub(super) entries: T,
}

/// Sort only the current phase. Comparing in reverse avoids negating i64::MIN.
pub(super) fn order<T>(phase: &mut [Group<T>]) {
    if phase
        .windows(2)
        .any(|pair| pair[0].priority < pair[1].priority)
    {
        phase.sort_by_key(|group| std::cmp::Reverse(group.priority));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn schedule(phases: &mut [&mut [Group<&[u8]>]]) -> Vec<u8> {
        let mut output = vec![0];
        for phase in phases {
            order(phase);
            for group in phase.iter() {
                output.extend_from_slice(group.entries);
            }
        }
        output
    }

    fn group(priority: i64, entries: &[u8]) -> Group<&[u8]> {
        Group { priority, entries }
    }

    #[test]
    fn phases_do_not_compete_for_priority() {
        assert_eq!(
            schedule(&mut [
                &mut [group(i64::MIN, &[2]), group(-1, &[1])],
                &mut [],
                &mut [group(i64::MAX, &[3])],
            ]),
            [0, 1, 2, 3]
        );
    }

    #[test]
    fn ties_and_duplicates_keep_registration_order() {
        assert_eq!(
            schedule(&mut [&mut [group(0, &[2, 3, 2]), group(0, &[4]), group(1, &[1]),]]),
            [0, 1, 2, 3, 2, 4]
        );
    }

    #[test]
    fn empty_phases_leave_the_merge_pass() {
        assert_eq!(schedule(&mut [&mut [], &mut [group(2, &[])]]), [0]);
    }

    #[test]
    fn handles_the_full_signed_range() {
        let mut phase = [group(0, &[2]), group(i64::MIN, &[3]), group(i64::MAX, &[1])];
        assert_eq!(schedule(&mut [&mut phase]), [0, 1, 2, 3]);
        assert_eq!(schedule(&mut [&mut phase]), [0, 1, 2, 3]);
    }

    #[test]
    fn long_runs_are_stable() {
        let mut phase: Vec<_> = (0..512)
            .map(|n| Group {
                priority: n % 13,
                entries: n,
            })
            .collect();
        order(&mut phase);
        assert!(
            phase
                .windows(2)
                .all(|pair| pair[0].priority > pair[1].priority
                    || (pair[0].priority == pair[1].priority && pair[0].entries < pair[1].entries))
        );
    }
}
