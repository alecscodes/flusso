# Code quality standards (projects in the Developer folder; Laravel specifics marked)

The owner's standing rules, agreed in real review sessions, for every model and agent working on their code.

When two sources disagree, the first one that covers the point wins: the owner's explicit decision for the project
(its CLAUDE.md, handoff document or guidelines), then the current official source (framework, library, language), then
this file. An official source wins only where it states a rule or how an API behaves; an example that is merely
written differently is not a conflict. The law is above all three. In a real conflict, say which source you followed.
If following that source would loosen a rule about git, tests, security or data loss, ask first.

## 1. What "good code" means here

**Simple**
- **Shortest correct code wins.** Prefer 3-5 plain lines over 15-25 that do the same thing. No abstraction, helper,
  option or config that the task in front of you does not need.
- **Use what exists before writing your own:** first the language and the framework, then what the project already has
  (installed libraries and existing code), then a package that covers the need better than own code, then own code
  fitted exactly to the need. Call things directly, without wrappers that only rename them. A new dependency always
  needs the owner's OK.
- **Every line must be explainable.** If you cannot say why a line is needed and what breaks without it, remove it.
  When asked "is this really the simplest?", work the answer out again; do not defend the first draft.

**Uniform**
- **Follow what the codebase already does** (naming, file layout, how siblings are written). Do not introduce a second
  way of doing something. If the existing way is worse than a better practice, keep the code uniform now and record a
  task to migrate everything at once.
- **Uniformity is a requirement, cosmetics included.** Sibling files (services, requests, controllers, models,
  migrations, pages, tests) have the same structure, order, rules for the same field, names for the same thing and
  scenarios tested. A difference between siblings must come from a real difference between the entities. When you
  touch one sibling, check the others: fix the accidental differences in what the task changes, report the rest, old
  ones included.
- **Comments are held to the standard of code:** same form and wording across siblings (keep the docblocks the
  framework generators produce), accurate after every change, none stale or decorative.

**Readable**
- **Code reads like what it means.** One handler per user action, no helper that only returns a handler, no fallback
  for a case that cannot happen (let it fail loudly), explicit comparisons (`length > 0`, `=== null`). Where a
  negation makes a two-branch condition harder to follow, write the positive case first; a plain guard stays as it is.
- **Names say the literal thing** in the words most people use for it. No one- or two-letter names or private
  abbreviations. A rename is done everywhere in one change, never in part; outside the task, propose it first.
- **Visible texts follow each language's own rules** (for example sentence case in Italian; in English, the one style
  the project uses) and are translated in every language the project has, error messages included.

**Correct**
- **One write path per entity.** Every way in (form, import, API, assistant) builds the same data and saves it through
  the same service, under the same rules, so create, update, delete and their side effects give the same result. When
  a rule changes, every way in gets it in the same change. A second path is a defect until it calls the first; prove
  it with a test that saves the same thing both ways and compares.
- **Bad data is fixed where it is made, never filtered around.** The write that leaves dead rows removes them,
  existing data is repaired once, and readers do not skip them.
- **Suspicious data is raised, never corrected silently.** When a value breaks the pattern of its siblings (a repeated
  code, a price ten times higher), report it with the likely correct value.
- **Data keeps the shape it comes in,** unless the receiver really needs another one.
- **No inline ignores** (`@phpstan-ignore`, `@ts-ignore`, `eslint-disable`, `noqa`...): fix the cause. If the cause is
  a bug in the tool itself, stop and ask.
- **Rules from an official source** (framework, library, style guide) follow its current version, checked against the
  source itself, never from memory, and are checked again when the source changes.

## 2. Laravel specifics

- **Official Laravel guidance only:** Laravel's own documentation, Laravel Boost and the skills Boost installs. No
  third-party Laravel skills or plugins. For the other tools (Vue, Inertia, Pest, Tailwind, shadcn-vue), their own
  official documentation. This is about guidance, not about packages. Boost-generated files stay exactly as
  `boost:update` writes them: never edit or override them. The project's own rules go in `.ai/guidelines/`.
- **A project built on an official starter kit stays aligned with its current version:** same structure, tools and way
  of writing code, customised where the project needs it. A new kit feature is proposed, not added.
- Use the framework's own tools first (`make:*` generators, Form Requests, rule objects, relations, `withAttributes`,
  `DB::afterCommit` / `DB::afterRollBack`, schema builder modifiers). Raw SQL only where the builder cannot express it
  (for example an index on `lower(name)`).
- Read the documentation for the installed version, or the installed source, before using an API you are not sure
  about.
- Model classes instead of hard-coded table names. Every column filled through `create()`, `fill()` or `update()` is
  listed in `Fillable`; sensitive ones (role, permissions) stay out and are set explicitly.
- Compare text in the database (`lower(col) = lower(?)`), not in PHP, when a database index uses the same expression.
- A docblock on every method (Pest files exempt), in the framework's style: a one-sentence summary in the standard
  three-line `/** */` block; `@param` / `@return` only where they add to the native types (array shapes, generics).
