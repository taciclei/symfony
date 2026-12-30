//! Match the expressions that the route dumper writes, without PCRE.
//!
//! This is a backtracking matcher for a small part of the PCRE syntax: ASCII
//! subjects, literal text, sets, groups, branch resets, assertions and marks.
//! It tries the alternatives in the same order as PCRE, so it finds the same
//! mark and the same captures. Everything else is refused, either when the
//! expression is compiled or when the subject needs too many steps.

use std::cell::Cell;

/// Captures of one alternative, without the complete match.
const CAPTURES: usize = 16;
const LISTS: usize = 8;
/// Most expressions have no more captures than this.
const FEW: usize = 4;
/// PCRE costs less than a search with more steps, such as one that tries the
/// hosts of many routes. An expression with many such searches is left to it.
const USUAL: u32 = 120;
const TOO_SLOW: u32 = 32;
/// Far below the limits of PCRE, so that it could not have failed.
const STEPS: u32 = 20_000;
const DEPTH: u32 = 200;
const SUBJECT: usize = 2048;
const NESTING: usize = 32;
/// The highest number of a quantifier.
const LARGEST: u32 = 65535;
const ALL: u128 = u128::MAX;
const UNSET: (u32, u32) = (u32::MAX, u32::MAX);

const fn range(first: u8, last: u8) -> u128 {
    (ALL >> (127 - (last - first))) << first
}

const DIGITS: u128 = range(b'0', b'9');
const UPPER: u128 = range(b'A', b'Z');
const LOWER: u128 = range(b'a', b'z');
const WORD: u128 = DIGITS | UPPER | LOWER | 1 << b'_';
const SPACE: u128 = range(b'\t', b'\r') | 1 << b' ';

const fn fold(set: u128) -> u128 {
    set | (set & UPPER) << 32 | (set & LOWER) >> 32
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Mode {
    Greedy,
    Lazy,
    Possessive,
}

/// An element of a sequence. Equal elements match the same text and write the
/// same captures.
#[derive(Clone, PartialEq, Eq)]
enum Item {
    /// One byte of literal text. No ASCII subject contains a byte above 127.
    Byte(u8),
    /// The same in a part that ignores the case.
    Folded(u8),
    Repeat {
        set: u128,
        least: u32,
        most: u32,
        mode: Mode,
    },
    Group {
        capture: Option<u8>,
        branches: Vec<Vec<Item>>,
    },
    /// One of these words, none of which starts another one.
    Words {
        capture: Option<u8>,
        words: Vec<Vec<u8>>,
    },
    Optional(Vec<Item>, Mode),
    /// Iterations that each consume a character, and whether one is required.
    Loop(Vec<Item>, Mode, bool),
    Atomic(Vec<Item>),
    Look {
        body: Vec<Item>,
        negative: bool,
    },
    Behind {
        text: Vec<u8>,
        negative: bool,
    },
    Again(u8),
    Mark(u32),
}

/// What can start a match: these characters, or the end of the subject.
#[derive(Clone, Copy)]
struct First {
    set: u128,
    empty: bool,
}

impl First {
    const ANY: Self = Self {
        set: ALL,
        empty: true,
    };

    fn or(self, other: Self) -> Self {
        Self {
            set: self.set | other.set,
            empty: self.empty || other.empty,
        }
    }

    fn way(self, target: Target) -> (Set, bool, Target) {
        (Set::new(self.set), self.empty, target)
    }
}

fn first(items: &[Item], next: First) -> First {
    let Some((item, rest)) = items.split_first() else {
        return next;
    };
    let set = |set| First { set, empty: false };
    match item {
        Item::Byte(byte) if *byte < 128 => set(1 << byte),
        Item::Folded(byte) => set(fold(1 << byte)),
        Item::Byte(_) => set(0),
        Item::Repeat {
            set: accepted,
            least,
            ..
        } => {
            if *least > 0 {
                set(*accepted)
            } else {
                first(rest, next).or(set(*accepted))
            }
        }
        Item::Group { branches, .. } => {
            let rest = first(rest, next);
            branches
                .iter()
                .fold(set(0), |all, branch| all.or(first(branch, rest)))
        }
        Item::Loop(body, _, true) => first(body, next),
        Item::Words { words, .. } => set(starts(words)),
        Item::Optional(body, _) | Item::Loop(body, ..) => {
            let rest = first(rest, next);
            first(body, rest).or(rest)
        }
        Item::Mark(_) => first(rest, next),
        Item::Atomic(_) | Item::Look { .. } | Item::Behind { .. } | Item::Again(_) => First::ANY,
    }
}

/// The first characters of these words.
fn starts(words: &[Vec<u8>]) -> u128 {
    words
        .iter()
        .filter(|word| word[0] < 128)
        .fold(0, |set, word| set | 1 << word[0])
}

/// Whether the items consume at least one character.
fn consumes(items: &[Item]) -> bool {
    items.iter().any(|item| match item {
        Item::Byte(_) | Item::Folded(_) | Item::Words { .. } => true,
        Item::Repeat { least, .. } => *least > 0,
        Item::Group { branches, .. } => branches.iter().all(|branch| consumes(branch)),
        Item::Atomic(body) | Item::Loop(body, _, true) => consumes(body),
        _ => false,
    })
}

/// The literal text of each branch, when all of them only contain text.
fn words(branches: &[Vec<Item>]) -> Option<Vec<Vec<u8>>> {
    branches
        .iter()
        .map(|branch| {
            branch
                .iter()
                .map(|item| match item {
                    Item::Byte(byte) => Some(*byte),
                    _ => None,
                })
                .collect::<Option<Vec<u8>>>()
                .filter(|word| !word.is_empty())
        })
        .collect()
}

/// Whether the item matches in at most one way before this next element. Only
/// then can two branches share it without changing the order of the attempts.
fn certain(item: &Item, next: Option<&Item>) -> bool {
    match item {
        Item::Byte(_) | Item::Folded(_) | Item::Words { .. } => true,
        Item::Repeat {
            set,
            least,
            most,
            mode,
        } => {
            least == most
                || *mode == Mode::Possessive
                || match next {
                    Some(Item::Byte(byte)) => *byte >= 128 || set & 1 << byte == 0,
                    Some(Item::Folded(byte)) => set & fold(1 << byte) == 0,
                    _ => false,
                }
        }
        Item::Group { branches, .. } if branches.len() == 1 => {
            let branch = &branches[0];
            (0..branch.len()).all(|index| certain(&branch[index], branch.get(index + 1).or(next)))
        }
        Item::Group { branches, .. } => words(branches).is_some_and(|words| {
            words.iter().all(|short| {
                words.iter().all(|long| {
                    long.len() <= short.len()
                        || !long.starts_with(short)
                        || matches!(next, Some(Item::Byte(byte)) if *byte != long[short.len()])
                })
            })
        }),
        _ => false,
    }
}

/// The branches of a group, as a list of words if they are one.
fn grouped(capture: Option<u8>, branches: Vec<Vec<Item>>) -> Item {
    if branches.len() > 1
        && let Some(mut words) = words(&branches)
    {
        words.sort_unstable();
        // A word comes right before the words that it starts.
        if words.windows(2).all(|pair| !pair[1].starts_with(&pair[0])) {
            return Item::Words { capture, words };
        }
    }
    Item::Group { capture, branches }
}

/// Let consecutive branches share their common start.
fn factor(branches: Vec<Vec<Item>>) -> Vec<Vec<Item>> {
    // A list of words has a node of its own.
    if words(&branches).is_some() {
        return branches;
    }
    let mut output: Vec<Vec<Item>> = Vec::with_capacity(branches.len());
    let mut branches = branches.into_iter().peekable();
    while let Some(branch) = branches.next() {
        let mut run = vec![branch];
        let shares = |a: &[Item], b: &[Item], at: usize| {
            a.get(at).is_some_and(|item| {
                b.get(at) == Some(item)
                    && certain(item, a.get(at + 1))
                    && certain(item, b.get(at + 1))
            })
        };
        while let Some(next) = branches.next_if(|next| shares(&run[0], next, 0)) {
            run.push(next);
        }
        let mut length = 0;
        while run.len() > 1 && run.iter().all(|branch| shares(&run[0], branch, length)) {
            length += 1;
        }
        if length == 0 {
            output.append(&mut run);
            continue;
        }
        let rest = run
            .iter_mut()
            .map(|branch| branch.split_off(length))
            .collect();
        let mut shared = run.swap_remove(0);
        shared.push(Item::Group {
            capture: None,
            branches: factor(rest),
        });
        output.push(shared);
    }
    output
}

struct Parser<'a> {
    input: &'a [u8],
    at: usize,
    /// "." also accepts a newline.
    all: bool,
    names: Vec<(u8, Vec<u8>)>,
    marks: Vec<(u32, usize)>,
    depth: usize,
}

