"""Tests for tools/build_knowledge.py, on small trees made in a temp folder.

Run: python3 -m unittest discover -s tools/tests
"""

import gzip
import hashlib
import json
import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
import build_knowledge as bk  # noqa: E402

PUT_LCDOC = """Name: put

Type: command

Syntax: put <value> [{into | after | before} <container>]

Summary:
Places a value into a <container>, or shows it in the <message box>.

Example:
put "Hello" into field "Greeting"

Description:
Use the <put> command to set the contents of a <variable|variables> or field.

References: get (command), container (glossary)
"""

GLOSSARY_LCDOC = """Name: AIFF

Synonyms: .aiff, aiff

Type: glossary

Description:
Audio Interchange File Format. A <format> for sound files developed by
Apple Computer and often used on <Mac OS|Mac OS systems>.
"""

CHANGELOG = """# Changelog

Intro text.

## 0.3.0 (2026-12-01)

- New thing

## 0.2.9 (2026-11-25)

- Older thing

## 0.2.8 (2026-11-20)

- Oldest kept

## 0.2.7 (2026-11-10)

- Kept too

## 0.2.6 (2026-11-01)

- Kept, the fifth

## 0.2.5 (2026-10-20)

- Kept, the sixth

## 0.2.4 (2026-10-10)

- Dropped from the bundle
"""

SUITE_README = """# SodiumXT

Intro paragraph about sodium.

## Quick start: encrypt a message

Use sxEncrypt to encrypt.

```
# not a heading, inside a fence
put sxEncrypt(tKey, tText) into tBox
```
"""


def write(root, rel, text):
    path = os.path.join(root, rel)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8") as f:
        f.write(text)


