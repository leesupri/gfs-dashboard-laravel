<?php

namespace App\Mail;

use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReportExportMail extends Mailable
{
    use Queueable, SerializesModels;

    /** e.g. "01 Oct 2026 – 31 Oct 2026"; null for undated reports. */
    public ?string $period = null;

    /**
     * @param string[] $labels  report names
     * @param array<int, array{name:string, data:string, mime:string}> $files
     */
    public function __construct(
        public array   $labels,
        public array   $files,
        public ?Carbon $periodFrom = null,
        public ?Carbon $periodTo = null,
        public ?string $note = null,
        public ?string $sentBy = null,
        public ?string $title = null,      // e.g. the schedule name; defaults to the report name(s)
    ) {
        if ($periodFrom && $periodTo) {
            $this->period = $periodFrom->isSameDay($periodTo)
                ? $periodFrom->format('d M Y')
                : $periodFrom->format('d M Y') . ' – ' . $periodTo->format('d M Y');
        }
    }

    public function envelope(): Envelope
    {
        $name = $this->title ?: (count($this->labels) === 1 ? $this->labels[0] : count($this->labels) . ' Reports');

        return new Envelope(
            subject: 'GFS Report — ' . $name . ($this->period ? ' · ' . $this->period : ''),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.report-export');
    }

    public function attachments(): array
    {
        return array_map(
            fn ($f) => Attachment::fromData(fn () => $f['data'], $f['name'])->withMime($f['mime']),
            $this->files
        );
    }
}
