# TBT Poll

Polls for TBT lessons, with live results. A vote is final, is recorded in the TBT Notes activity log, and earns Points.

Shortcode: `[tbt_poll id="123" domain="gi"]` (`domain`: `gi`, `pd`, `le` or none).

## Writing a poll

**Polls → Add New** (and Lesson Builder's poll box) take the paste format: one question per line, then its answers on the lines below it, starting `A.`, `B.`, `C.` … up to `J.`. A poll has 1–5 questions; each question has 2–10 answers.

```
Which happy word appeals to you the most?
A. Hygge
B. Lykke
C. Sisu

Which type of rest would you like to get more of? (choose up to 3)
A. Mental
B. Spiritual
C. Emotional
D. Physical

Which of these do you already do to rest? (choose any)
A. Switch off my phone in the evening
B. Go for a walk
C. Take a short nap
```

- Without a marker, a question takes **one answer**.
- `(choose up to N)` at the end of a question lets students pick up to N answers (N from 2 to one less than the number of answers; a bigger N means any).
- `(choose any)` has no limit.
- The marker is removed from the question and shown to students as a hint under it.
- A line starting `e.g.` or `i.e.` is never read as an answer.
- Once a poll has votes, only the wording can change: not the number of questions or answers, nor a question's kind.

## Development

See `CLAUDE.md` and the specs in `docs/`. Validation:

```bash
for f in tbt-poll.php includes/*.php; do php -l "$f"; done
node --check assets/js/poll.js && node --check assets/js/import.js
php tests/test-format.php && php tests/test-import-format.php
```
