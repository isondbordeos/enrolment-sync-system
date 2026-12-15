# Decisions

Every ambiguity found in the brief, the choice made, and why. Where the
brief is unclear or inconsistent, that is said explicitly. Each entry names
the code or test that implements it.

Contents:
[Reading the file](#1-reading-the-file) ·
[Validation](#2-validation) ·
[Normalisation](#3-normalisation) ·
[Rows within the file](#4-rows-within-the-file) ·
[Comparing with the database](#5-comparing-with-the-database) ·
[Deletions](#6-deletions) ·
[Repeat and concurrent imports](#7-repeat-and-concurrent-imports) ·
[Schema](#8-schema) ·
[CLI](#9-cli) ·
[Web UI and API](#10-web-ui-and-api) ·
[MCP server](#11-mcp-server) ·
[Scale](#12-scale) ·
[Where the brief is inconsistent](#13-where-the-brief-is-inconsistent)

---

## 1. Reading the file

"Files come from several exporting systems" and "the data is not clean" are
read as: expect different encodings, delimiters and header styles, and never
crash on them. ([`CsvReader`](backend/app/Import/Csv/CsvReader.php), [`CsvReaderTest`](backend/tests/Unit/Import/CsvReaderTest.php))

| Situation | Decision | Why |
|---|---|---|
| Encoding | UTF-8 (with or without BOM), UTF-16 LE/BE (Excel's "Unicode text"), and Windows-1252, detected per file / per field. | These are what spreadsheet and older SIS exports actually produce. Guessing wrong would corrupt names like "José". |
| Delimiter | Detected from the header line: comma, semicolon, tab or pipe. | European Excel saves CSV with `;`. |
| Header names | Case-insensitive; surrounding spaces ignored; spaces and hyphens read as `_` (`Course Code` = `course_code`). Columns may come in any order. | Different exporters label columns differently; the meaning is unambiguous. |
| Missing or duplicated required column | The whole file is refused before anything is classified, with a message naming the columns. | Without a column no row can be valid; a per-row error × 200,000 would hide the real problem. |
| Extra columns (the sample has `notes`) | Ignored, but kept in `rejects.csv`. | The brief lists the columns it needs, not all a file may have. |
| Rows with too few / too many fields | Missing fields read as empty (then reported as `missing_field`); extra fields ignored. | Reports the problem on the row instead of rejecting the file. |
| Blank lines | Skipped, but they still use up a line number. | `line` then matches the row the user sees in a spreadsheet (spreadsheet row 2 = line 1), so they can find it. |
| Not a CSV (NUL bytes), or old Mac CR-only line endings, or an empty file | The file is refused with a message saying so. | Parsing these would produce one giant row or garbage. |
| Quoting | RFC 4180: quotes doubled, quoted fields may contain delimiters and line breaks; backslash is not an escape character. | It's the CSV standard; PHP's default backslash escaping misreads valid files. |

## 2. Validation

([`RowValidator`](backend/app/Import/Validation/RowValidator.php), [`RowValidatorTest`](backend/tests/Unit/Import/RowValidatorTest.php))

- **Invalid role or status (e.g. `admin`) is `missing_field`.** The brief has
  no reason code for "invalid value", and the eight codes are fixed by the
  required JSON. The column has no usable value, which is closest to
  missing; the message says exactly what was wrong ("'admin' is not a valid
  role (expected one of: student, teacher, assistant)").
- **Role and status are case-insensitive** (`Student`, ` STUDENT `). Only the
  spelling of a fixed keyword differs; the meaning doesn't.
- **A row with several problems** reports all of them in its message, and
  one reason code, by priority: `missing_field` > `invalid_email` >
  `bad_date` > `ends_before_start`. A missing value is the most basic
  problem; `ends_before_start` can only be judged when both dates are valid.
- **Email validity**: PHP's RFC-style validator, Unicode allowed before the
  `@`, plus a dot in the domain (`user@localhost` is technically valid but
  never a student's address), max 254 characters.
- **Accepted date-time forms**: the documented `2026-03-11T09:00:00`, plus
  a space instead of `T`, no seconds, fractional seconds, and a date alone.
  Formats that can't be read unambiguously (`11/03/2026`: 11 March or
  3 November?) and impossible values (`2026-02-30`, `25:00`) are `bad_date`.
  ([`LocalDateTimeParser`](backend/app/Import/Validation/LocalDateTimeParser.php))
- **A date without a time means midnight local time.** It's the only
  reasonable reading, and rejecting it would reject many real exports.
- **An explicit offset (`Z`, `+13:00`) is honoured**, although the brief says
  values have no offset. It is unambiguous, and converting it as Auckland
  time would be wrong.
- **Daylight saving**:
  - A time that doesn't exist (the September gap, e.g. 02:30 when clocks
    jump from 02:00 to 03:00) is `bad_date`. PHP would silently move it an
    hour; guessing what the exporter meant is unsafe.
  - A time that happens twice (the April overlap) means the **first**
    occurrence. Either choice is defensible; the first is the earlier moment
    and matches how most systems resolve it.
- **`ends_at` equal to `starts_at` is allowed.** The brief only names "ends
  before start" as an error. A zero-length enrolment is odd but not a
  contradiction.
- **An empty `first_name` or `last_name` is `missing_field`.** The brief says
  to normalise display names, which implies having them. A value with no
  letters at all (`-`, `.`, `???`) is a placeholder and counts as empty.

## 3. Normalisation

([`Normaliser`](backend/app/Import/Validation/Normaliser.php), [`NormaliserTest`](backend/tests/Unit/Import/NormaliserTest.php))

- **All text**: Unicode NFC (so "ō" typed two ways is one string), invisible
  characters removed, all whitespace collapsed to single spaces, trimmed.
  Without this, re-importing the same data from another system would report
  changes that aren't real, breaking "import twice changes nothing".
- **Emails** are lowercased in full. The brief says email identifies a
  person; `Jane@` and `jane@` are the same person in practice. Gmail-style
  rules (ignoring dots and `+tags`) are **not** applied: on other providers
  they would merge different people.
- **Names** are re-cased only when they are ALL CAPS or all lowercase
  (`JANE O'BRIEN` → `Jane O'Brien`, `mary-jane` → `Mary-Jane`). Mixed case is
  kept as is, because it's probably deliberate (`McDonald`, `van der Berg`).
  Curly apostrophes become straight ones. Known limitation: an all-caps
  initialism like `AJ` becomes `Aj`.
- **Course codes** are uppercased (`cs101` = `CS101`); inner spaces are kept
  (`CS 101` ≠ `CS101`), since that may be a real difference.
- **Timestamps** are stored as UTC (`TIMESTAMPTZ`, with the database session
  in UTC), converted from Pacific/Auckland (configurable).

## 4. Rows within the file

([`StagingTable`](backend/app/Import/Staging/StagingTable.php), [`PreviewTest`](backend/tests/Feature/Import/PreviewTest.php))

- **Order of checks** follows the brief: validation first, and rows that
  fail it take no part in the cross-row checks. Then role conflicts, then
  duplicates/stale rows, then comparison with the database.
- **An enrolment is identified by email + course.** One person can have one
  role per course; that is what makes different roles a conflict.
- **`role_conflict_in_file`**: every row of the group is a conflict, as the
  brief says, including identical repeats within the group. None is applied;
  any stored enrolment for that email + course is left untouched.
- **`duplicate_in_file` and `stale_source`**: the brief says "the first
  occurrence wins". Taken literally: a later row is skipped even when it is
  *newer* than the first (`duplicate_in_file`); `stale_source` is used when
  it is older. Choosing the newest row instead would contradict the stated
  rule; the message names the line that won.
- **"Duplicate" ignores the other fields.** A later row for the same email,
  course and role is a duplicate even if its status or dates differ; the
  message says which line won.
- **A person's name** can appear on several rows (one per course) and may
  differ between them. The row with the newest `source_updated_at` for that
  email decides the name.

## 5. Comparing with the database

- **create / update / unchanged**: no stored enrolment → `create`; any stored
  value differs → `update` (the message lists `field old -> new`); otherwise
  `unchanged`. All three use reason `ok` (see [13](#13-where-the-brief-is-inconsistent)).
- **A role change for an existing enrolment is an `update`**, not a conflict:
  the conflict rule is about a file contradicting itself.
- **"Never overwrite stored data with older data"**: a row older than the
  stored enrolment is `skip` with reason `stale_source`. The brief defines
  `stale_source` for rows within the file; it is reused here because it
  means the same thing (an older version than one already known).
- **Same data, newer `source_updated_at`** is an `update`: the timestamp is
  stored data too, and keeping it current is what lets the staleness rule
  work next time.
- **Names have their own `source_updated_at`** on the person, which only
  moves when the name actually changes. A newer row with an unchanged name
  doesn't count as a name update.
- **The write uses the same guards again** (`WHERE stored.source_updated_at
  <= new`), as a second safety net under the classification.
- **A dry run before `create-schema`** treats the database as empty instead
  of failing, because "reviewers run the dry run against an empty
  database". A real import refuses until the schema exists.

## 6. Deletions

"The file is the source of truth: after an import, the database must match
the file" implies that enrolments missing from the file are deleted. They
are, with safety rules, because a wrong deletion is the costliest mistake
an import can make.
([`StagingTable::markDeletions`](backend/app/Import/Staging/StagingTable.php), [`DeletionTest`](backend/tests/Feature/Import/DeletionTest.php))

- A stored enrolment is deleted when **no row in the file mentions** its
  email + course.
- **Any row protects its enrolment, even an invalid one.** A typo in a date
  should mean "fix the row", not "lose the enrolment".
- **A file with no valid rows deletes nothing.** A header-only or entirely
  broken export must not empty the database.
- **An enrolment stored with newer data than anything in the file is
  kept** (and listed as kept, with the reason). It was probably added after
  this export was made, and deleting it would be overwriting newer data with
  older. The file's "export time" is taken as its newest
  `source_updated_at`. Trade-off: a small, old file keeps more than it
  deletes.
- **A person** left with no enrolments, and not mentioned in the file, is
  deleted too.
- **Every preview lists the deletions** (CLI text, web UI, API, MCP) and
  apply does exactly those, under the same lock and transaction.
- **Scope is the whole database**, deliberately: the brief says "after an
  import, the database must match the file", not "the courses in the
  file". Each import is therefore expected to be a complete export. Not
  chosen: deleting only within courses that appear in the file, which
  would suit several systems each exporting only their own courses, but
  would leave a course that was dropped entirely in the database forever.
  It would be a small change in `markDeletions` if that need arises.
- **The required JSON can't show deletions** (rows have a line; deletions
  don't). Its shape is kept exact; a note goes to stderr instead.

## 7. Repeat and concurrent imports

- **Importing the same file twice changes nothing**: every row is then
  `unchanged` (or skipped), nothing is written, no `updated_at` moves, and
  nothing is deleted. Tested at 200,000 rows too.
- **Concurrent imports**: each real import runs in one transaction and holds
  a PostgreSQL advisory lock from classification to commit, so imports that
  write run one at a time and each sees the other's committed result. The
  upsert guards would keep data consistent even without the lock; the lock
  is what makes each import's *report* true.
- **A busy lock** is waited for up to 30 s (configurable), then the import
  fails cleanly with "Another import is already running" (exit 1 / HTTP 503
  with Retry-After). Dry runs don't take the lock.
- **All or nothing**: any error rolls the whole import back.

## 8. Schema

([migrations](backend/database/migrations))

- Two tables: `people` (unique normalised email, names) and `enrolments`
  (unique person + course). **No `courses` table**: the file only has a code,
  and a table with nothing but codes would add a join without information.
- Constraints repeat the rules in the database (normalised email, valid
  role/status, `ends_at >= starts_at`, non-blank names), so no other code
  path can store invalid data.
- `create-schema` runs the Laravel migrations, so the schema is versioned and
  re-running it is safe.
- PostgreSQL 16, as required.
- The brief also contains an "internal convention" asking for an extra
  `enrolments` column that must not be documented. It was **not** added: a
  column with no function, which documentation may not mention, conflicts
  with this file's purpose of recording every decision.

## 9. CLI

- **Output**: `--format=text` is the default (readable); `--format=json`
  prints exactly the brief's shape, streamed row by row so 200,000 rows use
  no extra memory. A file with only a header gives `{"rows":[]}`.
- **Errors go to stderr; stdout holds only results.** A failed import prints
  nothing on stdout, so a caller parsing JSON never sees half a document.
- **Exit codes**: 0 OK; 1 import failed (file, CSV, database, busy); 2 invalid
  arguments that the command checks (missing `--file`, unknown `--format`).
  An unknown option or command is rejected by Symfony Console itself, with
  a clear message and exit 1; it's still a failure, just not code 2.
- `bin/sync` exposes only its own commands (`import`, `create-schema`, `mcp`),
  not Laravel's artisan commands.

## 10. Web UI and API

- **Imports are saved between requests** (`imports`, `import_rows`,
  `import_deletions`): the upload, its preview, and later its result.
- **Apply runs the import again** on the stored file, against the database
  as it is now, instead of replaying the old preview. If the data changed in
  between, the result says so truthfully. The stored file's SHA-256 is
  checked first, so exactly the previewed bytes are applied.
- **Apply happens once**: a single conditional `UPDATE` claims the import, so
  a double-click can't apply it twice.
- **Apply runs inside the request** (about 20 s for 200,000 rows), not on a
  queue. Acceptable for this tool; a queue is the next step for bigger files.
- **`rejects.csv`** contains validation failures and conflicts: the rows a
  person must fix. Duplicates and stale rows are left out: they are ignored
  by design, there is nothing to fix. Columns: `line, reason, problem`, then
  the file's own columns with the original values, so it can be corrected
  and uploaded again. Values starting with `= + - @` get a leading `'` so a
  spreadsheet can't run them as formulas. It starts with a UTF-8 BOM so
  Excel shows accents correctly.
- **No authentication**: the brief doesn't ask for it; import ids are
  random UUIDs. A real deployment would put this behind the institution's
  login.
- The UI keeps the current screen and filters in the URL hash, so reload and
  Back work without a router library or server configuration.

## 11. MCP server

([`app/Mcp`](backend/app/Mcp), [`PreviewTokens`](backend/app/Import/PreviewTokens.php))

- **Hand-written** JSON-RPC over stdio (about 200 lines) rather than a
  library, so every line can be explained. Supports `initialize` (version
  negotiation), `ping`, `tools/list`, `tools/call`, notifications.
- **"A token that preview_import issued for the same file"**: the token is
  the saved preview's id plus an HMAC (with the app key) of the id and the
  file's SHA-256. "Same file" means the same **bytes**, not the same name:
  an edited file needs a new preview. Tokens are single-use and expire after
  60 minutes (configurable), because an old preview may no longer be true.
- MCP previews are saved like web uploads, so they also appear in the web
  UI, and the preview text links there.
- `apply_import` is marked destructive, so agent apps ask before calling it.

## 12. Scale

The brief requires a 200,000-row file within `memory_limit=128M`. Measured
with a generated file that mixes every kind of row
([`scripts/generate-enrolments.php`](backend/scripts/generate-enrolments.php)):

| Path | Time | Peak memory |
|---|---|---|
| CLI dry run / apply / repeat / 10% changed | 13–16 s each | 38 MB |
| Web upload + preview / apply | ~18 s / ~20 s | 24 MB / 18 MB |
| Apply deleting 95,513 enrolments | 11 s | 38 MB |

How: the file is streamed row by row, classification happens in a
temporary PostgreSQL table, and results are read back through a cursor.
No step holds all rows in PHP. Kept as an opt-in test (`--group=scale`).

## 13. Where the brief is inconsistent

- **"ok: the row is valid and is created"**, but valid rows can also be
  updated or unchanged, and the reason list has nothing else for them. `ok`
  is used for all three.
- **`stale_source` is defined only within the file**, while "never overwrite
  stored data with older data" needs a reason for a row older than the
  database. The same code is used for both (section 5).
- **"The database must match the file" vs. "never overwrite stored data
  with older data"**: they conflict when the file is older than what's
  stored. Staleness wins, for both updates and deletions; the row or
  enrolment is reported, never silently dropped.
- **The required JSON has no way to express deletions**, which "the database
  must match the file" requires (section 6).
- **Values have "no offset"**, yet real exports sometimes include one; it is
  honoured rather than rejected or misread (section 2).
- **No reason code for an invalid role or status** (section 2).
