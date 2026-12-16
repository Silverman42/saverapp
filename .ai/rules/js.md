---
paths:
  - 'resources/js/**'
---

# Js

## Status pill and amount colors
Status pills use Badge tones via `statusTone()` from `@/lib/status` (pass overrides for domain-specific states): green `success` = success/completed/paid/posted/active; red `danger` = failed/rejected/cancelled/expired; yellow `warning` = pending/awaiting/needs review/approved-not-paid; brand blue `processing` = processing/in progress/paying out; gray `inactive` = inactive/archived/disabled/closed/draft.
Money amounts: credit = green `text-success`, debit = red `text-destructive` (use `amountToneClass()`).
Never hand-pick status colors per page or use raw Tailwind palette colors (green-*, red-*, amber-*) for statuses; keep `outline`/`secondary` for non-status badges.