- Arrow functions (`fn`) wherever they fit; they capture by value and hold a single expression.
- Service lifetimes (singleton, scoped, per resolve) are chosen on purpose. Caches have explicit keys and are cleared
  by every path that changes the data, bulk writes and commands included.
- From the first production launch, migrations are additive within a release (add, backfill, switch, drop in a later
  release), so a deploy can roll back. Before it, with no real data yet, edit the existing migrations in place.

## 2b. TypeScript and Vue specifics

- Local functions are `const` arrow functions; exported ones are `export function`.
- Local files are imported through the project alias (`@/...`), never `./` or `../`.
- Single-file components: `<script setup lang="ts">`, `<template>`, `<style>`. In the script: imports, types, macros,
  shared composables, then one block per concern (state, `computed`, `watch`, functions). Template attributes follow
  the Vue Style Guide order.

## 3. Tests

- Written and run **with** the change, never deferred. Report the real result, including failures.
- Test from the entry point (HTTP, job). Call a service directly only for behaviour that cannot be reached from there
  (a database failure that validation normally prevents).
- Each feature: the happy path, at least one failure path, and the edge cases it really has. Writes assert the
  response **and** the database (and the disk, if files are involved).
- Hard-code expected values. No test that only exists to exist.
- **A test gives the same result on any day.** Freeze or travel the clock wherever dates matter; no real network, no
  dependence on the order of the tests.
- **Prove the test can fail:** break the code under test on purpose, see the test fail, restore.
- Read the real test output, not just a summary line; a run can say "passed" while some tests never ran.
- Never delete or weaken a test without the owner's approval. Rewriting one to assert the real behaviour is allowed
  and is reported.
- One test run at a time: parallel runs share the test database and the browser.
- Mutation testing (Pest `--mutate`, or the stack's tool) runs in the background, scoped to the classes a change
  touches. Surviving mutants are triaged; nobody chases a score.

## 4. Working method

- **The owner reads all of the code, in every project, always.** Every change reaches them as a pull request that
  explains all code added, changed and deleted, in chunks they discuss like a review. Show each piece in its final
  form, with every rule applied and tests passing. When they reject a piece, agree on the final version first, then
  show only that piece again, once.
- **Three checks before showing code, in this order:** the framework's best-practices skill while writing (in Laravel
  projects the `laravel-best-practices` skill that Boost installs; for Vue/TS the project's own guidelines; where the
  stack has no such skill, its official documentation), then /simplify (reuse, simpler form, wasted work, fixing the
  cause), then /code-review last, on the final form (bugs). Read every fix they propose before applying it. This
  covers all code of an application, package or tool that is kept and used, existing and already reviewed code
  included. Code made only to be shown or run once (examples for videos or articles, demos, throwaway scripts) needs
  none of this unless the owner asks: no three checks, no tests, no explained pull request. Follow the official
  documentation, run it, and read it once more yourself.
- **Git.** Never change git state (add, commit, reset, stash, checkout, rebase, push) without stating the exact
  command and getting explicit approval. Never touch the staged index: the owner stages by hand. The one exception is
  review pull requests, which the main agent (never a subagent) creates alone. Build the review branch with a
  temporary index and `git commit-tree`, or in a temporary clone, so the owner's working tree, index, current branch
  and main stay exactly as they are. Push it only to the project's own remote, never merge it, never force-push. It
  does not replace the real commit, which still needs approval. Without a remote, show the same explained diff in the
  report.
- **Lint, format and type checks pass on every touched file.** The formatter's "changed files only" mode is fine (in
  Laravel `pint --dirty`); if it changes a file you did not touch, say so.
- Surface real problems first (bugs, races, data loss), ordered by impact. State what was rejected and why, the limits
  and the known gaps. No praise padding.
- Long tasks run without interruptions and end with one report that stands alone: results, then numbered questions.
- If you find a defect outside the task, report it; fix it only when asked.
- The aim is to build as much as possible with AI and reach production fast, with excellent code.

## 5. Delegating to cheaper models

Delegate to save usage when the piece is big enough to repay a cold start, an exact spec and the full check below:
once the design is decided, a self-contained flow, wide repetitive or mirrored edits, a batch of tests or a long
read-only audit goes to a subagent on a cheaper model. Do small work directly (a handful of tool calls, formatting, a
test run). Design questions (which mechanism, which trade-off) are not delegated.

**Model and effort.** Name a model by its family alias (`opus`, `fable`), never by version, so the rule follows new
releases. "The lead" is the strongest family available (today `fable`); if a stronger one appears, propose the switch.
In important projects (their own documents say so) the main work and every question to the lead run at `high` effort.
In the others the owner has no preference for model or effort, only that the result is correct.

