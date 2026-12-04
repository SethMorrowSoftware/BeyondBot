#!/usr/bin/env python3
"""Build Beyond Bot's knowledge bundle from the OXT-Beyond, OXT-Beyond Experimental and xTalk Suite trees.

The bundle is what the forum extension searches when Claude calls its
search_docs and get_dictionary_entry tools. It is built here, on a CI
runner, because the forum's host has no Python and no vector database:
the extension only has to load rows into two tables and add up weights.

What it reads (each source is optional; a part missing from a checkout
is skipped, so a docs-only checkout still builds):

  OXT-Beyond (--oxt)
    the Dictionary and glossary (docs/dictionary, docs/glossary), the
    Builder language (docs/builder) and the other .lcdoc files the IDE's
    Dictionary is built from (ide/Documentation/dictionary, mergjson);
    the doc comments (/** */) of every script library, LCB library,
    widget and module, and of the IDE's libraries, which is where the
    Dictionary's extension entries come from; the guides
    (docs/guides, ide/Documentation/guides, the widgets' guides); the
    release notes; the newest releases of CHANGELOG.md and the lines
    merged since (changelog/); the developer docs (docs/development,
    docs/specs, CONTRIBUTING.md, every README); and the codebase itself:
    a map of its folders and files, what each tool and workflow says it
    does, and the header comments of the libraries
  OXT-Beyond Experimental (--experimental)
    the same, kept only where it differs from OXT-Beyond's: its own
    changelog sections and pending lines, and every page or entry whose
    text is not OXT-Beyond's (multi-line text, constant expressions...)
  xTalk Suite (--suite)
    every member's README and docs, and the suite's docs

Output (in --out):
  beyondbot-knowledge-<sha>.ndjson.gz the bundle as JSON Lines: a header with
                                the primer, then one line per chunk with its terms
  manifest.json                 format, sha256, size, counts, sources

The index is a precomputed BM25: for every chunk we keep the TOP_TERMS
terms with the highest BM25 weight, scaled to integers. At question time
the extension sums the weights of the query's terms per chunk. That is
the whole search, and it is portable to every database phpBB supports.

Python standard library only.
"""

import argparse
import ast
import datetime as _dt
import gzip
import hashlib
import json
import math
import os
import re
import subprocess
import urllib.parse
import sys
from collections import Counter

FORMAT = 1
TOP_TERMS = 64          # terms kept per chunk
MAX_CHUNK_CHARS = 6000  # a chunk longer than this is split or cut, with a pointer to the page
K1, B = 1.2, 0.75       # BM25 constants
TITLE_BOOST = 3         # title words count this many times
CHANGELOG_RELEASES = 6  # newest CHANGELOG.md sections kept (the bot links the file for the rest)
# The extension shows Claude the first 2,500 characters of a search hit
# (responder::RESULT_CHARS). Changelog lines and the source map are lists
# whose every line matters, so they are cut into pieces that fit whole.
HIT_CHARS = 2400

OXT_REPO = "SethMorrowSoftware/OpenXTalk-Beyond"
EXPERIMENTAL_REPO = "SethMorrowSoftware/beyond-experimental"
SUITE_REPO = "SethMorrowSoftware/xtalk-suite"
OXT_LABEL = "OXT-Beyond"
EXPERIMENTAL_LABEL = "OXT-Beyond Experimental"
# The online Dictionary opens at an entry from ?entry=<name>&type=<type>
# (OXT-Beyond tools/pages/build_dictionary.py, the same link the forum's
# [dict] tag makes), so a reader lands on the page, not the .lcdoc source.
DICTIONARY_URL = "https://sethmorrowsoftware.github.io/OpenXTalk-Beyond/dictionary/"

# Folders that are not ours to describe (vendored code, build inputs) or
# that are thousands of generated or per-bug files: the codebase map lists
# what is in them but no folder below them.
SHALLOW_DIRS = ("thirdparty", "prebuilt", "docs/dictionary", "docs/glossary", "docs/notes",
                "docs/lcb/notes", "ide/notes", "stack-scripts", "tests/lcs-input-files")
SKIP_PARTS = frozenset(("images", "node_modules", "third_party", "third-party", "vendor", "build", "__pycache__"))
MAP_DEPTH = 3           # folders this deep or shallower get a map chunk of their own

STOPWORDS = frozenset("""
a an and are as at be but by can do does for from has have how i if in into is
it its me my no not of on or our so than that the their them then there these
they this to was we were what when where which who why will with you your
""".split())

TOKEN_RE = re.compile(r"[a-z0-9_]+")


def tokenize(text):
    """Lower-case word tokens, as the PHP side tokenizes queries.

    Kept deliberately simple and mirrored exactly in
    knowledge_base::tokenize(): a token is [a-z0-9_]+, at least 2 long,
    not a stopword. No stemming: xTalk names are exact words.
    """
    return [t for t in TOKEN_RE.findall(text.lower()) if len(t) >= 2 and t not in STOPWORDS]


def read(path):
    with open(path, encoding="utf-8", errors="replace") as f:
        return f.read().lstrip("﻿")


def blob_url(repo, ref, rel, line=None):
    url = f"https://github.com/{repo}/blob/{ref}/{urllib.parse.quote(rel, safe='/')}"
    return f"{url}#L{line}" if line else url


