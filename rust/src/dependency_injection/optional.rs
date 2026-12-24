//! Check an optional lookup before entering Container::make(). The caller
//! has already ruled out a loading cycle and observable property accesses.

const EXCEPTION_ON_INVALID_REFERENCE: i64 = 1;
pub(super) const IGNORE_ON_UNINITIALIZED_REFERENCE: i64 = 4;

#[inline]
pub(crate) fn unavailable(
    behavior: i64,
    file: impl FnOnce() -> bool,
    method: impl FnOnce() -> bool,
) -> bool {
    match behavior {
        EXCEPTION_ON_INVALID_REFERENCE => false,
        IGNORE_ON_UNINITIALIZED_REFERENCE => true,
        _ => !file() && !method(),
    }
}

#[cfg(test)]
mod tests {
    use super::unavailable;

    fn unused() -> bool {
        unreachable!()
    }

    #[test]
    fn mandatory_and_uninitialized_skip_map_lookups() {
        assert!(!unavailable(1, unused, unused));
        assert!(unavailable(4, unused, unused));
    }

    #[test]
    fn a_file_or_method_may_still_supply_an_optional_service() {
        for mode in [0, 2, 3, -1, i64::MIN, i64::MAX] {
            assert!(!unavailable(mode, || true, unused));
            assert!(!unavailable(mode, || false, || true));
            assert!(unavailable(mode, || false, || false));
        }
    }
}
