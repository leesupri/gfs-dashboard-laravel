<?php

namespace App\Mail\Graph;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Turns the message Laravel built (the unchanged Mailable: subject, HTML view, attachments) into the
 * JSON body of POST /users/{sender}/sendMail, after two checks that never change the message:
 *
 *  - Sender: the From address (and a Sender header, if any) must be the one authorised mailbox
 *    (GRAPH_MAIL_SENDER). The application never sends as anyone else.
 *  - Size: Graph's single-request sendMail takes file attachments under 3 MB each (larger ones need a
 *    draft and an upload session, which needs Mail.ReadWrite, a permission this app does not have) and
 *    the request is kept under max_request_bytes (default 4 000 000 bytes, the request limit Microsoft
 *    reports for sendMail). A larger message is refused with a clear reason: attachments are never
 *    dropped and reports are never cut.
 */
class GraphMessageBuilder
{
    /** Documented single-request attachment limit ("under 3 MB"). */
    public const MAX_ATTACHMENT_BYTES = 3 * 1024 * 1024;
    public const MAX_REQUEST_BYTES = 4_000_000;

    public function __construct(private array $config)
    {
    }

    public function sender(): string
    {
        $sender = strtolower(trim((string) ($this->config['sender'] ?? '')));
        if ($sender === '' || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            throw GraphMailException::make('Not sent: GRAPH_MAIL_SENDER (the authorised sending mailbox) is not set to a valid address.', 'config');
        }

        return $sender;
    }

    /** @return string JSON request body */
    public function build(Email $email, Envelope $envelope): string
    {
        $sender = $this->sender();
        $this->assertSender($email, $sender);

        $to = $this->recipients($email->getTo());
        $cc = $this->recipients($email->getCc());
        $bcc = $this->recipients($email->getBcc());
        // Envelope recipients not in a header (rare) still receive it, as blind copies.
        $listed = array_map(fn ($r) => strtolower($r['emailAddress']['address']), array_merge($to, $cc, $bcc));
        foreach ($envelope->getRecipients() as $r) {
            if (!in_array(strtolower($r->getAddress()), $listed, true)) {
                $bcc[] = $this->address($r);
            }
        }
        if ($to === [] && $cc === [] && $bcc === []) {
            throw GraphMailException::make('Not sent: the message has no recipient.', 'invalid');
        }

        $html = $email->getHtmlBody();
        $text = $email->getTextBody();
        $from = $email->getFrom()[0];

        $message = array_filter([
            'subject'       => (string) $email->getSubject(),
            'body'          => $html !== null
                ? ['contentType' => 'HTML', 'content' => $this->string($html)]
                : ['contentType' => 'Text', 'content' => $this->string($text ?? '')],
            'from'          => ['emailAddress' => array_filter(['address' => $sender, 'name' => $from->getName() ?: null])],
            'toRecipients'  => $to,
            'ccRecipients'  => $cc,
            'bccRecipients' => $bcc,
            'replyTo'       => $this->recipients($email->getReplyTo()),
            'attachments'   => $this->attachments($email),
        ], fn ($v) => $v !== []);

        $json = json_encode(['message' => $message, 'saveToSentItems' => (bool) ($this->config['save_to_sent_items'] ?? true)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // GRAPH_MAIL_MAX_REQUEST_BYTES can lower the limit, never raise it above what Graph takes.
        $configured = (int) ($this->config['max_request_bytes'] ?? 0);
        $max = $configured > 0 ? min($configured, self::MAX_REQUEST_BYTES) : self::MAX_REQUEST_BYTES;
        // Measured on the exact request body that would be sent (JSON, attachments base64-encoded).
        if (strlen($json) > $max) {
            $files = array_map(fn (DataPart $p) => sprintf('%s %s', $p->getFilename() ?? 'attachment', self::mb(strlen($p->getBody()))),
                $email->getAttachments());
            throw GraphMailException::make(sprintf('Not sent: the e-mail is %s as sent (attachments: %s; Microsoft Graph sends files base64-encoded, '
                . 'a third larger); Microsoft Graph accepts at most %s per e-mail with the current Mail.Send permission. Send fewer reports per '
                . 'e-mail, a shorter period, or send them separately.',
                self::mb(strlen($json)), $files ? implode(', ', $files) : 'none', self::mb($max)), 'too_large', 413);
        }

        return $json;
    }

    private function assertSender(Email $email, string $sender): void
    {
        $from = $email->getFrom();
        $headerSender = $email->getSender();
        $ok = count($from) === 1 && strtolower($from[0]->getAddress()) === $sender
            && ($headerSender === null || strtolower($headerSender->getAddress()) === $sender);
        if (!$ok) {
            throw GraphMailException::make('Not sent: the From address is not the authorised sender. Set MAIL_FROM_ADDRESS to the same mailbox as '
                . 'GRAPH_MAIL_SENDER.', 'sender');
        }
    }

    /** @param  Address[]  $addresses */
    private function recipients(array $addresses): array
    {
        return array_values(array_map(fn (Address $a) => $this->address($a), $addresses));
    }

    private function address(Address $a): array
    {
        return ['emailAddress' => array_filter(['address' => $a->getAddress(), 'name' => $a->getName() ?: null])];
    }

    private function attachments(Email $email): array
    {
        $configured = (int) ($this->config['max_attachment_bytes'] ?? 0);
        $max = $configured > 0 ? min($configured, self::MAX_ATTACHMENT_BYTES) : self::MAX_ATTACHMENT_BYTES;
        $out = [];
        foreach ($email->getAttachments() as $part) {
            /** @var DataPart $part */
            $body = $part->getBody();
            $name = $part->getFilename() ?? 'attachment';
            if (strlen($body) >= $max) {
                throw GraphMailException::make(sprintf('Not sent: the attachment "%s" is %s; Microsoft Graph takes attachments under %s in one e-mail '
                    . 'with the current Mail.Send permission. Choose a shorter period or fewer filters, or send it separately.',
                    $name, self::mb(strlen($body)), self::mb($max)), 'too_large', 413);
            }
            $out[] = array_filter([
                '@odata.type'  => '#microsoft.graph.fileAttachment',
                'name'         => $name,
                'contentType'  => $part->getMediaType() . '/' . $part->getMediaSubtype(),
                'contentBytes' => base64_encode($body),
                'isInline'     => $part->getDisposition() === 'inline',
                'contentId'    => $part->hasContentId() ? $part->getContentId() : null,
            ], fn ($v) => $v !== null);
        }

        return $out;
    }

    /** @param  string|resource  $body */
    private function string($body): string
    {
        return is_resource($body) ? (string) stream_get_contents($body, -1, 0) : (string) $body;
    }

    public static function mb(int $bytes): string
    {
        return number_format($bytes / 1_000_000, 1, ',', '.') . ' MB';
    }
}