def tree_url(repo, ref, rel):
    rel = rel.strip("/")
    return f"https://github.com/{repo}/tree/{ref}" + (f"/{urllib.parse.quote(rel, safe='/')}" if rel else "")


# ---------------------------------------------------------------- lcdoc

LCDOC_FIELD_RE = re.compile(r"^([A-Z][A-Za-z ]*(?:\([a-z]+\))?):\s*(.*)$")


def parse_lcdoc(text):
    """Return {field: value} from an .lcdoc file or a doc comment.

    The format is "Field:" lines; a field's value runs until the next
    line that starts a known-shaped field at column 0. Values keep their
    line breaks. Text before the first field is kept under "" (a doc
    comment's opening words are its summary).
    """
    fields = {}
    current = ""
    buf = []

    def flush():
        value = "\n".join(buf).strip()
        if value:
            # A field given twice (two Examples, a Syntax per form) keeps both.
            fields[current] = f"{fields[current]}\n\n{value}" if current in fields else value

    for line in text.splitlines():
        m = LCDOC_FIELD_RE.match(line)
        if m and (not line.startswith(" ")) and len(m.group(1)) <= 24:
            flush()
            current = m.group(1).strip()
            buf = [m.group(2)] if m.group(2) else []
        else:
            buf.append(line)
    flush()
    return fields


def lcdoc_entries(text):
    """Split an .lcdoc text holding several entries at each "Name:" line.

    One file in docs/dictionary is one entry; the IDE's datagrid.lcdoc,
    mergJSON.lcdoc and the Builder language hold many, each starting at
    "Name:", after a head that may describe the library itself.
    Returns (head_text, [entry_text, ...]).
    """
    parts, buf = [], []
    for line in text.splitlines():
        if line.startswith("Name:") and buf:
            parts.append("\n".join(buf))
            buf = []
        buf.append(line)
    parts.append("\n".join(buf))
    if parts and not parts[0].lstrip().startswith("Name:"):
        return parts[0], parts[1:]
    return "", parts


REF_RE = re.compile(r"<([^<>|\n]+)\|([^<>\n]+)>|<([^<>\n]+)>")


def plain_refs(text):
    """<put> -> put, <Mac OS|Mac OS systems> -> Mac OS systems."""
    def sub(m):
        if m.group(2):
            return m.group(2)
        return m.group(3)
    return REF_RE.sub(sub, text)


def cut(text, url):
    if len(text) <= MAX_CHUNK_CHARS:
        return text
    return text[:MAX_CHUNK_CHARS].rsplit("\n", 1)[0] + f"\n[... continues at {url}]"


def dictionary_url(name, kind):
    query = urllib.parse.urlencode({"entry": name, "type": kind}, quote_via=urllib.parse.quote)
    return DICTIONARY_URL + "?" + query


def entry_chunk(fields, url, kind_of=None, library=""):
    """One Dictionary entry as a chunk, or None when it has no name."""
    name = fields.get("Name", "").strip()
    kind = fields.get("Type", "").strip() or "entry"
    if not name:
        return None
    parts = [f"{name} ({kind})"]
    if library:
        parts.append(f"Library: {library}")
    # Syntax and Summary first, then every other field in the entry's own
    # order: a Builder syntax's operands ("Target:"), a property's
    # "Value (string):" and a "Note:" are the entry too.
    keys = [k for k in ("Syntax", "Summary") if fields.get(k)]
    keys += [k for k in fields if k not in keys and k not in ("", "Name", "Type", "Library") and fields[k]]
    for key in keys:
        parts.append(f"{key}:\n{plain_refs(fields[key])}")
    return {
        "kind": kind_of or ("glossary" if kind == "glossary" else "dictionary"),
        "title": f"{name} ({kind})",
        "key": name.lower(),
        "url": url,
        "text": cut("\n\n".join(parts), url),
    }


def dictionary_chunk(path, rel, ref, online=True, repo=OXT_REPO):
    """docs/dictionary and docs/glossary: one entry per file."""
    fields = parse_lcdoc(read(path))
    name = fields.get("Name", "").strip()
    kind = fields.get("Type", "").strip() or "entry"
    url = dictionary_url(name, kind) if online else blob_url(repo, ref, rel)
    return entry_chunk(fields, url)


def multi_lcdoc_chunks(path, rel, ref, repo, kind_of=None):
    """An .lcdoc file of many entries (the IDE's Data Grid, mergJSON, the Builder language)."""
    head, entries = lcdoc_entries(read(path))
    hf = parse_lcdoc(head)
    library = hf.get("Library", "").strip()
    url = blob_url(repo, ref, rel)
    chunks = []
    if library and (hf.get("Summary") or hf.get("Description")):
        lib = dict(hf)
        lib["Name"] = library
        lib.setdefault("Type", "library")
        c = entry_chunk(lib, url, kind_of)
        if c:
            chunks.append(c)
    for e in entries:
        c = entry_chunk(parse_lcdoc(e), url, kind_of, library)
        if c:
            chunks.append(c)
    return chunks


# ---------------------------------------------------------------- doc comments

