<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Modules\Core\Models\Investor;

/** The monthly statement of one investor, as a mail. */
class InvestorStatementMail extends Mailable
{
    /** @param  array{buildings: list<array<string, mixed>>, totals: array<string, string>}  $statement */
    public function __construct(
        public readonly Investor $investor,
        public readonly array $statement,
        public readonly string $periodLabel,
        public readonly string $language,
        public readonly ?string $link = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('investor.mail_subject', ['period' => $this->periodLabel], $this->language));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.investor-statement');
    }
}