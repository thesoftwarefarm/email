<?php

namespace TsfCorp\Email\Tests;

use Closure;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use TsfCorp\Email\Attachment;
use TsfCorp\Email\Email;
use TsfCorp\Email\Models\EmailModel;
use TsfCorp\Email\Transport;

class InlineAttachmentTest extends TestCase
{
    private const IMAGE = __DIR__.'/../stubs/inline.png';

    private string $mailgunPayload = '';

    public function test_an_inline_attachment_is_stored_with_the_email()
    {
        $email = $this->emailWith(new Attachment(self::IMAGE, 'logo.png', inline: true, content_type: 'image/png'));

        $attachments = json_decode($email->attachments);

        $this->assertTrue($attachments[0]->inline);
        $this->assertEquals('image/png', $attachments[0]->content_type);
    }

    public function test_an_inline_attachment_reaches_mailgun_inline_and_keeps_its_cid()
    {
        $this->sendThroughMailgun($this->emailWith(new Attachment(self::IMAGE, 'logo.png', inline: true)));

        $this->assertStringContainsString("Content-Type: image/png\r\nContent-Transfer-Encoding: 8bit\r\nContent-Disposition: form-data; name=\"inline[0]\"; filename=\"logo.png\"", $this->mailgunPayload);
        $this->assertStringContainsString(file_get_contents(self::IMAGE), $this->mailgunPayload);
        $this->assertStringContainsString('<img src="cid:logo.png">', $this->mailgunPayload);
        $this->assertStringNotContainsString('name="attachment', $this->mailgunPayload);
    }

    public function test_an_attachment_still_reaches_mailgun_as_an_attachment()
    {
        $this->sendThroughMailgun($this->emailWith(new Attachment(self::IMAGE, 'logo.png')));

        $this->assertStringContainsString('Content-Disposition: form-data; name="attachment[0]"; filename="logo.png"', $this->mailgunPayload);
        $this->assertStringNotContainsString('name="inline', $this->mailgunPayload);
    }

    public function test_an_attachment_stored_before_inline_attachments_existed_is_still_an_attachment()
    {
        $email = $this->emailWith(new Attachment(self::IMAGE, 'logo.png'));
        $email->attachments = json_encode([['path' => self::IMAGE, 'disk' => 'local', 'name' => 'logo.png']]);
        $email->save();

        $this->sendThroughMailgun($email);

        $this->assertStringContainsString('name="attachment[0]"; filename="logo.png"', $this->mailgunPayload);
    }

    public function test_an_inline_attachment_from_a_disk_takes_its_content_type()
    {
        Storage::fake('s3')->put('images/logo', file_get_contents(self::IMAGE));

        $this->sendThroughMailgun($this->emailWith(new Attachment('images/logo', 'logo.png', 's3', inline: true, content_type: 'image/png')));

        $this->assertStringContainsString("Content-Type: image/png\r\nContent-Transfer-Encoding: 8bit\r\nContent-Disposition: form-data; name=\"inline[0]\"; filename=\"logo.png\"", $this->mailgunPayload);
    }

    public function test_an_inline_attachment_is_a_related_part_of_a_raw_message()
    {
        $provider = new class implements TransportInterface {
            public ?RawMessage $message = null;

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->message = $message;

                return new SentMessage($message, $envelope ?? Envelope::create($message));
            }

            public function __toString(): string
            {
                return 'capture://';
            }
        };

        (new Transport($provider))->send($this->emailWith(new Attachment(self::IMAGE, 'logo.png', inline: true)));

        $raw = $provider->message->toString();
        $this->assertMatchesRegularExpression('/Content-Type: multipart\/related/', $raw);
        $this->assertStringContainsString('Content-Type: image/png; name=logo.png', $raw);
        $this->assertStringContainsString('Content-Disposition: inline; name=logo.png; filename=logo.png', $raw);
        $this->assertSame(1, preg_match('/Content-ID: <([^>]+)>/', $raw, $id));
        $this->assertStringContainsString('cid:'.$id[1], quoted_printable_decode($raw));
    }

    private function emailWith(Attachment $attachment): EmailModel
    {
        return (new Email())
            ->to('to@mail.com')
            ->subject('Inline')
            ->body('<img src="cid:logo.png">')
            ->addAttachment($attachment)
            ->enqueue()
            ->getModel()
            ->fresh();
    }

    private function sendThroughMailgun(EmailModel $email): void
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->mailgunPayload = $this->read($options['body']);

            return new MockResponse(json_encode(['id' => '<1@mail.com>', 'message' => 'Queued']), ['http_code' => 200]);
        });

        (new Transport(new MailgunApiTransport('key', 'mail.com', null, $client)))->send($email);
    }

    private function read(Closure|string $body): string
    {
        if (is_string($body)) {
            return $body;
        }

        $read = '';
        while ('' !== $chunk = $body(8192)) {
            $read .= $chunk;
        }

        return $read;
    }
}
