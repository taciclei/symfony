//! Freeze the iteration order before any list is reset. A destructor can
//! replace the graph, append nodes or change the edges of a later node.

/// Fill caller-owned scratch space with borrowed node handles. This plan
/// deliberately retains duplicates and initially empty nodes. A callback
/// can attach new edges before their turn. Nothing is published on refusal.
pub(super) fn plan<T, H>(
    entries: impl Iterator<Item = T>,
    output: &mut [H],
    mut inspect: impl FnMut(T) -> Option<H>,
) -> bool {
    if output.is_empty() {
        return false;
    }
    let mut slots = output.iter_mut();
    for value in entries {
        let Some(slot) = slots.next() else {
            return false;
        };
        let Some(handle) = inspect(value) else {
            return false;
        };
        *slot = handle;
    }
    slots.next().is_none()
}

#[cfg(test)]
mod tests {
    use super::plan;

    #[test]
    fn duplicate_and_empty_nodes_still_take_their_turn() {
        let mut handles = [0; 5];
        let values = [7, 3, 7, 0, 1];
        assert!(plan(values.into_iter(), &mut handles, Some));
        assert_eq!(values, handles);
    }

    #[test]
    fn reject_the_whole_batch_on_a_late_override() {
        let mut handles = [0; 4];
        let mut inspected = Vec::new();
        assert!(!plan(1..=4, &mut handles, |n| {
            inspected.push(n);
            (n != 3).then_some(n)
        }));
        assert_eq!(inspected, [1, 2, 3]);
    }

    #[test]
    fn the_last_handle_must_be_initialized() {
        assert!(!plan(0..0, &mut [], Some));
        assert!(!plan(0..3, &mut [0; 4], Some));
        assert!(!plan(0..4, &mut [0; 3], Some));
        let mut handles = [0; 1];
        assert!(plan(5..6, &mut handles, Some));
        assert_eq!(handles, [5]);
    }
}