/// Where a group starts to count its captures, and whether it ignores the case.
#[derive(Clone, Copy)]
struct Scope {
    reset: bool,
    fold: bool,
}

impl Parser<'_> {
    fn peek(&self) -> Option<u8> {
        self.input.get(self.at).copied()
    }

    fn eat(&mut self, text: &[u8]) -> bool {
        let found = self.input[self.at..].starts_with(text);
        if found {
            self.at += text.len();
        }
        found
    }

    fn number(&mut self) -> Option<u32> {
        let digits = self.input[self.at..]
            .iter()
            .take_while(|byte| byte.is_ascii_digit())
            .count();
        let text = self.input.get(self.at..self.at + digits)?;
        if !(1..=9).contains(&digits) || digits > 1 && text[0] == b'0' {
            return None;
        }
        self.at += digits;
        Some(
            text.iter()
                .fold(0, |number, byte| number * 10 + u32::from(byte - b'0')),
        )
    }

    /// Read the branches up to the end of their group.
    fn branches(&mut self, count: &mut usize, scope: Scope) -> Option<Vec<Vec<Item>>> {
        if self.depth == NESTING {
            return None;
        }
        self.depth += 1;
        let start = *count;
        let mut highest = start;
        let mut branches = vec![];
        loop {
            if scope.reset {
                *count = start;
            }
            branches.push(self.sequence(count, scope.fold)?);
            highest = highest.max(*count);
            if !self.eat(b"|") {
                break;
            }
        }
        *count = highest;
        self.depth -= 1;
        Some(factor(branches))
    }

    fn sequence(&mut self, count: &mut usize, folded: bool) -> Option<Vec<Item>> {
        let mut items = vec![];
        while let Some(byte) = self.peek() {
            let set = match byte {
                b'|' | b')' => break,
                b'(' => {
                    let item = self.group(count, folded)?;
                    match self.repeated(item)? {
                        // Its elements can then be compared with those of other branches.
                        Item::Group {
                            capture: None,
                            mut branches,
                        } if branches.len() == 1 => items.append(&mut branches[0]),
                        item => items.push(item),
                    }
                    continue;
                }
                b'[' => {
                    self.at += 1;
                    self.class(folded)?
                }
                b'.' => {
                    self.at += 1;
                    if self.all { ALL } else { !(1 << b'\n') }
                }
                b'\\' => match self.escape()? {
                    Escape::Set(set) => set,
                    Escape::Again(index) => {
                        // PCRE compares it without the case in such a part.
                        if folded || usize::from(index) > *count || self.quantified() {
                            return None;
                        }
                        items.push(Item::Again(index));
                        continue;
                    }
                    Escape::Byte(byte) => {
                        self.text(&mut items, byte, folded)?;
                        continue;
                    }
                },
                b'^' | b'$' | b'*' | b'+' | b'?' | b'{' | b'}' => return None,
                _ => {
                    self.at += 1;
                    self.text(&mut items, byte, folded)?;
                    continue;
                }
            };
            let (least, most, mode) = self.quantifier()?.unwrap_or((1, 1, Mode::Greedy));
            items.push(Item::Repeat {
                set,
                least,
                most,
                mode,
            });
        }
        Some(items)
    }

    fn text(&mut self, items: &mut Vec<Item>, byte: u8, folded: bool) -> Option<()> {
        if self.quantified() {
            // The previous bytes can belong to the same character.
            if byte >= 128 {
                return None;
            }
            let (least, most, mode) = self.quantifier()??;
            let set = 1 << byte;
            items.push(Item::Repeat {
                set: if folded { fold(set) } else { set },
                least,
                most,
                mode,
            });
        } else if folded && byte.is_ascii_alphabetic() {
            items.push(Item::Folded(byte));
        } else {
            items.push(Item::Byte(byte));
        }
        Some(())
    }

    fn quantified(&self) -> bool {
        matches!(self.peek(), Some(b'*' | b'+' | b'?' | b'{'))
    }

    /// The outer option refuses the expression.
    fn quantifier(&mut self) -> Option<Option<(u32, u32, Mode)>> {
        let (least, most) = match self.peek() {
            Some(b'*') => (0, u32::MAX),
            Some(b'+') => (1, u32::MAX),
            Some(b'?') => (0, 1),
            Some(b'{') => {
                self.at += 1;
                let least = self.number()?;
                let most = if !self.eat(b",") {
                    least
                } else if self.peek() == Some(b'}') {
                    u32::MAX
                } else {
                    self.number()?
                };
                if self.peek() != Some(b'}') || most < least {
                    return None;
                }
                // PCRE refuses these numbers.
                if least > LARGEST || most != u32::MAX && most > LARGEST {
                    return None;
                }
                (least, most)
            }
            _ => return Some(None),
        };
        self.at += 1;
        let mode = if self.eat(b"+") {
            Mode::Possessive
        } else if self.eat(b"?") {
            Mode::Lazy
        } else {
            Mode::Greedy
        };
        Some(Some((least, most, mode)))
    }

    /// Read a group with everything before its quantifier.
    fn group(&mut self, count: &mut usize, folded: bool) -> Option<Item> {
        self.at += 1;
        let scope = |reset, fold| Scope { reset, fold };
        let item = if self.eat(b"*:") {
            let position = self.at - 1;
            let mark = self.number()?;
            self.marks.push((mark, position));
            Item::Mark(mark)
        } else if self.eat(b"?|") {
            self.plain(count, scope(true, folded))?
        } else if self.eat(b"?:") {
            self.plain(count, scope(false, folded))?
        } else if self.eat(b"?i:") {
            self.plain(count, scope(false, true))?
        } else if self.eat(b"?>") {
            Item::Atomic(vec![self.plain(count, scope(false, folded))?])
        } else if self.eat(b"?=") {
            self.look(count, folded, false)?
        } else if self.eat(b"?!") {
            self.look(count, folded, true)?
        } else if self.eat(b"?<=") {
            self.behind(folded, false)?
        } else if self.eat(b"?<!") {
            self.behind(folded, true)?
        } else {
            let index = *count + 1;
            if index > CAPTURES {
                return None;
            }
            *count = index;
            if self.eat(b"?P<") || self.eat(b"?<") {
                let length = self.input[self.at..]
                    .iter()
                    .take_while(|byte| byte.is_ascii_alphanumeric() || **byte == b'_')
                    .count();
                let name = self.input[self.at..self.at + length].to_vec();
                self.at += length;
                if name.first().is_none_or(u8::is_ascii_digit)
                    || !self.eat(b">")
                    || self.names.iter().any(|(_, other)| *other == name)
                {
                    return None;
                }
                self.names.push((index as u8, name));
            } else if self.peek() == Some(b'?') || self.peek() == Some(b'*') {
                return None;
            }
            let branches = self.branches(count, scope(false, folded))?;
            grouped(Some(index as u8), branches)
        };
        self.eat(b")").then_some(item)
    }

    fn plain(&mut self, count: &mut usize, scope: Scope) -> Option<Item> {
        Some(grouped(None, self.branches(count, scope)?))
    }

    fn look(&mut self, count: &mut usize, folded: bool, negative: bool) -> Option<Item> {
        let body = vec![self.plain(
            count,
            Scope {
                reset: false,
                fold: folded,
            },
        )?];
        Some(Item::Look { body, negative })
    }

    fn behind(&mut self, folded: bool, negative: bool) -> Option<Item> {
        let mut text = vec![];
        for item in self.sequence(&mut 0, folded)? {
            match item {
                Item::Byte(byte) if byte < 128 => text.push(byte),
                _ => return None,
            }
        }
        Some(Item::Behind { text, negative })
    }

    fn repeated(&mut self, item: Item) -> Option<Item> {
        let Some((least, most, mode)) = self.quantifier()? else {
            return Some(item);
        };
        if !matches!(
            item,
            Item::Group { .. } | Item::Words { .. } | Item::Atomic(_)
        ) {
            return None;
        }
        // An iteration without a character has rules of its own.
        let body = vec![item];
        if !consumes(&body) {
            return None;
        }
        let greedy = if mode == Mode::Possessive {
            Mode::Greedy
        } else {
            mode
        };
        let item = match (least, most) {
            (0, 1) => Item::Optional(body, greedy),
            (0 | 1, u32::MAX) => Item::Loop(body, greedy, least == 1),
            _ => return None,
        };
        Some(if mode == Mode::Possessive {
            Item::Atomic(vec![item])
        } else {
            item
        })
    }

    fn escape(&mut self) -> Option<Escape> {
        let byte = *self.input.get(self.at + 1)?;
        self.at += 2;
        Some(match byte {
            b'd' => Escape::Set(DIGITS),
            b'D' => Escape::Set(!DIGITS),
            b'w' => Escape::Set(WORD),
            b'W' => Escape::Set(!WORD),
            b's' => Escape::Set(SPACE),
            b'S' => Escape::Set(!SPACE),
            b'1'..=b'9' if !self.peek().is_some_and(|next| next.is_ascii_digit()) => {
                Escape::Again(byte - b'0')
            }
            b'0'..=b'9' | b'a'..=b'z' | b'A'..=b'Z' | 128.. => return None,
            _ => Escape::Byte(byte),
        })
    }

    fn class(&mut self, folded: bool) -> Option<u128> {
        let negated = self.eat(b"^");
        let mut set = 0;
        let mut previous = None;
        let mut begins = true;
        loop {
            let byte = self.peek()?;
            let member = match byte {
                b']' if begins => return None,
                b']' => {
                    self.at += 1;
                    break;
                }
                b'[' if matches!(self.input.get(self.at + 1), Some(b':' | b'.' | b'=')) => {
                    return None;
                }
                b'\\' => self.escape()?,
                _ => {
                    self.at += 1;
                    Escape::Byte(byte)
                }
            };
            begins = false;
            let dash = self.peek() == Some(b'-') && self.input.get(self.at + 1) != Some(&b']');
            // The character before a dash that follows a range or a class.
            if previous == Some(()) && byte == b'-' && self.peek() != Some(b']') {
                return None;
            }
            previous = None;
            match member {
                Escape::Again(_) => return None,
                Escape::Set(members) => {
                    if dash {
                        return None;
                    }
                    set |= members;
                    previous = Some(());
                }
                // It has no effect on an ASCII subject.
                Escape::Byte(128..) if dash => return None,
                Escape::Byte(128..) => {}
                Escape::Byte(start) if dash => {
                    self.at += 1;
                    let end = match self.peek()? {
                        b'\\' => self.escape()?,
                        b'[' => return None,
                        byte => {
                            self.at += 1;
                            Escape::Byte(byte)
                        }
                    };
                    let Escape::Byte(end) = end else {
                        return None;
                    };
                    if end >= 128 || end < start {
                        return None;
                    }
                    set |= range(start, end);
                    previous = Some(());
                }
                Escape::Byte(byte) => set |= 1 << byte,
            }
        }
        if folded {
            set = fold(set);
        }
        Some(if negated { !set } else { set })
    }
}

