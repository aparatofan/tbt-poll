# Changelog

## 0.3.0 — 10 answers, multi-choice questions, prism results

- Up to **10 answers** per question, lettered A–J. Still 1–5 questions.
- **Multi-choice questions:** end a question line with `(choose up to 3)` or `(choose any)`. Students tick checkboxes (square markers); a grey hint and a live count show under the question; once the limit is reached the other answers fade until one is unticked. A line starting `e.g.` or `i.e.` stays text.
- **Prism results:** every answer's bar has its own colour, with a matching swatch before its letter. "Your vote" is the pill and an ink percentage; the bar no longer changes colour.
- Multi-choice results show each answer's share of the voters (may total more than 100%), with a note saying so.
- Votes table: new `picks` bitmask column (DB version 2); existing rows are filled from `answer` on upgrade. Still one row per student per question, so a vote stays final.
- A poll with votes can't change a question's kind either.
- Polls list: "· multi" after the shape. New help text under the textarea.
- Old-poll import: questions with 7–10 answers and YOP multi-choice questions (with their votes) are now Ready. "Other" answers and sliders still can't be imported.

## 0.2.1 — Import fixes

- Domain guess looks at every category of a lesson and all their ancestors, so Learning English lessons under `VIP` get `le` (and Personal Development `pd`) instead of `gi`.
- Answers numbered `1.` `2)` `3:` lose their numbers when every answer of the question has one (`1–3 hours` style answers stay). A question starting with a letter (`A. Which…`) loses it too.

## 0.2.0 — Import old polls

- **Polls → Import old polls** (administrators only): one screen with a **YOP Poll** and a **TS Poll** tab. A read-only scan lists every old poll a lesson uses, with its cleaned questions and answers, votes, lessons, a domain preset from the lesson's top-level category, and **Ready**, **Imported** or **Can't import: reason**.
- **Import selected** copies each old poll into a `tbt_poll` titled after its lesson, swaps the shortcode in every lesson that uses it (no revision, `post_modified` unchanged) and logs the exact old and new text. It runs 10 polls per request with a progress bar. Running it again reuses the same poll and never doubles votes.
- YOP votes from logged-in students who still exist come across as their TBT Poll ballots, with the YOP vote time. They are not reported to Notes and earn no Points. TS votes start at zero; their totals are kept in `_tbtpl_legacy_counts`.
- **Undo import** puts the old shortcodes back exactly. A poll with only imported votes goes to the Trash; a poll students voted in since is kept and named.
- Safety net: when TS Poll or YOP Poll is inactive, `[Total_Soft_Poll]` and `[yop_poll]` render nothing for visitors and a small note for administrators.
- `TBTPL_DB::insert_ballot()` takes an optional `$created_at` (GMT). The live vote path is unchanged.
- New data contracts: `_tbtpl_legacy_source`, `_tbtpl_legacy_counts`, `_tbtpl_legacy_vote_max`, option `tbtpl_legacy_import_log`. No schema change (`TBTPL_DB_VERSION` stays 1).

## 0.1.0

- Lesson polls with live results, reported to TBT Notes and Points.
