//! Response predicates shared by HttpFoundation and HttpKernel.

pub(crate) fn redirect(code: i64) -> bool {
    matches!(code, 201 | 301 | 302 | 303 | 307 | 308)
}

/// The exception listener has not opted into a custom response code.
/// Keep error responses and redirects, including a 201 Created response.
pub(crate) fn replace_on_exception(code: i64) -> bool {
    !(400..600).contains(&code) && !redirect(code)
}

#[cfg(test)]
mod tests {
    use super::replace_on_exception;

    #[test]
    fn only_error_and_redirect_codes_survive_by_default() {
        for code in 100..600 {
            let keep = matches!(code, 201 | 301..=303 | 307..=308 | 400..=599);
            assert_eq!(replace_on_exception(code), !keep, "status {code}");
        }
    }

    #[test]
    fn invalid_codes_are_not_errors_or_redirects() {
        for code in [i64::MIN, 0, 99, 600, i64::MAX] {
            assert!(replace_on_exception(code));
        }
    }
}