DOC_BLOCK_RE = re.compile(r"/\*\*(.*?)\*/", re.S)
DECL_RE = re.compile(
    r"^\s*(?:(?:public|private)\s+)?(?:unsafe\s+)?"
    r"(foreign\s+handler|handler|function|command|on|getprop|setprop|event|property|syntax|library|module|widget)"
    r"\s+\"?([A-Za-z_][\w.]*)\"?(.*)$", re.I)
LIBRARY_ID_RE = re.compile(r"^\s*(?:library|module|widget)\s+([\w.]+)|^\s*script\s+\"([^\"]+)\"", re.I | re.M)
DECL_TYPE = {"function": "function", "command": "command", "on": "command", "getprop": "property",
             "setprop": "property", "event": "message", "property": "property", "handler": "handler",
             "foreign handler": "handler", "syntax": "syntax"}


def doc_block_body(raw):
    """The text of a /** */ comment, without a leading " * " on every line."""
    raw = raw.rstrip("*")
    lines = raw.split("\n")
    body = [l for l in lines if l.strip()]
    if body and all(re.match(r"^\s*\*", l) for l in body):
        lines = [re.sub(r"^\s*\* ?", "", l) for l in lines]
    return "\n".join(lines).strip("\n")


def following_declaration(text, pos):
    """The first line of code after pos that declares something, and the line after it."""
    lines = text[pos:].split("\n")[1:]
    for i, line in enumerate(lines[:8]):
        s = line.strip()
        if not s or s.startswith(("--", "//", "#", "metadata", "use ")):
            continue
        m = DECL_RE.match(line)
        if not m:
            return None
        # an LCB signature may go on over lines ending in "\"
        sig, j = line.strip(), i
        while sig.endswith("\\") and j + 1 < len(lines):
            j += 1
            sig = sig[:-1].rstrip() + " " + lines[j].strip()
        nxt = next((l.strip() for l in lines[j + 1:j + 3] if l.strip()), "")
        return m.group(1).lower(), m.group(2), sig, nxt
    return None


def syntax_pattern(line):
    """'"add" <Value: Expression> "to" <Target: Expression>' -> 'add <Value> to <Target>'."""
    line = re.sub(r"<(\w+)\s*:[^>]*>", r"<\1>", line)
    return re.sub(r"\s+", " ", line.replace('"', "")).strip()


def doc_comment_chunks(text, rel, repo, ref, kind_of):
    """Dictionary entries from the doc comments of a script or LCB file.

    This is how the Dictionary documents a library, widget or module: a
    /** */ comment above each handler, property or syntax, and one at the
    top for the library. A comment may also carry entries of its own
    ("Name: hiliteChanged" for a message), each starting at "Name:".
    """
    m = LIBRARY_ID_RE.search(text)
    library = (m.group(1) or m.group(2)) if m else os.path.splitext(os.path.basename(rel))[0]
    chunks = []
    first = True
    for block in DOC_BLOCK_RE.finditer(text):
        line_no = text.count("\n", 0, block.start()) + 1
        url = blob_url(repo, ref, rel, line_no)
        body = doc_block_body(block.group(1))
        head, named = lcdoc_entries(body)
        decl = following_declaration(text, block.end())
        hf = parse_lcdoc(head)
        if hf.get(""):
            hf.setdefault("Summary", hf.pop(""))
        hf.pop("", None)
        if decl and decl[0] not in ("library", "module", "widget"):
            what, name, sig, nxt = decl
            fields = dict(hf)
            kind = fields.get("Type", "").strip() or DECL_TYPE.get(what, "handler")
            if what == "syntax":
                pattern = syntax_pattern(nxt)
                fields.setdefault("Syntax", pattern)
                fields["Name"] = fields.get("Name") or pattern or name
            else:
                fields.setdefault("Name", name)
                if what in ("handler", "foreign handler", "function", "command", "on") and "Syntax" not in fields:
                    fields["Syntax"] = sig
            fields["Type"] = kind
            if fields.get("Summary") or fields.get("Description"):
                c = entry_chunk(fields, url, kind_of, library)
                if c:
                    if what == "syntax":
                        c["key"] = ""
                    c["text"] = cut(c["text"] + f"\n\nSource: {rel}", url)
                    chunks.append(c)
        elif (first or decl) and (hf.get("Summary") or hf.get("Description")):
            fields = dict(hf)
            fields["Name"] = library
            fields.setdefault("Type", "library")
            c = entry_chunk(fields, url, kind_of)
            if c:
                c["text"] = cut(c["text"] + f"\n\nSource: {rel}", url)
                chunks.append(c)
        for e in named:
            c = entry_chunk(parse_lcdoc(e), url, kind_of, library)
            if c:
                chunks.append(c)
        first = False
    return chunks


# ---------------------------------------------------------------- markdown

HEADING_RE = re.compile(r"^(#{1,3})\s+(.*?)\s*#*\s*$")


def split_long(body, limit=MAX_CHUNK_CHARS):
    """Split text into pieces of at most `limit` characters, losing nothing.

    Paragraphs first; a paragraph that is itself too long (a changelog
    section is one paragraph of a hundred "- " lines) is split at its
    lines, and only a single line longer than the limit is cut.
    """
    units = []
    for para in body.split("\n\n"):
        if len(para) <= limit:
            units.append((para, "\n\n"))
        else:
            for line in para.split("\n"):
                units.append((line[:limit], "\n"))
    pieces, cur = [], ""
    for unit, sep in units:
        if cur and len(cur) + len(sep) + len(unit) > limit:
            pieces.append(cur)
            cur = unit
        else:
            cur = f"{cur}{sep}{unit}" if cur else unit
    if cur:
        pieces.append(cur)
    return pieces