enum Escape {
    Byte(u8),
    Set(u128),
    Again(u8),
}

type Target = u32;

enum Node {
    Byte {
        byte: u8,
        next: Target,
    },
    Text {
        text: Box<[u8]>,
        next: Target,
    },
    Folded {
        byte: u8,
        next: Target,
    },
    Repeat {
        set: Set,
        least: u32,
        most: u32,
        mode: Mode,
        /// No character of the set can start what follows.
        exclusive: bool,
        next: Target,
    },
    /// One of these words, none of which starts another one.
    Words {
        list: u8,
        next: Target,
    },
    Choice(Box<[(Set, bool, Target)]>),
    Open {
        index: u8,
        next: Target,
    },
    Close {
        index: u8,
        next: Target,
    },
    Atomic {
        body: Target,
        next: Target,
    },
    Look {
        body: Target,
        negative: bool,
        next: Target,
    },
    Behind {
        text: Box<[u8]>,
        negative: bool,
        next: Target,
    },
    Again {
        index: u8,
        next: Target,
    },
    Mark {
        mark: u32,
        next: Target,
    },
    /// The end of the subject.
    End,
    /// The end of an assertion or of an atomic group.
    Accept,
}

pub(super) struct Program {
    nodes: Vec<Node>,
    lists: Vec<List>,
    start: Target,
    names: Vec<(u8, Vec<u8>)>,
    offset: Option<u32>,
    /// No capture is higher than FEW.
    few: bool,
    /// How often a search took too many steps lately.
    slow: Cell<u32>,
}

