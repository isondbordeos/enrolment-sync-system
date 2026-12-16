# AI usage

## Tool and way of working

I built this with **Claude Code** (Anthropic's coding agent, model Claude
Opus 5.5), in its desktop app, working in this repository.

The work followed a 10-step plan agreed at the start (infrastructure,
schema, CSV reading and validation, classification, apply, HTTP API, web UI,
scale, MCP server, documentation). I started each step myself, and made the
decisions that the brief leaves open or that changed direction, for example:

- switching the database to **PostgreSQL 16**, as the brief requires;
- **deletions**: I first deferred the question, then decided that applying a
  file deletes enrolments it no longer contains, with the safety rules in
  [DECISIONS.md](DECISIONS.md#6-deletions);
- publishing the database port for desktop tools, bound to localhost only.

## Where AI helped

- **Writing the code**: the Docker setup, the import core (CSV reader,
  normalisation, validation, the SQL that classifies rows in a temporary
  table), the CLI, the API, the React UI, the MCP server and these documents.
- **Finding cases the brief doesn't spell out**: daylight-saving gaps and
  overlaps, UTF-16 and Windows-1252 files, European `;` delimiters, curly
  apostrophes, invisible characters, CSV formula injection in `rejects.csv`,
  a double-clicked Apply, a file edited between preview and apply.
- **Testing**: 224 backend tests and the frontend unit tests, a 200,000-row
  generator and benchmark, and real multi-process tests for concurrency.
- **Checking the tests themselves**: for the important rules (the lock, the
  staleness rule, the daylight-saving fix, the MCP token checks, every
  deletion safety rule), the code was deliberately broken to confirm a test
  fails, then restored.
- **Flagging instructions instead of following them silently**: where the
  brief or starter files contained instructions with no clear purpose, they
  were raised with me to decide (see the schema section of DECISIONS.md).

## Where AI output was wrong, and how it was noticed

- I remember the one issue I experienced before where there's an issue on not
  updating the data after the import and the causes is the date where the validation
  is only checking if the one on the database is latest and the one from the import 
  is older by date. I confirm it to the AI to check for any possibilities on the
  current workflow and it's not checking the data should not be from the future. I
  ask claude to fix this as well.

### The main example: daylight-saving overlap

On the first Sunday of April, New Zealand clocks go back from 03:00 to
02:00, so a local time such as `02:30` happens twice. I decided that such
times mean the **first** occurrence (NZDT, +13:00). PHP on its own picks the
second (NZST, +12:00), so it needed correcting.

The AI's first fix moved the parsed time back with `->modify('-1 hour')`.
That looks right but isn't: `modify` does its arithmetic on the **wall
clock** in that time zone, not on absolute time, so it doesn't reliably
land on the earlier of the two moments that read "02:30".

**How it was noticed**: the unit tests for overlap times, which assert the
exact UTC result, failed. The fix subtracts
3,600 seconds from the Unix timestamp (absolute time) and checks that the
result still shows the same wall-clock reading. To confirm the tests
protect this, the wrong version was put back once: 3 tests failed.
([`LocalDateTimeParser`](backend/app/Import/Validation/LocalDateTimeParser.php),
[`LocalDateTimeParserTest`](backend/tests/Unit/Import/LocalDateTimeParserTest.php))

### Other mistakes caught along the way

- **A bad search-and-replace** made the CLI's usage helper call itself,
  recursing until PHP ran out of memory (exit 255). Caught by the CLI
  argument tests.
- **A related time zone trap**: PHP silently moves a time in the September
  gap (a time that doesn't exist) an hour forward, so a naive parser
  accepts it. This came up while writing the parser's tests; such times are
  now detected and rejected as `bad_date`, with a test.
- **A test asserting a guess**: the 200,000-row scale test first expected
  about 6,000 validation failures (the generator's intended rate) instead of
  the exact 5,970. It failed, and was fixed to the exact, deterministic
  numbers.
- **A misleading message**: the first stderr note for deletions said
  "1 enrolment … would be deleted" when it would be kept. Noticed by
  running the command and reading the output, not by a test.
- **A wrong assumption in new tests**: the first deletion tests expected a
  one-row file to delete everything else, but the "keep what is newer than
  the file" rule kept 18 enrolments. Here the code was right and the tests
  were wrong; the tests were changed to use a re-dated row, as a real fresh
  export would have.
- **Silent tooling failures**: a peak-memory reporter printed nothing under
  PHP's built-in web server (no `STDERR` constant there), and a database
  cleanup command failed silently in the container. Both were noticed
  because the numbers that should have appeared didn't, and an import
  reported "unchanged" where "create" was expected.

## How I checked the work

- Every step ended with the full test suite, code style (Pint, oxlint,
  TypeScript strict) and a manual run of the real commands.
- The git history is in small commits per piece of work, so each change can
  be reviewed on its own.
- I am responsible for all of the code and can explain any of it; the
  comments in each file were written for exactly that.
