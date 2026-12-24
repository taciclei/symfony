//! Render the authority of an absolute URL or network path.
use super::export::{Writer, decimal};

pub(super) fn write(
    output: &mut Writer,
    scheme: &[u8],
    host: &[u8],
    network: bool,
    http: i64,
    https: i64,
) -> Option<()> {
    if host.is_empty() && matches!(scheme, b"" | b"http" | b"https") {
        return Some(());
    }

    if network || scheme.is_empty() {
        output.raw(b"//")?;
    } else {
        output.raw(scheme)?;
        output.raw(b"://")?;
    }
    output.raw(host)?;
    let port = match scheme {
        b"http" if http != 80 => http,
        b"https" if https != 443 => https,
        _ => return Some(()),
    };
    output.raw(b":")?;
    // PHP's minimum integer is an expression in exported code and plain
    // decimal text in a URL.
    if port == i64::MIN {
        return output.raw(b"-9223372036854775808");
    }
    output.raw(decimal(port, &mut [0; 20]))
}

#[cfg(test)]
mod tests {
    use super::{Writer, write};

    #[test]
    fn scheme_controls_the_port_even_on_network_paths() {
        for (scheme, host, network, expected) in [
            ("http", "localhost", false, "http://localhost:8080"),
            ("https", "localhost", true, "//localhost:8443"),
            ("", "example.test", false, "//example.test"),
            ("file", "", false, "file://"),
            ("https", "", true, ""),
        ] {
            let mut out = Writer::new();
            write(
                &mut out,
                scheme.as_bytes(),
                host.as_bytes(),
                network,
                8080,
                8443,
            )
            .unwrap();
            assert_eq!(out.bytes(), expected.as_bytes());
        }
    }

    #[test]
    fn port_limits_and_binary_host() {
        for number in [i64::MIN, -1, 0, 80, 443, i64::MAX] {
            let mut out = Writer::new();
            write(&mut out, b"https", b"x\xff", false, 80, number).unwrap();
            let mut expected = b"https://x\xff".to_vec();
            if number != 443 {
                expected.extend(format!(":{number}").as_bytes());
            }
            assert_eq!(out.bytes(), expected);
        }
    }
}
