// Only these stages allow bypassing dispatch. Controller event objects
// still feed the metadata seen by later listeners.
fn optional_event(name: &[u8]) -> bool {
    matches!(
        name,
        b"kernel.request"
            | b"kernel.controller"
            | b"kernel.controller_arguments"
            | b"kernel.response"
            | b"kernel.finish_request"
            | b"kernel.terminate"
    )
}

// The lookup belongs to this dispatch only. The caller supplies the live
// registry and any pending optimized entries without resolving callbacks.
#[inline]
pub(crate) fn required(name: &[u8], registered: impl FnOnce() -> bool) -> bool {
    !optional_event(name) || registered()
}

#[cfg(test)]
mod tests {
    use super::{optional_event, required};

    #[test]
    fn only_query_the_live_registry_for_supported_events() {
        assert!(required(b"kernel.view", || unreachable!()));
        assert!(required(b"kernel.request", || true));
        assert!(!required(b"kernel.request", || false));
    }

    #[test]
    fn only_supported_kernel_dispatches_are_optional() {
        for name in [
            "request",
            "controller",
            "controller_arguments",
            "response",
            "finish_request",
            "terminate",
        ] {
            assert!(optional_event(format!("kernel.{name}").as_bytes()));
        }
        for name in ["view", "exception", "request\0", "REQUEST"] {
            assert!(!optional_event(format!("kernel.{name}").as_bytes()));
        }
    }
}
