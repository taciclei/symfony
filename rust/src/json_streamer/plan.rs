//! The steps of a generated stream writer, read from its PHP code. The code has
//! few forms, all from PhpGenerator. PHP runs a writer that has any other line.

use std::cell::Cell;

const FLAGS: &str = r"\JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE";
const WRITER: &str = r"return static function (mixed $data, \Psr\Container\ContainerInterface $transformers, array $options): \Traversable {";
const TOO_DEEP: &str = r"Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Maximum stack depth exceeded');";
const FAILURE: &str =
    r"throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('";
const UNEXPECTED: &str = r#"throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value.', \get_debug_type("#;

/// What follows the text of a plan, so that it can be copied by blocks.
pub(super) const PADDING: &str = "                ";

/// Where a value comes from.
#[derive(Debug, PartialEq)]
pub(super) enum Source {
    Null,
    Local(usize),
    /// A property of a variable.
    Field(usize, usize),
    Property(Box<Source>, usize),
    Transformed {
        service: usize,
        value: Box<Source>,
        /// The object given to the transformer of a property.
        owner: Option<Box<Source>>,
    },
}

#[derive(Debug, PartialEq)]
pub(super) enum Kind {
    Array,
    Bool,
    Float,
    Int,
    Iterable,
    Object,
    Text,
}

#[derive(Debug, PartialEq)]
pub(super) enum Condition {
    /// Whether a value is null and "include_null_properties" is set.
    WrittenNull(usize),
    NotNull(usize),
    Null(usize),
    Bool(usize, bool),
    Always,
    Instance(usize, usize),
    Is(usize, Kind),
    List(usize),
    Depth(i64, i64),
    /// Whether the encoded value is a collection that is too deep.
    DeepCollection(i64),
    Full,
    NotEmpty,
}

/// How a loop prepares its keys.
#[derive(Clone, Copy, Debug, PartialEq)]
pub(super) enum Key {
    Unused,
    /// The text of the key.
    Text,
    /// The key with its quotes and its colon, or nothing if the flag is set.
    Member(usize),
}

#[derive(Debug, PartialEq)]
pub(super) struct Json {
    pub(super) source: Source,
    pub(super) depth: i64,
    pub(super) force: bool,
    pub(super) object: bool,
    /// Whether Rust can encode the arrays, as far as is known.
    pub(super) plain: Cell<bool>,
}

/// A flag tells whether a separator is needed, or whether a value is a list.
#[derive(Debug, PartialEq)]
pub(super) enum Step {
    Text(usize, usize),
    Separator(usize),
    SetFlag(usize, bool),
    Json(Json),
    Bool(Source),
    /// Encode a value apart, in a level that depends on the current depth.
    Encode(Json),
    Encoded,
    /// Write the key of the current entry.
    Key,
    Bracket(usize, u8, u8),
    /// Assign a variable. The steps that then write a property are known, whether
    /// it has a value or not, unless its null value is written.
    Assign(usize, Source, Option<(usize, usize)>),
    SetList(usize, usize),
    Unless(Condition, usize),
    Jump(usize),
    /// Start a loop, which ends with a jump to the next step.
    Loop(Source),
    Next {
        value: usize,
        key: Key,
        end: usize,
    },
    Call {
        routine: usize,
        source: Source,
        relative: bool,
        depth: i64,
    },
    TooDeep,
    Unexpected(Source),
    Yield,
    End,
}

#[derive(Default)]
pub(super) struct Routine {
    pub(super) steps: Vec<Step>,
    pub(super) values: usize,
    pub(super) flags: usize,
}

#[derive(Default)]
pub(super) struct Plan {
    /// The last one is the writer itself.
    pub(super) routines: Vec<Routine>,
    pub(super) text: String,
    pub(super) properties: Vec<String>,
    pub(super) services: Vec<String>,
    pub(super) classes: Vec<String>,
    /// The start of the message of the encoding errors.
    pub(super) error: String,
}