def text_chunks(title, body, url, kind, key="", limit=MAX_CHUNK_CHARS):
    pieces = [body] if len(body) <= limit else split_long(body, limit)
    return [{
        "kind": kind,
        "title": title if len(pieces) == 1 else f"{title} (part {i + 1})",
        "key": key,
        "url": url,
        "text": piece,
    } for i, piece in enumerate(pieces)]


def markdown_chunks(text, doc_title, url, kind, limit=MAX_CHUNK_CHARS):
    """Split Markdown at #, ## and ### headings into chunks.

    Each chunk's title is "doc title > heading". A section longer than
    MAX_CHUNK_CHARS is split (split_long) so nothing is silently lost.
    Fenced code blocks are kept whole: a heading-shaped line inside a
    fence is not a heading.
    """
    sections = []
    heading = None
    buf = []
    in_fence = False
    for line in text.splitlines():
        if line.lstrip().startswith("```"):
            in_fence = not in_fence
        m = None if in_fence else HEADING_RE.match(line)
        if m:
            if buf and "".join(buf).strip():
                sections.append((heading, "\n".join(buf).strip()))
            heading = m.group(2)
            buf = []
        else:
            buf.append(line)
    if buf and "".join(buf).strip():
        sections.append((heading, "\n".join(buf).strip()))

    chunks = []
    for heading, body in sections:
        title = f"{doc_title} > {heading}" if heading and heading != doc_title else doc_title
        chunks.extend(text_chunks(title, body, url, kind, limit=limit))
    return chunks


def md_title(text, fallback):
    for line in text.splitlines():
        m = HEADING_RE.match(line)
        if m and len(m.group(1)) == 1:
            return m.group(2)
    return fallback


# ---------------------------------------------------------------- walking

def walk(root, sub, exts, skip=()):
    base = os.path.join(root, sub)
    if not os.path.isdir(base):
        return
    for dirpath, dirnames, filenames in os.walk(base):
        dirnames[:] = sorted(d for d in dirnames if not d.startswith(".") and d not in SKIP_PARTS)
        for name in sorted(filenames):
            if os.path.splitext(name)[1].lower() in exts:
                full = os.path.join(dirpath, name)
                rel = os.path.relpath(full, root).replace(os.sep, "/")
                if any(f"/{s}/" in f"/{rel}" for s in skip):
                    continue
                yield full, rel


def tree_files(root):
    """Every file of the tree, as git knows it (a sparse checkout lists all of them), else on disk."""
    try:
        out = subprocess.run(["git", "-C", root, "ls-tree", "-r", "--name-only", "HEAD"],
                             capture_output=True, text=True, check=True, timeout=120).stdout
        files = [f for f in out.splitlines() if f]
        if files:
            return sorted(files)
    except (OSError, subprocess.SubprocessError):
        pass
    files = []
    for dirpath, dirnames, filenames in os.walk(root):
        dirnames[:] = sorted(d for d in dirnames if d != ".git")
        for name in filenames:
            files.append(os.path.relpath(os.path.join(dirpath, name), root).replace(os.sep, "/"))
    return sorted(files)


LICENSE_WORDS = ("Copyright", "GNU General Public License", "This file is part of",
                 "WITHOUT ANY WARRANTY", "Free Software Foundation", "If not see <http")


def without_license(text):
    """Drop the licence and copyright paragraphs that start most source files."""
    paras = [p.strip("\n") for p in re.split(r"\n\s*\n", text)]
    keep = [p for p in paras if p.strip() and not any(w in p for w in LICENSE_WORDS)
            and not p.lstrip().startswith(("Modified from LiveCode", "-- Modified from LiveCode"))]
    return "\n\n".join(keep).strip()


def leading_comment(text, ext):
    """What a tool or workflow says about itself at its top: the module docstring, or the first comments."""
    if ext == ".py":
        try:
            doc = ast.get_docstring(ast.parse(text))
        except (SyntaxError, ValueError):
            doc = None
        if doc:
            return without_license(doc)
    lines = text.splitlines()
    out = []
    started = False
    for line in lines:
        s = line.strip()
        if not started and (s.startswith("#!") or s.startswith("# -*-") or not s):
            continue
        if s.startswith("#"):
            started = True
            out.append(re.sub(r"^#+ ?", "", s))
        elif ext in (".livecodescript", ".lcb") and s.startswith("--"):
            started = True
            out.append(re.sub(r"^-- ?", "", s))
        elif ext in (".livecodescript", ".lcb") and s.startswith("script "):
            continue
        else:
            break
    text_out = without_license("\n".join(out))
    if ext in (".livecodescript", ".lcb"):
        # A library's story is often in its first /* */ comment, after the licence.
        m = re.search(r"/\*(?!\*)(.*?)\*/", text[:20000], re.S)
        if m and text[:m.start()].count("\n") < 40:
            block = without_license(m.group(1))
            text_out = (text_out + "\n\n" + block).strip()
    return text_out