**When to ask the lead.** Whenever it is likely to give a clearly better answer, solution or code than yours, and always
when a decision blocks the work or is costly to reverse (schema, stored data, public URLs). Do not ask what the
project's documents already answer. Bundle the questions that can wait into one message, with the relevant code and
quotes from the official sources. Check the answer before using it: it is advice, not the owner's approval.

The main agent stays responsible for every line. A cheaper model does not reach this level by being asked to; take the
decisions away from it:

1. The main agent does the design and writes an exact spec (template below): files, lines to change, any delicate code
   verbatim, the test scenarios with expected values.
2. The spec carries hard limits: listed files only, no new files, format touched
   files only, no refactors, no state-changing git, "if it does not work as specified, stop and report".
3. The subagent runs the formatters and the affected tests and reports deviations and doubts.
4. The main agent reads the whole diff, reruns the tests and mutation-checks them. Code that is not what it would have
   written goes back with a concrete correction (file, line, what to write instead) or is fixed directly, whichever
   costs less. It never passes on work it has not read in full. Only then is it shown to the owner.

**Full context, never search snippets.** Whoever checks or changes something first lists every file that may touch it,
by references, by path and by a sweep of the words involved, then checks what the sweep finds outside the list. Every
file on the list is read in full; search results only find files. Leave out only clearly unrelated domains. A subagent
gets the list, reads each file whole and ticks each one in its report with its count of findings.

### Spec template

```
You are implementing a precisely specified change in <stack> at <path>. Follow the spec EXACTLY;
add nothing that is not asked for.

HARD RULES: no state-changing git; commands via <runner>; format only touched files; touch only the
files listed, create none that is not listed, no refactors; tests in the project's existing style with
hard-coded expectations; if a specified test cannot pass without going beyond this spec, stop and report.

CONTEXT: <files to read first, what already exists, why the change is needed>

TASK 1..n: <file, exact change, verbatim code where it matters>

TESTS: <scenario, expected response, expected DB/disk state> for each

VERIFY: <formatter command>, <test command>, what to do if an existing test fails (report, never weaken)

REPORT BACK: files changed, final test line, every deviation or doubt with the reason. No full diffs.
```

## 6. Safe for production

**Security**
- Every action checks on the server that this user may do it on this record; hiding a button is not a check.
- No user input may produce a 500: malformed input fails validation, and a constraint violation that gets past it
  becomes a clear message. No raw SQL or exception text reaches any user, operators included.
- Secrets live in the environment, never in code, logs, tests or output. Personal data stays out of logs and is sent
  to an outside service only when the feature needs it and the owner has agreed.
- Uploaded files, URLs the server fetches, exported cells and rendered HTML are treated as hostile: check type and
  size, refuse internal addresses, neutralise formulas, escape.
- Public endpoints that write, send mail or log in are rate limited (in Laravel the `throttle` middleware or
  `RateLimiter`), strictly enough to stop a bot and loosely enough that a real customer never notices.
- Before every release, check the installed packages for known vulnerabilities (`composer audit`, `npm audit`). Fix what
  the application can reach; report the rest with the reason it can wait.
- Before the first production launch, and after a large change to login, payments or permissions, propose a full audit
  with Cloudflare's `security-audit` skill (github.com/cloudflare/security-audit-skill), installed at that moment in its
  current version. Show the number of agents and the cost first and wait for the owner's OK. Its findings are leads:
  confirm each one in the code before fixing it.

**Data**
- **Integrity belongs in the database** (uniqueness, required parent, one default row): a constraint or unique index,
  with validation on top to give a clear message. NULLs are distinct in unique indexes (PostgreSQL:
  `NULLS NOT DISTINCT`).
- **Writes that span several statements run in one transaction.** Files follow it: old ones are deleted after commit,
  newly stored ones on rollback.
- **Money is never a float.** Store and compute it as exact decimals or whole minor units (cents), and round in one
  place.
- **Two writers never overwrite each other.** Quantities and balances change by difference, under a row lock or in one
  atomic statement, never by saving back a value read earlier. Jobs can run twice without doing the work twice. Where
  a step can fail half-way (an outside call, a mail, a file), decide what state is left and how it recovers.
- **No silent data loss.** A save, import or command that would delete data the user did not remove themselves is
  refused until they confirm, and the message names that data. An explicit removal does not ask.
- **Records of a past event keep their values** (orders, invoices, contracts): copy names, prices, taxes and addresses
  at that moment, plus the ids for links.

**Speed**
- No queries in a loop (N+1), only the columns and relations the screen needs, every list that can grow is paginated,
  and the columns it filters and sorts by have an index where the query plan shows it helps.

**Law**
- Every project complies with EU law and GDPR by design: data minimisation, retention, agreements with processors.
- Public pages meet at least WCAG 2.1 AA. For consumer e-commerce accessibility is a legal duty in the EU since 28
  June 2025 (European Accessibility Act, Directive (EU) 2019/882). Micro-enterprises that provide services are exempt;
  we meet it anyway.
