// Pure-std Mustache 1.4 compiler & evaluator matching MediaWiki TemplateParser
// (LightnCandy FLAG_MUSTACHELOOKUP | FLAG_RUNTIMEPARTIAL).
use crate::json::JsonValue;
use std::{collections::HashMap, fs, io, path::Path};

const MAX_PARTIAL_DEPTH: usize = 32;

#[derive(Debug, Clone)]
pub enum Node {
    Text(String),
    Escaped(Vec<String>),
    Raw(Vec<String>),
    Section {
        path: Vec<String>,
        inverted: bool,
        children: Vec<Node>,
    },
    Partial {
        name: String,
        indent: String,
    },
}

#[derive(Default)]
pub struct TemplateSet {
    templates: HashMap<String, Vec<Node>>,
}

impl TemplateSet {
    pub fn load_dir(dir: &Path) -> io::Result<Self> {
        let mut templates = HashMap::new();
        Self::load_dir_recursive(dir, dir, &mut templates)?;
        if !templates.contains_key("skin") {
            return Err(io::Error::new(
                io::ErrorKind::NotFound,
                "skin.mustache missing from template directory",
            ));
        }
        Ok(Self { templates })
    }

    fn load_dir_recursive(
        root: &Path,
        dir: &Path,
        templates: &mut HashMap<String, Vec<Node>>,
    ) -> io::Result<()> {
        for entry in fs::read_dir(dir)? {
            let entry = entry?;
            let path = entry.path();
            if path.is_dir() {
                Self::load_dir_recursive(root, &path, templates)?;
                continue;
            }
            if path.extension().and_then(|s| s.to_str()) != Some("mustache") {
                continue;
            }
            let Ok(rel) = path.strip_prefix(root) else {
                continue;
            };
            let rel_no_ext = rel.with_extension("");
            let key = rel_no_ext
                .components()
                .map(|c| c.as_os_str().to_string_lossy().into_owned())
                .collect::<Vec<_>>()
                .join("/");
            if key.is_empty() {
                continue;
            }
            let src = fs::read_to_string(&path)?;
            let ast = compile(&src)
                .map_err(|e| io::Error::new(io::ErrorKind::InvalidData, format!("{key}: {e}")))?;
            templates.insert(key, ast);
        }
        Ok(())
    }

    #[allow(dead_code)]
    pub fn from_pairs(pairs: &[(&str, &str)]) -> Result<Self, String> {
        let mut templates = HashMap::new();
        for &(name, src) in pairs {
            templates.insert(name.to_string(), compile(src)?);
        }
        Ok(Self { templates })
    }

    pub fn len(&self) -> usize {
        self.templates.len()
    }

    pub fn render(&self, name: &str, root: &JsonValue) -> Result<String, String> {
        let nodes = self
            .templates
            .get(name)
            .ok_or_else(|| format!("unknown template '{name}'"))?;
        let mut out = String::with_capacity(49152);
        let mut stack = vec![root];
        self.eval_nodes(nodes, &mut stack, "", 0, &mut out)?;
        Ok(out)
    }

    fn eval_nodes<'a>(
        &self,
        nodes: &[Node],
        stack: &mut Vec<&'a JsonValue>,
        indent: &str,
        depth: usize,
        out: &mut String,
    ) -> Result<(), String> {
        if depth > MAX_PARTIAL_DEPTH {
            return Err("partial recursion limit exceeded".into());
        }
        for node in nodes {
            match node {
                Node::Text(t) => push_indented(out, t, indent),
                Node::Escaped(path) => {
                    if let Some(val) = lookup(stack, path) {
                        let s = val.display_scalar();
                        escape_html_into(&s, out);
                    }
                }
                Node::Raw(path) => {
                    if let Some(val) = lookup(stack, path) {
                        out.push_str(&val.display_scalar());
                    }
                }
                Node::Section {
                    path,
                    inverted,
                    children,
                } => {
                    let val = lookup(stack, path);
                    let truthy = val.map(|v| v.is_truthy()).unwrap_or(false);
                    if *inverted {
                        if !truthy {
                            self.eval_nodes(children, stack, indent, depth, out)?;
                        }
                    } else if truthy {
                        match val.unwrap() {
                            JsonValue::Array(items) => {
                                for item in items {
                                    stack.push(item);
                                    self.eval_nodes(children, stack, indent, depth, out)?;
                                    stack.pop();
                                }
                            }
                            other => {
                                stack.push(other);
                                self.eval_nodes(children, stack, indent, depth, out)?;
                                stack.pop();
                            }
                        }
                    }
                }
                Node::Partial {
                    name,
                    indent: p_indent,
                } => {
                    if let Some(partial_nodes) = self.templates.get(name) {
                        let combined = if indent.is_empty() && p_indent.is_empty() {
                            String::new()
                        } else {
                            format!("{indent}{p_indent}")
                        };
                        if !combined.is_empty() {
                            let mut sub = String::new();
                            self.eval_nodes(partial_nodes, stack, "", depth + 1, &mut sub)?;
                            out.push_str(&sub);
                        } else {
                            self.eval_nodes(partial_nodes, stack, "", depth + 1, out)?;
                        }
                    }
                }
            }
        }
        Ok(())
    }
}

