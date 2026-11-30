# TBT Poll 0.2.0 — Import old polls (TS Poll and YOP Poll)

**Repo:** `aparatofan/tbt-poll`, from `main` at **0.1.0**. **Version:** `TBTPL_VERSION = '0.2.0'` (plugin header too). **`TBTPL_DB_VERSION` stays `'1'`**: no schema change.

**This spec replaces the TS-only 0.2.0 spec of 20 Nov 2026**, which was never built. Every TS decision from it is kept; YOP Poll is added to the same tool.

**New files:**
- `includes/class-tbtpl-import.php` (scan, readers, import, undo, safety net), required from `tbt-poll.php` and booted in the `plugins_loaded` block like its siblings
- `includes/class-tbtpl-import-format.php` (pure helpers, no WordPress, tested)
- `assets/js/import.js`, `assets/css/import.css` (plain wp-admin styling)
- `tests/test-import-format.php`

**Changed:** `tbt-poll.php` (version, require, boot), `includes/class-tbtpl-db.php` (optional `$created_at` on `insert_ballot()`), `CHANGELOG.md`, `CLAUDE.md`, and this spec as `docs/SPEC-0.2.0.md`.

**New meta keys** (additive, fixed contracts from now on), all on a `tbt_poll`:
- `_tbtpl_legacy_source`: `ts:N` or `yop:N`
- `_tbtpl_legacy_counts`: TS only, JSON `{"total":T,"answers":[n0,n1,…]}`, kept for the record, not shown
- `_tbtpl_legacy_vote_max`: YOP only, the highest `{prefix}tbtpl_votes.id` written by the import for this poll (Undo uses it to tell imported votes from new ones)

**New option:** `tbtpl_legacy_import_log` (autoload off).

---

## Why

Two old poll plugins still run in TBT lessons. Both look nothing like TBT, and neither reports to Results or Points.

| | TS Poll (Total-Soft, folder `TS-Poll`, "Poll 8.0.1") | YOP Poll Pro 6.5.32 |
|---|---|---|
| Shortcode | `[Total_Soft_Poll id="N"]` | `[yop_poll id="N"]` |
| Lessons (live scan, 30 Nov 2026) | **133**: 124 published posts, 5 draft, 1 pending, 1 published page, 2 draft pages | **231**: 225 published posts, 5 drafts, 1 published page (*Dlaczego raporty są ważne*) |
| Polls in use | **141** (147 shortcodes: some lessons have several) | **223** of 240 (7 used by more than one lesson; no lesson has two) |
| Votes | anonymous | logged-in only (`data-access="wordpress"`), so every vote has a user |

One lesson uses both. (The 20 Nov spec said 28 TS lessons; the 30 Nov scan of post content found 133. Phase 0 settles the real number.)

A sample of 28 YOP polls rendered live: 19 have 3 questions, 7 have 1, 1 has 2, and 1 has 5. Every question is a text question. Answers run from 3 to **7**. 3 of 71 questions allow **several answers**. Most question titles start with a number (`1. Do you think…`) and most answers with a letter (`A. Mostly positive…`), which TBT Poll draws itself.

0.2.0 adds a one-off admin tool that finds every old poll in use, copies each one into a `tbt_poll`, swaps the shortcode in every lesson that uses it, brings the YOP votes across, and can be undone. Afterwards Mariusz deletes both plugins.

## Locked decisions (Mariusz, 20 and 30 Nov 2026)

