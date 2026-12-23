use std::net::Ipv4Addr;

// IpUtils moves each visited entry to the end of the cache. A complete
// ordered suffix is the one case where replaying those moves has no effect.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) struct Decision {
    pub(super) matched: bool,
    pub(super) visited: u32,
}

pub(super) fn suffix(
    count: u32,
    mut probe: impl FnMut(u32, u32) -> Option<bool>,
) -> Option<Decision> {
    for last in 0..count {
        let Some(matched) = probe(last, 0) else {
            continue;
        };
        // A miss finishes a lookup only at the end of the list. In both
        // cases every preceding rule must be a miss at its exact position.
        if !matched && last + 1 != count {
            return None;
        }
        for index in 0..last {
            if probe(index, last - index)? {
                return None;
            }
        }
        return Some(Decision {
            matched,
            visited: last + 1,
        });
    }
    None
}

// Symfony checks the peer last and returns untrusted clients in reverse
// order. Walk backwards from that peer through the same contiguous cache
// entries. The caller discards the local list if any check fails.
pub(super) fn client_chain<'a>(
    field: &'a str,
    mut skip: u32,
    mut lookup: impl FnMut(&str, u32) -> Option<Decision>,
    mut append: impl FnMut(&'a str) -> Option<()>,
) -> Option<()> {
    if field.len() > 512 {
        return None;
    }
    let mut first_trusted = None;
    let mut found = false;
    for element in field.rsplit(',') {
        let ip = element.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0b']);
        ip.parse::<Ipv4Addr>().ok()?;
        let decision = lookup(ip, skip)?;
        skip += decision.visited;
        if decision.matched {
            first_trusted = Some(ip);
        } else {
            append(ip)?;
            found = true;
        }
    }
    if !found {
        append(first_trusted?)?;
    }
    Some(())
}

#[cfg(test)]
mod tests {
    use super::{Decision, client_chain, suffix};

    fn check(rules: &[u8], cache: &[(u8, bool)]) -> Option<Decision> {
        suffix(rules.len() as u32, |rule, previous| {
            let (key, value) = cache.iter().rev().nth(previous as usize)?;
            (*key == rules[rule as usize]).then_some(*value)
        })
    }

    #[test]
    fn a_match_ends_the_prefix_before_later_rules() {
        let cache = [(5, true), (2, false), (1, true)];
        assert_eq!(
            check(&[2, 1, 4], &cache),
            Some(Decision {
                matched: true,
                visited: 2
            })
        );
        assert_eq!(
            check(&[1], &cache),
            Some(Decision {
                matched: true,
                visited: 1
            })
        );
        assert_eq!(check(&[2, 1], &cache[..2]), None);
    }

    #[test]
    fn misses_need_every_rule_in_order() {
        let cache = [(2, false), (1, false), (4, false)];
        assert_eq!(
            check(&[2, 1, 4], &cache),
            Some(Decision {
                matched: false,
                visited: 3
            })
        );
        assert_eq!(check(&[1, 2, 4], &cache), None);
        assert_eq!(check(&[2, 4], &cache), None);
        assert_eq!(check(&[2, 1, 4, 3], &cache), None);
        assert_eq!(check(&[2, 1, 1, 4], &cache), None);
        assert_eq!(check(&[], &cache), None);
    }

    #[test]
    fn a_hit_before_the_end_would_reorder_the_cache() {
        let cache = [(1, false), (2, true), (3, false)];
        assert_eq!(check(&[1, 2, 3], &cache), None);
        assert_eq!(check(&[1, 2], &cache), None);
    }

    #[test]
    fn every_accepted_lookup_preserves_the_full_cache_order() {
        // Check all three-rule lookups, including repeats and a missing key,
        // against the remove-and-append behavior of the PHP cache.
        for bits in 0..8 {
            let cache = [0, 1, 2].map(|key| (key, bits & (1 << key) != 0));
            for code in 0_u8..64 {
                let rules = [code & 3, (code >> 2) & 3, code >> 4];
                let Some(decision) = check(&rules, &cache) else {
                    continue;
                };
                let mut replay = cache.to_vec();
                let mut visited = 0;
                let matched = rules.iter().any(|rule| {
                    let at = replay.iter().position(|(key, _)| key == rule).unwrap();
                    let entry = replay.remove(at);
                    replay.push(entry);
                    visited += 1;
                    entry.1
                });
                assert_eq!(decision, Decision { matched, visited });
                assert_eq!(replay, cache);
            }
        }
    }

    fn clients<'a>(field: &'a str, expected: &[(&str, u32, bool, u32)]) -> Option<Vec<&'a str>> {
        let mut expected = expected.iter();
        let mut result = Vec::new();
        client_chain(
            field,
            2,
            |ip, skip| {
                let &(address, offset, matched, visited) = expected.next()?;
                assert_eq!((ip, skip), (address, offset));
                Some(Decision { matched, visited })
            },
            |ip| {
                result.push(ip);
                Some(())
            },
        )?;
        assert!(expected.next().is_none());
        Some(result)
    }

    #[test]
    fn each_address_starts_before_all_later_lookups() {
        let expected = [
            ("10.1.2.3", 2, true, 2),
            ("198.51.100.1", 4, false, 9),
            ("203.0.113.7", 13, false, 9),
        ];
        let field = " 203.0.113.7,\t198.51.100.1 , 10.1.2.3 ";
        assert_eq!(
            clients(field, &expected).unwrap(),
            ["198.51.100.1", "203.0.113.7"]
        );
        assert_eq!(clients(field, &expected[..2]), None);
    }

    #[test]
    fn fully_trusted_chains_keep_the_leftmost_address() {
        let expected = [("10.1.2.3", 2, true, 2), ("127.0.0.1", 4, true, 1)];
        assert_eq!(
            clients("127.0.0.1, 10.1.2.3", &expected).unwrap(),
            ["127.0.0.1"]
        );
    }

    #[test]
    fn noncanonical_chains_use_the_original_normalizer() {
        for field in [
            "",
            "10.1.02.3",
            "[::1]",
            "10.1.2.3:80",
            "10.1.2.3,",
            &" ".repeat(513),
        ] {
            assert_eq!(
                client_chain(field, 0, |_, _| unreachable!(), |_| unreachable!()),
                None
            );
        }
    }
}
