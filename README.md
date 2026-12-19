# Beyond Bot

A phpBB 3.3 extension, by Seth Morrow, that adds a forum member called
**Beyond Bot**. When someone writes `@Beyond Bot` in a post in one of the
forums you choose, it answers in the topic, using Claude and the
OpenXTalk-Beyond, OXT-Beyond Experimental and xTalk Suite documentation
and source.

- It answers only in the forums you pick (for openxtalk.org, the
  OXT-Beyond sections), only to members with enough posts, and only
  within the daily, per-topic and monthly spend limits you set.
- It looks things up before it answers: Claude gets two read-only tools
  over a docs index built from the OXT-Beyond dictionary, glossary,
  guides and changelog, the built-in libraries' and widgets' own docs,
  what OXT-Beyond Experimental does differently, a map of OXT-Beyond's
  source and what its tools and workflows do, and every xTalk Suite
  member's docs, and links what it used.
- Every answer quotes the question, ends with a line saying it was
  written by AI, and is logged in the admin panel with its model, tokens,
  cost and the docs it looked up.
- The model is a setting: Sonnet 5.5 by default, Opus 5.5, Haiku 5.5 or
  Fable 5.2 from a list, or any other model id with its prices.
- It saves bug reports for the maintainers: when a member tells it about
  a bug in OXT-Beyond or an xTalk Suite extension, it files a short
  report on the ACP's **Bug reports** page as well as answering. Each
  report has a status, a note, and a **Create GitHub issue** button that
  opens GitHub's own new-issue form filled in (with filing switched off,
  the board holds no GitHub token). It can also read every new topic in forums you tick
  (a Bug Reports section, say) with a cheap model, mention or not.
- It can file those reports on GitHub itself (off until you switch it
  on and save a token): each bug a member tells it about becomes a
  public issue in the repository it belongs in (OXT-Beyond, the xTalk
  Suite, Experimental, OXTB7 or Beyond Bot, from a list you edit), and
  the answer ends with the issue's link so the member can follow it.
  While it is on, members can also call it `@Bug Bot` to report a bug,
  and the forums you tick for new topics are watched: a bug posted
  there is filed too, and the bot replies with the link.

## How it works

1. A member's post that mentions `@Beyond Bot` (outside quotes and code)
   in an allowed forum is put on a queue. Posting is never slowed down.
2. phpBB's cron works the queue: it checks the limits, gathers the topic,
   and asks Claude, letting it look up dictionary entries and search the
   docs (at most four rounds of lookups per question).
3. The answer is cleaned (a short list of BBCodes, links only to allowed
   sites, no images, no mention of itself) and posted as Beyond Bot.

Forum posts are treated as material to answer, never as instructions:
they are fenced off in the prompt, the bot's only tool that writes
anything is the one that saves a bug report to its own table (shown to
admins only, every field escaped) and, when filing on GitHub is on,
opens that report as an issue (only in the listed repositories, with
mentions and issue references defused, never more than the daily report
limit), and its output is filtered before it is posted.

## Installing

