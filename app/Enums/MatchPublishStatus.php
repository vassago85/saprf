<?php

namespace App\Enums;

/**
 * Lifecycle of the ExCo-approval gate that sits in front of making an
 * MD-created match visible on the public calendar.
 *
 *   NotSubmitted — default for every draft; MD has not asked yet.
 *   Pending      — MD hit "Request to publish"; waiting on ExCo.
 *   Approved     — ExCo approved. Status has moved to `open` and the
 *                  match is live. Kept as a permanent stamp so later
 *                  edits that go back to draft (`revert-to-draft`) can
 *                  still remember "this one has been cleared once".
 *   Rejected     — ExCo rejected with a reason the MD can read inline.
 *                  Match stays `draft`; MD can fix and resubmit (that
 *                  flips back to `Pending`).
 *
 * `status` + `published` stay as the public-calendar switches. This
 * enum only governs the drafting → open transition for MD matches.
 */
enum MatchPublishStatus: string
{
    case NotSubmitted = 'not_submitted';
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::NotSubmitted => 'Not submitted',
            self::Pending => 'Awaiting ExCo approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}
