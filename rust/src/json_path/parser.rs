//! A strict subset of RFC 9535 that PHP accepts and reads in the same way.
//! JsonCrawler also refuses some valid queries: they are not in this subset.

const LENGTH: usize = 1000;
const DEPTH: u32 = 16;
/// PHP refuses a filter with more than 100 nested operators, and it nests each
/// operator of a chain.
const TESTS: usize = 64;

pub struct Query {
    pub segments: Vec<Segment>,
    pub functions: bool,
    pub length: usize,
}

pub struct Segment {
    pub recursive: bool,
    pub selectors: Vec<Selector>,
    pub length: usize,
}

pub enum Selector {
    Name(Vec<u8>),
    Index(i64),
    Wildcard,
    Slice(Option<i64>, Option<i64>, i64),
    Filter(Filter),
}

pub enum Filter {
    And(Box<Filter>, Box<Filter>),
    Or(Box<Filter>, Box<Filter>),
    Not(Box<Filter>),
    Test(Test),
}

pub struct Test {
    pub length: usize,
    pub left: Operand,
    pub comparison: Option<(Operator, Operand)>,
}

#[derive(Clone, Copy)]
pub enum Operator {
    Equal,
    Different,
    LessOrEqual,
    GreaterOrEqual,
    Less,
    Greater,
}

pub enum Operand {
    Null,
    Bool(bool),
    Integer(i64),
    Float(f64),
    Text(Vec<u8>),
    Path(Vec<Segment>),
    Count(Vec<Segment>),
    Length(Vec<Segment>),
}

struct Parser<'a> {
    text: &'a [u8],
    at: usize,
    tests: usize,
    functions: bool,
}

pub fn parse(text: &[u8]) -> Option<Query> {
    if text.len() > LENGTH {
        return None;
    }
    let mut parser = Parser {
        text,
        at: 0,
        tests: 0,
        functions: false,
    };
    if !parser.take(b"$") {
        return None;
    }
    let segments = parser.segments(true)?;
    (parser.at == text.len()).then_some(Query {
        segments,
        functions: parser.functions,
        length: text.len(),
    })
}