Needs phpBB 3.3, PHP 8.1 or later with the curl and zlib extensions, and
a Claude API key from [console.anthropic.com](https://console.anthropic.com).

1. Download `beyondbot-<version>.zip` from the
   [releases](https://github.com/SethMorrowSoftware/BeyondBot/releases)
   and unzip it in the board's root folder, so that it lands in
   `ext/sethmorrow/beyondbot/`. (The zip carries its libraries; there is
   nothing to run with Composer.)
2. In the ACP, **Customise > Manage extensions**, enable **Beyond Bot**.
   This creates the member "Beyond Bot" (rank "AI helper", no password,
   nobody can log in as it). The bot starts switched **off**. If a
   member named "Beyond Bot" already exists and can log in, the install
   stops and says so: rename that member first.
3. Open **Extensions > Beyond Bot > Settings**:
   - paste the API key (it is stored in the database, never shown again
     and never sent anywhere but Anthropic's API),
   - pick the **Forums it answers in**,
   - check the limits and the **Monthly spend cap**,
   - wait for **Docs index** in the status panel to show it is loaded
     (it loads over the next few cron runs),
   - then tick **Beyond Bot is on**.

Recommended:

- **Run phpBB's cron from the system**, so answers do not wait for page
  views: in the ACP set **Server settings > Run periodic tasks from
  system cron** to Yes and add
  `* * * * * php /path/to/board/bin/phpbbcli.php cron:run` to the
  host's crontab.
- **Set a spend limit in the Claude Console as well**, on a workspace
  used only by this key. The extension's monthly cap is computed from
  the token counts each answer reports; the Console limit is the one
  nothing on the forum can get around.
- Say in the forum's privacy policy that posts in the bot's topics are
  sent to Anthropic to be answered.

## Settings worth knowing

| Setting | Default | |
|---|---|---|
| Forums it answers in | none | the bot does nothing until you pick some |
| Posts a member needs first | 5 | keeps new accounts from spending your money |
| Answers per member per day | 5 | past it, the member gets one short note a day |
| Answers per topic | 3 | |
| Answers per day, whole board | 100 | |
| Monthly spend cap | $50 | answers wait (they are not lost) until next month or a higher cap |
| Model | Sonnet 5.5 | Opus 5.5 costs about twice as much per token |
| Effort | Medium | how hard the model thinks; higher costs more |
| Sites answers may link to | openxtalk.org, github.com, sethmorrowsoftware.github.io | |
| Docs bundle | this repository's `knowledge` release | rebuilt from OXT-Beyond, OXT-Beyond Experimental and the xTalk Suite: within a day of a release, weekly for docs changes |
| Save bug reports | on | only where the bot answers, unless you tick forums below |
| Also read every new topic in | none | each new topic there costs about a tenth of a cent on Haiku 5.5 |
| New reports per day, whole board | 20 | one report per topic; later posts fill it in |
| GitHub repository for issues | SethMorrowSoftware/OpenXTalk-Beyond | where the Create GitHub issue button points |
| File reports on GitHub | off | needs a token; see below |
| Repositories it files in | OXT-Beyond, xtalk-suite, beyond-experimental, OXTB7, BeyondBot | one a line, `owner/name: what belongs there`; the first is the fallback |
| Labels on new issues | bug | should exist in every listed repository; a refused label files the issue without labels |
| Bug report name | Bug Bot | a second name members can call it by while filing is on |

### Filing bug reports on GitHub

1. On GitHub, make a **fine-grained personal access token**
   (Settings > Developer settings > Personal access tokens >
   Fine-grained tokens): resource owner SethMorrowSoftware, **Only
   select repositories** (the ones in the list), and one permission,
   **Issues: Read and write**. A fine-grained token covers one owner, so
   list only that owner's repositories.
2. In **Extensions > Beyond Bot > Settings > Bug reports on GitHub**,
   paste the token, check the repository list and its descriptions
   (Claude picks a repository from those words), and set **File reports
   on GitHub** to Yes.

From then on, a bug told to `@Beyond Bot` or `@Bug Bot` is saved as
before and opened as an issue, and the answer ends with "I have logged
this bug on GitHub, where you can follow it: <link>". A later post in
the same topic links the same issue, and what it adds to that bug (the
steps, a version) goes on the issue as a comment. The member does not
have to call the bot again for that: a reply of theirs in the topic is
read (by the report model, up to five replies within 30 days) and only
what it adds is put on the issue; nothing is posted in the forum. A bug whose title is
the same as one already filed in the same repository links that issue
instead of opening another; one whose title is only like it gets its
own issue that names the other, because two titles alike are often two
bugs. The issue holds Claude's summary of the post and a link back to
it, never the member's forum name, and Claude is told to leave out
names, email addresses, keys and paths with a user name. Any `@name`,
`#123`, `GH-123` or link to another issue from a post is made inert so
it cannot ping anyone or touch other issues, and an HTML comment is
shown rather than hidden. Nothing from a forum guests cannot read is
put on GitHub: the report stays on the Bug reports page. To watch forums
for bugs nobody tags the bot in, tick them under **Also read every new
topic in**: each new topic there is read once by the report model
(about a tenth of a cent on Haiku 5.5), and one that describes a bug in
OXT-Beyond, Experimental, OXTB7 or an xTalk Suite extension is filed in
its repository like any other, with a short reply in the topic giving
the link ("Thanks for the report. I have logged this bug on GitHub...").
Questions and discussions are left alone, and the member's later
replies there go on the issue as above. The daily report
limit covers issues too. If GitHub refuses (an expired token, say), the
member still gets an answer, the report stays on the Bug reports page,
and the status panel and the board's error log say why (once, however
many reports it holds up). The report is then tried again by itself,
waiting longer each time (ten minutes, an hour, six hours, a day), for
up to a week, and at once after you save a new token; when it goes
through, the bot posts the link in the topic. If GitHub answers too
late to tell whether it made the issue, the next try first looks for
it (each issue carries a hidden mark naming the board and the report),
so a bug is never filed twice.

If the API refuses the key (revoked, expired, out of credit), the bot
pauses, and the status panel and the board's error log say why. Nothing is
lost: waiting questions are answered as soon as the bot can call Claude
again. It tries again by itself on the next cron run after a different key
is saved, and every 10 minutes with the same key (credit topped up, say).
**Clear the error** tries again at once.

A cron run that dies part way (a web server cutting a long request off,
say) frees the bot's queue lock within 10 minutes; before 1.1.2 it held
it for an hour.

## The docs bundle

`tools/build_knowledge.py` reads an OXT-Beyond checkout, a
beyond-experimental checkout and an xtalk-suite checkout and writes a
gzipped NDJSON bundle with a precomputed search index, plus
`manifest.json` (size and SHA-256). From OXT-Beyond it takes:

- the Dictionary and glossary, the Builder language, the Data Grid and
  mergJSON entries, and the doc comments of every built-in script
  library, LCB library, widget and module and of the IDE's libraries
  (the Dictionary's own source for them: asyncShell, workerStart...);
- the guides (`docs/guides`, the IDE's `ide/Documentation/guides`, the
  widgets' guides), the release notes, the newest six releases of
  `CHANGELOG.md` whole, and the `changelog/` lines merged since;
- the codebase: a map of its folders and files, what each tool, CI
  workflow and IDE library says it does at its top, the developer docs
  and every README.

From beyond-experimental it keeps only what differs from OXT-Beyond's
(its own changelog sections and pending lines, and every page or entry
whose text is its own), marked "OXT-Beyond Experimental". The primer
names the newest published release of each (the workflow asks GitHub
for the newest `v*` tag), and calls a version whose changelog is
written but whose tag is not out yet "being prepared".

`.github/workflows/knowledge.yml` runs daily: a new release tag (or a
change to the builder or primer) is published the same day, and a
change to the docs alone on Mondays. Forums check the manifest about
once a week (or at once with **Update now**), download only a changed
bundle, verify it, and load it in steps across cron runs; the old index
answers until the new one is complete. `tools/primer.md` is Beyond
Bot's standing instructions; it travels in the bundle.

## Development

```sh
python3 -m unittest discover -s tools/tests      # the bundle builder
composer install && vendor/bin/phpunit            # the extension's pure parts
# a real phpBB board on SQLite, with a stand-in for the Claude API:
composer create-project phpbb/phpbb:3.3.* /tmp/phpbb
tests/e2e/run.sh /tmp/phpbb path/to/OpenXTalk-Beyond path/to/xtalk-suite
tools/package.sh                                  # the release zip, in build/
```

The end-to-end test installs a fresh board, enables the extension
through phpBB's own CLI, posts as real members and checks every reply,
limit, refusal, retry, cost and log line. It never calls Claude: it
talks to `tests/e2e/fake_anthropic.php`, which also records exactly what
would have been sent. CI runs it on the release zip.

## Licence

GPL-2.0-only, as phpBB extensions are. Copyright (c) 2026 Seth Morrow.
