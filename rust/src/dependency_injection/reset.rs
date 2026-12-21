//! Plan a reset at the point of invocation. An earlier service can change
//! the lazy state of a later one, including a second entry for itself.

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
#[repr(i32)]
pub(super) enum Action {
    Scoped = -2,
    Skip = -1,
    Reset = 0,
    Shutdown = 1,
}

#[inline]
pub(super) fn action(
    dedicated: bool,
    custom_proxy: bool,
    initialized: bool,
    shutdown: bool,
    accepts_shutdown: bool,
) -> Action {
    if !dedicated {
        if custom_proxy {
            return Action::Scoped;
        }
        if !initialized {
            return Action::Skip;
        }
    }
    if shutdown && accepts_shutdown {
        Action::Shutdown
    } else {
        Action::Reset
    }
}

#[cfg(test)]
mod tests {
    use super::{Action::*, action};

    #[test]
    fn dedicated_resetter_runs_even_if_lazy() {
        for custom in [false, true] {
            assert_eq!(Reset, action(true, custom, false, false, true));
            assert_eq!(Shutdown, action(true, custom, false, true, true));
        }
    }

    #[test]
    fn custom_state_checks_precede_native_laziness() {
        for initialized in [false, true] {
            assert_eq!(Scoped, action(false, true, initialized, true, true));
        }
        assert_eq!(Skip, action(false, false, false, true, true));
    }

    #[test]
    fn shutdown_argument_requires_both_intent_and_support() {
        assert_eq!(Reset, action(false, false, true, false, true));
        assert_eq!(Reset, action(false, false, true, true, false));
        assert_eq!(Shutdown, action(false, false, true, true, true));
    }
}
