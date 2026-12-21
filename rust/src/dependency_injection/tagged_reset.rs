//! Plan the kernel.reset calls for one service, in declaration order.
//! A direct call is either a method name or a tuple forwarding true.
//! Optional methods and live references require PHP at invocation time.

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Call<T> {
    Keep,
    Name(T),
    Skip,
    Scoped,
}

#[inline]
pub(super) fn short<T>(name: &[u8]) -> Call<T> {
    match name.first() {
        None | Some(b'?') => Call::Scoped,
        Some(_) => Call::Keep,
    }
}

#[inline]
pub(super) fn tagged<T>(name: T, mode: Option<&[u8]>, shutdown: bool) -> Call<T> {
    match mode {
        Some(b"only") if !shutdown => Call::Skip,
        Some(b"flag") if shutdown => Call::Keep,
        None | Some(b"only" | b"flag") => Call::Name(name),
        Some(_) => Call::Scoped,
    }
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(super) enum Batch {
    Original,
    Build(usize),
    Scoped,
}

// Validate before allocating. A late reference invalidates the entire
// plan, and an unchanged list can be passed straight back to the caller.
#[inline]
pub(super) fn batch<T>(calls: impl Iterator<Item = Call<T>>) -> Batch {
    let mut unchanged = true;
    let mut count = 0;
    for call in calls {
        match call {
            Call::Scoped => return Batch::Scoped,
            Call::Skip => {
                unchanged = false;
                continue;
            }
            Call::Name(_) => unchanged = false,
            Call::Keep => {}
        }
        count += 1;
    }
    if unchanged {
        Batch::Original
    } else {
        Batch::Build(count)
    }
}

#[cfg(test)]
mod tests {
    use super::{Batch, Call::*, batch, short, tagged};

    #[test]
    fn only_defers_without_forwarding_the_flag() {
        assert_eq!(Skip, tagged("close", Some(b"only"), false));
        assert_eq!(Name("close"), tagged("close", Some(b"only"), true));
    }

    #[test]
    fn flag_forwards_true_only_at_shutdown() {
        assert_eq!(Name("reset"), tagged("reset", Some(b"flag"), false));
        assert_eq!(Keep, tagged("reset", Some(b"flag"), true));
    }

    #[test]
    fn null_and_unknown_modes_stay_distinct() {
        for shutdown in [true, false] {
            assert_eq!(Name(1), tagged(1, None, shutdown));
            for unknown in [b"".as_slice(), b"FLAG", b"only\0", b"\xff"] {
                assert_eq!(Scoped, tagged(1, Some(unknown), shutdown));
            }
        }
    }

    #[test]
    fn short_names_leave_optional_lookups_and_diagnostics_in_scope() {
        assert_eq!(Keep, short::<()>(b"clear"));
        assert_eq!(Keep, short::<()>(b"\xff\0"));
        assert_eq!(Scoped, short::<()>(b"?clear"));
        assert_eq!(Scoped, short::<()>(b""));
    }

    #[test]
    fn late_fallback_is_atomic_and_skips_preserve_order() {
        assert_eq!(
            Batch::Scoped,
            batch([Keep, Name(1), Skip, Scoped].into_iter())
        );
        assert_eq!(
            Batch::Build(2),
            batch([Skip, Keep, Name(2), Skip].into_iter())
        );
        assert_eq!(Batch::Build(0), batch([Skip::<()>].into_iter()));
        assert_eq!(Batch::Original, batch([Keep::<()>, Keep].into_iter()));
    }
}