fn push_indented(out: &mut String, text: &str, indent: &str) {
    if indent.is_empty() {
        out.push_str(text);
        return;
    }
    let bytes = text.as_bytes();
    let mut start = 0usize;
    for (i, &b) in bytes.iter().enumerate() {
        if b == b'\n' && i + 1 < bytes.len() {
            out.push_str(&text[start..=i]);
            out.push_str(indent);
            start = i + 1;
        }
    }
    if start < bytes.len() {
        out.push_str(&text[start..]);
    }
}

fn escape_html_into(s: &str, out: &mut String) {
    for ch in s.chars() {
        match ch {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#039;"),
            _ => out.push(ch),
        }
    }
}

fn split_path(raw: &str) -> Vec<String> {
    let t = raw.trim();
    if t == "." {
        vec![".".to_string()]
    } else {
        t.split('.').map(|s| s.trim().to_string()).collect()
    }
}

fn lookup<'a>(stack: &[&'a JsonValue], path: &[String]) -> Option<&'a JsonValue> {
    if path.is_empty() {
        return None;
    }
    if path.len() == 1 && path[0] == "." {
        return stack.last().copied();
    }
    let first = &path[0];
    for frame in stack.iter().rev() {
        if let JsonValue::Object(entries) = frame {
            if let Some((_, start)) = entries.iter().find(|(k, _)| k == first) {
                let mut cur = start;
                for seg in &path[1..] {
                    match cur.get(seg) {
                        Some(next) => cur = next,
                        None => return None,
                    }
                }
                return Some(cur);
            }
        }
    }
    None
}

#[derive(Debug, Clone)]
enum Token {
    Text(String),
    Escaped(String),
    Raw(String),
    SectionOpen { name: String, inverted: bool },
    SectionClose(String),
    Partial { name: String, indent: String },
    Comment,
}

impl Token {
    fn is_standalone_eligible(&self) -> bool {
        matches!(
            self,
            Token::SectionOpen { .. }
                | Token::SectionClose(_)
                | Token::Partial { .. }
                | Token::Comment
        )
    }
}

pub fn compile(src: &str) -> Result<Vec<Node>, String> {
    let mut tokens = tokenize(src)?;
    strip_standalone_lines(&mut tokens);
    let mut pos = 0usize;
    parse_nodes(&tokens, &mut pos, None)
}

fn tokenize(src: &str) -> Result<Vec<Token>, String> {
    let mut tokens = Vec::new();
    let mut rest = src;
    while let Some(open) = rest.find("{{") {
        if open > 0 {
            tokens.push(Token::Text(rest[..open].to_string()));
        }
        let after_open = &rest[open + 2..];
        if let Some(stripped) = after_open.strip_prefix('{') {
            let close = stripped
                .find("}}}")
                .ok_or_else(|| "unclosed '{{{' tag".to_string())?;
            tokens.push(Token::Raw(stripped[..close].trim().to_string()));
            rest = &stripped[close + 3..];
        } else {
            let close = after_open
                .find("}}")
                .ok_or_else(|| "unclosed '{{' tag".to_string())?;
            let inner = &after_open[..close];
            let trimmed = inner.trim();
            if trimmed.is_empty() {
                return Err("empty '{{}}' tag".into());
            }
            let first = trimmed.as_bytes()[0];
            match first {
                b'!' => tokens.push(Token::Comment),
                b'&' => tokens.push(Token::Raw(trimmed[1..].trim().to_string())),
                b'#' => tokens.push(Token::SectionOpen {
                    name: trimmed[1..].trim().to_string(),
                    inverted: false,
                }),
                b'^' => tokens.push(Token::SectionOpen {
                    name: trimmed[1..].trim().to_string(),
                    inverted: true,
                }),
                b'/' => tokens.push(Token::SectionClose(trimmed[1..].trim().to_string())),
                b'>' => tokens.push(Token::Partial {
                    name: trimmed[1..].trim().to_string(),
                    indent: String::new(),
                }),
                _ => tokens.push(Token::Escaped(trimmed.to_string())),
            }
            rest = &after_open[close + 2..];
        }
    }
    if !rest.is_empty() {
        tokens.push(Token::Text(rest.to_string()));
    }
    Ok(tokens)
}

