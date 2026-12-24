//! Split a multipart/form-data body. PHP decodes the field names, which can
//! describe nested arrays, and receives file contents by position.

use hyper::header::{self, HeaderMap};
use memchr::memmem;

/// PHP's own default limit for multipart parts is of the same order.
const MAX_PARTS: usize = 1024;

#[derive(Debug, PartialEq)]
pub struct File {
    pub name: String,
    pub filename: Vec<u8>,
    pub media_type: Vec<u8>,
    pub start: usize,
    pub length: usize,
}

#[derive(Debug, Default, PartialEq)]
pub struct Form {
    /// Percent-encoded pairs for parse_str().
    pub fields: String,
    pub files: Vec<File>,
}

pub fn is_form(headers: &HeaderMap) -> bool {
    headers.get(header::CONTENT_TYPE).is_some_and(|value| {
        let kind = value.as_bytes().split(|b| *b == b';').next();
        kind.is_some_and(|v| v.trim_ascii().eq_ignore_ascii_case(b"multipart/form-data"))
    })
}

fn encode(output: &mut String, bytes: &[u8]) {
    for byte in bytes {
        if byte.is_ascii_alphanumeric() {
            output.push(char::from(*byte));
        } else {
            output.push_str(&format!("%{byte:02X}"));
        }
    }
}

/// Read a header parameter. Browsers write a quote as %22, others as \".
fn parameter(header: &[u8], wanted: &[u8]) -> Option<Vec<u8>> {
    let mut rest = &header[header.iter().position(|b| *b == b';')?..];
    while let Some((b';', tail)) = rest.split_first() {
        let tail = tail.trim_ascii_start();
        let end = tail.iter().position(|b| matches!(b, b'=' | b';'))?;
        let name = tail[..end].trim_ascii();
        rest = &tail[end..];
        let Some((b'=', value)) = rest.split_first() else {
            continue;
        };
        let value = value.trim_ascii_start();
        let (value, tail) = if let Some((b'"', quoted)) = value.split_first() {
            let mut text = Vec::new();
            let mut i = 0;
            loop {
                match quoted.get(i)? {
                    b'"' => break,
                    b'\\' if quoted.get(i + 1) == Some(&b'"') => {
                        text.push(b'"');
                        i += 1;
                    }
                    byte => text.push(*byte),
                }
                i += 1;
            }
            (text, quoted[i + 1..].trim_ascii_start())
        } else {
            let end = value.iter().position(|b| *b == b';').unwrap_or(value.len());
            (value[..end].trim_ascii_end().to_vec(), &value[end..])
        };
        if name.eq_ignore_ascii_case(wanted) {
            return Some(value);
        }
        rest = tail;
    }
    None
}

/// None for a malformed or truncated body.
pub fn parse(headers: &HeaderMap, body: &[u8]) -> Option<Form> {
    let kind = headers.get(header::CONTENT_TYPE)?.as_bytes();
    let boundary = parameter(kind, b"boundary").filter(|b| (1..=200).contains(&b.len()))?;
    let delimiter = [b"\r\n--", &boundary[..]].concat();
    let finder = memmem::Finder::new(&delimiter);
    // The first delimiter can open the body or follow a preamble.
    let mut position = if body.starts_with(&delimiter[2..]) {
        delimiter.len() - 2
    } else {
        finder.find(body)? + delimiter.len()
    };
    let mut form = Form::default();
    for _ in 0..MAX_PARTS {
        let rest = &body[position..];
        if rest.starts_with(b"--") {
            return Some(form);
        }
        // Transport padding may follow the delimiter.
        let line = rest.iter().position(|b| !matches!(b, b' ' | b'\t'))?;
        if !rest[line..].starts_with(b"\r\n") {
            return None;
        }
        // Keep the line break: a part without headers has an empty block.
        let head = position + line;
        let start = head + memmem::find(&body[head..], b"\r\n\r\n")? + 4;
        let length = finder.find(&body[start..])?;
        let (mut disposition, mut media_type) = (None, Vec::new());
        for line in body[head..start].split(|b| *b == b'\n') {
            let Some(colon) = line.iter().position(|b| *b == b':') else {
                continue;
            };
            let value = line[colon + 1..].trim_ascii();
            if line[..colon].eq_ignore_ascii_case(b"content-disposition") {
                disposition = Some(value);
            } else if line[..colon].eq_ignore_ascii_case(b"content-type") {
                media_type = value.to_vec();
            }
        }
        if let Some(disposition) = disposition
            && let Some(name) = parameter(disposition, b"name")
        {
            let mut encoded = String::new();
            encode(&mut encoded, &name);
            if let Some(filename) = parameter(disposition, b"filename") {
                form.files.push(File {
                    name: encoded,
                    filename,
                    media_type,
                    start,
                    length,
                });
            } else {
                form.fields += &encoded;
                form.fields.push('=');
                encode(&mut form.fields, &body[start..start + length]);
                form.fields.push('&');
            }
        }
        position = start + length + delimiter.len();
    }
    None
}