def described_files(root, ref, repo, label, files):
    """What each tool, script and workflow says it does, one chunk each."""
    chunks = []
    for rel in files:
        parts = rel.split("/")
        ext = os.path.splitext(rel)[1].lower()
        wanted = (
            (parts[0] == "tools" and ext in (".py", ".sh") and "tests" not in parts) or
            (rel.startswith(".github/workflows/") and ext in (".yml", ".yaml")) or
            (rel.startswith("ide/Toolset/libraries/") and ext == ".livecodescript") or
            (parts[0] == "extensions" and ext in (".lcb", ".livecodescript")
             and not ({"tests", "test"} & set(parts))) or
            (parts[0] in ("prebuilt", "config") and ext in (".sh", ".py")) or
            rel in ("Makefile", "config.py")
        )
        if not wanted or any(p in SKIP_PARTS for p in parts):
            continue
        full = os.path.join(root, rel)
        if not os.path.isfile(full):
            continue
        doc = leading_comment(read(full), ext)
        if len(doc) < 80:
            continue
        chunks.extend(text_chunks(f"{label} codebase: {rel}", f"{rel}\n\n{doc}",
                                  blob_url(repo, ref, rel), "codebase"))
    return chunks


def first_paragraph(text):
    for para in re.split(r"\n\s*\n", text):
        s = para.strip()
        if s and not s.startswith(("#", "<", "[!", "![", "|", "```")):
            return re.sub(r"\s+", " ", s)[:600]
    return ""


def tree_chunks(root, ref, repo, label, files):
    """A map of the source: one chunk per folder (to MAP_DEPTH), naming what is in it.

    So that "where is printing done?" finds engine/src and its
    exec-printing.cpp, and "which tools make a release?" finds tools/oxt.
    """
    direct = {}      # folder -> [file names directly in it]
    total = Counter()
    subdirs = {}     # folder -> Counter(child folder -> files below it)
    for rel in files:
        parts = rel.split("/")
        for depth in range(len(parts)):
            folder = "/".join(parts[:depth])
            total[folder] += 1
            if depth < len(parts) - 1:
                subdirs.setdefault(folder, Counter())[parts[depth]] += 1
        direct.setdefault("/".join(parts[:-1]), []).append(parts[-1])

    def described(folder):
        depth = len(folder.split("/")) if folder else 0
        if depth > MAP_DEPTH:
            return False
        segs = folder.split("/") if folder else []
        if any(s in SKIP_PARTS or s.startswith(".") and s != ".github" for s in segs):
            return False
        # a shallow folder is described itself, but nothing below it
        return not any(folder.startswith(s + "/") for s in SHALLOW_DIRS)

    chunks = []
    for folder in sorted(total):
        if not described(folder):
            continue
        name = f"{folder}/" if folder else "the top folder"
        lines = [f"Folder {name} of the {label} source ({total[folder]} files in all)."]
        readme = os.path.join(root, folder, "README.md")
        if os.path.isfile(readme):
            p = first_paragraph(read(readme))
            if p:
                lines.append(f"Its README: {p}")
        if subdirs.get(folder):
            lines.append("Folders in it:\n" + "\n".join(
                f"- {d}/ ({n} files)" for d, n in sorted(subdirs[folder].items())))
        if direct.get(folder):
            names = sorted(direct[folder])
            # ten to a line, so a long list splits between lines, never inside one
            rows = [", ".join(names[i:i + 10]) for i in range(0, len(names), 10)]
            lines.append("Files in it:\n" + "\n".join(rows))
        title = f"{label} source map: {name}"
        chunks.extend(text_chunks(title, "\n\n".join(lines), tree_url(repo, ref, folder), "codebase",
                                  limit=HIT_CHARS))
    return chunks


# ---------------------------------------------------------------- the trees

def changelog_sections(text):
    """[(heading, start_line)] of the CHANGELOG.md "## " release sections."""
    return [(line[3:].strip(), i) for i, line in enumerate(text.splitlines()) if line.startswith("## ")]


def recent_changelog(text, releases):
    """Keep the changelog's head and its newest `releases` release sections.

    The full changelog is long and old entries would crowd out current
    ones in search; the bot is told to link the full file for history.
    """
    out, seen = [], 0
    for line in text.splitlines():
        if line.startswith("## "):
            seen += 1
            if seen > releases:
                break
        out.append(line)
    return "\n".join(out)


def pending_changes(root, ref, repo, label):
    """The changelog/ fragments: changes merged to main that no release has yet."""
    folder = os.path.join(root, "changelog")
    if not os.path.isdir(folder):
        return []
    names = [n for n in os.listdir(folder) if n.endswith(".md") and n != "README.md"]
    names.sort(key=lambda n: (0, int(n[:-3])) if n[:-3].isdigit() else (1, n))
    lines = []
    for n in names:
        lines.extend(l for l in read(os.path.join(folder, n)).splitlines() if l.strip())
    if not lines:
        return []
    body = (f"Changes merged to {label}'s main branch since its newest release, not in a "
            f"published release yet (they come in the next one):\n\n" + "\n".join(lines))
    return text_chunks(f"{label}: changes since the last release (not released yet)", body,
                       tree_url(repo, ref, "changelog"), "changelog", limit=HIT_CHARS)


