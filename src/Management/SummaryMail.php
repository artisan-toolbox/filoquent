<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use Illuminate\Support\Facades\Mail;

/** @internal */
final class SummaryMail
{
    /** @param array<string, int> $counts */
    public function send(array $counts): bool
    {
        $configured = config('filoquent.maintenance.recipients', []);
        $recipients = [];
        foreach (is_array($configured) ? $configured : [] as $recipient) {
            if (is_string($recipient) && filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false) {
                $recipients[$recipient] = true;
            }
        }

        $summary = array_intersect_key($counts, array_flip(['deleted', 'missing', 'quarantined', 'checked', 'restored', 'acknowledged', 'errors']));
        foreach (array_keys($recipients) as $recipient) {
            Mail::to($recipient)->send(new MaintenanceSummary($summary));
        }

        return $recipients !== [];
    }
}
