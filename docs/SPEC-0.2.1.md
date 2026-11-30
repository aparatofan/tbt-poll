# TBT Poll 0.2.1 — Import fixes: Learning English colour, numbered answers

**Repo:** `aparatofan/tbt-poll`, from `main` at 0.2.0. **Version:** `TBTPL_VERSION = '0.2.1'` (header too). `TBTPL_DB_VERSION` unchanged. No new meta, options or routes.

**Files:** `includes/class-tbtpl-import.php` (domain guess), `includes/class-tbtpl-import-format.php` (cleaning), `tests/test-import-format.php`, `CHANGELOG.md`, `CLAUDE.md` (current release line), this spec as `docs/SPEC-0.2.1.md`.

## Why

Before the first import, the live scan of **Polls → Import old polls** (30 Nov 2026) showed two problems. Nothing has been imported yet.

1. **Learning English lessons get the General Interest colour.** On the live site the category tree is:
   - `VIP > GENERAL INTEREST > …` (Culture, Man and Society, …)
   - `VIP > LEARNING ENGLISH > …` (Business English, Everyday English, Learn more words, Talking Picture, Tests and Quizzes, …)
   - `VIP > BUSINESS SKILLS > …`
   - `PERSONAL DEVELOPMENT > …` (top-level)

   T4 walks to the top-level parent, so every Learning English lesson ends at `VIP` and gets `gi`. That's 27 YOP polls and 22 TS polls that should be `le`. A lesson's first category can also be a label like *darmowa lekcja*.
2. **Numbered answers keep their numbers.** 18 Ready YOP polls (7, 111, 158, 162–164, 166, 167, 174–178, 189, 190, 192, 194, 230) and 1 TS poll have answers written `1. Talk like a human…`, `2. Cut complexity`. TBT Poll draws its own A, B, C, so they would read "A 1. Talk like a human". Poll 194 also has a question written `A. Which example of biomimicry…`.

## Tasks

### T1 — Domain guess (`domain_guess()`)
Look at **every** category of the lesson and **all** their ancestors, not only the first category's top-level parent. Match the names and slugs, case-insensitively:
1. any contains `personal` → `pd`;
2. else any contains `english` → `le`;
3. else → `gi`.

Pages and Library items stay at none, as now. The rest of T4 is unchanged: when lessons sharing a poll disagree, the title lesson wins, and the dropdown can still change it.

### T2 — Numbered answers (`class-tbtpl-import-format.php`)
- New `strip_answer_numbers( array $answers ): array`. **Only when every answer of the question** starts with `^\s*\d{1,2}\s*[.):]\s+`, that prefix is removed from each answer. If even one answer has no number, nothing is removed. This keeps answers like `1–3 hours`, `5–6 hours` and `More than 8 hours` intact: a number without `.`, `)` or `:` and a space is not a prefix.
- Apply it after `strip_answer_letter()` in both readers (YOP and TS).
- Questions: also remove a leading letter prefix (`^\s*[A-Ha-h]\s*[.)]\s+`, the same rule as answers) after the number rule, so `A. Which example of biomimicry…` becomes `Which example of biomimicry…`. `A fast…` and `I don't…` stay as they are.

### T3 — Tests
- `strip_answer_numbers`: all numbered (`1. A`, `2. B`, `3. C`) → stripped; one unnumbered → unchanged; `1–3 hours` / `3–5 hours` / `More than 5 hours` → unchanged; `1) x`, `2) y` and `1: x`, `2: y` → stripped.
- Question cleaning: `A. Which example…` → stripped; `A fast is…` and `I think…` → unchanged; `1. Do you…` → stripped (as before).
- Domain guess: pure helper `domain_from_paths( string[] $paths ): string` taking ancestor chains such as `VIP>LEARNING ENGLISH>Business English` → `le`; `PERSONAL DEVELOPMENT>Personal productivity` → `pd`; `VIP>GENERAL INTEREST>Culture` → `gi`; `darmowa lekcja` + `VIP>LEARNING ENGLISH>Everyday English` → `le`; `VIP>BUSINESS SKILLS>Persuasive Presentations` → `gi`. `domain_guess()` builds the chains and calls it.

### T4 — Version and docs
Bump to `0.2.1`, add a CHANGELOG entry, and update the `CLAUDE.md` current release line.

## Validation

```bash
for f in tbt-poll.php includes/*.php; do php -l "$f"; done
node --check assets/js/import.js
php tests/test-format.php && php tests/test-import-format.php
```

## Acceptance (live, before importing)
- [ ] YOP tab: a Business English or Everyday English lesson's row shows `le`; *How to make hard choices* and other Personal Development lessons show `pd`.
- [ ] TS tab: Learning English rows show `le` too.
- [ ] YOP poll 7 lists its answers as `Talk like a human, not a business`, `Cut complexity`… with no numbers. Poll 194's question starts `Which example of biomimicry`.
- [ ] A poll with `1–3 hours`-style answers keeps them as they are.
- [ ] The Ready and Can't-import counts are unchanged (YOP 190 / 33, TS 133 / 8).