/// Words in their order, all in one text.
struct List {
    first: Set,
    text: Vec<u8>,
    /// Where each word ends.
    ends: Vec<u32>,
    /// The first word that starts with this character or a higher one.
    index: [u16; 129],
}

impl List {
    fn new(words: &[Vec<u8>]) -> Self {
        let mut text = Vec::new();
        let mut ends = Vec::with_capacity(words.len());
        for word in words {
            text.extend_from_slice(word);
            ends.push(text.len() as u32);
        }
        let mut index = [0; 129];
        for (byte, first) in index.iter_mut().enumerate() {
            *first = words.partition_point(|word| usize::from(word[0]) < byte) as u16;
        }
        Self {
            first: Set::new(starts(words)),
            text,
            ends,
            index,
        }
    }

    /// The length of the only word that starts this text, or zero.
    fn find(&self, text: &[u8]) -> usize {
        let Some(&byte) = text.first().filter(|byte| self.first.has(**byte)) else {
            return 0;
        };
        let byte = usize::from(byte);
        let words = usize::from(self.index[byte])..usize::from(self.index[byte + 1]);
        for word in words {
            let start = match word {
                0 => 0,
                _ => self.ends[word - 1] as usize,
            };
            let word = &self.text[start..self.ends[word] as usize];
            if text.starts_with(word) {
                return word.len();
            }
        }
        0
    }
}

/// The same characters as in a mask, with a cheaper test.
#[derive(Clone, Copy)]
struct Set([u64; 2]);

impl Set {
    fn new(mask: u128) -> Self {
        Self([mask as u64, (mask >> 64) as u64])
    }

    #[inline(always)]
    fn has(self, byte: u8) -> bool {
        self.0[usize::from(byte >> 6 & 1)] >> (byte & 63) & 1 == 1
    }
}

struct Builder {
    nodes: Vec<Node>,
    lists: Vec<Vec<Vec<u8>>>,
}

impl Builder {
    fn add(&mut self, node: Node) -> Target {
        self.nodes.push(node);
        self.nodes.len() as Target - 1
    }