enum Block {
    If { otherwise: usize, ends: Vec<usize> },
    Loop { next: usize },
    Else { ends: Vec<usize> },
}

struct Parser<'a> {
    plan: Plan,
    generators: Vec<String>,
    names: Vec<&'a str>,
    flags: Vec<&'a str>,
    steps: Vec<Step>,
    blocks: Vec<Block>,
    /// The key of the last loop, and its first step.
    key: Option<&'a str>,
    loop_start: usize,
}

fn intern(list: &mut Vec<String>, name: String) -> usize {
    list.iter()
        .position(|known| *known == name)
        .unwrap_or_else(|| {
            list.push(name);
            list.len() - 1
        })
}

fn slot<'a>(list: &mut Vec<&'a str>, name: &'a str) -> usize {
    list.iter()
        .position(|known| *known == name)
        .unwrap_or_else(|| {
            list.push(name);
            list.len() - 1
        })
}

fn name(text: &str) -> Option<(&str, &str)> {
    let end = text
        .bytes()
        .position(|byte| !(byte.is_ascii_alphanumeric() || byte == b'_' || byte >= 0x80))
        .unwrap_or(text.len());
    (end > 0 && !text.as_bytes()[0].is_ascii_digit()).then(|| text.split_at(end))
}

/// A variable whose name has this prefix, and a number.
fn numbered<'a>(text: &'a str, prefix: &str) -> Option<(&'a str, &'a str)> {
    let (variable, rest) = name(text.strip_prefix('$')?)?;
    let number = variable.strip_prefix(prefix)?;
    (!number.is_empty() && number.bytes().all(|byte| byte.is_ascii_digit()))
        .then_some((variable, rest))
}

/// A string between single quotes, after the first one.
fn quoted(text: &str) -> Option<(String, &str)> {
    let mut value = String::new();
    let mut characters = text.char_indices();
    while let Some((index, character)) = characters.next() {
        match character {
            '\'' => return Some((value, &text[index + 1..])),
            '\\' => match characters.next()?.1 {
                escaped @ ('\\' | '\'') => value.push(escaped),
                _ => return None,
            },
            _ => value.push(character),
        }
    }
    None
}

fn number(text: &str) -> Option<(i64, &str)> {
    let end = text
        .bytes()
        .position(|byte| !byte.is_ascii_digit())
        .unwrap_or(text.len());
    Some((text[..end].parse().ok()?, &text[end..]))
}

impl<'a> Parser<'a> {
    fn source(&mut self, text: &'a str) -> Option<(Source, &'a str)> {
        let (mut source, mut rest) = if let Some(rest) = text.strip_prefix("$transformers->get('") {
            let (service, rest) = quoted(rest)?;
            let (value, rest) = self.source(rest.strip_prefix(")->transform(")?)?;
            let (owner, rest) = if let Some(rest) = rest.strip_prefix(", ['_current_object' => ") {
                let (owner, rest) = self.source(rest)?;
                (Some(Box::new(owner)), rest.strip_prefix("] + $options)")?)
            } else {
                (None, rest.strip_prefix(", $options)")?)
            };
            let service = intern(&mut self.plan.services, service);
            let value = Box::new(value);
            (
                Source::Transformed {
                    service,
                    value,
                    owner,
                },
                rest,
            )
        } else if let Some(rest) = text.strip_prefix("null") {
            (Source::Null, rest)
        } else {
            let (local, rest) = self.local(text)?;
            (Source::Local(local), rest)
        };
        while let Some(property) = rest.strip_prefix("->") {
            let (property, after) = name(property)?;
            // Two classes can have it, so each use has its own place.
            self.plan.properties.push(property.to_owned());
            let property = self.plan.properties.len() - 1;
            source = match source {
                Source::Local(local) => Source::Field(local, property),
                _ => Source::Property(Box::new(source), property),
            };
            rest = after;
        }
        Some((source, rest))
    }

