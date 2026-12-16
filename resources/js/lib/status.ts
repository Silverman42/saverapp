/**
 * Semantic tone for a status pill.
 *
 * success = green, danger = red, warning = yellow (pending),
 * processing = brand blue, inactive = gray.
 */
export type StatusTone =
    | 'success'
    | 'danger'
    | 'warning'
    | 'processing'
    | 'inactive';

export type AmountDirection = 'credit' | 'debit';

const tonePatterns: Array<[StatusTone, RegExp]> = [
    ['inactive', /inactive|deactivat|archiv|disabled|closed|draft|dormant/],
    ['danger', /fail|reject|cancel|declin|expired|error|revoked|blocked|suspend|(?<!un)locked|denied|void/],
    ['processing', /processing|in_progress|progress|sending|paying|running|queued|settling/],
    ['warning', /pending|review|await|waiting|unknown|needs|paused|on_hold|requested|invited|unverified|partial|outstanding|overdue/],
    ['success', /success|succeeded|activated|complete|posted|paid|approved|active|verified|settled|reconciled|accepted|confirmed|resolved|enabled|delivered|done/],
];

/**
 * Map a status value (e.g. `payment_failed`, `pending_review`) to its pill tone.
 * Pass `overrides` for statuses whose meaning differs from the keyword match.
 */
export function statusTone(
    status: string | null | undefined,
    overrides: Record<string, StatusTone> = {},
): StatusTone {
    if (!status) {
        return 'inactive';
    }

    const normalized = status.toLowerCase().replaceAll(/[\s-]+/g, '_');

    if (overrides[normalized]) {
        return overrides[normalized];
    }

    for (const [tone, pattern] of tonePatterns) {
        if (pattern.test(normalized)) {
            return tone;
        }
    }

    return 'inactive';
}

/**
 * Text color class for a money amount: credits are green, debits are red.
 */
export function amountToneClass(
    direction: AmountDirection | string | null | undefined,
): string {
    if (direction === 'credit') {
        return 'text-success';
    }

    if (direction === 'debit') {
        return 'text-destructive';
    }

    return '';
}
