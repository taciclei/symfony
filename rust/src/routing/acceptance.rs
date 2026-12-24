//! HTTP method and scheme comparisons on the original route bytes.

// A route restored from serialized data can contain mixed case. Only the
// query is lowercased before strict comparison with each stored scheme.
pub(super) fn has_scheme<'a>(query: &[u8], mut schemes: impl Iterator<Item = &'a [u8]>) -> bool {
    // Compare the common schemes at fixed widths, including HTTPS
    // requests that are already normalized by RequestContext.
    match query {
        b"http" => return schemes.any(|scheme| scheme == b"http"),
        b"https" => return schemes.any(|scheme| scheme == b"https"),
        _ => {}
    }
    if query.len() <= 16 {
        return schemes.any(|scheme| {
            scheme.len() == query.len()
                && query
                    .iter()
                    .zip(scheme)
                    .all(|(&a, &b)| a.to_ascii_lowercase() == b)
        });
    }

    // Bound temporary storage even for custom scheme names. Lowercase
    // short strings once, and compare longer ones one block at a time.
    let mut buffer = [0; 256];
    if let Some(lower) = buffer.get_mut(..query.len()) {
        lower.copy_from_slice(query);
        lower.make_ascii_lowercase();
        return schemes.any(|scheme| scheme == lower);
    }
    schemes.any(|scheme| {
        scheme.len() == query.len()
            && query
                .chunks(256)
                .zip(scheme.chunks(256))
                .all(|(input, stored)| {
                    let lower = &mut buffer[..input.len()];
                    lower.copy_from_slice(input);
                    lower.make_ascii_lowercase();
                    lower == stored
                })
    })
}

// HEAD may use a GET route. A GET request cannot use a HEAD-only route.
pub(super) fn accepts_method<'a>(
    request: &[u8],
    mut methods: impl Iterator<Item = &'a [u8]>,
) -> bool {
    if request == b"HEAD" {
        methods.any(|method| matches!(method, b"GET" | b"HEAD"))
    } else {
        methods.any(|method| method == request)
    }
}