impl Parser<'_> {
    fn peek(&self) -> Option<u8> {
        self.text.get(self.at).copied()
    }

    fn take(&mut self, expected: &[u8]) -> bool {
        let found = self.text[self.at..].starts_with(expected);
        if found {
            self.at += expected.len();
        }
        found
    }

    fn spaces(&mut self) {
        while self.take(b" ") {}
    }

    /// The segments of a query, or the names and indexes of a filter operand.
    fn segments(&mut self, query: bool) -> Option<Vec<Segment>> {
        let mut segments = Vec::new();
        loop {
            let start = self.at;
            let recursive = query && self.take(b"..");
            let selectors = if self.take(b"[") {
                let selectors = self.selectors(query)?;
                if !self.take(b"]") {
                    return None;
                }
                selectors
            } else if recursive || self.take(b".") {
                if query && self.take(b"*") {
                    vec![Selector::Wildcard]
                } else {
                    vec![Selector::Name(self.name()?)]
                }
            } else {
                return Some(segments);
            };
            segments.push(Segment {
                recursive,
                selectors,
                length: self.at - start,
            });
        }
    }

    fn name(&mut self) -> Option<Vec<u8>> {
        let start = self.at;
        while self
            .peek()
            .is_some_and(|c| c.is_ascii_alphanumeric() || c == b'_')
        {
            self.at += 1;
        }
        let name = &self.text[start..self.at];
        // JsonPathTokenizer takes these names for literals in a filter.
        let literal = [&b"true"[..], b"false", b"null"]
            .iter()
            .any(|word| name.eq_ignore_ascii_case(word));
        (!literal && name.first().is_some_and(|c| !c.is_ascii_digit())).then(|| name.to_vec())
    }

    fn selectors(&mut self, query: bool) -> Option<Vec<Selector>> {
        if query && self.take(b"?") {
            self.spaces();
            let filter = self.or(0)?;
            return Some(vec![Selector::Filter(filter)]);
        }
        let mut selectors = Vec::new();
        loop {
            selectors.push(match self.peek()? {
                b'\'' | b'"' => Selector::Name(self.string()?),
                b'*' if query => {
                    self.at += 1;
                    Selector::Wildcard
                }
                _ => {
                    let start = self.integer()?;
                    if query && self.take(b":") {
                        let end = self.integer()?;
                        let step = if self.take(b":") {
                            self.integer()?.unwrap_or(1)
                        } else {
                            1
                        };
                        if step == 0 {
                            return None;
                        }
                        Selector::Slice(start, end, step)
                    } else {
                        Selector::Index(start?)
                    }
                }
            });
            if !query || !self.take(b",") {
                return Some(selectors);
            }
            self.spaces();
        }
    }

    /// Some(None) if there is no number here.
    fn integer(&mut self) -> Option<Option<i64>> {
        let start = self.at;
        self.take(b"-");
        let digits = self.at;
        while self.peek().is_some_and(|c| c.is_ascii_digit()) {
            self.at += 1;
        }
        if self.at == start {
            return Some(None);
        }
        let text = &self.text[start..self.at];
        let size = self.at - digits;
        if size == 0 || size > 9 || text == b"-0" || size > 1 && self.text[digits] == b'0' {
            return None;
        }
        Some(Some(std::str::from_utf8(text).ok()?.parse().ok()?))
    }

    /// PHP splits filters and lists at some characters, even in a string.
    fn string(&mut self) -> Option<Vec<u8>> {
        let quote = self.peek()?;
        self.at += 1;
        let start = self.at;
        while self.peek()? != quote {
            if !matches!(self.peek()?, b' ' | b'-' | b'_' | b'.' | b'/' | b':' | b'a'..=b'z' | b'A'..=b'Z' | b'0'..=b'9')
            {
                return None;
            }
            self.at += 1;
        }
        self.at += 1;
        Some(self.text[start..self.at - 1].to_vec())
    }

    fn or(&mut self, depth: u32) -> Option<Filter> {
        let mut filter = self.and(depth)?;
        while self.take(b"||") {
            self.spaces();
            filter = Filter::Or(Box::new(filter), Box::new(self.and(depth)?));
        }
        Some(filter)
    }

    fn and(&mut self, depth: u32) -> Option<Filter> {
        let mut filter = self.unary(depth)?;
        while self.take(b"&&") {
            self.spaces();
            filter = Filter::And(Box::new(filter), Box::new(self.unary(depth)?));
        }
        Some(filter)
    }

    fn unary(&mut self, depth: u32) -> Option<Filter> {
        if depth >= DEPTH {
            return None;
        }
        let negated = self.take(b"!");
        let filter = if self.take(b"(") {
            self.spaces();
            let filter = self.or(depth + 1)?;
            if !self.take(b")") {
                return None;
            }
            self.spaces();
            filter
        } else {
            let test = self.test()?;
            // PHP refuses the negation of a comparison without parentheses.
            if negated && test.comparison.is_some() {
                return None;
            }
            Filter::Test(test)
        };
        Some(if negated {
            Filter::Not(Box::new(filter))
        } else {
            filter
        })
    }

    fn test(&mut self) -> Option<Test> {
        self.tests += 1;
        if self.tests > TESTS {
            return None;
        }
        let start = self.at;
        let left = self.operand()?;
        self.spaces();
        let operator = [
            (&b"=="[..], Operator::Equal),
            (b"!=", Operator::Different),
            (b"<=", Operator::LessOrEqual),
            (b">=", Operator::GreaterOrEqual),
            (b"<", Operator::Less),
            (b">", Operator::Greater),
        ]
        .into_iter()
        .find(|(text, _)| self.take(text));
        let comparison = match operator {
            Some((_, operator)) => {
                self.spaces();
                let right = match self.peek()? {
                    b'@' => self.path()?,
                    _ => self.literal()?,
                };
                self.spaces();
                // PHP refuses to compare a function with a boolean.
                if !matches!(left, Operand::Path(_)) && !matches!(right, Operand::Integer(_)) {
                    return None;
                }
                // JsonPathTokenizer does not see that such a number is compared.
                let negative = match right {
                    Operand::Integer(value) => value < 0,
                    Operand::Float(value) => value.is_sign_negative(),
                    _ => false,
                };
                if negative && matches!(self.peek(), Some(b'&' | b'|')) {
                    return None;
                }
                Some((operator, right))
            }
            None if matches!(left, Operand::Path(_)) => None,
            None => return None,
        };
        Some(Test {
            length: self.at - start,
            left,
            comparison,
        })
    }

    /// The left side: PHP refuses some filters with a literal there.
    fn operand(&mut self) -> Option<Operand> {
        for (name, build) in [
            (
                &b"count("[..],
                Operand::Count as fn(Vec<Segment>) -> Operand,
            ),
            (b"length(", Operand::Length),
        ] {
            if self.take(name) {
                self.functions = true;
                let Operand::Path(segments) = self.path()? else {
                    return None;
                };
                return self.take(b")").then(|| build(segments));
            }
        }
        self.path()
    }

    fn path(&mut self) -> Option<Operand> {
        if !self.take(b"@") {
            return None;
        }
        let bracket = self.peek() == Some(b'[');
        let segments = self.segments(false)?;
        // PHP can read "@['a']['b']" as one selector, and then refuses it.
        (!bracket || segments.len() == 1).then_some(Operand::Path(segments))
    }

    fn literal(&mut self) -> Option<Operand> {
        if matches!(self.peek()?, b'\'' | b'"') {
            return self.string().map(Operand::Text);
        }
        for (text, value) in [
            (&b"true"[..], Operand::Bool(true)),
            (b"false", Operand::Bool(false)),
            (b"null", Operand::Null),
        ] {
            if self.take(text) {
                return self
                    .peek()
                    .is_none_or(|c| !c.is_ascii_alphanumeric())
                    .then_some(value);
            }
        }
        let start = self.at;
        let integer = self.integer()??;
        if !self.take(b".") {
            return Some(Operand::Integer(integer));
        }
        let digits = self.at;
        while self.peek().is_some_and(|c| c.is_ascii_digit()) {
            self.at += 1;
        }
        if self.at == digits || self.at - digits > 9 {
            return None;
        }
        let text = std::str::from_utf8(&self.text[start..self.at]).ok()?;
        Some(Operand::Float(text.parse().ok()?))
    }
}
