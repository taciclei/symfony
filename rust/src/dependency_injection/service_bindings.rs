//! Select an argument binding while the caller owns the live service map.

/// PHP resolves each unqualified preg_replace and substr call separately.
/// Report even the duplicate lookups that PHP would have evaluated.
pub(super) struct Selection<T> {
    pub value: Option<T>,
    pub replacements: u8,
    pub substring: bool,
}

/// Try the target, its parsed spelling, then the actual parameter. A name
/// without a type beats a class-only binding, even for a nullable class.
pub(super) fn select<T>(
    hint: &[u8],
    names: [&[u8]; 3],
    mut lookup: impl FnMut(&[u8]) -> Option<T>,
) -> Option<Selection<T>> {
    let mut key = [0; 512];
    let mut result = Selection {
        value: None,
        replacements: 0,
        substring: false,
    };
    let typed = !hint.is_empty() && hint != b"0";
    let mut len = 0;
    if typed {
        // Strip a leading namespace separator at each type boundary,
        // including the constituents of (A&B)|C. Keep inner separators.
        let mut boundary = true;
        for &byte in hint {
            if !boundary || byte != b'\\' {
                *key.get_mut(len)? = byte;
                len += 1;
            }
            boundary = matches!(byte, b'(' | b'|' | b'&');
        }
        *key.get_mut(len)? = b' ';
        len += 1;
    }
    for qualified in [true, false] {
        if qualified && !typed {
            continue;
        }
        let prefix = if qualified { len } else { 0 };
        *key.get_mut(prefix)? = b'$';
        for (i, name) in names.iter().enumerate() {
            if i == 2 && names[0] == *name {
                break;
            }
            if qualified {
                result.replacements += 1;
            }
            if names[..i].contains(name) {
                continue;
            }
            let end = prefix + 1 + name.len();
            key.get_mut(prefix + 1..end)?.copy_from_slice(name);
            if let Some(value) = lookup(&key[..end]) {
                result.value = Some(value);
                return Some(result);
            }
        }
    }
    if let Some(class) = hint.strip_prefix(b"\\") {
        result.substring = true;
        result.value = lookup(class);
    }
    Some(result)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn target_precedence_does_not_depend_on_declaration_order() {
        let names: [&[u8]; 3] = [b"item_id", b"itemId", b"id"];
        let keys: [&[u8]; 7] = [
            b"Item $item_id",
            b"Item $itemId",
            b"Item $id",
            b"$item_id",
            b"$itemId",
            b"$id",
            b"Item",
        ];
        for start in 0..keys.len() {
            let hit = select(br"\Item", names, |key| {
                keys[start..].iter().rev().find(|&&k| k == key).copied()
            })
            .unwrap();
            assert_eq!(hit.value, Some(keys[start]));
            assert_eq!(hit.replacements, (start + 1).min(3) as u8);
            assert_eq!(hit.substring, start == 6);
        }
    }

    #[test]
    fn normalize_only_at_type_boundaries() {
        let hit = select(br"(\App\A&\B)|\C", [b"n"; 3], |key| {
            assert_eq!(key, br"(App\A&B)|C $n");
            Some(())
        })
        .unwrap();
        assert_eq!(hit.value, Some(()));
        assert_eq!(hit.replacements, 1);
    }

    #[test]
    fn repeated_names_probe_once_but_preserve_php_sites() {
        let mut visited = Vec::new();
        let hit = select(b"int", [b"value"; 3], |key| {
            visited.push(key.to_vec());
            None::<()>
        })
        .unwrap();
        assert_eq!(visited, [b"int $value".as_slice(), b"$value"]);
        assert_eq!(hit.replacements, 2);
        assert!(!hit.substring);
    }

    #[test]
    fn bare_parameter_names_are_binary_and_do_not_match_scalar_types() {
        for hint in [b"".as_slice(), b"0"] {
            let hit = select(hint, [b"\xff\0"; 3], |k| {
                assert_eq!(k, b"$\xff\0");
                None::<()>
            })
            .unwrap();
            assert_eq!(hit.replacements, 0);
            assert!(hit.value.is_none());
        }
    }

    #[test]
    fn large_keys_go_back_to_php_without_truncation() {
        assert!(select::<()>(b"", [&[b'a'; 512]; 3], |_| panic!()).is_none());
        assert!(select::<()>(&[b'a'; 512], [b""; 3], |_| panic!()).is_none());
        assert!(
            select(b"", [&[b'a'; 511]; 3], |k| Some(k.len()))
                .unwrap()
                .value
                == Some(512)
        );
    }
}