| Topic | Decision |
|---|---|
| Where | **Polls → Import old polls** (administrators only), inside TBT Poll. One screen for both sources. |
| One to one | One old poll → one `tbt_poll`. Lessons sharing an old poll all get the same new poll. A lesson with several old polls keeps them as separate polls; nothing is merged. |
| Title | The title of the lesson that uses it. If several do, the one **without** `darmowa-lekcja` in its slug, else the lowest post ID. (YOP's own names, like "Crazy Busy 2" or "… clone", are not used.) |
| Shape | **TS:** one question with its answers in TS order. **YOP:** every question in YOP order (`sorder`), each with its answers in order. TBT Poll's limits apply (`TBTPL_Format::validate()`): 1–5 questions, 2–6 answers each. |
| Numbering | Leading numbers on questions (`1.` `1)` `Q1.`) and letters on answers (`A.` `a)` `A)`, A–H) are removed, since TBT Poll draws its own. A letter with no `.` or `)` after it is text (`A fast` stays). |
| Old votes, TS | **Start at zero.** TS votes can't be linked to students. Totals go into `_tbtpl_legacy_counts`, not shown. |
| Old votes, YOP | **Kept.** Each logged-in student's YOP vote becomes their TBT Poll ballot, with the YOP vote time. Those students see the results straight away and can't vote again. Imported votes are **not** reported to Notes and earn **no points**, so they don't appear in Results. |
| Multi-answer | A YOP poll with any question that allows several answers is **Can't import**. Mariusz rebuilds it by hand. |
| Domain colour | From the lesson's top-level category (T4), editable per row before import. |
| Never changed | Anything flagged **Can't import**. Those lessons keep the old shortcode until Mariusz fixes them by hand. Widgets are reported, never changed. |
| Divi Library | **Report only.** The 6 library items with an old poll are section templates, not global modules: no lesson references them (checked 30 Nov 2026). 16765 *PD S opinion* (TS 94), 26079 *PD S vote* (TS 192), 26902 *PD S poll*, 31760 *GI POLL full section*, 242098 *PD Poll - new section* (all YOP 5), 242419 *TEMP - What makes you happy at work* (YOP 73). They're listed under the table as "Library templates (not changed)", so they don't count as lessons left. |
| Active rows only | YOP keeps every deleted question and answer (status `deleted`, `sorder` 0) next to the live ones (status `active`, `sorder` 1, 2, 3…). Poll 200 has 10 deleted questions and 3 active ones. Only `active` elements, subelements and votes are read. |
| Saving lessons | Like Flashcards' glossary import: `$wpdb->update()` on `post_content`, then `clean_post_cache()`. No revision, `post_modified` unchanged, no `save_post` side effects. The log holds the exact old and new text for Undo. |
| Safety net | When TS Poll or YOP Poll is inactive, TBT Poll registers its shortcode tags as empty shortcodes, so a missed lesson shows nothing instead of raw `[yop_poll id="12"]`. |

## Phase 0 findings (Mariusz's phpMyAdmin results, 30 Nov 2026)

**Database:** prefix `wp_`. `timezone_string` = `Europe/Warsaw`, `gmt_offset` empty. MySQL `NOW()` is local time (22:12 when UTC was 21:12).

**Posts with an old shortcode:** 349 `post`/publish, 9 draft, 1 pending; `page` 2 publish, 2 draft; `et_pb_layout` 6 (templates, report only). `_et_pb_old_content` with a poll: **0**. Widgets with a poll: **none**. Shortcode forms in use (all 363 posts and pages read): only `[yop_poll id="N"]` and `[Total_Soft_Poll id="N"]`, no other attributes. Divi 4 shortcode content, no Divi 5 blocks.

**YOP Poll Pro 6.5.32**, tables `wp_yoppoll_*`:
- `polls`: `id`, `name`, `status` (`published`), `meta_data` = PHP-serialized style and options (`maybe_unserialize()`).
- `elements` (questions): `id`, `poll_id`, `etype`, `status` (`active` / `deleted`), `sorder`, `etext`, `meta_data` (PHP-serialized, 14 keys incl. `isRequired`, `allowOtherAnswers`, …). `etype` values in use: **`text-question`**, **`question-text-slider`**. Question texts carry numbers (`1. How do you…`; some old ones `2: …`).
- `subelements` (answers): `id`, `poll_id`, `element_id`, `stype`, `status`, `sorder`, `stext`, `total_submits`. Among **active** rows, every answer is `stype` **`text`** (1 500 under `text-question`, 5 under `question-text-slider`); `answer` occurs only in deleted rows. Answer texts carry letters (`A. Grab my phone immediately`).
- `votes`: one row per ballot, with `poll_id`, `user_id`, `user_type` (`wordpress` / `anonymous`), `status`, `added_date` and a PHP-serialized `vote_data` (`a:3:{s:8:"elements";…}`). Counts: **1 058 active `wordpress` votes, of which 121 have `user_id` 0**; 21 active anonymous; 12 deleted. Some users voted many times in one poll (user 45: up to 19 votes; user 652: 18), probably testing.
- `votes_details`: one row per answered question: `id`, `vote_id`, `poll_id`, `element_id`, `answer_id`, `answer_value`, `vote_status`. **Use this, joined to `votes`, to map ballots**, rather than unserializing `vote_data`. **All 937** active votes with a user have details rows (`without_details` = 0).
- Columns used by the import, all confirmed by queries that ran: `elements(id, poll_id, etext, etype, status, sorder, meta_data)`, `subelements(id, poll_id, element_id, stext, stype, status, sorder)`, `votes(id, poll_id, user_id, user_type, status, added_date)`, `votes_details(vote_id, element_id, answer_id)`. Full `polls` columns: `id, name, template, template_base, skin_base, author, stype, status, meta_data, total_submits, total_submited_answers, added_date, modified_date`.
- Questions 2 and 3 of poll 200 have `isRequired = no`, so some ballots will lack an answer. Such ballots are skipped (T5) and counted.

**TS Poll** (one question per poll), tables `wp_totalsoft_poll_*`:
- `manager`: `id` (= the shortcode ID), `TotalSoftPoll_Question`, `TotalSoftPoll_Theme`, `TotalSoftPoll_Ans_C` (answer count).
- `answers`: `id`, `Question_ID` (→ `manager.id`), `TotalSoftPoll_Ans` (text, HTML entities such as `&#039;`), `TotalSoftPoll_Ans_Im`, `TotalSoftPoll_Ans_Vd`, `TotalSoftPoll_Ans_Cl` (colour), `_01`…`_05`. Order by `id`.
- `quest_im`: `Question_ID`, `TotalSoftPoll_Q_Im`, `TotalSoftPoll_Q_Vd` (question image/video; ignored, text only).
- `results`: `Poll_ID`, `Poll_A_ID` (→ `answers.id`), `Poll_A_Votes`: the source for `_tbtpl_legacy_counts`.
- The other `wp_totalsoft_*` tables are themes and settings; not read.

- TS columns (confirmed): `manager(id, TotalSoftPoll_Question, TotalSoftPoll_Theme, TotalSoftPoll_Ans_C)`, `answers(id, Question_ID varchar, TotalSoftPoll_Ans, _Im, _Vd, _Cl, _01…_05)`, `results(id, Poll_ID, Poll_A_ID, Poll_A_Votes)`. Note `answers.Question_ID` is a **varchar**: compare as a string or cast.

**Hard stops:** none. Both plugins store answers as plain text, every YOP ballot maps through `votes_details`, and Divi content is classic shortcode text. **Phase 0 is answered:** CC only checks 0.5 against the code (already reported) and goes straight to the tasks.

---

## Phase 0 — read-only inventory, then STOP and report

**Answered on 30 Nov 2026: see Phase 0 findings above.** Kept for reference only.

**0.1b Columns.** phpMyAdmin cut off `SHOW CREATE TABLE`, so Mariusz runs:
```sql
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('wp_yoppoll_elements','wp_yoppoll_subelements','wp_yoppoll_votes','wp_yoppoll_votes_details',
                     'wp_totalsoft_poll_manager','wp_totalsoft_poll_answers','wp_totalsoft_poll_results')
  ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT e.etype, s.stype, COUNT(*) FROM wp_yoppoll_subelements s
  JOIN wp_yoppoll_elements e ON e.id = s.element_id
  WHERE s.status = 'active' AND e.status = 'active' GROUP BY e.etype, s.stype;
SELECT COUNT(*) AS votes, SUM(d.vote_id IS NULL) AS without_details FROM wp_yoppoll_votes v
  LEFT JOIN (SELECT DISTINCT vote_id FROM wp_yoppoll_votes_details) d ON d.vote_id = v.id
  WHERE v.status = 'active' AND v.user_id > 0;
```
If `without_details` isn't 0, report it: those ballots then need `vote_data` instead.

The original Phase 0 queries follow for reference. CC can't see the live database. Mariusz runs these read-only queries in phpMyAdmin (database `serwer135893_bluetree`) and pastes the output. Adjust the `wp_` prefix if 0.1 shows another.

**0.1 Tables.**
```sql
SHOW TABLES LIKE '%totalsoft%';
SHOW TABLES LIKE '%yop%';
```
Then `SHOW CREATE TABLE` for each table listed.

**0.2 TS Poll.** For the TS tables: `SELECT * FROM <table> LIMIT 5;` each. Report which table holds the polls, which the answers (poll link, text, image/video columns, order), where vote counts live, and whether any poll allows several answers.

**0.3 YOP Poll.** YOP 6 is expected to use `wp_yoppoll_polls`, `wp_yoppoll_elements` (questions), `wp_yoppoll_subelements` (answers) and `wp_yoppoll_votes`. Confirm against 0.1, then run, for poll 203 (*Dancing the Ultimate Brain Workout*) and one 3-question poll Mariusz picks:
```sql
SELECT id, name, status, LEFT(meta_data, 400) FROM wp_yoppoll_polls WHERE id IN (203, X);
SELECT id, poll_id, etype, status, sorder, LEFT(etext, 120), LEFT(meta_data, 600)
  FROM wp_yoppoll_elements WHERE poll_id IN (203, X) ORDER BY poll_id, sorder;
SELECT id, poll_id, element_id, stype, status, sorder, LEFT(stext, 80), total_submits
  FROM wp_yoppoll_subelements WHERE poll_id IN (203, X) ORDER BY element_id, sorder;
SELECT id, poll_id, user_id, user_type, status, added_date, LEFT(vote_data, 400)
  FROM wp_yoppoll_votes WHERE poll_id IN (203, X) ORDER BY id LIMIT 10;
SELECT status, user_type, COUNT(*) AS votes, SUM(user_id = 0) AS no_user
  FROM wp_yoppoll_votes GROUP BY status, user_type;
SELECT poll_id, user_id, COUNT(*) AS c FROM wp_yoppoll_votes
  WHERE user_id > 0 GROUP BY poll_id, user_id HAVING c > 1 LIMIT 10;
```
Report:
- which element types exist (`etype`) and which mean "question"; where "allow multiple answers" and "allow other answers" live (element `meta_data`);
- which answer types exist (`stype`) and which are text;
- the exact `vote_data` format, and how it names the question and the chosen answer;
- which vote `status` values count (only those the YOP results count);
- whether one user can have several votes on one poll (last query), and what YOP shows in that case.

Cross-check with YOP Poll's free source on WordPress.org (6.x) if you can reach it. If you can't, say so; the live tables win either way.

**0.4 Shortcode forms.** Every tag TS Poll and YOP Poll register (expected: `Total_Soft_Poll`, maybe `TS_Poll`; `yop_poll`, maybe `yop_poll_archive`). Then, for Mariusz to run:
```sql
SELECT post_type, post_status, COUNT(*) FROM wp_posts
  WHERE post_type NOT IN ('revision') AND post_status <> 'auto-draft'
  AND (post_content LIKE '%[yop_poll%' OR post_content LIKE '%[Total_Soft_Poll%' OR post_content LIKE '%[TS_Poll%')
  GROUP BY post_type, post_status;
SELECT COUNT(*) FROM wp_postmeta WHERE meta_key = '_et_pb_old_content'
  AND (meta_value LIKE '%[yop_poll%' OR meta_value LIKE '%[Total_Soft_Poll%');
SELECT option_name FROM wp_options
  WHERE option_name IN ('widget_text', 'widget_custom_html')
  AND (option_value LIKE '%yop_poll%' OR option_value LIKE '%Total_Soft_Poll%');
```
Report any post type beyond `post`, `page` and `et_pb_layout`, and any shortcode with attributes other than `id`.

**0.5 TBT Poll.** Read `class-tbtpl-admin.php`, `class-tbtpl-polls.php` and `tbt-poll.php`. Report how to add a submenu next to **Polls** when `show_in_menu` is `TBT_HUB_SLUG` and when Hub is absent. Confirm `TBTPL_DB::insert_ballot( $poll_id, $user_id, $answers )` reports to nothing by itself (Notes and Points are called from the REST vote handler, not from it). It always writes `gmdate()` as `created_at`; T5 adds an optional fourth parameter `$created_at = ''` (empty → now, as today).

**0.6 Report and STOP.** **Hard stop** if:
- answers can't be read back as plain text per answer (either plugin);
- YOP's `vote_data` can't be mapped to one answer per question;
- the shortcode can't be swapped reliably in Divi content.

---

## Tasks

### T1 — The screen
**Polls → Import old polls** (`manage_options`, English, plain wp-admin styling like Flashcards' **Import glossaries**). Nothing is written on page load.

- Two tabs: **YOP Poll** and **TS Poll**, each with a count badge of lessons left. The tab whose plugin tables don't exist says "*{Plugin}'s tables were not found. Nothing to import.*"
- Each tab shows the scan table (T2), filter chips **All · Ready · Imported · Can't import**, a count line, **IMPORT SELECTED** and, when the log has entries for that source, **UNDO IMPORT** (T6).
- Import and Undo run through REST (`tbt-poll/v1/legacy/…`, `manage_options`, `wp_rest` nonce, no-cache headers), **10 polls per request**, one request at a time, with a progress bar ("Importing 40 of 223…"). A failed request stops the run and says where; what was done stays done and logged.

### T2 — Scan (read-only)
1. Search `post_content` in `wp_posts` for every tag from 0.4: post types `post`, `page`, `et_pb_layout` (plus any 0.4 found), statuses `publish`, `draft`, `pending`, `private`, `future`; never revisions or autosaves. `et_pb_layout` hits are **report only** (Decisions: Divi Library). Check `widget_text` and `widget_custom_html` too, **report only**.
2. Read each referenced old poll from its tables (0.2, 0.3) and clean its text (T3).
3. One row per old poll:

| Column | Content |
|---|---|
| ☐ | Ticked by default when **Ready** |
| ID | `N` (TS or YOP ID) |
| Poll | The questions, each with its answers in small text under it |
| Votes | TS: total votes. YOP: "38 students" (votes that will be imported) |
| Used in | Every lesson using it, linked to its edit screen, with its status when not published |
| Domain | Dropdown `gi` / `pd` / `le` / none, preset by T4 |
| Status | **Ready**, **Imported → poll #ID**, or **Can't import: reason** |

4. **Can't import** (not ticked, checkbox disabled), with the reason:
   - the old poll ID isn't in the tables (broken shortcode);
   - more than 5 questions;
   - a question with fewer than 2 or more than 6 answers ("Question 2 has 7 answers");
   - an empty question or answer once cleaned;
   - an answer that isn't text (image or video);
   - **YOP:** an active element that isn't a `text-question` (e.g. `question-text-slider`), a question that allows several answers or has an "other" free-text answer, or an active answer whose `stype` isn't `text`;
   - **TS:** a multi-answer poll.
5. Under the table: one line per widget hit, and a summary such as *231 lessons · 223 YOP polls · 210 ready · 13 can't import*.

### T3 — Cleaning (`class-tbtpl-import-format.php`)
Pure helpers, tested in T8:
- `clean_text( string $s ): string`: `html_entity_decode( …, ENT_QUOTES, 'UTF-8' )`, `wp_strip_all_tags()` equivalent (strip tags), collapse whitespace, trim. (`wp_unslash()` is applied before, in WordPress code.)
- `strip_question_number( string $q ): string`: removes `^\s*(?:Q\s*)?\d{1,2}\s*[.)]\s+`.
- `strip_answer_letter( string $a ): string`: removes `^\s*[A-Ha-h]\s*[.)]\s+`.
- `pick_title( array $lessons ): int`: the title rule (no `darmowa-lekcja`, else the lowest ID).
- `map_yop_vote( array $details, array $question_ids, array $answer_ids ): ?array`: `$details` is one ballot's `votes_details` rows as `[ [element_id, answer_id], … ]`; `$question_ids` the active element IDs in `sorder` order; `$answer_ids[ element_id ]` its active answer IDs in `sorder` order. Returns `[ q0 => a, q1 => a, … ]` (0-based) when every question has exactly one known answer, else `null`.
- `shortcode_regex( string $tag, int $id ): string`: tolerant to the quote forms (`"`, `'`, `”`, `″`, `&#8221;`, `&#8243;`, `&quot;`, none) and extra attributes, anchored to this ID only, e.g. `\[(yop_poll)\s+id\s*=\s*(?:"|'|”|″|&#8221;|&#8243;|&quot;)?203(?:"|'|”|″|&#8221;|&#8243;|&quot;)?(?=[\s\]])[^\]]*\]`.

Then `TBTPL_Format::validate()` on the cleaned questions.

### T4 — Domain guess
Walk the lesson's first category up to its top-level parent and match its slug or name (case-insensitive): contains `personal` → `pd`; contains `english` → `le`; anything else → `gi`. Pages and Library items have no category, so none. When lessons sharing one old poll disagree, the lesson chosen for the title wins. The dropdown can change it before import; the choice goes into every new shortcode for that poll.

### T5 — Import selected
For each ticked **Ready** row, in this order:
1. **Reuse or create.** If a `tbt_poll` already has `_tbtpl_legacy_source` = `yop:N` / `ts:N`, reuse it (restore it from the Trash if Undo put it there), so a second run never makes duplicates. Otherwise `TBTPL_Polls::api_create( $title, $questions )`, then set `_tbtpl_legacy_source`.
2. **TS:** store `_tbtpl_legacy_counts` (or `{"total":null}` when 0.2 shows counts can't be read).
3. **YOP votes** (only when the poll was just created, or has no `_tbtpl_legacy_vote_max` yet):
   - Read `active` votes with `user_id > 0` whose user still exists (`get_userdata()`), with their `votes_details` rows (`vote_id` → `votes.id`; `element_id` → question, `answer_id` → answer).
   - One ballot per user: when a user has several votes on the poll, use the **earliest** that `map_yop_vote()` accepts. A ballot missing an answer to any imported question (non-required questions) is skipped.
   - Insert through `TBTPL_DB::insert_ballot( $poll_id, $user_id, $answers, $created_at )` with `get_gmt_from_date( added_date )` (YOP dates are site-local), **never** through the REST vote handler, so nothing goes to Notes or Points. The new parameter is optional; the live vote path is unchanged. A `tbtpl_already_voted` result is skipped, never an error.
   - Store `MAX(id)` of the poll's vote rows, read right after its votes are inserted, in `_tbtpl_legacy_vote_max` (`0` when no votes were imported), and report "38 votes imported, 2 skipped (deleted users or incomplete)".
4. **Swap the shortcode** in every lesson that uses it with `shortcode_regex()`, replacing it with `tbt_poll_shortcode( $poll_id, $domain )`. Save as in Decisions, and update any `_et_pb_old_content` copy the same way.
5. **Log** one entry per changed post into `tbtpl_legacy_import_log`: `source`, `post_id`, `old_id`, `old` (the exact matched text), `new`, `poll_id`, time, user.

Afterwards show the notice "*Imported N polls into M lessons (V old votes). Purge LiteSpeed's cache, then open two lessons to check.*" and list any post whose save failed. A failure in one post never stops the others, and nothing is half-written within one post.

### T6 — Undo import
Per tab, only when the log has entries for that source. A checkbox "*I understand this puts the old shortcodes back*" plus the button; **no JavaScript `confirm()`**. Then, newest first:
1. In each logged post, replace the exact `new` text with the exact `old` text (first match only), saved the same way.
2. When every entry for a `tbt_poll` has been undone:
   - **no new votes** (no vote row with `id > _tbtpl_legacy_vote_max`, or no votes at all for TS): delete its imported votes and move the poll to the **Trash**;
   - **new votes**: keep the poll and its votes, and name it on screen.
3. Clear the undone log entries.

Undo is meant for the first days. Once a plugin is deleted, Undo still restores its shortcodes, and the safety net (T7) hides them.

### T7 — Safety net
On `init` at priority 20: for each tag from 0.4, if `! shortcode_exists( $tag )`, register it to return `''` for visitors and a small grey note for administrators: "*Old {TS Poll / YOP Poll} poll (id N) — not imported*". While the old plugin is active, its own shortcode wins.

### T8 — Tests (`tests/test-import-format.php`)
Plain PHP, like `test-format.php`:
- `strip_question_number`: `1. Do you…`, `2) Why…`, `Q3. How…`, `10. …`, `1984 was…` (unchanged), no number.
- `strip_answer_letter`: `A. Mostly positive`, `b) No`, `A fast` (unchanged), `I don't know` (unchanged), `H. …`.
- `clean_text`: entities (`&#8217;`, `&amp;`), tags, double spaces.
- `pick_title`: one lesson; a lesson and its `darmowa-lekcja` copy; two ordinary lessons.
- `map_yop_vote` (fixtures from Phase 0): a full vote; a missing question → `null`; two answers on one question → `null`; an unknown answer ID → `null`.
- `shortcode_regex`: straight, curly and `&quot;` quotes; `id="203"` vs `id="2030"` (only 203 matches); extra attributes.

### T9 — Version and docs
- `TBTPL_VERSION` and the header → `0.2.0`; CHANGELOG entry.
- `CLAUDE.md`: current release `docs/SPEC-0.2.0.md` (commit this spec there); the three meta keys and the option as data contracts; "imported YOP ballots are written without reporting to Notes or Points".

## Validation

```bash
for f in tbt-poll.php includes/*.php; do php -l "$f"; done
node --check assets/js/poll.js && node --check assets/js/import.js
php tests/test-format.php && php tests/test-import-format.php
```

---

## Out of scope
- Showing the old TS totals (kept in `_tbtpl_legacy_counts` for a later release).
- Importing anonymous votes, or votes from deleted users.
- Points or Results entries for imported votes.
- Merging several old polls in one lesson; polls in widgets.
- Polls no lesson uses (17 YOP polls today): they go when YOP is deleted.
- Deleting the old plugins' tables (each plugin's own uninstall decides).

## Manual steps for Mariusz
1. Before CC starts: run the Phase 0 SQL and paste the results.
2. After merging: **Polls → Import old polls**. On the **YOP Poll** tab, read the scan, adjust any domain, and import **two lessons first** (untick the rest). Check them live, then import the rest. Do the same on the **TS Poll** tab.
3. Purge LiteSpeed's cache.
4. Run the checklist.
5. Fix each **Can't import** lesson by hand: **Polls → Add New**, paste the questions (drop the extra answer, or make the multi-answer question one-answer), then put the poll's shortcode in the lesson.
6. After a few days of students voting: rescan. When both tabs show **no lessons left**, deactivate and delete **YOP Poll Pro** and **Poll** (TS).

## Acceptance checklist (live)
- [ ] The YOP tab lists about **231 lessons / 223 polls**, the TS tab about **133 lessons / 141 polls** (Phase 0 numbers win). Each row's questions and answers match what the lesson shows today, without the old `1.` / `A.` prefixes.
- [ ] Rows with problems say why and can't be ticked: a 7-answer question and a multi-answer question both show up as **Can't import**.
- [ ] Import two YOP lessons: **Polls** shows the new polls titled after their lessons. *Dancing the Ultimate Brain Workout* shows the same questions, in TBT style, in the green PD colour.
- [ ] Signed in as a student who voted in YOP before: the lesson shows the results with **✓ Your vote** on their old answers, and no Vote button. Bars and the vote count reflect the old votes.
- [ ] Signed in as `pna` (if `pna` never voted there): vote, see the results, the vote appears in **Results**, and **Points** are earned.
- [ ] Signed out: the poll shows with **Log in to vote**. No YOP or TS markup, no raw shortcode text.
- [ ] A lesson and its "darmowa lekcja" copy show the **same** poll.
- [ ] *Dlaczego raporty są ważne* (a page) is converted, and the lesson that had both a TS and a YOP poll shows two TBT polls.
- [ ] A converted lesson's "last modified" date hasn't changed.
- [ ] Run Import again: nothing new is created, no votes are doubled, rows say **Imported**.
- [ ] Undo is optional. If you try it on one lesson: the old shortcode comes back exactly, a poll with only imported votes goes to the Trash, and a poll `pna` voted in after import stays and is named. Import again afterwards.
- [ ] After both rescans show nothing left: deactivate both old plugins and open three converted lessons (all fine) and any **Can't import** lesson not yet fixed (no raw text; admins see the grey note).
- [ ] PHP error log and console: nothing new from `tbt-poll`.