class Trees(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        t = self.tmp.name
        self.oxt = os.path.join(t, "oxt")
        self.suite = os.path.join(t, "suite")
        write(self.oxt, "docs/dictionary/command/put.lcdoc", PUT_LCDOC)
        write(self.oxt, "docs/glossary/a/AIFF.lcdoc", GLOSSARY_LCDOC)
        write(self.oxt, "docs/guides/Processing Text.md", "# Processing Text\n\n## Chunks\n\nUse word, line and item.\n")
        write(self.oxt, "CHANGELOG.md", CHANGELOG)
        write(self.suite, "sodiumxt/README.md", SUITE_README)
        write(self.suite, "sodiumxt/docs/api.md", "# API\n\n## sxEncrypt\n\nEncrypts.\n")
        write(self.suite, "sodiumxt/CLAUDE.md", "# agent notes\n\nnot for users\n")
        write(self.suite, "tests/README.md", "# tests\n\nnot for users\n")
        write(self.suite, "sodiumxt/third_party/lib/README.md", "# vendored\n\nnot ours\n")
        write(self.suite, "sodiumxt/src/notes.md", "# source notes\n\nnot docs\n")
        self.primer = os.path.join(t, "primer.md")
        write(t, "primer.md", "Release {{OXT_RELEASE}}.")

    def tearDown(self):
        self.tmp.cleanup()

    def build(self):
        return bk.build(self.oxt, self.suite, "abc123", "def456", self.primer, built_at="2026-01-01T00:00:00Z")

    def test_dictionary_entry_is_one_chunk_with_key_and_link(self):
        b = self.build()
        put = [c for c in b["chunks"] if c["key"] == "put"]
        self.assertEqual(len(put), 1)
        c = put[0]
        self.assertEqual(c["kind"], "dictionary")
        self.assertEqual(c["title"], "put (command)")
        # the online Dictionary's own page for the entry, not the .lcdoc source
        self.assertEqual(c["url"], "https://sethmorrowsoftware.github.io/OpenXTalk-Beyond/dictionary/?entry=put&type=command")
        self.assertIn('put "Hello" into field "Greeting"', c["text"])
        # <refs> are made plain, <a|b> keeps the shown words
        self.assertIn("contents of a variables or field", c["text"])
        self.assertNotIn("<", c["text"].split("Syntax:")[0])

    def test_glossary_kind_and_aliases(self):
        b = self.build()
        aiff = [c for c in b["chunks"] if c["key"] == "aiff"][0]
        self.assertEqual(aiff["kind"], "glossary")
        self.assertIn("Mac OS systems", aiff["text"])
        self.assertNotIn("Mac OS|", aiff["text"])
        self.assertEqual(aiff["url"], "https://sethmorrowsoftware.github.io/OpenXTalk-Beyond/dictionary/?entry=AIFF&type=glossary")

    def test_dictionary_url_quotes_names_and_types(self):
        self.assertEqual(bk.dictionary_url("open file", "command"),
                         "https://sethmorrowsoftware.github.io/OpenXTalk-Beyond/dictionary/?entry=open%20file&type=command")
        self.assertEqual(bk.dictionary_url("repeat", "control structure"),
                         "https://sethmorrowsoftware.github.io/OpenXTalk-Beyond/dictionary/?entry=repeat&type=control%20structure")
        self.assertEqual(bk.dictionary_url("&", "operator"),
                         "https://sethmorrowsoftware.github.io/OpenXTalk-Beyond/dictionary/?entry=%26&type=operator")

    def test_markdown_split_by_heading_and_fence_respected(self):
        b = self.build()
        titles = [c["title"] for c in b["chunks"] if c["kind"] == "suite"]
        self.assertIn("xTalk Suite sodiumxt: SodiumXT > Quick start: encrypt a message", titles)
        quick = [c for c in b["chunks"] if c["title"].endswith("Quick start: encrypt a message")][0]
        self.assertIn("# not a heading, inside a fence", quick["text"])

    def test_suite_skips_agent_notes_tests_vendored_and_source(self):
        b = self.build()
        text = " ".join(c["text"] for c in b["chunks"])
        for word in ("agent notes", "not for users", "not ours", "not docs"):
            self.assertNotIn(word, text)

    def test_changelog_keeps_six_newest_releases(self):
        b = self.build()
        log = " ".join(c["text"] for c in b["chunks"] if c["kind"] == "changelog")
        self.assertIn("New thing", log)
        self.assertIn("Kept too", log)
        self.assertIn("Kept, the sixth", log)
        self.assertNotIn("Dropped from the bundle", log)

    def test_primer_gets_current_release(self):
        b = self.build()
        self.assertEqual(b["oxt_release"], "0.3.0 (2026-12-01)")
        self.assertEqual(b["primer"], "Release 0.3.0 (2026-12-01).")

    def test_index_finds_the_right_chunk(self):
        b = self.build()
        scores = {}
        for term, chunk, weight in b["terms"]:
            if term in bk.tokenize("encrypt sodium"):
                scores[chunk] = scores.get(chunk, 0) + weight
        best = max(scores, key=scores.get)
        self.assertIn("SodiumXT", b["chunks"][best]["title"])
        for term, chunk, weight in b["terms"]:
            self.assertIsInstance(weight, int)
            self.assertGreater(weight, 0)
            self.assertLess(chunk, len(b["chunks"]))

    def test_ids_are_positions_and_build_is_deterministic(self):
        a, b = self.build(), self.build()
        self.assertEqual([c["id"] for c in a["chunks"]], list(range(len(a["chunks"]))))
        out1, out2 = os.path.join(self.tmp.name, "o1"), os.path.join(self.tmp.name, "o2")
        m1, m2 = bk.write(a, out1), bk.write(b, out2)
        self.assertEqual(m1["sha256"], m2["sha256"])

    def test_builder_fingerprint_follows_the_primer(self):
        a = self.build()["builder"]
        self.assertRegex(a, r"^[0-9a-f]{16}$")
        self.assertEqual(a, self.build()["builder"])
        write(self.tmp.name, "primer.md", "Another primer {{OXT_RELEASE}}.")
        self.assertNotEqual(a, self.build()["builder"])
        m = bk.write(self.build(), os.path.join(self.tmp.name, "o3"))
        self.assertEqual(m["builder"], self.build()["builder"])

    def test_manifest_hash_matches_file(self):
        out = os.path.join(self.tmp.name, "out")
        m = bk.write(self.build(), out)
        with open(os.path.join(out, m["file"]), "rb") as f:
            data = f.read()
        self.assertEqual(hashlib.sha256(data).hexdigest(), m["sha256"])
        self.assertEqual(len(data), m["size"])
        self.assertEqual(m["file"], "beyondbot-knowledge-%s.ndjson.gz" % m["sha256"][:16])
        # the name passes the extension's own check (kb_updater::check_manifest)
        self.assertRegex(m["file"], r"^[a-z0-9][a-z0-9._-]*$")
        lines = gzip.decompress(data).decode("utf-8").splitlines()
        self.assertEqual(len(lines), m["lines"])
        header = json.loads(lines[0])["header"]
        self.assertEqual(header["format"], bk.FORMAT)
        self.assertEqual(header["chunks"], m["chunks"])
        self.assertIn("primer", header)
        chunks = [json.loads(l)["chunk"] for l in lines[1:]]
        self.assertEqual(len(chunks), m["chunks"])
        self.assertEqual(sum(len(c["terms"]) for c in chunks), m["terms"])
        self.assertEqual([c["id"] for c in chunks], list(range(m["chunks"])))


ASYNC_LCB = """/*
Copyright (C) 2026 OXT-Beyond contributors.

This file is part of OXT-Beyond.
*/

/**
Runs shell commands in the background.

Description:
A call such as <asyncShell> starts a job.
*/
library org.openxtalk.library.async

use com.livecode.foreign

/**
Summary: Runs a shell command in the background.

Example:
get asyncShell("ls", "done")

Example:
put asyncShell("rsync", "synced") into sJob

Parameters:
pCommand: The command, as <shell> takes it.

Returns: The number of the job.

Description:
Use <asyncShell> in place of <shell>.
*/
public handler asyncShell(in pCommand as String, \\
		in pMessage as String) returns Number
end handler

/**
Summary:    Adds <Value> to <Target>.
Target:     A numeric container.

Description:
Adds the number.
*/
syntax AddNumberTo is statement
    "add" <Value: Expression> "to" <Target: Expression>
begin
end syntax
"""

WIDGET_LCB = """/**
A switch button.

Name: hiliteChanged
Type: message
Syntax: hiliteChanged
Summary: Sent when the switch is changed
*/
widget com.livecode.widget.switchbutton

/**
Syntax: set the highlight of <widget> to {true | false}

Summary: Whether the switch is on or off

Value (boolean): `true` if the switch is on.
*/
property "highlight" get mOn set setOn
"""

WORKER_LCS = """script "com.livecode.library.worker"
/*
Copyright (C) 2026 OXT-Beyond contributors.

HOW IT WORKS. A worker is this same engine started again, as a process of
its own and without a window, which is given a script to run.
*/

/**
Summary: Starts a worker.

Description:
<workerStart> returns the worker's name.
*/
function workerStart pScript
   return 1
end workerStart
"""

DATAGRID_LCDOC = """Library: Datagrid

Type: object

Summary: An object for forms or tables

Name: allow editing

Type: property

Syntax: set the dgProp["allow editing"] of group "Data Grid"

Summary: Set to true to allow editing.

Name: Datagrid General Properties

Type: glossary

Summary: General properties.
"""

TOOL_PY = """#!/usr/bin/env python3
# Copyright (C) 2026 OXT-Beyond contributors.
#
# This file is part of OXT-Beyond, under the GNU General Public License.

\"\"\"The changelog fragments of changelog/, and folding them into CHANGELOG.md.

Every pull request writes its lines to a file of its own.
\"\"\"
"""

EXP_CHANGELOG = CHANGELOG.replace("## 0.3.0 (2026-12-01)", """## 0.3.0-experimental.2 (2026-12-04, pre-release)

- Being prepared

## 0.3.0-experimental.1 (2026-12-02, pre-release)

- Multi-line text

## 0.3.0 (2026-12-01)""")


class Codebase(unittest.TestCase):
    """The newer sources: doc comments, multi-entry .lcdoc, the source map, Experimental."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        t = self.tmp.name
        self.oxt = os.path.join(t, "oxt")
        self.exp = os.path.join(t, "exp")
        for root in (self.oxt, self.exp):
            write(root, "docs/dictionary/command/put.lcdoc", PUT_LCDOC)
            write(root, "docs/glossary/a/AIFF.lcdoc", GLOSSARY_LCDOC)
            write(root, "extensions/libraries/async/async.lcb", ASYNC_LCB)
            write(root, "extensions/libraries/async/tests/t.lcb", "/**\nSummary: a test\n*/\nhandler testIt()\n")
            write(root, "extensions/widgets/switchbutton/switchbutton.lcb", WIDGET_LCB)
            write(root, "extensions/script-libraries/worker/worker.livecodescript", WORKER_LCS)
            write(root, "ide/Documentation/dictionary/datagrid.lcdoc", DATAGRID_LCDOC)
            write(root, "ide/Documentation/guides/XTalk Script.md", "# xTalk Script\n\n## Handlers\n\nA handler runs.\n")
            write(root, "tools/ci/changelog.py", TOOL_PY)
            write(root, "tools/ci/tests/test_changelog.py",
                  '"""A test of the changelog tool, long enough to be kept if it were wanted here."""\n')
            write(root, "tools/oxt/README.md", "# OXT tools\n\nThe tools that lay out and package OXT-Beyond.\n")
            write(root, "engine/src/exec-printing.cpp", "// printing\n")
            write(root, "thirdparty/libgif/lib/gif.c", "")
            write(root, "README.md", "# OXT-Beyond\n\n## Download\n\nGet it from the releases.\n")
        write(self.oxt, "CHANGELOG.md", CHANGELOG)
        write(self.exp, "CHANGELOG.md", EXP_CHANGELOG)
        write(self.exp, "docs/dictionary/constant/quote.lcdoc",
              "Name: quote\n\nType: constant\n\nSummary: The quote character.\n\n"
              "Description:\nThree quotes start a multi-line text.\n")
        write(self.oxt, "docs/dictionary/constant/quote.lcdoc",
              "Name: quote\n\nType: constant\n\nSummary: The quote character.\n\n"
              "Description:\nEquivalent to numToChar(34).\n")
        write(self.exp, "changelog/26.md", "- duckdbxt is built in (#26)\n")
        write(self.oxt, "changelog/README.md", "# Changelog fragments\n\nA pull request puts its lines here.\n")
        write(self.oxt, "changelog/700.md", "- Something merged after the release (#700)\n")
        self.primer = os.path.join(t, "primer.md")
        write(t, "primer.md", "OXT {{OXT_RELEASE}}. Experimental {{EXPERIMENTAL_RELEASE}}. {{UPCOMING}}")

    def tearDown(self):
        self.tmp.cleanup()

    def build(self, **kw):
        return bk.build(self.oxt, None, "abc123", "def456", self.primer, built_at="2026-01-01T00:00:00Z",
                        experimental_root=self.exp, experimental_ref="fed789", **kw)

    def chunk(self, b, pred):
        found = [c for c in b["chunks"] if pred(c)]
        self.assertTrue(found, "no chunk matched")
        return found[0]

    def test_lcb_handler_from_its_doc_comment(self):
        b = self.build()
        c = self.chunk(b, lambda c: c["key"] == "asyncshell" and c["kind"] == "library")
        self.assertEqual(c["title"], "asyncShell (handler)")
        self.assertIn("Library: org.openxtalk.library.async", c["text"])
        # the signature, its continuation joined, is the syntax
        self.assertIn("public handler asyncShell(in pCommand as String, in pMessage as String) returns Number",
                      c["text"])
        # both examples are kept, and <refs> are made plain
        self.assertIn('get asyncShell("ls", "done")', c["text"])
        self.assertIn('put asyncShell("rsync", "synced") into sJob', c["text"])
        self.assertIn("Use asyncShell in place of shell.", c["text"])
        self.assertEqual(c["url"], "https://github.com/SethMorrowSoftware/OpenXTalk-Beyond/blob/abc123/"
                                   "extensions/libraries/async/async.lcb#L17")

    def test_library_entry_and_no_tests(self):
        b = self.build()
        lib = self.chunk(b, lambda c: c["key"] == "org.openxtalk.library.async")
        self.assertIn("Runs shell commands in the background.", lib["text"])
        self.assertFalse([c for c in b["chunks"] if c["key"] == "testit"])

    def test_lcb_syntax_is_titled_by_its_pattern(self):
        b = self.build()
        c = self.chunk(b, lambda c: c["title"] == "add <Value> to <Target> (syntax)")
        self.assertEqual(c["key"], "")
        self.assertIn("Target:\nA numeric container.", c["text"])

    def test_widget_property_and_named_entry_in_a_comment(self):
        b = self.build()
        prop = self.chunk(b, lambda c: c["key"] == "highlight")
        self.assertEqual(prop["title"], "highlight (property)")
        self.assertIn("Value (boolean):", prop["text"])
        msg = self.chunk(b, lambda c: c["key"] == "hilitechanged")
        self.assertEqual(msg["title"], "hiliteChanged (message)")
        self.assertIn("Library: com.livecode.widget.switchbutton", msg["text"])

    def test_script_library_function_and_its_story(self):
        b = self.build()
        c = self.chunk(b, lambda c: c["key"] == "workerstart")
        self.assertEqual(c["title"], "workerStart (function)")
        self.assertIn("function workerStart pScript", c["text"])
        story = self.chunk(b, lambda c: c["title"].endswith(
            "codebase: extensions/script-libraries/worker/worker.livecodescript"))
        self.assertIn("HOW IT WORKS", story["text"])
        self.assertNotIn("Copyright", story["text"])

    def test_multi_entry_lcdoc(self):
        b = self.build()
        c = self.chunk(b, lambda c: c["key"] == "allow editing")
        self.assertEqual(c["kind"], "dictionary")
        self.assertIn("Library: Datagrid", c["text"])
        g = self.chunk(b, lambda c: c["key"] == "datagrid general properties")
        self.assertEqual(g["kind"], "glossary")
        self.chunk(b, lambda c: c["key"] == "datagrid" and "An object for forms" in c["text"])

    def test_ide_guides_with_quoted_links(self):
        b = self.build()
        c = self.chunk(b, lambda c: c["title"] == "OXT-Beyond: xTalk Script > Handlers")
        self.assertEqual(c["kind"], "guide")
        self.assertTrue(c["url"].endswith("/ide/Documentation/guides/XTalk%20Script.md"))

    def test_tool_says_what_it_does_without_licence_or_tests(self):
        b = self.build()
        c = self.chunk(b, lambda c: c["title"] == "OXT-Beyond codebase: tools/ci/changelog.py")
        self.assertIn("folding them into CHANGELOG.md", c["text"])
        self.assertNotIn("General Public License", c["text"])
        self.assertFalse([c for c in b["chunks"] if "test_changelog.py" in c["title"]])

    def test_source_map(self):
        b = self.build()
        src = self.chunk(b, lambda c: c["title"] == "OXT-Beyond source map: engine/src/")
        self.assertIn("exec-printing.cpp", src["text"])
        self.assertEqual(src["url"], "https://github.com/SethMorrowSoftware/OpenXTalk-Beyond/tree/abc123/engine/src")
        tools = self.chunk(b, lambda c: c["title"] == "OXT-Beyond source map: tools/oxt/")
        self.assertIn("The tools that lay out and package OXT-Beyond.", tools["text"])
        top = self.chunk(b, lambda c: c["title"] == "OXT-Beyond source map: the top folder")
        self.assertIn("- thirdparty/ (1 files)", top["text"])
        # vendored code is listed, not described folder by folder
        self.chunk(b, lambda c: c["title"] == "OXT-Beyond source map: thirdparty/")
        self.assertFalse([c for c in b["chunks"]
                          if c["title"].startswith("OXT-Beyond source map: thirdparty/libgif")])
        # Experimental has no map of its own: it would be OXT-Beyond's again
        self.assertFalse([c for c in b["chunks"] if "Experimental source map" in c["title"]])

    def test_pending_changes(self):
        b = self.build()
        c = self.chunk(b, lambda c: c["title"] == "OXT-Beyond: changes since the last release (not released yet)")
        self.assertEqual(c["kind"], "changelog")
        self.assertIn("Something merged after the release (#700)", c["text"])
        self.assertNotIn("A pull request puts its lines here", c["text"])

    def test_experimental_keeps_only_what_differs(self):
        b = self.build()
        exp = [c for c in b["chunks"] if c["kind"] == "experimental"]
        titles = {c["title"] for c in exp}
        self.assertIn("quote (constant), in OXT-Beyond Experimental", titles)
        self.assertIn("OXT-Beyond Experimental CHANGELOG > 0.3.0-experimental.1 (2026-12-02, pre-release)", titles)
        self.assertIn("OXT-Beyond Experimental: changes since the last release (not released yet)", titles)
        # the same page, entry or release in both trees is OXT-Beyond's alone
        for t in titles:
            self.assertNotIn("asyncShell", t)
            self.assertNotIn("0.3.0 (2026-12-01)", t)
            self.assertNotIn("put (command)", t)
        q = [c for c in exp if c["key"] == "quote"][0]
        self.assertIn("Three quotes start a multi-line text.", q["text"])
        self.assertTrue(q["text"].startswith("[OXT-Beyond Experimental only"))
        self.assertTrue(q["url"].startswith("https://github.com/SethMorrowSoftware/beyond-experimental/blob/fed789/"))
        # OXT-Beyond's own entry of the same name stays a dictionary entry
        self.chunk(b, lambda c: c["key"] == "quote" and c["kind"] == "dictionary")
        self.assertIn({"repo": bk.EXPERIMENTAL_REPO, "ref": "fed789"}, b["sources"])

    def test_releases_follow_the_published_tags(self):
        b = self.build(oxt_tag="v0.3.0", experimental_tag="v0.3.0-experimental.1")
        self.assertEqual(b["oxt_release"], "0.3.0 (2026-12-01)")
        self.assertEqual(b["experimental_release"], "0.3.0-experimental.1 (2026-12-02, pre-release)")
        self.assertIn("OXT-Beyond Experimental 0.3.0-experimental.2 is being prepared", b["primer"])
        self.assertIn("nobody can download it", b["primer"])
        self.assertTrue(b["primer"].startswith("OXT 0.3.0 (2026-12-01). Experimental 0.3.0-experimental.1"))
        # once its tag is out, it is the release, and nothing is being prepared
        b2 = self.build(oxt_tag="v0.3.0", experimental_tag="v0.3.0-experimental.2")
        self.assertEqual(b2["experimental_release"], "0.3.0-experimental.2 (2026-12-04, pre-release)")
        self.assertNotIn("being prepared", b2["primer"])
        self.assertNotEqual(b["builder"], b2["builder"])
        # without tags, the newest heading, as before
        self.assertEqual(self.build()["experimental_release"], "0.3.0-experimental.2 (2026-12-04, pre-release)")

    def test_kinds_and_urls_fit_the_extension_tables(self):
        b = self.build()
        for c in b["chunks"]:
            self.assertLessEqual(len(c["kind"]), 16)
            self.assertLessEqual(len(c["url"]), 255)
            self.assertNotIn(" ", c["url"])


class Units(unittest.TestCase):
    def test_tokenize_matches_php_rules(self):
        self.assertEqual(bk.tokenize("How do I put a Value into Field_1?"),
                         ["put", "value", "field_1"])

    def test_long_section_is_split_not_lost(self):
        body = "\n\n".join(f"para {i} " + "x" * 900 for i in range(20))
        chunks = bk.markdown_chunks("# T\n\n## Big\n\n" + body, "Doc", "u", "guide")
        joined = "".join(c["text"] for c in chunks)
        for i in range(20):
            self.assertIn(f"para {i} ", joined)
        self.assertTrue(all(len(c["text"]) <= bk.MAX_CHUNK_CHARS for c in chunks))
        self.assertGreater(len(chunks), 1)

    def test_long_changelog_section_split_at_lines(self):
        lines = [f"- change {i} " + "y" * 200 + f" (#{i})" for i in range(120)]
        text = "# Changelog\n\n## 1.0 (2026-12-04)\n\n" + "\n".join(lines)
        chunks = bk.markdown_chunks(text, "Log", "u", "changelog", limit=bk.HIT_CHARS)
        joined = "\n".join(c["text"] for c in chunks)
        for i in range(120):
            self.assertIn(f"- change {i} ", joined)
        self.assertTrue(all(len(c["text"]) <= bk.HIT_CHARS for c in chunks))
        self.assertTrue(all(c["text"].startswith("- change") for c in chunks[1:]))

    def test_repeated_fields_are_all_kept(self):
        f = bk.parse_lcdoc("Name: x\n\nExample:\none\n\nExample:\ntwo\n")
        self.assertEqual(f["Example"], "one\n\ntwo")

    def test_long_dictionary_entry_points_to_page(self):
        text = bk.cut("line\n" * 3000, "https://example/x")
        self.assertLessEqual(len(text), bk.MAX_CHUNK_CHARS + 60)
        self.assertTrue(text.endswith("[... continues at https://example/x]"))


if __name__ == "__main__":
    unittest.main()
