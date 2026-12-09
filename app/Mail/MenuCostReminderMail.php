<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/** Reminder of unresolved menu cost alerts (from the app database only). */
class MenuCostReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Collection $alerts)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[GFS] Reminder · ' . $this->alerts->count() . ' unresolved menu cost ' . ($this->alerts->count() === 1 ? 'alert' : 'alerts'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.menu-cost-reminder', with: ['alerts' => $this->alerts]);
    }
}