def oxt_chunks(root, ref, repo=OXT_REPO, label=OXT_LABEL, codebase_map=True):
    """Everything Beyond Bot reads from an OXT-Beyond tree (or Experimental's)."""
    chunks = []
    online = repo == OXT_REPO
    for sub in ("docs/dictionary", "docs/glossary"):
        for full, rel in walk(root, sub, {".lcdoc"}):
            c = dictionary_chunk(full, rel, ref, online=online, repo=repo)
            if c:
                chunks.append(c)
    for sub, kind in (("docs/builder", "lcb"), ("ide/Documentation/dictionary", None), ("mergjson", None)):
        for full, rel in walk(root, sub, {".lcdoc"}):
            chunks.extend(multi_lcdoc_chunks(full, rel, ref, repo, kind))

    # Doc comments: the Dictionary's entries for the libraries, widgets and
    # modules (the IDE builds them from these, so no .lcdoc holds them).
    for sub, kind, exts in (("extensions", "library", {".lcb", ".livecodescript"}),
                            ("ide/Toolset/libraries", "library", {".livecodescript"}),
                            ("libscript/src", "lcb", {".lcb"}),
                            ("engine/src", "lcb", {".lcb"})):
        for full, rel in walk(root, sub, exts, skip=("tests", "test")):
            text = read(full)
            if "/**" in text:
                chunks.extend(doc_comment_chunks(text, rel, repo, ref, kind))

    md_sources = [
        ("docs/guides", "guide"),
        ("ide/Documentation/guides", "guide"),
        ("docs/cheat-sheet", "guide"),
        ("docs/lcb", "release-note"),
        ("docs/notes", "release-note"),
        ("docs/notes-base", "release-note"),
        ("docs/development", "codebase"),
        ("docs/specs", "codebase"),
    ]
    seen = set()
    for sub, kind in md_sources:
        for full, rel in walk(root, sub, {".md"}):
            seen.add(rel)
            text = read(full)
            title = md_title(text, os.path.splitext(os.path.basename(rel))[0])
            chunks.extend(markdown_chunks(text, f"{label}: {title}", blob_url(repo, ref, rel), kind))
    for rel, kind in (("README.md", "guide"), ("SUPPORT.md", "guide"), ("BUILDING.md", "guide"),
                      ("CONTRIBUTING.md", "codebase"), ("HISTORY.md", "codebase"),
                      ("SECURITY.md", "codebase"), ("LEGACY-TODO.md", "codebase"),
                      ("CHANGELOG.md", "changelog")):
        full = os.path.join(root, rel)
        seen.add(rel)
        if os.path.isfile(full):
            text = read(full)
            if kind == "changelog":
                text = recent_changelog(text, releases=CHANGELOG_RELEASES)
            chunks.extend(markdown_chunks(text, f"{label} {os.path.splitext(rel)[0]}",
                                          blob_url(repo, ref, rel), kind,
                                          limit=HIT_CHARS if kind == "changelog" else MAX_CHUNK_CHARS))
    # Every other Markdown file of the tree that is ours: the READMEs of the
    # tools, the IDE's plugins, the installer, the widgets' guides...
    for full, rel in walk(root, "", {".md"}):
        parts = rel.split("/")
        if rel in seen or parts[0] in ("docs", "thirdparty", "prebuilt", ".github") or \
                (parts[0] == "changelog" and parts[-1] != "README.md"):
            continue
        if "notes" in parts[:-1] or parts[-1] in ("CLAUDE.md", "AGENTS.md", "CODE_OF_CONDUCT.md",
                                                   "THIRD-PARTY-NOTICES.md", "NOTICE-OF-MODIFICATIONS.md",
                                                   "LICENSE-EXCEPTION.md"):
            continue
        text = read(full)
        kind = "guide" if "guide" in parts[:-1] or "guides" in parts[:-1] else "codebase"
        title = md_title(text, os.path.splitext(parts[-1])[0])
        chunks.extend(markdown_chunks(text, f"{label} {os.path.dirname(rel)}: {title}",
                                      blob_url(repo, ref, rel), kind))
    chunks.extend(pending_changes(root, ref, repo, label))

    files = tree_files(root)
    chunks.extend(described_files(root, ref, repo, label, files))
    if codebase_map:
        chunks.extend(tree_chunks(root, ref, repo, label, files))
    return chunks


def signature(chunk, label):
    """What a chunk says, whichever tree it came from: its kind, its title with the tree's name taken out, and its text."""
    t = chunk["title"].replace(label, "\x00", 1)
    # a long entry ends with a pointer to its own page, which is the tree's
    x = re.sub(r"\n\[\.\.\. continues at \S+\]$", "", chunk["text"])
    return (chunk["kind"], t, x)


