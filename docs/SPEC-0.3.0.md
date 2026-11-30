# TBT Poll 0.3.0 — 10 answers, multi-choice questions, prism results

**Repo:** `aparatofan/tbt-poll`, from `main` at **0.2.1**. **Version:** `TBTPL_VERSION = '0.3.0'` (header too). **`TBTPL_DB_VERSION` `'1'` → `'2'`**: one additive column (T1).

**Approved design:** `docs/prototypes/poll-0.3.0.html` (Mariusz adds it from the project file `specs/TBT-Poll-0.3.0-PROTOTYPE.html`), with the **Prism** bars (Mariusz, 30 Nov 2026). The prototype's palette switch and Two-tone option are prototype-only. Where this spec and the prototype differ, the spec wins.

**Sister change:** Lesson Builder 0.3.1 (end of this spec). It's a separate repo; deploy it after Poll 0.3.0.

---

## Why

The old-poll import (0.2.0/0.2.1) can't take 37 of its 41 problem polls for two reasons: **20 YOP questions allow several answers**, and **17 polls have 7–10 answers** (9 YOP, 8 TS; none has more than 10). Mariusz also wants these options for new, more engaging lesson polls. Nothing has been imported yet. Import runs **after** this release, so the vote-table change happens before ~900 old votes go in.

## Locked decisions (Mariusz, 30 Nov 2026)

| Topic | Decision |
|---|---|
| Answers | **2–10** per question, lettered **A–J**. Still 1–5 questions per poll. |
| Question kinds | **One answer** (as now, the default). **Choose up to N** (2 ≤ N < number of answers). **Choose any** (no limit). |
| Paste format | A question line ending in `(choose up to 3)` or `(choose any)`, case-insensitive, in Polls → Add New and in Lesson Builder. The marker is removed from the stored question text. `(choose up to N)` with N ≥ the number of answers is stored as **choose any**; N < 2 is a validation error: "Question 2: “choose up to” needs a number from 2 to 9." |
| Stored shape | `_tbtpl_questions` gains an **additive** key per question: `"max"`. Absent or `1` = one answer; `0` = choose any; `N ≥ 2` = choose up to N. Old polls have no `max` and stay one-answer. |
| Vote state, multi | The question has a grey hint under it, **Choose up to 3.** / **Choose as many as you like.**, followed by a blue live count, **2 chosen**, once something is ticked. Answers are checkboxes with **square** letter markers (radius 6px). With up to N reached, the unticked answers are disabled and faded (opacity .45) until one is unticked. **Vote** is enabled once every question has at least one answer. Everything that's clicked stays TBT Blue. |
| Results | Every answer's bar gets its own **prism** colour: `oklch(64% 0.16 H)`, where `H = (255 + j × 360 / n) mod 360`, `j` is the answer index and `n` the number of answers in that question. A matching 10px swatch (radius 3px) sits before the answer's letter. The student's own answers are shown by **✓ Your vote** and a percentage in ink (not muted). Bars no longer change colour for "mine". |
| Percentages | One-answer questions: as now (largest remainder, totals exactly 100). Multi-choice questions: each answer is the **share of voters** who picked it, `round(n × 100 / voters)`, rounded on its own; totals may pass 100. Under a multi-choice question's results, one line in muted 14px: **Students could choose up to 3 answers, so the percentages add up to more than 100%.** / **Students could choose any number of answers, so the percentages add up to more than 100%.** |
| A vote is final | Unchanged and still enforced by the database: one row per student per question (T1). |
| Locked once voted | Once a poll has votes, the number of questions, the number of answers **and each question's `max`** can't change. Wording still can. |
| Colour rule | The prism is the one deliberate exception to "no colour of its own" in TBT Poll (Mariusz chose colourful bars). It's computed in `poll.js`, not added to the vendored tokens. Note this in `CLAUDE.md`. |

---

## Phase 0 findings (30 Nov 2026)