    /// Add the items before a node, from the last one to the first one.
    fn sequence(&mut self, items: &[Item], mut next: Target, mut after: First) -> Target {
        let mut end = items.len();
        while let Some(item) = items[..end].last() {
            let start = if matches!(item, Item::Byte(_)) {
                items[..end]
                    .iter()
                    .rposition(|item| !matches!(item, Item::Byte(_)))
                    .map_or(0, |index| index + 1)
            } else {
                end - 1
            };
            next = if let Item::Byte(_) = item {
                let text = items[start..end]
                    .iter()
                    .filter_map(|item| match item {
                        Item::Byte(byte) => Some(*byte),
                        _ => None,
                    })
                    .collect::<Box<[u8]>>();
                self.add(match *text {
                    [byte] => Node::Byte { byte, next },
                    _ => Node::Text { text, next },
                })
            } else {
                self.item(item, next, after)
            };
            after = first(&items[start..end], after);
            end = start;
        }
        next
    }

    fn choice(&mut self, branches: &[Vec<Item>], next: Target, after: First) -> Target {
        if let [branch] = branches {
            return self.sequence(branch, next, after);
        }
        let targets = branches
            .iter()
            .map(|branch| {
                let target = self.sequence(branch, next, after);
                first(branch, after).way(target)
            })
            .collect();
        self.add(Node::Choice(targets))
    }

    fn ordered(mode: Mode, body: (First, Target), rest: (First, Target)) -> Node {
        let (body, rest) = (body.0.way(body.1), rest.0.way(rest.1));
        Node::Choice(if mode == Mode::Lazy {
            Box::new([rest, body])
        } else {
            Box::new([body, rest])
        })
    }

    fn item(&mut self, item: &Item, next: Target, after: First) -> Target {
        match item {
            Item::Byte(byte) => self.add(Node::Byte { byte: *byte, next }),
            Item::Folded(byte) => self.add(Node::Folded { byte: *byte, next }),
            Item::Repeat {
                set,
                least,
                most,
                mode,
            } => self.add(Node::Repeat {
                set: Set::new(*set),
                least: *least,
                most: *most,
                mode: *mode,
                exclusive: set & after.set == 0,
                next,
            }),
            Item::Group { capture, branches } => {
                let end = match capture {
                    Some(index) => self.add(Node::Close {
                        index: *index,
                        next,
                    }),
                    None => next,
                };
                let body = self.choice(branches, end, after);
                match capture {
                    Some(index) => self.add(Node::Open {
                        index: *index,
                        next: body,
                    }),
                    None => body,
                }
            }
            Item::Words { capture, words } => {
                let list = self
                    .lists
                    .iter()
                    .position(|list| list == words)
                    .unwrap_or_else(|| {
                        self.lists.push(words.clone());
                        self.lists.len() - 1
                    }) as u8;
                let Some(index) = *capture else {
                    return self.add(Node::Words { list, next });
                };
                let next = self.add(Node::Close { index, next });
                let next = self.add(Node::Words { list, next });
                self.add(Node::Open { index, next })
            }
            Item::Optional(body, mode) => {
                let first = first(body, after);
                let body = self.sequence(body, next, after);
                let choice = Self::ordered(*mode, (first, body), (after, next));
                self.add(choice)
            }
            Item::Loop(body, mode, once) => {
                let first = first(body, after);
                let choice = self.add(Node::Accept);
                let body = self.sequence(body, choice, first.or(after));
                self.nodes[choice as usize] = Self::ordered(*mode, (first, body), (after, next));
                if *once { body } else { choice }
            }
            Item::Atomic(body) => {
                let accept = self.add(Node::Accept);
                let body = self.sequence(body, accept, First::ANY);
                self.add(Node::Atomic { body, next })
            }
            Item::Look { body, negative } => {
                let accept = self.add(Node::Accept);
                let body = self.sequence(body, accept, First::ANY);
                self.add(Node::Look {
                    body,
                    negative: *negative,
                    next,
                })
            }
            Item::Behind { text, negative } => self.add(Node::Behind {
                text: text.clone().into_boxed_slice(),
                negative: *negative,
                next,
            }),
            Item::Again(index) => self.add(Node::Again {
                index: *index,
                next,
            }),
            Item::Mark(mark) => self.add(Node::Mark { mark: *mark, next }),
        }
    }
}

/// Split "{^...$}flags" as PCRE does in PHP. The braces must be balanced.
fn delimited(regex: &[u8]) -> Option<(&[u8], &[u8])> {
    let content = regex.strip_prefix(b"{")?;
    let mut depth = 1;
    let mut at = 0;
    loop {
        match content.get(at)? {
            b'\\' => at += 1,
            b'{' => depth += 1,
            b'}' => {
                depth -= 1;
                if depth == 0 {
                    break;
                }
            }
            _ => {}
        }
        at += 1;
    }
    let body = content[..at].strip_prefix(b"^")?.strip_suffix(b"$")?;
    // An escaped dollar is literal text.
    let slashes = body.iter().rev().take_while(|byte| **byte == b'\\').count();
    (slashes % 2 == 0).then_some((body, &content[at + 1..]))
}

/// The result of a search.
pub(super) struct Found {
    pub(super) mark: Option<u32>,
    captures: [(u32, u32); CAPTURES + 1],
    /// One more than the highest capture that matched.
    pub(super) count: usize,
}

impl Found {
    /// PHP reads a capture without a match before another one as "".
    pub(super) fn capture<'a>(&self, subject: &'a [u8], index: usize) -> Option<&'a [u8]> {
        if index >= self.count {
            return None;
        }
        let (start, end) = self.captures[index];
        Some(subject.get(start as usize..end as usize).unwrap_or(b""))
    }
}

