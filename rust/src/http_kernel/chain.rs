//! Decide how far the standard resolver chain can run without callbacks.

#[derive(Debug, PartialEq, Eq)]
pub(crate) enum Step<T> {
    Argument(T),
    NextResolver,
}

pub(crate) fn request_type(kind: Option<&[u8]>) -> bool {
    kind == Some(br"Symfony\Component\HttpFoundation\Request")
}

/// A missing value and a present null have different precedence. Request
/// injection is only available when the second resolver is the standard one.
/// None means the host must handle the conversion and its diagnostics.
pub(crate) fn resolve<V, T>(
    variadic: bool,
    lookup: impl FnOnce() -> Option<V>,
    convert: impl FnOnce(V) -> Option<T>,
    request: impl FnOnce() -> Option<T>,
) -> Option<Step<T>> {
    if variadic {
        return Some(Step::NextResolver);
    }
    match lookup() {
        Some(value) => convert(value).map(Step::Argument),
        None => Some(request().map_or(Step::NextResolver, Step::Argument)),
    }
}

#[cfg(test)]
mod tests {
    use super::{Step, request_type, resolve};

    #[test]
    fn variadic_arguments_skip_the_lookup() {
        assert_eq!(
            resolve::<u8, u8>(
                true,
                || unreachable!(),
                |_| unreachable!(),
                || unreachable!()
            ),
            Some(Step::NextResolver)
        );
    }

    #[test]
    fn present_null_shadows_the_request() {
        assert_eq!(
            resolve(false, || Some(None::<u8>), Some, || unreachable!()),
            Some(Step::Argument(None))
        );
    }

    #[test]
    fn conversion_failure_does_not_try_the_next_resolver() {
        assert_eq!(
            resolve::<_, u8>(false, || Some("bad"), |_| None, || unreachable!()),
            None
        );
    }

    #[test]
    fn the_host_controls_request_availability() {
        assert!(request_type(Some(
            br"Symfony\Component\HttpFoundation\Request"
        )));
        assert!(!request_type(Some(br"App\Request")));
        assert!(!request_type(None));
        for request in [None, Some(7)] {
            assert_eq!(
                resolve::<u8, _>(false, || None, |_| unreachable!(), || request),
                Some(request.map_or(Step::NextResolver, Step::Argument))
            );
        }
    }
}