#[cfg(test)]
mod tests {
    use super::*;
    use hyper::header::HeaderValue;

    fn read(kind: &'static str, body: &[u8]) -> Option<Form> {
        let value = HeaderValue::from_static(kind);
        parse(&HeaderMap::from_iter([(header::CONTENT_TYPE, value)]), body)
    }

    const KIND: &str = "multipart/form-data; charset=x; Boundary=\"a b\"";

    #[test]
    fn fields_and_files_keep_their_bytes() {
        let body = b"preamble\r\n--a b \r\ncontent-disposition: form-data; name=\"k[\xc3\xa9]\"\r\n\r\n1&\r\n2\r\n--a b\r\nContent-Type: image/png\r\nContent-Disposition: form-data; filename=\"a\\\"b;c\\d\"; name=f\r\n\r\n\0\r\n--a \xff\r\n--a b--\r\nepilogue";
        let form = read(KIND, body).unwrap();
        assert_eq!(form.fields, "k%5B%C3%A9%5D=1%26%0D%0A2&");
        let [file] = &form.files[..] else { panic!() };
        assert_eq!(
            (&file.name[..], &file.filename[..]),
            ("f", &b"a\"b;c\\d"[..])
        );
        assert_eq!(file.media_type, b"image/png");
        assert_eq!(
            &body[file.start..file.start + file.length],
            b"\0\r\n--a \xff"
        );
    }

    #[test]
    fn empty_values_and_parts_without_a_name_are_accepted() {
        let body = b"--a b\r\nContent-Disposition: form-data; name=x\r\n\r\n\r\n--a b\r\n\r\nignored\r\n--a b--";
        let form = read(KIND, body).unwrap();
        assert_eq!((&form.fields[..], form.files.len()), ("x=&", 0));
        assert_eq!(read(KIND, b"--a b--"), Some(Form::default()));
    }

    #[test]
    fn malformed_bodies_are_refused() {
        for body in [
            &b""[..],
            b"--a b",
            b"--a b\r\n",
            b"--a bc\r\n\r\n\r\n--a b--",
            b"--a b\r\nContent-Disposition: form-data; name=x\r\n\r\nvalue",
            b"--a b\r\nContent-Disposition: form-data; name=x\r\n\r\nvalue\r\n--a b",
        ] {
            assert_eq!(read(KIND, body), None, "{}", body.escape_ascii());
        }
        assert_eq!(read("multipart/form-data", b"--a--"), None);
        assert_eq!(read("multipart/form-data; boundary=\"a", b"--a--"), None);
        let many = b"--a\r\n\r\n\r\n".repeat(MAX_PARTS + 1);
        assert_eq!(read("multipart/form-data; boundary=a", &many), None);
    }
}
