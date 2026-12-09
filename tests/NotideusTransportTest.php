<?php

declare(strict_types=1);

namespace Notideus\Laravel\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Notideus\Laravel\Mail\NotideusTransport;
use Notideus\NotideusClient;
use Notideus\NotideusException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class NotideusTransportTest extends TestCase
{
    public function testSendsEmailThroughTheApi(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(201, [], '{"id":"mail-1"}'),
        ]));
        $stack->push(Middleware::history($history));

        $client = new NotideusClient('k', ['handler' => $stack]);
        $transport = new NotideusTransport($client);

        $email = (new Email())
            ->from(new Address('noreply@acme.com', 'Acme Inc'))
            ->to(new Address('jane@example.com'))
            ->subject('Welcome')
            ->html('<p>Hi Jane</p>');

        $transport->send($email);

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('/v1/emails', $request->getUri()->getPath());
        /** @var array{from: string, to: list<string>, subject: string, html: string, idempotency_key: string} $body */
        $body = json_decode((string) $request->getBody(), true);
        self::assertSame('Acme Inc <noreply@acme.com>', $body['from']);
        self::assertSame(['jane@example.com'], $body['to']);
        self::assertSame('Welcome', $body['subject']);
        self::assertSame('<p>Hi Jane</p>', $body['html']);
        self::assertArrayHasKey('idempotency_key', $body);
        self::assertStringStartsWith('mail-', $body['idempotency_key']);
    }

    public function testIncludesTextAlternativeWhenSet(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(201, [], '{"id":"m"}')]));
        $stack->push(Middleware::history($history));

        $client = new NotideusClient('k', ['handler' => $stack]);
        $transport = new NotideusTransport($client);

        $email = (new Email())
            ->from('noreply@acme.com')
            ->to('jane@example.com')
            ->subject('Welcome')
            ->text('Hi Jane')
            ->html('<p>Hi Jane</p>');

        $transport->send($email);

        /** @var array{text: string} $body */
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('Hi Jane', $body['text']);
    }

    public function testRejectedAttachmentReachesTheAppAsNotideusException(): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response(
                400,
                [],
                '{"error":{"code":"blocked_type","message":"attachments with the .exe extension are not accepted",'
                . '"fields":{"attachments":"blocked_type"},"filename":"setup.exe","index":0}}'
            ),
        ]));
        $transport = new NotideusTransport(new NotideusClient('k', ['handler' => $stack]));

        $email = (new Email())
            ->from('noreply@acme.com')
            ->to('jane@example.com')
            ->subject('Setup')
            ->html('<p>Attached.</p>')
            ->attach('MZ', 'setup.exe', 'application/octet-stream');

        try {
            $transport->send($email);
            self::fail('expected NotideusException');
        } catch (NotideusException $e) {
            self::assertSame('blocked_type', $e->getErrorCode());
            self::assertSame(400, $e->getStatus());
            self::assertSame(['attachments' => 'blocked_type'], $e->getFields());
        }
    }

    public function testMapsAttachmentsAndSkipsInlineParts(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(201, [], '{"id":"m"}')]));
        $stack->push(Middleware::history($history));

        $client = new NotideusClient('k', ['handler' => $stack]);
        $transport = new NotideusTransport($client);

        $email = (new Email())
            ->from('noreply@acme.com')
            ->to('jane@example.com')
            ->subject('Your invoice')
            ->html('<p>Attached.</p><img src="cid:logo">')
            ->attach('%PDF-1.4', 'facture.pdf', 'application/pdf')
            ->attach('hello', 'notes.txt')
            ->embed('GIF89a', 'logo', 'image/gif');

        $transport->send($email);

        /** @var array{attachments: list<array<string, string>>} $body */
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame([
            ['filename' => 'facture.pdf', 'content' => 'JVBERi0xLjQ=', 'content_type' => 'application/pdf'],
            ['filename' => 'notes.txt', 'content' => 'aGVsbG8='],
        ], $body['attachments']);
    }

    public function testOmitsAttachmentsWhenNone(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(201, [], '{"id":"m"}')]));
        $stack->push(Middleware::history($history));

        $client = new NotideusClient('k', ['handler' => $stack]);
        $transport = new NotideusTransport($client);

        $transport->send((new Email())
            ->from('noreply@acme.com')
            ->to('jane@example.com')
            ->subject('Welcome')
            ->html('<p>Hi Jane</p>'));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertArrayNotHasKey('attachments', $body);
    }
}