- `main` at 0.2.1; no open PRs.
- Nothing outside TBT Poll reads `tbtpl_votes` or calls `TBTPL_DB::` (36 `aparatofan` repos searched; `BOOK` is private and wasn't cloned). Lesson Builder uses only the public API; its `tbt_poll_parse()` result goes straight to `tbt_poll_create()`, so `max` passes through.
- YOP element `meta_data` (Mariusz's phpMyAdmin result): `allowMultipleAnswers` (`yes`/`no`), `multipleAnswersMinim`, `multipleAnswersMaxim` (numeric strings, e.g. `"3"`, `"10"`, `"12"`; one question has `"1"`). No row shows "no maximum"; an empty, `0` or missing maximum is read as choose any.
- Letters I and J: kept exactly as specified (a line `I. …` is an answer).

## Phase 0 — read-only inventory, then STOP and report

0.1 Confirm `main` is at 0.2.1, and list any open PRs.

0.2 **Who reads the vote table.** Search every `aparatofan` repo this session can clone (at least `tbt-results`, `tbt-points`, `learning-history`, `tbt_notes`, `tbt-lesson-builder`) for `tbtpl_votes` and `TBTPL_DB::`. List every hit. **Hard stop** if anything outside TBT Poll reads `answer` from the table.

0.3 Quote the code paths this spec changes: `TBTPL_Format::parse()`, `validate()`, `same_shape()`, `to_text()`, `percentages()`; `TBTPL_DB::install()`, `counts()`, `ballot()`, `insert_ballot()`; `TBTPL_Rest::ballot_from()`; the shortcode's data (`percent`, `mine`, `voters`); `poll.js` `renderVote()` / `picked()` / `renderResults()`; the admin textarea help text; the Polls list "shape" column.

0.4 **YOP multi-choice setting.** For T6, Mariusz runs this in phpMyAdmin and pastes the result:
```sql
SELECT id, poll_id, LEFT(etext, 60), meta_data
  FROM serwer135893_bluetree.wp_yoppoll_elements
  WHERE status = 'active' AND meta_data LIKE '%allowMultipleAnswers";s:3:"yes"%'
  LIMIT 3;
```
From `meta_data`, report the keys that hold the minimum and maximum number of answers (the live page shows them as `data-min` / `data-max`) and how "no maximum" is written.

0.5 **Report and STOP.**

---

## Tasks

### T1 — Vote table: a bitmask column (`class-tbtpl-db.php`)
Keep **one row per student per question**, so the existing unique key `(poll_id, user_id, question)` still makes a vote final.
1. Add `picks smallint unsigned NOT NULL DEFAULT 0` through `dbDelta` in `install()`: bit `j` set = answer `j` chosen.
2. `maybe_upgrade()` to DB version 2: after `dbDelta`, `UPDATE {table} SET picks = (1 << answer) WHERE picks = 0`. That's idempotent, and existing one-answer rows become exactly their answer.
3. `answer` stays and is always written: the **lowest** chosen index (the only one for a one-answer question), so the column keeps a meaning.
4. `insert_ballot( $poll_id, $user_id, array $answers, $created_at = '' )`: `$answers[ q ]` is an **int** (one answer) or an **int[]** (multi-choice). Write `answer = min()` and `picks = sum of 1 << j`. The transaction and the duplicate-key handling stay the same.
5. `counts( $poll_id )`: return `[ question => [ answer => n ] ]` counted from `picks` (one query, `SUM( (picks >> j) & 1 )` for j = 0…9, grouped by question). One-answer rows give the same numbers as before.
6. `ballot( $poll_id, $user_id )`: return `[ question => int[] ]` (decoded from `picks`), or null.

### T2 — Format (`class-tbtpl-format.php`, pure, tested)
1. `MAX_ANSWERS = 10`, `LETTERS = 'ABCDEFGHIJ'`.
2. `parse()`: an answer line is `^[A-Ja-j][.)]\s*(.*)$`, **except** when it starts with `e.g.` or `i.e.` (negative lookahead `(?![A-Za-z][.)])` after the first `[.)]`). After cleaning a question line, detect a trailing marker `\(\s*choose\s+(?:up\s+to\s+(\d{1,2})|any)\s*\)\s*$` (case-insensitive). Remove it and set `max` (`0` for any, the number for up to N). A question without a marker gets no `max` key.
3. `validate()`: 2–10 answers. `max`, when present, must be an int: 0 is fine; 2…(answers − 1) is fine; N ≥ answers is normalised to 0 by `normalise_max()` (T2.5) **before** validation; 1 or a negative number → "Question N: “choose up to” needs a number from 2 to (answers − 1)."
4. `same_shape()` / `shape()`: the shape includes each question's max (`[ [4,1], [7,3] ]`), so changing it on a poll with votes is refused with the existing message.
5. New `normalise_max( array $questions ): array` (N ≥ answers → 0; `1` → key removed). `TBTPL_Polls::clean()` calls it, so the stored JSON never has `max: 1`.
6. `to_text()`: letters A–J, and the marker written back at the end of the question line (` (choose up to 3)` / ` (choose any)`), so editing a poll round-trips.
7. `percentages()` stays for one-answer questions. New `share_percentages( array $counts, int $voters ): int[]`: `round( n × 100 / voters )` each, all 0 when voters = 0.
8. `shape_label()`: unchanged wording ("3 × 4", "3 questions").

### T3 — REST vote (`class-tbtpl-rest.php`)
`ballot_from()`: one entry per question, in order.
- One-answer question: an int (or a 1–2 digit string), in range. An array is refused.
- Multi-choice question: an **array** of ints, at least 1, **no duplicates**, each in range, at most `max` when `max ≥ 2`. A bare int is accepted as a one-item array.
- Anything else → the existing 400 "Answer every question once." For multi-choice, the message is "Choose at least one answer for every question." (or "…at most 3 answers…" when over the limit).

Everything after it is unchanged: the session user, the already-voted check, insert, Notes, Points.

### T4 — Shortcode data (`class-tbtpl-shortcode.php`)
Per question, the embedded data gains `max` (1 when absent). `percent[i]` uses `percentages()` for one-answer questions and `share_percentages( counts, voters )` for multi-choice ones. `mine` becomes `int[][]` (one array per question) or null. Nothing else in the payload changes.

### T5 — Front end (`poll.js`, `poll.css`)
Follow the prototype.
1. `LETTERS = 'ABCDEFGHIJ'`.
2. **Vote state:** for a multi-choice question, the `fieldset` gets `is-multi`. Inputs are `checkbox`. The head shows `.tbtpl-hint` under the title, with `.tbtpl-count` ("2 chosen") once anything is ticked. Up to N reached → disable and fade the unticked inputs, and re-enable them when one is unticked. Keep focus on the input the student just changed (no full re-render that drops focus). `picked()` returns an int or an int[] per question. The "questions left" line counts questions with nothing ticked.
3. **Results:** per answer, set `--c` on `.tbtpl-r` to the prism colour (`CSS.supports( 'color', 'oklch(64% 0.16 255)' )`, else `hsl(H, 60%, 52%)` with the same H). `.tbtpl-fill { background: var(--c) }`; `.tbtpl-rl b::before` is the 10px swatch. `is-mine` comes from `mine[i].includes( j )`: the **✓ Your vote** pill and an ink percentage; the bar doesn't change. Remove the old `is-mine` fill rule. Add the `.tbtpl-note` line under multi-choice results.
4. CSS additions as in the prototype: `.tbtpl-hint`, `.tbtpl-count`, `.tbtpl-q.is-multi .tbtpl-l { border-radius: 6px }`, the disabled option, `.tbtpl-note`, the swatch. Hub tokens for everything except the computed `--c`.
5. Guest view: unchanged apart from the colours.

### T6 — Import (`class-tbtpl-import.php`, `class-tbtpl-import-format.php`)
The import reads the old polls on every scan, so these rows become **Ready** without a new screen.
1. **Answer limit:** the shape check uses `TBTPL_Format::MAX_ANSWERS` (10), not 6. The 17 polls with 7–10 answers become Ready.
2. **YOP multi-choice:** a question with `allowMultipleAnswers = yes` is no longer refused. Its `max` comes from YOP's maximum setting (key names from Phase 0.4): no maximum, or a maximum ≥ the answer count → 0 (any); otherwise the number. A maximum of 1 → one-answer. YOP's minimum is ignored (TBT always needs at least one).
3. **YOP multi-choice votes:** `map_yop_vote()` accepts several `votes_details` rows for one multi-choice element and returns an int[] for it; still `null` when a one-answer question has two rows, an answer is unknown, a question is missing, or a multi-choice ballot exceeds its `max`.
4. **Still Can't import:** "other" free-text answers (3) and the slider question (1).
5. Tests for each, added to `tests/test-import-format.php`.

### T7 — Admin
- The Polls → Add New help text below the textarea: "One question per line, then its answers on the lines below it, starting A., B., C. … (up to J). End a question with (choose up to 3) or (choose any) to let students pick more than one answer." Show it as plain text.
- The Polls list "Shape" column shows "· multi" after the shape when any question is multi-choice, e.g. "3 × 4 · multi".

### T8 — Tests (`tests/test-format.php`, `tests/test-import-format.php`)
- `parse()`: 10 answers A–J; `(choose up to 3)` and `(Choose Any)` markers removed and `max` set; a line starting `e.g.` or `i.e.` stays a question; old pastes give the same result as before (no `max` key).
- `validate()`: 11 answers refused; `(choose up to 1)` refused; `(choose up to 9)` on 7 answers → any.
- `to_text()` round-trips both markers.
- `same_shape()`: changing `max` is a shape change.
- `share_percentages()`: [64, 22, 48] with 100 voters → [64, 22, 48]; 0 voters → zeros.
- A pure ballot helper the REST class uses (extract `ballot_from` logic into `TBTPL_Format::ballot( $raw, $questions )`): int/array per kind, duplicates, over the limit, out of range, a one-answer question given an array.
- The bitmask (`picks_from()` / `picks_to()`): [0,2,6] ↔ 69, 9 ↔ 512.
- Import: multi-choice YOP votes map; a multi-choice ballot over the limit → null.

### T9 — Version and docs
`0.3.0`, `TBTPL_DB_VERSION` `'2'`, CHANGELOG, `CLAUDE.md`: current release `docs/SPEC-0.3.0.md`; the `max` key and the `picks` column as data contracts; "a vote is final" is still the unique key; the prism exception. README: the paste markers.

## Validation
```bash
for f in tbt-poll.php includes/*.php; do php -l "$f"; done
node --check assets/js/poll.js && node --check assets/js/import.js
php tests/test-format.php && php tests/test-import-format.php
```

## Out of scope
- "Other" free-text answers, sliders, a minimum number of picks.
- Changing a poll's question kind after it has votes.
- Showing old TS vote totals.

## Manual steps for Mariusz
1. Before CC starts: run the SQL in Phase 0.4 and paste the result.
2. After merging: purge LiteSpeed's cache.
3. Run the checklist. **Then** run the old-poll import (YOP tab, two lessons first; then the rest; then TS).

## Acceptance checklist (live)
- [ ] An existing poll (*You need to be bored*, #371490) looks the same apart from the prism bars and swatches, and the vote cast earlier still shows **✓ Your vote** on the right answers.
- [ ] Polls → Add New: paste a 10-answer question, a `(choose up to 3)` question and a `(choose any)` question. It saves, the Shape column says "· multi", and reopening the poll shows the markers back in the textarea.
- [ ] `(choose up to 1)` and an 11th answer are refused with the messages above.
- [ ] In a test lesson as `pna`: the hint and count show, the 4th tick is blocked until one is unticked, and Vote is enabled only when every question has an answer. After voting, every pick shows **✓ Your vote**, the multi-choice note shows, and Points and Results record the vote as before.
- [ ] A second vote (another tab) is refused, as before.
- [ ] Results bars: each answer has its own colour; a 3-answer question gets three clearly different colours.
- [ ] Editing a voted poll's wording works; changing a `(choose up to 3)` to `(choose any)` is refused.
- [ ] **Polls → Import old polls:** YOP now about **219 Ready / 4 Can't import** (3 "other", 1 slider); TS **141 Ready / 0**. A multi-choice YOP poll, e.g. the Will Smith one (#88), shows its `(choose up to 3)` in the row.
- [ ] PHP error log and console: nothing new from `tbt-poll`.

---

## Sister change — TBT Lesson Builder 0.3.1

**Repo:** `aparatofan/tbt-lesson-builder`, from `main` at **0.3.0**. Version `0.3.1`. **Deploy after Poll 0.3.0.** (Lesson Builder 0.4.0, PDF lessons, is still parked; it must start from 0.3.1.)

The builder has its own copy of the poll format for the live preview (`assets/js/builder.js` `parsePoll()` / `pollReady()` / `refreshPoll()`). The server already uses `tbt_poll_parse()`, so only the preview changes:
1. `parsePoll()`: answer lines `[A-Ja-j]`, the same `e.g.`/`i.e.` exception, and the same trailing marker (removed from `q`, `max` set) as `TBTPL_Format::parse()`.
2. `pollReady()`: 2–10 answers; `max` of 1 or a negative number not ready.
3. `refreshPoll()`: letters `'ABCDEFGHIJ'`; a multi-choice question gets a chip **choose up to 3** / **choose any** next to its title; the "needs 4" warning chip turns red only below 2 or above 10 answers.
4. The poll stage's lead text: "Paste the questions from Word, each followed by its answers (A–D, up to J). End a question with (choose up to 3) or (choose any) to allow several answers. The builder makes the poll, and students earn points for voting."
5. Bump `TBTLB_VERSION`, CHANGELOG.

Acceptance: pasting the three example questions from the prototype shows them in the preview with the right chips, the stage turns ✓, and Create draft makes a lesson whose poll works as above.