    /// A variable that has a value.
    fn local(&mut self, text: &'a str) -> Option<(usize, &'a str)> {
        let (variable, rest) = name(text.strip_prefix('$')?)?;
        let known = variable == "data"
            || ["property", "value", "collection"]
                .iter()
                .any(|prefix| numbered(text, prefix).is_some());
        known.then(|| (slot(&mut self.names, variable), rest))
    }

    /// The arguments of json_encode(), until the depth.
    fn json(&mut self, text: &'a str) -> Option<(Json, &'a str)> {
        let text = text.strip_prefix(r"\json_encode(")?;
        let (source, rest, object) = match text.strip_prefix(r"\array_is_list($dict = ") {
            Some(text) => {
                let (source, rest) = self.source(text)?;
                (
                    source,
                    rest.strip_prefix(") ? (object) $dict : $dict")?,
                    true,
                )
            }
            None => {
                let (source, rest) = self.source(text)?;
                (source, rest, false)
            }
        };
        let rest = rest.strip_prefix(", ")?.strip_prefix(FLAGS)?;
        let (force, rest) = match rest.strip_prefix(r" | \JSON_FORCE_OBJECT") {
            Some(rest) => (true, rest),
            None => (false, rest),
        };
        let json = Json {
            source,
            depth: 0,
            force,
            object,
            plain: Cell::new(true),
        };
        Some((json, rest.strip_prefix(", ")?))
    }

    fn flag(&mut self, text: &'a str, prefix: &str) -> Option<(usize, &'a str)> {
        let (variable, rest) = numbered(text, prefix)?;
        Some((slot(&mut self.flags, variable), rest))
    }

    fn write(&mut self, start: usize) {
        if start < self.plan.text.len() {
            self.steps.push(Step::Text(start, self.plan.text.len()));
        }
    }