def experimental_chunks(root, ref, oxt_chunks_list):
    """What OXT-Beyond Experimental says that OXT-Beyond does not.

    Experimental is OXT-Beyond's main branch plus changes still being
    tried (multi-line text, constant expressions, Core downloads...), and
    it merges OXT-Beyond in often, so most of its tree is OXT-Beyond's
    word for word. Only what differs is kept, as kind "experimental": its
    own changelog sections and pending lines, and every page or entry
    whose text is its own. An Experimental Dictionary entry keeps its
    name, so get_dictionary_entry finds it where OXT-Beyond has none;
    where OXT-Beyond has one of the same name, OXT-Beyond's comes first
    and search_docs finds both.
    """
    ours = {signature(c, OXT_LABEL) for c in oxt_chunks_list}
    out = []
    for c in oxt_chunks(root, ref, EXPERIMENTAL_REPO, EXPERIMENTAL_LABEL, codebase_map=False):
        if signature(c, EXPERIMENTAL_LABEL) in ours:
            continue
        c = dict(c)
        if c["key"] and EXPERIMENTAL_LABEL not in c["title"]:
            c["title"] = f"{c['title']}, in {EXPERIMENTAL_LABEL}"
        c["text"] = cut(f"[{EXPERIMENTAL_LABEL} only: this differs from OXT-Beyond's own]\n\n" + c["text"], c["url"])
        c["kind"] = "experimental"
        out.append(c)
    return out


def suite_chunks(root, ref):
    chunks = []
    for full, rel in walk(root, "", {".md"}):
        parts = rel.split("/")
        # Member and suite docs, and every member's README. Skip tests,
        # tools, vendored third-party trees and agent notes: they are
        # not user documentation.
        if parts[0] in ("tests", "tools", ".github"):
            continue
        if any(p in ("third_party", "third-party", "vendor", "external", "node_modules", "build")
               for p in parts):
            continue
        name = parts[-1]
        if name in ("CLAUDE.md", "AGENTS.md"):
            continue
        if not (name == "README.md" or "docs" in parts[:-1]):
            continue
        text = read(full)
        url = blob_url(SUITE_REPO, ref, rel)
        member = parts[0] if len(parts) > 1 else "suite"
        title = md_title(text, os.path.splitext(name)[0])
        prefix = "xTalk Suite" if member in ("suite", "docs") else f"xTalk Suite {member}"
        chunks.extend(markdown_chunks(text, f"{prefix}: {title}", url, "suite"))
    return chunks


# ---------------------------------------------------------------- releases

def release_status(root, tag=None):
    """(current release heading, [headings above it]) from a tree's CHANGELOG.md.

    Without a tag, the newest heading is taken to be released (as before).
    With the tag of the newest published release (the workflow asks
    GitHub for it), a heading above that release's is a version that is
    being prepared: its changelog is written but nobody can download it
    yet, so the bot must not say it is out.
    """
    path = os.path.join(root, "CHANGELOG.md") if root else ""
    headings = [h for h, _ in changelog_sections(read(path))] if path and os.path.isfile(path) else []
    if not tag:
        return (headings[0] if headings else "unknown"), []
    version = tag[1:] if tag.startswith("v") else tag
    for i, h in enumerate(headings):
        if h == version or h.startswith(version + " "):
            return h, headings[:i]
    return version, []


def upcoming_note(label, upcoming, current):
    if not upcoming:
        return ""
    names = " and ".join(h.split(" ")[0] for h in reversed(upcoming))
    return (f"{label} {names} is being prepared: its changelog is written, but it has not been "
            f"published yet, so nobody can download it. The newest {label} release that can be "
            f"downloaded is {current}. ")


# ---------------------------------------------------------------- index

def build_index(chunks):
    """Precomputed BM25: [term, chunk_index, weight*1000] for each chunk's top terms."""
    docs = []
    df = Counter()
    for c in chunks:
        toks = tokenize(c["text"]) + tokenize(c["title"]) * TITLE_BOOST
        tf = Counter(toks)
        docs.append((tf, len(toks)))
        df.update(tf.keys())
    n = len(chunks)
    avgdl = (sum(dl for _, dl in docs) / n) if n else 1.0
    rows = []
    for i, (tf, dl) in enumerate(docs):
        scored = []
        for term, f in tf.items():
            idf = math.log(1 + (n - df[term] + 0.5) / (df[term] + 0.5))
            w = idf * (f * (K1 + 1)) / (f + K1 * (1 - B + B * dl / avgdl))
            scored.append((w, term))
        scored.sort(key=lambda x: (-x[0], x[1]))
        for w, term in scored[:TOP_TERMS]:
            weight = int(round(w * 1000))
            if weight > 0:
                rows.append([term[:64], i, weight])
    return rows


