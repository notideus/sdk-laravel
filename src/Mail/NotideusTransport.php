<?php

declare(strict_types=1);

namespace Notideus\Laravel\Mail;

use Notideus\NotideusClient;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class NotideusTransport extends AbstractTransport
{
    public function __construct(private readonly NotideusClient $notideus)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();
        if (!$email instanceof Email) {
            throw new \UnexpectedValueException('The notideus transport only supports Symfony Email instances.');
        }

        /** @var list<Address> $from */
        $from = $email->getFrom();
        /** @var list<Address> $to */
        $to = $email->getTo();
        $recipients = array_map(static fn (Address $a): string => $a->getAddress(), $to);
        $sender = $from[0];
        $fromHeader = $sender->getName() !== ''
            ? $sender->getName() . ' <' . $sender->getAddress() . '>'
            : $sender->getAddress();

        $params = [
            'from' => $fromHeader,
            'to' => $recipients,
            'subject' => $email->getSubject() ?? '',
            'html' => $email->getHtmlBody() ?? '',
            'idempotency_key' => 'mail-' . hash(
                'sha256',
                ($email->getHtmlBody() ?? '') . '|' . implode(',', $recipients) . '|' . ($email->getSubject() ?? '')
                    . '|' . bin2hex(random_bytes(8)),
            ),
        ];

        if (($text = $email->getTextBody()) !== null) {
            $params['text'] = $text;
        }
        /** @var list<Address> $replyTo */
        $replyTo = $email->getReplyTo();
        if ($replyTo !== []) {
            $params['reply_to'] = $replyTo[0]->getAddress();
        }
        if (($attachments = $this->attachments($email)) !== []) {
            $params['attachments'] = $attachments;
        }

        $this->notideus->emails()->send($params);
    }

    /**
     * Maps the email's file attachments to the API's `attachments` array.
     * Inline parts (embedded `cid:` images) are skipped: the API only
     * accepts regular attachments.
     *
     * @return list<array{filename: string, content: string, content_type?: string}>
     */
    private function attachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $part) {
            if ($part->getDisposition() === 'inline') {
                continue;
            }

            $attachment = [
                'filename' => $part->getFilename() ?? '',
                // getBody() is the raw bytes; bodyToString() would already be
                // MIME transfer-encoded.
                'content' => base64_encode($part->getBody()),
            ];
            // DataPart falls back to application/octet-stream when no type is
            // known; omit it so the API derives the type from the extension.
            $contentType = $part->getMediaType() . '/' . $part->getMediaSubtype();
            if ($contentType !== 'application/octet-stream') {
                $attachment['content_type'] = $contentType;
            }
            $attachments[] = $attachment;
        }

        return $attachments;
    }

    public function __toString(): string
    {
        return 'notideus';
    }
}