    /// A string between double quotes, after the first one.
    fn interpolated(&mut self, mut text: &'a str) -> Option<&'a str> {
        let mut start = self.plan.text.len();
        loop {
            let character = text.chars().next()?;
            if let Some(variable) = text.strip_prefix('{').filter(|rest| rest.starts_with('$')) {
                self.write(start);
                start = self.plan.text.len();
                if let Some((flag, rest)) = self.flag(variable, "prefix") {
                    self.steps.push(Step::Separator(flag));
                    text = rest.strip_prefix('}')?;
                } else {
                    let (key, rest) = numbered(variable, "key")?;
                    let is_ready = matches!(
                        self.steps[self.loop_start..],
                        [
                            Step::Next {
                                key: Key::Text | Key::Member(_),
                                ..
                            },
                            ..
                        ]
                    );
                    if self.key.take() != Some(key) || !is_ready {
                        return None;
                    }
                    self.steps.push(Step::Key);
                    text = rest.strip_prefix('}')?;
                }
                continue;
            }
            text = &text[character.len_utf8()..];
            let written = match character {
                '"' => {
                    self.write(start);
                    return Some(text);
                }
                '$' => return None,
                '\\' => {
                    let escaped = text.chars().next()?;
                    text = &text[escaped.len_utf8()..];
                    match escaped {
                        '\\' | '"' | '$' => escaped,
                        _ => return None,
                    }
                }
                _ => character,
            };
            self.plan.text.push(written);
        }
    }

    /// What a statement adds to the buffer.
    fn expression(&mut self, mut text: &'a str) -> Option<()> {
        loop {
            if let Some(rest) = text.strip_prefix('"') {
                text = self.interpolated(rest)?;
            } else if let Some(rest) = text.strip_prefix("$encoded") {
                self.steps.push(Step::Encoded);
                text = rest;
            } else if text.starts_with('\\') {
                let (mut json, rest) = self.json(text)?;
                let (depth, rest) = number(rest)?;
                json.depth = depth;
                if depth < 1 {
                    return None;
                }
                self.steps.push(Step::Json(json));
                text = rest.strip_prefix(')')?;
            } else {
                text = text.strip_prefix('(')?;
                if let Some((flag, rest)) = self.flag(text, "isList") {
                    let (step, rest) = match rest.strip_prefix(" ? '[' : '{')") {
                        Some(rest) => (Step::Bracket(flag, b'[', b'{'), rest),
                        None => (
                            Step::Bracket(flag, b']', b'}'),
                            rest.strip_prefix(" ? ']' : '}')")?,
                        ),
                    };
                    self.steps.push(step);
                    text = rest;
                } else {
                    let (source, rest) = self.source(text)?;
                    self.steps.push(Step::Bool(source));
                    text = rest.strip_prefix(" ? 'true' : 'false')")?;
                }
            }
            if text == ";" {
                return Some(());
            }
            text = text.strip_prefix('.')?;
        }
    }

    fn condition(&mut self, text: &'a str) -> Option<Condition> {
        match text {
            "true" => return Some(Condition::Always),
            r"\strlen($buffer) >= 8192" => return Some(Condition::Full),
            "'' !== $buffer" => return Some(Condition::NotEmpty),
            _ => {}
        }
        if let Some(rest) = text.strip_prefix("$depth") {
            if let Some(limit) =
                rest.strip_suffix(" && ('[' === $encoded[0] || '{' === $encoded[0])")
            {
                let limit = limit.strip_prefix(" >= ")?.parse().ok()?;
                return Some(Condition::DeepCollection(limit));
            }
            let (added, rest) = match rest.strip_prefix(" + ") {
                Some(rest) => number(rest)?,
                None => (0, rest),
            };
            let limit = rest.strip_prefix(" >= ")?.parse().ok()?;
            return Some(Condition::Depth(added, limit));
        }
        if let Some(rest) = text.strip_prefix("null === ") {
            let (value, rest) = self.local(rest)?;
            return match rest {
                "" => Some(Condition::Null(value)),
                " && ($options['include_null_properties'] ?? false)" => {
                    Some(Condition::WrittenNull(value))
                }
                _ => None,
            };
        }
        for (prefix, condition) in [
            ("null !== ", Condition::NotNull as fn(usize) -> _),
            ("true === ", |value| Condition::Bool(value, true)),
            ("false === ", |value| Condition::Bool(value, false)),
        ] {
            if let Some(rest) = text.strip_prefix(prefix) {
                let (value, rest) = self.local(rest)?;
                return rest.is_empty().then(|| condition(value));
            }
        }
        let Some(rest) = text.strip_prefix(r"\is_") else {
            let (value, rest) = self.local(text)?;
            let class = rest.strip_prefix(r" instanceof \")?;
            let plain =
                |byte: u8| byte.is_ascii_alphanumeric() || byte >= 0x80 || b"_\\".contains(&byte);
            let class = class.bytes().all(plain).then(|| class.to_owned())?;
            return Some(Condition::Instance(
                value,
                intern(&mut self.plan.classes, class),
            ));
        };
        let (kind, rest) = rest.split_once('(')?;
        let kind = match kind {
            "array" => Kind::Array,
            "bool" => Kind::Bool,
            "float" => Kind::Float,
            "int" => Kind::Int,
            "iterable" => Kind::Iterable,
            "object" => Kind::Object,
            "string" => Kind::Text,
            _ => return None,
        };
        let (value, rest) = if rest.starts_with("$collection") {
            self.assigned(rest)?
        } else {
            self.local(rest)?
        };
        let rest = rest.strip_prefix(')')?;
        if rest.is_empty() {
            return Some(Condition::Is(value, kind));
        }
        let (list, rest) = self.local(rest.strip_prefix(r" && \array_is_list(")?)?;
        (kind == Kind::Array && list == value && rest == ")").then_some(Condition::List(value))
    }

    /// An assignment, or only the variable.
    fn assigned(&mut self, text: &'a str) -> Option<(usize, &'a str)> {
        let (value, rest) = self.local(text)?;
        let Some(rest) = rest.strip_prefix(" = ") else {
            return Some((value, rest));
        };
        let (source, rest) = self.source(rest)?;
        self.steps.push(Step::Assign(value, source, None));
        Some((value, rest))
    }

    fn open(&mut self, condition: &'a str, ends: Vec<usize>) -> Option<()> {
        let condition = self.condition(condition)?;
        self.blocks.push(Block::If {
            otherwise: self.steps.len(),
            ends,
        });
        self.steps.push(Step::Unless(condition, 0));
        Some(())
    }

    fn land(&mut self, jump: usize) {
        let here = self.steps.len();
        if let Step::Unless(_, target) | Step::Jump(target) | Step::Next { end: target, .. } =
            &mut self.steps[jump]
        {
            *target = here;
        }
    }

    /// The previous conditions of a chain, whose blocks jump to its end.
    fn branch(&mut self) -> Option<Vec<usize>> {
        let Some(Block::If {
            otherwise,
            mut ends,
        }) = self.blocks.pop()
        else {
            return None;
        };
        ends.push(self.steps.len());
        self.steps.push(Step::Jump(0));
        self.land(otherwise);
        Some(ends)
    }

    fn close(&mut self) -> Option<()> {
        let ends = match self.blocks.pop()? {
            Block::If {
                otherwise,
                mut ends,
            } => {
                ends.push(otherwise);
                ends
            }
            Block::Else { ends } => ends,
            Block::Loop { next } => {
                self.steps.push(Step::Jump(next));
                vec![next]
            }
        };
        for end in ends {
            self.land(end);
        }
        Some(())
    }

    fn assignment(&mut self, line: &'a str) -> Option<()> {
        if let Some(rest) = line.strip_prefix("$encoded = ") {
            let (mut json, rest) = self.json(rest)?;
            let depth = rest
                .strip_prefix(r"\max(1, ")?
                .strip_suffix(" - $depth));")?;
            json.depth = depth.parse().ok()?;
            self.steps.push(Step::Encode(json));
            return Some(());
        }
        if let Some((flag, rest)) = self.flag(line, "prefix") {
            let separator = match rest {
                " = '';" => false,
                " = ',';" => true,
                _ => return None,
            };
            self.steps.push(Step::SetFlag(flag, separator));
            return Some(());
        }
        if let Some((flag, rest)) = self.flag(line, "isList") {
            let (value, rest) = self.assigned(rest.strip_prefix(r" = !\is_array(")?)?;
            let (list, rest) = self.local(rest.strip_prefix(r") || \array_is_list(")?)?;
            self.steps.push(Step::SetList(flag, value));
            return (list == value && rest == ");").then_some(());
        }
        if let Some((key, rest)) = numbered(line, "key") {
            let rest = rest.strip_prefix(" = ")?;
            let (list, rest) = match self.flag(rest, "isList") {
                Some((flag, rest)) => (
                    Some(flag),
                    rest.strip_prefix(" ? '' : '\"'.(")?
                        .strip_suffix(").'\":';")?,
                ),
                None => (None, rest.strip_suffix(';')?),
            };
            let encoded = rest
                .strip_prefix("is_int($")?
                .strip_prefix(key)?
                .strip_prefix(") ? $")?
                .strip_prefix(key)?
                .strip_prefix(r" : \substr(\json_encode($")?
                .strip_prefix(key)?
                .strip_prefix(", ")?;
            if encoded.strip_prefix(FLAGS)? != "), 1, -1)" {
                return None;
            }
            // A loop starts with the text of its key.
            let Some(Step::Next { key: form, .. }) = self.steps.last_mut() else {
                return None;
            };
            *form = list.map_or(Key::Text, Key::Member);
            return (self.key == Some(key)).then_some(());
        }
        let count = self.steps.len();
        let (_, rest) = self.assigned(line)?;
        (rest == ";" && self.steps.len() > count).then_some(())
    }

    fn statement(&mut self, line: &'a str) -> Option<()> {
        if let Some(rest) = line.strip_prefix("$buffer .= ") {
            return self.expression(rest);
        }
        if let Some(rest) = line.strip_prefix("$buffer = ") {
            // The buffer is always empty there.
            return if rest == "'';" {
                Some(())
            } else {
                self.expression(rest)
            };
        }
        if line.starts_with('$') {
            return self.assignment(line);
        }
        if line == "}" {
            return self.close();
        }
        if line == "} else {" {
            let ends = self.branch()?;
            self.blocks.push(Block::Else { ends });
            return Some(());
        }
        if let Some(rest) = line.strip_prefix("} elseif (") {
            let ends = self.branch()?;
            return self.open(rest.strip_suffix(") {")?, ends);
        }
        if let Some(rest) = line.strip_prefix("if (") {
            return self.open(rest.strip_suffix(") {")?, Vec::new());
        }
        if let Some(rest) = line.strip_prefix("foreach (") {
            let (source, rest) = self.source(rest)?;
            let rest = rest.strip_prefix(" as ")?;
            self.key = None;
            let rest = match numbered(rest, "key") {
                Some((key, rest)) => {
                    self.key = Some(key);
                    rest.strip_prefix(" => ")?
                }
                None => rest,
            };
            numbered(rest, "value")?;
            let (value, rest) = self.local(rest)?;
            self.steps.push(Step::Loop(source));
            self.loop_start = self.steps.len();
            self.blocks.push(Block::Loop {
                next: self.loop_start,
            });
            self.steps.push(Step::Next {
                value,
                key: Key::Unused,
                end: 0,
            });
            return (rest == ") {").then_some(());
        }
        if let Some(rest) = line.strip_prefix("yield from $generators['") {
            let (generator, rest) = quoted(rest)?;
            let routine = self.generators.iter().position(|id| *id == generator);
            let (source, rest) = self.source(rest.strip_prefix("](")?)?;
            let rest = rest.strip_prefix(", ")?;
            let (relative, depth, rest) = match rest.strip_prefix("$depth") {
                Some(rest) => match rest.strip_prefix(" + ") {
                    Some(rest) => number(rest).map(|(depth, rest)| (true, depth, rest))?,
                    None => (true, 0, rest),
                },
                None => number(rest).map(|(depth, rest)| (false, depth, rest))?,
            };
            self.steps.push(Step::Call {
                routine: routine?,
                source,
                relative,
                depth,
            });
            return (rest == ", $buffer);").then_some(());
        }
        if let Some(rest) = line.strip_prefix(UNEXPECTED) {
            let (source, rest) = self.source(rest)?;
            self.steps.push(Step::Unexpected(source));
            return (rest == ")));").then_some(());
        }
        if let Some(rest) = line.strip_prefix("yield ") {
            if rest != "$buffer;" {
                self.expression(rest)?;
            }
            self.steps.push(Step::Yield);
            return Some(());
        }
        if line == "unset($encoded);" {
            return Some(());
        }
        let thrown = line.strip_prefix("throw new ")?;
        self.steps.push(Step::TooDeep);
        (thrown.strip_prefix('\\').unwrap_or(thrown) == TOO_DEEP).then_some(())
    }

    fn start(&mut self) {
        self.names = vec!["data"];
        self.flags.clear();
    }

    fn finish(&mut self) -> Option<()> {
        self.steps.push(Step::End);
        for index in 1..self.steps.len() {
            if let Step::Unless(Condition::WrittenNull(local), filled) = self.steps[index]
                && let Step::Unless(Condition::NotNull(other), empty) = self.steps[filled]
                && let Step::Assign(target, _, ends) = &mut self.steps[index - 1]
                && [local, other] == [*target; 2]
            {
                *ends = Some((filled + 1, empty));
            }
        }
        self.plan.routines.push(Routine {
            steps: std::mem::take(&mut self.steps),
            values: self.names.len(),
            flags: self.flags.len(),
        });
        self.blocks.is_empty().then_some(())
    }
}

fn generator(line: &str) -> Option<(String, &str)> {
    quoted(line.strip_prefix("$generators['")?)
}

pub(super) fn parse(code: &str) -> Option<Plan> {
    const START: &str = "] = static function ($data, $depth, &$buffer) use ($transformers, $options, &$generators) {";
    let (header, body) = code.split_once(" */\n")?;
    header.strip_prefix("<?php\n\n/**\n * @param ")?;
    let mut lines = body.lines().map(|line| line.trim_start_matches(' '));
    if lines.next() != Some(WRITER) {
        return None;
    }
    let mut parser = Parser {
        plan: Plan::default(),
        generators: body
            .lines()
            .filter_map(|line| generator(line.trim_start_matches(' ')))
            .filter(|(_, rest)| *rest == START)
            .map(|(id, _)| id)
            .collect(),
        names: Vec::new(),
        flags: Vec::new(),
        steps: Vec::new(),
        blocks: Vec::new(),
        key: None,
        loop_start: 0,
    };
    loop {
        let line = lines.next()?;
        parser.start();
        if line == "try {" {
            break;
        }
        let (id, rest) = generator(line)?;
        if rest != START || parser.generators.get(parser.plan.routines.len()) != Some(&id) {
            return None;
        }
        loop {
            match lines.next()? {
                "};" => break,
                line => parser.statement(line)?,
            }
        }
        parser.finish()?;
    }
    loop {
        match lines.next()? {
            r"} catch (\JsonException $e) {" => break,
            line => parser.statement(line)?,
        }
    }
    parser.finish()?;
    let (error, rest) = quoted(lines.next()?.strip_prefix(FAILURE)?)?;
    parser.plan.error = error;
    parser.plan.text.push_str(PADDING);
    (rest == ".$e->getMessage(), 0, $e);"
        && lines.eq(["}", "};"])
        && parser.plan.routines.len() == parser.generators.len() + 1)
        .then_some(parser.plan)
}

#[cfg(test)]
mod tests {
    use super::{Step, parse};

    #[test]
    fn reads_every_generated_form() {
        let directory = concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../src/Symfony/Component/JsonStreamer/Tests/Fixtures/stream_writer"
        );
        // A transformer that is a function stays in PHP.
        let refused = [
            "object_with_value_transformer.php",
            "object_with_synthetic_properties.php",
        ];
        for entry in std::fs::read_dir(directory).unwrap() {
            let entry = entry.unwrap();
            let name = entry.file_name().into_string().unwrap();
            let plan = parse(&std::fs::read_to_string(entry.path()).unwrap());
            assert_eq!(plan.is_none(), refused.contains(&&*name), "{name}");
        }
    }

    #[test]
    fn refuses_other_code() {
        let code = |line: &str| {
            format!(
                "<?php\n\n/**\n * @param mixed $data\n */\n{}\n    try {{\n        {line}\n    }} catch (\\JsonException $e) {{\n        {}Cannot'.$e->getMessage(), 0, $e);\n    }}\n}};\n",
                super::WRITER,
                super::FAILURE
            )
        };
        let plan = parse(&code("yield \"a\\\\\\\"\\$b\";")).unwrap();
        assert_eq!("a\\\"$b", plan.text.trim_end());
        assert_eq!(
            vec![Step::Text(0, 5), Step::Yield, Step::End],
            plan.routines[0].steps
        );
        for line in [
            "yield \"a$b\";",
            "yield \"\\x41\";",
            "yield strtoupper($data);",
            "echo 1;",
            "if (true) {",
            "}",
            "$buffer .= \"{$key1}\";",
            "yield ($data->a->{'b'} ? 'true' : 'false');",
        ] {
            assert!(parse(&code(line)).is_none(), "{line}");
        }
    }
}