def build(oxt_root, suite_root, oxt_ref, suite_ref, primer_path, built_at=None,
          experimental_root=None, experimental_ref="main", oxt_tag=None, experimental_tag=None):
    chunks = []
    oxt = oxt_chunks(oxt_root, oxt_ref) if oxt_root else []
    chunks.extend(oxt)
    if experimental_root:
        chunks.extend(experimental_chunks(experimental_root, experimental_ref, oxt))
    if suite_root:
        chunks.extend(suite_chunks(suite_root, suite_ref))
    # One chunk per (title, url, text): a file found twice is kept once.
    unique = {}
    for c in chunks:
        unique.setdefault((c["kind"], c["title"], c["url"], c["text"]), c)
    chunks = list(unique.values())
    # Deterministic order and ids: the same trees give the same bundle.
    chunks.sort(key=lambda c: (c["kind"], c["title"], c["url"], c["text"]))
    for i, c in enumerate(chunks):
        c["id"] = i
    primer = read(primer_path)
    release, oxt_upcoming = release_status(oxt_root, oxt_tag) if oxt_root else ("unknown", [])
    exp_release, exp_upcoming = (release_status(experimental_root, experimental_tag)
                                 if experimental_root else ("unknown", []))
    upcoming = (upcoming_note(OXT_LABEL, oxt_upcoming, release) +
                upcoming_note(EXPERIMENTAL_LABEL, exp_upcoming, exp_release)).strip()
    primer = (primer.replace("{{OXT_RELEASE}}", release)
              .replace("{{EXPERIMENTAL_RELEASE}}", exp_release)
              .replace("{{UPCOMING}}", upcoming))
    # Fingerprint of how the bundle was made (this builder and the
    # primer, releases included), so the publish job can tell "same
    # sources, same builder" from a change worth sending to every forum.
    with open(os.path.abspath(__file__), "rb") as f:
        builder = hashlib.sha256(f.read() + primer.encode("utf-8")).hexdigest()[:16]
    sources = [{"repo": OXT_REPO, "ref": oxt_ref}]
    if experimental_root:
        sources.append({"repo": EXPERIMENTAL_REPO, "ref": experimental_ref})
    sources.append({"repo": SUITE_REPO, "ref": suite_ref})
    return {
        "format": FORMAT,
        "built_at": built_at or _dt.datetime.now(_dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "sources": sources,
        "oxt_release": release,
        "experimental_release": exp_release,
        "builder": builder,
        "primer": primer,
        "chunks": chunks,
        "terms": build_index(chunks),
    }


def ndjson_lines(bundle):
    """The bundle as JSON Lines: one header line, then one line per chunk.

    Each chunk line carries its own terms, so the forum side can import
    the bundle a line at a time, resume after a time limit by counting
    lines, and never hold the whole thing in memory (a shared host may
    give PHP 128 MB).
    """
    terms_by_chunk = {}
    for term, chunk, weight in bundle["terms"]:
        terms_by_chunk.setdefault(chunk, []).append([term, weight])
    header = {k: bundle[k] for k in ("format", "built_at", "sources", "oxt_release",
                                     "experimental_release", "primer")}
    header["chunks"] = len(bundle["chunks"])
    header["terms"] = len(bundle["terms"])
    yield json.dumps({"header": header}, ensure_ascii=False, separators=(",", ":"), sort_keys=True)
    for c in bundle["chunks"]:
        line = dict(c)
        line["terms"] = terms_by_chunk.get(c["id"], [])
        yield json.dumps({"chunk": line}, ensure_ascii=False, separators=(",", ":"), sort_keys=True)


def write(bundle, out_dir):
    os.makedirs(out_dir, exist_ok=True)
    raw = ("\n".join(ndjson_lines(bundle)) + "\n").encode("utf-8")
    # mtime=0 keeps the gzip byte-identical for identical input.
    gz = gzip.compress(raw, compresslevel=9, mtime=0)
    sha = hashlib.sha256(gz).hexdigest()
    # Named by content: publishing a new bundle never replaces a file a
    # forum may be downloading under an older manifest.
    name = f"beyondbot-knowledge-{sha[:16]}.ndjson.gz"
    with open(os.path.join(out_dir, name), "wb") as f:
        f.write(gz)
    manifest = {
        "format": bundle["format"],
        "built_at": bundle["built_at"],
        "sources": bundle["sources"],
        "builder": bundle["builder"],
        "oxt_release": bundle["oxt_release"],
        "experimental_release": bundle["experimental_release"],
        "chunks": len(bundle["chunks"]),
        "terms": len(bundle["terms"]),
        "lines": len(bundle["chunks"]) + 1,
        "file": name,
        "size": len(gz),
        "sha256": sha,
    }
    with open(os.path.join(out_dir, "manifest.json"), "w", encoding="utf-8") as f:
        json.dump(manifest, f, indent=2, sort_keys=True)
        f.write("\n")
    return manifest


def main(argv=None):
    here = os.path.dirname(os.path.abspath(__file__))
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--oxt", help="OpenXTalk-Beyond checkout")
    p.add_argument("--experimental", help="beyond-experimental checkout")
    p.add_argument("--suite", help="xtalk-suite checkout")
    p.add_argument("--oxt-ref", default="main")
    p.add_argument("--experimental-ref", default="main")
    p.add_argument("--suite-ref", default="main")
    p.add_argument("--oxt-tag", help="tag of OXT-Beyond's newest published release (v0.2.8-dp.4)")
    p.add_argument("--experimental-tag", help="tag of Experimental's newest published release")
    p.add_argument("--primer", default=os.path.join(here, "primer.md"))
    p.add_argument("--out", required=True)
    a = p.parse_args(argv)
    if not a.oxt and not a.suite:
        p.error("give --oxt, --suite or both")
    bundle = build(a.oxt, a.suite, a.oxt_ref, a.suite_ref, a.primer,
                   experimental_root=a.experimental, experimental_ref=a.experimental_ref,
                   oxt_tag=a.oxt_tag, experimental_tag=a.experimental_tag)
    m = write(bundle, a.out)
    kinds = Counter(c["kind"] for c in bundle["chunks"])
    print(f"{m['chunks']} chunks ({', '.join(f'{k} {v}' for k, v in sorted(kinds.items()))}), "
          f"{m['terms']} term rows, {m['size']} bytes, sha256 {m['sha256']}")
    print(f"OXT-Beyond release: {m['oxt_release']}; Experimental release: {m['experimental_release']}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
