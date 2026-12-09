<?php

declare(strict_types=1);

namespace ArtisanToolbox\Filoquent\Management;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class MaintenanceSummary extends Mailable
{
    /** @param array<string, int> $counts */
    public function __construct(public readonly array $counts) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Filoquent maintenance summary');
    }

    public function content(): Content
    {
        return new Content(text: 'filoquent::summary');
    }
}
