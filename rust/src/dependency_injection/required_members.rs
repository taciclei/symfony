//! Selection of #[Required] members in declaration order.
//! A prototype contributes the attribute, never a second call. The visible
//! method is still looked up in PHP, where the attribute is constructed.

pub(super) enum Member<T> {
    Absent,
    Required,
    Prototype(T),
}

/// Following an unusually long chain is left to reflection. Each caller
/// owns its walk and retains no pointers between PHP calls.
pub(super) fn select<T>(
    slots: u32,
    mut read: impl FnMut(u32) -> Option<Member<T>>,
    mut parent: impl FnMut(T) -> Option<Member<T>>,
) -> Option<Vec<u32>> {
    let mut selected = Vec::new();
    let mut budget = 65_536_u32.checked_sub(slots)?;
    for slot in 0..slots {
        let mut member = read(slot)?;
        loop {
            match member {
                Member::Absent => break,
                Member::Required => {
                    selected.push(slot);
                    break;
                }
                Member::Prototype(next) => {
                    budget = budget.checked_sub(1)?;
                    member = parent(next)?;
                }
            }
        }
    }
    Some(selected)
}

#[cfg(test)]
mod tests {
    use super::{Member::*, select};

    #[test]
    fn prototyped_and_declared_members_keep_visible_order() {
        let slots = [0, 1, 2, 3, 4];
        let result = select(
            slots.len() as u32,
            |slot| match slot {
                0 | 3 => Some(Absent),
                1 => Some(Prototype(2)),
                _ => Some(Required),
            },
            |id| Some(if id == 0 { Required } else { Prototype(id - 1) }),
        );
        assert_eq!(result, Some(vec![1, 2, 4]));
    }

    #[test]
    fn missing_metadata_discards_prior_matches() {
        assert_eq!(
            select(
                2,
                |i| (i == 0).then_some(Required::<()>),
                |_| unreachable!()
            ),
            None
        );
        assert_eq!(select(1, |_| Some(Prototype(())), |_| None), None);
    }

    #[test]
    fn prototype_without_attribute_is_not_selected() {
        assert_eq!(
            select(1, |_| Some(Prototype(())), |_| Some(Absent)),
            Some(vec![])
        );
    }

    #[test]
    fn cycles_and_oversize_tables_fall_back() {
        assert_eq!(
            select(1, |_| Some(Prototype(())), |_| Some(Prototype(()))),
            None
        );
        assert_eq!(
            select::<()>(65_537, |_| unreachable!(), |_| unreachable!()),
            None
        );
    }
}