/// Apply Mustache 1.4 standalone line whitespace stripping & partial indentation.
fn strip_standalone_lines(tokens: &mut [Token]) {
    let len = tokens.len();
    let mut token_starts_at_bol = vec![false; len];
    if len > 0 {
        token_starts_at_bol[0] = true;
    }
    let mut i = 0usize;
    while i < len {
        if !tokens[i].is_standalone_eligible() {
            i += 1;
            continue;
        }
        // Check preceding token(s) back to start of current line.
        let prev_indent = if token_starts_at_bol[i] {
            Some((None, String::new()))
        } else if i > 0 {
            if let Token::Text(prev) = &tokens[i - 1] {
                if let Some(nl) = prev.rfind('\n') {
                    let line_start = nl + 1;
                    let tail = &prev[line_start..];
                    if tail.bytes().all(|b| b == b' ' || b == b'\t') {
                        Some((Some((i - 1, line_start)), tail.to_string()))
                    } else {
                        None
                    }
                } else if token_starts_at_bol[i - 1]
                    && prev.bytes().all(|b| b == b' ' || b == b'\t')
                {
                    Some((Some((i - 1, 0)), prev.clone()))
                } else {
                    None
                }
            } else {
                None
            }
        } else {
            None
        };

        let Some((prev_cut, indent_str)) = prev_indent else {
            i += 1;
            continue;
        };

        // Advance across consecutive standalone-eligible tags (and horizontal-only text on same line).
        let mut j = i;
        let mut valid = true;
        let mut next_cut: Option<(usize, usize)> = None;
        while j < len {
            if tokens[j].is_standalone_eligible() {
                j += 1;
                continue;
            }
            if let Token::Text(txt) = &tokens[j] {
                if let Some(nl) = txt.find('\n') {
                    let before_nl = txt[..nl].strip_suffix('\r').unwrap_or(&txt[..nl]);
                    if before_nl.bytes().all(|b| b == b' ' || b == b'\t') {
                        next_cut = Some((j, nl + 1));
                    } else {
                        valid = false;
                    }
                    break;
                } else if txt.bytes().all(|b| b == b' ' || b == b'\t') {
                    j += 1;
                    continue;
                } else {
                    valid = false;
                    break;
                }
            } else {
                valid = false;
                break;
            }
        }

        if !valid {
            i += 1;
            continue;
        }

        let partial_count = tokens[i..j]
            .iter()
            .filter(|t| matches!(t, Token::Partial { .. }))
            .count();
        if partial_count == 1 {
            for tok in &mut tokens[i..j] {
                if let Token::Partial { indent, .. } = tok {
                    *indent = indent_str.clone();
                }
            }
        }

        if let Some((p_idx, cut_at)) = prev_cut {
            if let Token::Text(prev) = &mut tokens[p_idx] {
                prev.truncate(cut_at);
            }
        }
        for tok in &mut tokens[i..j] {
            if let Token::Text(t) = tok {
                t.clear();
            }
        }
        if let Some((n_idx, after_nl)) = next_cut {
            let became_empty = if let Token::Text(nxt) = &mut tokens[n_idx] {
                *nxt = nxt[after_nl..].to_string();
                nxt.is_empty()
            } else {
                false
            };
            token_starts_at_bol[n_idx] = true;
            if became_empty && n_idx + 1 < len {
                token_starts_at_bol[n_idx + 1] = true;
            }
        }

        i = j;
    }
}

fn parse_nodes(
    tokens: &[Token],
    pos: &mut usize,
    open_section: Option<&str>,
) -> Result<Vec<Node>, String> {
    let mut nodes = Vec::new();
    while *pos < tokens.len() {
        let tok = &tokens[*pos];
        *pos += 1;
        match tok {
            Token::Text(t) => {
                if !t.is_empty() {
                    if let Some(Node::Text(prev)) = nodes.last_mut() {
                        prev.push_str(t);
                    } else {
                        nodes.push(Node::Text(t.clone()));
                    }
                }
            }
            Token::Comment => {}
            Token::Escaped(p) => nodes.push(Node::Escaped(split_path(p))),
            Token::Raw(p) => nodes.push(Node::Raw(split_path(p))),
            Token::Partial { name, indent } => nodes.push(Node::Partial {
                name: name.clone(),
                indent: indent.clone(),
            }),
            Token::SectionOpen { name, inverted } => {
                let children = parse_nodes(tokens, pos, Some(name))?;
                nodes.push(Node::Section {
                    path: split_path(name),
                    inverted: *inverted,
                    children,
                });
            }
            Token::SectionClose(name) => match open_section {
                Some(expected) if expected == name => return Ok(nodes),
                Some(expected) => {
                    return Err(format!(
                        "mismatched closing tag '{{{{/{name}}}}}' inside '{{{{#{expected}}}}}'"
                    ))
                }
                None => return Err(format!("unexpected closing tag '{{{{/{name}}}}}'")),
            },
        }
    }
    if let Some(expected) = open_section {
        return Err(format!("unclosed section '{{{{#{expected}}}}}'"));
    }
    Ok(nodes)
}