impl Program {
    pub(super) fn new(regex: &[u8]) -> Option<Self> {
        let (body, flags) = delimited(regex)?;
        let has = |flag| flags.contains(&flag);
        if !has(b'D') || flags.iter().any(|flag| !b"sDui".contains(flag)) {
            return None;
        }
        // PHP reports such an expression.
        if has(b'u') && std::str::from_utf8(body).is_err() {
            return None;
        }
        // A few characters outside of ASCII are variants of "k" and "s".
        if !body.is_ascii() && (has(b'i') || body.windows(3).any(|text| text == b"?i:")) {
            return None;
        }
        let mut parser = Parser {
            input: body,
            at: 0,
            all: has(b's'),
            names: vec![],
            marks: vec![],
            depth: 0,
        };
        let mut count = 0;
        let items = parser.sequence(&mut count, has(b'i'))?;
        // "^" and "$" only belong to the first and the last branch, so another
        // branch here is refused.
        if parser.at != body.len() {
            return None;
        }
        // The name of a mark is its position in the list of expressions.
        let mut offset = None;
        for (mark, position) in &parser.marks {
            let start = mark.checked_sub(u32::try_from(position + 2).ok()?)?;
            if *offset.get_or_insert(start) != start {
                return None;
            }
        }
        let mut builder = Builder {
            nodes: vec![Node::End],
            lists: vec![],
        };
        let end = First {
            set: 0,
            empty: true,
        };
        let start = builder.sequence(&items, 0, end);
        if builder.lists.len() > LISTS {
            return None;
        }
        Some(Self {
            nodes: builder.nodes,
            lists: builder.lists.iter().map(|list| List::new(list)).collect(),
            start,
            names: parser.names,
            offset,
            few: count <= FEW,
            slow: Cell::new(0),
        })
    }

    pub(super) fn names(&self) -> impl Iterator<Item = (usize, &[u8])> {
        self.names
            .iter()
            .map(|(index, name)| (usize::from(*index), name.as_slice()))
    }

    /// The position that all the marks count from.
    pub(super) fn offset(&self) -> Option<u32> {
        self.offset
    }

    /// Search from the start of an ASCII subject, without the excluded marks.
    /// The outer option leaves the search to PCRE.
    pub(super) fn find(&self, subject: &[u8], excluded: &[u32]) -> Option<Option<Found>> {
        if subject.len() > SUBJECT || self.slow.get() >= TOO_SLOW || !subject.is_ascii() {
            return None;
        }
        let mut search = Search {
            nodes: &self.nodes,
            lists: &self.lists,
            subject,
            excluded,
            few: self.few,
            steps: 0,
            depth: 0,
            stopped: false,
            mark: None,
            end: 0,
            open: [0; CAPTURES + 1],
            captures: [UNSET; CAPTURES + 1],
            words: [(u32::MAX, 0); LISTS],
        };
        let found = search.run(self.start, 0, None);
        let slow = self.slow.get();
        self.slow.set(if search.steps > USUAL {
            slow + 2
        } else {
            slow.saturating_sub(1)
        });
        if search.stopped {
            return None;
        }
        if !found {
            return Some(None);
        }
        Some(Some({
            let count = search
                .captures
                .iter()
                .rposition(|capture| *capture != UNSET)
                .map_or(1, |index| index + 1);
            Found {
                mark: search.mark,
                captures: search.captures,
                count,
            }
        }))
    }
}

struct Search<'a> {
    nodes: &'a [Node],
    lists: &'a [List],
    subject: &'a [u8],
    excluded: &'a [u32],
    few: bool,
    steps: u32,
    depth: u32,
    stopped: bool,
    mark: Option<u32>,
    /// Where the last assertion or atomic group ended.
    end: usize,
    open: [u32; CAPTURES + 1],
    captures: [(u32, u32); CAPTURES + 1],
    /// The last position of each list of words, with the length found there.
    words: [(u32, u32); LISTS],
}

