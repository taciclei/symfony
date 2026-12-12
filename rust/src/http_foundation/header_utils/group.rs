use super::{array, binary, bytes, cb, copy, push, text};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::collections::VecDeque;

struct Frame {
    tail: Zval,
    groups: VecDeque<Zval>,
    output: Zval,
}
impl Frame {
    fn start(
        matches: &Zval,
        separators: &Zval,
        first: bool,
        calls: &ZendHashTable,
    ) -> PhpResult<Self> {
        let head = cb(calls, "head", vec![separators])?;
        let tail = cb(calls, "tail", vec![separators])?;
        let tail = if tail.coerce_to_bool() {
            copy(&tail)
        } else {
            text("")?
        };
        let mut output = Zval::new_array();
        let mut groups = VecDeque::new();
        if bytes(&tail)?.is_empty() && !first {
            let mut pieces = vec![Vec::new()];
            let mut index = 0;
            for (_, item) in array(matches)?.iter() {
                let item = copy(item);
                if index == 0 && cb(calls, "present", vec![&item])?.coerce_to_bool() {
                    index = 1;
                    pieces.push(Vec::new());
                } else {
                    pieces[index].extend_from_slice(bytes(&cb(calls, "unquote", vec![&item])?)?);
                }
            }
            for piece in pieces {
                push(&mut output, binary(piece))?;
            }
        } else {
            let mut group = Zval::new_array();
            for (_, item) in array(matches)?.iter() {
                let item = copy(item);
                if cb(calls, "separator", vec![&item])?
                    .dereference()
                    .is_identical(head.dereference())
                {
                    if !array(&group)?.is_empty() {
                        groups.push_back(group);
                        group = Zval::new_array();
                    }
                } else {
                    push(&mut group, item)?;
                }
            }
            if !array(&group)?.is_empty() {
                groups.push_back(group);
            }
        }
        Ok(Self {
            tail,
            groups,
            output,
        })
    }
}

#[php_function]
pub fn symfony_rust_header_utils_group(
    matches: &Zval,
    separators: &Zval,
    first: bool,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut stack = vec![Frame::start(matches, separators, first, calls)?];
    while let Some(frame) = stack.last_mut() {
        if let Some(group) = frame.groups.pop_front() {
            if bytes(&frame.tail)?.is_empty() {
                let value = cb(calls, "first", vec![&group])?;
                if !bytes(&value)?.is_empty() {
                    push(&mut frame.output, value)?;
                    continue;
                }
            }
            let next = Frame::start(&group, &frame.tail, false, calls)?;
            stack.push(next);
        } else {
            let completed = stack
                .pop()
                .ok_or_else(|| PhpException::from("Missing header group frame."))?
                .output;
            if let Some(parent) = stack.last_mut() {
                if completed.coerce_to_bool() {
                    push(&mut parent.output, completed)?;
                }
            } else {
                return Ok(completed);
            }
        }
    }
    Ok(Zval::new_array())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_header_utils_group))
}