impl Search<'_> {
    /// Try one of several ways. The captures only change if it matches.
    #[inline]
    fn attempt(&mut self, node: Target, at: usize, mark: Option<u32>) -> bool {
        if self.depth == DEPTH {
            self.stopped = true;
            return false;
        }
        self.depth += 1;
        let found = if self.few {
            self.restored::<{ FEW + 1 }>(node, at, mark)
        } else {
            self.restored::<{ CAPTURES + 1 }>(node, at, mark)
        };
        self.depth -= 1;
        found
    }

    /// Run with a copy of the first captures only, because most ways fail soon.
    #[inline]
    fn restored<const N: usize>(&mut self, node: Target, at: usize, mark: Option<u32>) -> bool {
        let captures: [_; N] = std::array::from_fn(|index| self.captures[index]);
        let open: [_; N] = std::array::from_fn(|index| self.open[index]);
        let found = self.run(node, at, mark);
        if !found {
            self.captures[..N].copy_from_slice(&captures);
            self.open[..N].copy_from_slice(&open);
        }
        found
    }

    #[inline]
    fn word(&mut self, list: usize, at: usize) -> usize {
        let (position, length) = self.words[list % LISTS];
        if position as usize == at {
            return length as usize;
        }
        let length = self.lists[list].find(&self.subject[at..]);
        self.words[list % LISTS] = (at as u32, length as u32);
        length
    }

    fn run(&mut self, mut node: Target, mut at: usize, mut mark: Option<u32>) -> bool {
        let subject = self.subject;
        loop {
            self.steps += 1;
            if self.steps > STEPS || self.stopped {
                self.stopped = true;
                return false;
            }
            let nodes = self.nodes;
            match &nodes[node as usize] {
                Node::Byte { byte, next } => {
                    if subject.get(at) != Some(byte) {
                        return false;
                    }
                    at += 1;
                    node = *next;
                }
                Node::Text { text, next } => {
                    if !subject[at..].starts_with(text) {
                        return false;
                    }
                    at += text.len();
                    node = *next;
                }
                Node::Folded { byte, next } => {
                    if !subject
                        .get(at)
                        .is_some_and(|other| other.eq_ignore_ascii_case(byte))
                    {
                        return false;
                    }
                    at += 1;
                    node = *next;
                }
                Node::Repeat {
                    set,
                    least,
                    most,
                    mode,
                    exclusive,
                    next,
                } => {
                    let (least, most) = (*least as usize, *most as usize);
                    let rest = &subject[at..];
                    let rest = &rest[..rest.len().min(most)];
                    let length = rest
                        .iter()
                        .position(|byte| !set.has(*byte))
                        .unwrap_or(rest.len());
                    if length < least {
                        return false;
                    }
                    node = *next;
                    if *exclusive || *mode == Mode::Possessive || length == least {
                        at += length;
                        continue;
                    }
                    if *mode == Mode::Lazy {
                        for shorter in least..length {
                            if self.attempt(node, at + shorter, mark) {
                                return true;
                            }
                        }
                        at += length;
                    } else {
                        for longer in (least + 1..=length).rev() {
                            if self.attempt(node, at + longer, mark) {
                                return true;
                            }
                        }
                        at += least;
                    }
                }
                Node::Words { list, next } => {
                    let length = self.word(usize::from(*list), at);
                    if length == 0 {
                        return false;
                    }
                    at += length;
                    node = *next;
                }
                Node::Choice(branches) => {
                    let next = subject.get(at).copied();
                    let mut last = None;
                    for (first, empty, target) in branches {
                        if next.map_or(*empty, |byte| first.has(byte))
                            && let Some(previous) = last.replace(*target)
                            && self.attempt(previous, at, mark)
                        {
                            return true;
                        }
                    }
                    let Some(target) = last else {
                        return false;
                    };
                    node = target;
                }
                Node::Open { index, next } => {
                    self.open[usize::from(*index)] = at as u32;
                    node = *next;
                }
                Node::Close { index, next } => {
                    let index = usize::from(*index);
                    self.captures[index] = (self.open[index], at as u32);
                    node = *next;
                }
                Node::Atomic { body, next } => {
                    if !self.attempt(*body, at, mark) {
                        return false;
                    }
                    at = self.end;
                    mark = self.mark;
                    node = *next;
                }
                Node::Look {
                    body,
                    negative,
                    next,
                } => {
                    let captures = self.captures;
                    let found = self.attempt(*body, at, mark);
                    if found == *negative {
                        return false;
                    }
                    if *negative {
                        self.captures = captures;
                    }
                    node = *next;
                }
                Node::Behind {
                    text,
                    negative,
                    next,
                } => {
                    if subject[..at].ends_with(text) == *negative {
                        return false;
                    }
                    node = *next;
                }
                Node::Again { index, next } => {
                    let (start, end) = self.captures[usize::from(*index)];
                    // An unset group never matches.
                    let Some(text) = subject.get(start as usize..end as usize) else {
                        return false;
                    };
                    if !subject[at..].starts_with(text) {
                        return false;
                    }
                    at += text.len();
                    node = *next;
                }
                Node::Mark { mark: name, next } => {
                    if self.excluded.contains(name) {
                        return false;
                    }
                    mark = Some(*name);
                    node = *next;
                }
                Node::End => {
                    self.mark = mark;
                    return at == subject.len();
                }
                Node::Accept => {
                    self.mark = mark;
                    self.end = at;
                    return true;
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::Program;

    /// The mark and the captures, or None without a match.
    fn find(regex: &str, subject: &str, excluded: &[u32]) -> Option<(u32, Vec<String>)> {
        let program = Program::new(regex.as_bytes()).expect(regex);
        let found = program
            .find(subject.as_bytes(), excluded)
            .expect("Few steps")?;
        let captures = (1..found.count)
            .map(|index| {
                let text = found.capture(subject.as_bytes(), index).unwrap();
                String::from_utf8(text.to_vec()).unwrap()
            })
            .collect();
        Some((found.mark.unwrap_or(0), captures))
    }

    fn captures(list: &[&str]) -> Vec<String> {
        list.iter().map(ToString::to_string).collect()
    }

    const ROUTES: &str = concat!(
        r"{^(?",
        r"|/(en|fr|pt_BR)/_components/([^/]++)(?:/([^/]++))?(*:56)",
        r"|/(en|fr|pt_BR)?(*:78)",
        r"|/(en|fr|pt_BR)/admin(?",
        r"|(*:108)",
        r"|/([1-9][0-9]*)(*:130)",
        r")",
        r"|/(en|fr|pt_BR)/posts/([A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)(*:192)",
        r")/?$}sDu",
    );

    #[test]
    fn the_first_route_in_order_wins() {
        for (path, expected) in [
            ("/en", Some((78, captures(&["en"])))),
            ("/", Some((78, captures(&[])))),
            ("/pt_BR/admin/", Some((108, captures(&["pt_BR"])))),
            ("/fr/admin/12", Some((130, captures(&["fr", "12"])))),
            ("/fr/admin/012", None),
            (
                "/en/posts/a-b1-c/",
                Some((192, captures(&["en", "a-b1-c"]))),
            ),
            ("/en/posts/a--b", None),
            (
                "/en/_components/a/b",
                Some((56, captures(&["en", "a", "b"]))),
            ),
            ("/en/_components/a/", Some((56, captures(&["en", "a"])))),
            ("/de/admin", None),
            ("", None),
        ] {
            assert_eq!(find(ROUTES, path, &[]), expected, "{path}");
        }
        assert_eq!(find(ROUTES, "/en", &[78]), None);
    }

    #[test]
    fn marks_share_one_origin() {
        assert_eq!(Program::new(ROUTES.as_bytes()).unwrap().offset(), Some(0));
        assert!(Program::new(b"{^(?|/a(*:3)|/b(*:4))/?$}sD").is_none());
    }

    #[test]
    fn a_shared_start_keeps_the_order_of_the_attempts() {
        // "a" is also the start of "ab", so both ways count for each branch.
        let regex = "{^(?|(a|ab)(c|bcd)(?:x|(d*))|(a|ab)(c|bcd)d)$}sD";
        assert_eq!(
            find(regex, "abcd", &[]).unwrap().1,
            captures(&["a", "bcd", ""])[..2]
                .to_vec()
                .into_iter()
                .chain([String::new()])
                .collect::<Vec<_>>()
        );
        assert_eq!(
            find("{^(?|(a|ab)c|(a|ab)bd)$}sD", "abd", &[]).unwrap().1,
            captures(&["a"])
        );
        assert_eq!(
            find("{^(?|(a+)(a+)b|(a+)(a+)c)$}sD", "aaac", &[])
                .unwrap()
                .1,
            captures(&["aa", "a"])
        );
    }

    #[test]
    fn quantifiers_give_back_what_they_can() {
        for (regex, subject, expected) in [
            ("{^(.*)(\\d+)$}sD", "ab12", Some(captures(&["ab1", "2"]))),
            ("{^(.*?)(\\d+)$}sD", "ab12", Some(captures(&["ab", "12"]))),
            ("{^(.*+)(\\d+)$}sD", "ab12", None),
            (
                "{^(a{2,3})(a*)$}sD",
                "aaaaa",
                Some(captures(&["aaa", "aa"])),
            ),
            ("{^(?>a|ab)c$}sD", "abc", None),
            ("{^(?:(a)|b)*$}sD", "ab", Some(captures(&["a"]))),
            ("{^(?:(a)|b)++$}sD", "abb", Some(captures(&["a"]))),
            ("{^(x)?(y)$}sD", "y", Some(captures(&["", "y"]))),
            ("{^(?!draft)([a-z]+)$}sD", "drafts", None),
            (
                "{^(?=(\\w+))\\w(.*)$}sD",
                "ab",
                Some(captures(&["ab", "b"])),
            ),
            (
                "{^(\\d+)-(?:0[1-9]|(?<!02-)3[01])$}sD",
                "03-31",
                Some(captures(&["03"])),
            ),
            ("{^02-(?:(?<!02-)3[01])$}sD", "02-31", None),
            (
                "{^(?i:(?:(?:[^./]*+\\.)++))/(a)$}sD",
                "x.y./a",
                Some(captures(&["a"])),
            ),
            ("{^(?i:A[b-c]\\-)$}sD", "aC-", Some(vec![])),
            ("{^.$}D", "\n", None),
            ("{^(\\w+)-\\1$}sD", "ab-ab", Some(captures(&["ab"]))),
        ] {
            assert_eq!(
                find(regex, subject, &[]).map(|found| found.1),
                expected,
                "{regex} {subject}"
            );
        }
    }

    #[test]
    fn names_follow_their_group() {
        let program = Program::new(br"{^(?P<tenant>[^\.]++)\.(?P<zone>eu|us)$}sDi").unwrap();
        assert_eq!(
            program.names().collect::<Vec<_>>(),
            [(1, b"tenant".as_slice()), (2, b"zone")]
        );
        assert!(program.find("\u{e9}".as_bytes(), &[]).is_none());
    }

    #[test]
    fn other_syntax_is_refused() {
        for regex in [
            "{^a$}s",
            "{^a}D",
            "{a$}D",
            "#^a$#D",
            "{^a|b$}D",
            "{^\\d{2}a|\\d{2}b$}D",
            "{^(a)\\1$}Di",
            "{^(?i:(a)\\1)$}D",
            "{^\\d{1,65536}$}D",
            "{^\\d{65536,}$}D",
            "{^a\\$}D",
            "{^\\bA$}D",
            "{^\\p{L}+$}Du",
            "{^a{,3}$}D",
            "{^a{3$}D",
            "{^[[:alpha:]]$}D",
            "{^[]a]$}D",
            "{^[\\w-z]$}D",
            "{^[a-z-9]$}D",
            "{^[z-a]$}D",
            "{^(?-i:a)$}D",
            "{^(a?)*$}D",
            "{^(a){2}$}D",
            "{^\u{e9}?$}Du",
            "{^[a-\u{e9}]$}Du",
            "{^(?i:\u{17f})$}Du",
            "{^a^b$}D",
            "{^(a$}D",
            "{^a)$}D",
            "{^(?P<n>a)(?P<n>b)$}D",
            "{^\\2(a)$}D",
            "{^a$}Dx",
            "{^a**$}D",
        ] {
            assert!(Program::new(regex.as_bytes()).is_none(), "{regex}");
        }
        assert!(Program::new(b"{^(?:a|\xff)$}Du").is_none());
    }

    #[test]
    fn costly_searches_stop() {
        let program = Program::new(b"{^(?:(a+)+)+b$}sD").unwrap();
        assert!(program.find(&[b'a'; 60], &[]).is_none());
        assert!(program.find(&[b'a'; 3000], &[]).is_none());
    }

    #[test]
    fn many_routes_share_their_first_variable() {
        let routes = (0..100)
            .map(|index| format!("|(?i:shop{index}\\.org)\\./([a-z]+)/(\\d+)/p{index}"))
            .collect::<String>();
        let program = Program::new(format!("{{^(?{routes})$}}sD").as_bytes()).unwrap();
        for _ in 0..100 {
            let found = program.find(b"Shop99.org./ab/12/p99", &[]).unwrap();
            assert_eq!(found.unwrap().count, 3);
            assert!(
                program
                    .find(b"shop99.org./ab/12/p98", &[])
                    .unwrap()
                    .is_none()
            );
        }
    }

    #[test]
    fn an_expression_with_many_costly_searches_is_left_to_pcre() {
        let routes = (0..100)
            .map(|index| format!("|/([a-z]+)([a-z\\d]+)/p{index}"))
            .collect::<String>();
        let program = Program::new(format!("{{^(?{routes})$}}sD").as_bytes()).unwrap();
        let costly = |_| program.find(b"/abc12/p99", &[]).is_some();
        assert!(costly(0));
        for _ in 0..100 {
            assert!(program.find(b"/abc12/p0", &[]).unwrap().is_some());
        }
        assert_eq!((0..100).filter(|index| costly(*index)).count(), 16);
        assert!(program.find(b"/abc12/p0", &[]).is_none());
    }
}
