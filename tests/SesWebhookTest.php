<?php

namespace TsfCorp\Email\Tests;

use Aws\Sns\MessageValidator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use TsfCorp\Email\Email;
use Illuminate\Support\Facades\Event;
use TsfCorp\Email\Events\EmailComplained;
use TsfCorp\Email\Events\EmailDelivered;
use TsfCorp\Email\Events\EmailFailed;
use TsfCorp\Email\Models\EmailRecipient;
use TsfCorp\Email\Webhooks\ComplainedWebhook;
use TsfCorp\Email\Webhooks\DeliveredWebhook;
use TsfCorp\Email\Webhooks\BouncedWebhook;
use TsfCorp\Email\Webhooks\Ses\SesComplainedWebhook;
use TsfCorp\Email\Webhooks\Ses\SesDeliveredWebhook;
use TsfCorp\Email\Webhooks\Ses\SesBouncedWebhook;
use TsfCorp\Email\Webhooks\Ses\SesWebhookFactory;
use TsfCorp\Email\Webhooks\UnknownWebhook;
use TsfCorp\Email\Webhooks\WebhookRecipient;

class SesWebhookTest extends TestCase
{
    public function test_parsing_unknown_webhook()
    {
        $unknown_webhook = SesWebhookFactory::make([]);

        $this->assertInstanceOf(UnknownWebhook::class, $unknown_webhook);
    }

    public function test_parsing_delivered_webhook()
    {
        $payload = [
            'eventType' => 'Delivery',
            'delivery' => [
                'recipients' => [
                    'to@mail.com',
                ]
            ],
            'mail' => [
                'messageId' => 'EMAIL_IDENTIFIER',
                'tags' => [
                    'key_1' => [
                        'value_1' // the value coming from ses is an array
                    ]
                ],
            ],
        ];

        $delivered_webhook = SesWebhookFactory::make($payload);


        $this->assertInstanceOf(SesDeliveredWebhook::class, $delivered_webhook);
        $this->assertInstanceOf(DeliveredWebhook::class, $delivered_webhook);
        $this->assertEquals('EMAIL_IDENTIFIER', $delivered_webhook->getRemoteIdentifier());
        $this->assertEquals([WebhookRecipient::makeForDelivered('to@mail.com')], $delivered_webhook->getRecipients());
        $this->assertEquals(['key_1' => 'value_1'], $delivered_webhook->getMetadata());
        $this->assertEquals($payload, $delivered_webhook->getPayload());
    }

    public function test_parsing_bounced_webhook()
    {
        $payload = [
            'eventType' => 'Bounce',
            'bounce' => [
                'bounceType' => 'Permanent',
                'bouncedRecipients' => [
                    [
                        'emailAddress' => 'to@mail.com',
                        'action' => 'failed',
                        'status' => '5.1.1',
                        'diagnosticCode' => 'Diagnostic code',
                    ],
                ],
            ],
            'mail' => [
                'messageId' => 'EMAIL_IDENTIFIER',
                'tags' => [
                    'key_1' => [
                        'value_1' // the value coming from ses is an array
                    ]
                ],
            ],
        ];

        $failed_webhook = SesWebhookFactory::make($payload);

        $this->assertInstanceOf(SesBouncedWebhook::class, $failed_webhook);
        $this->assertInstanceOf(BouncedWebhook::class, $failed_webhook);
        $this->assertEquals('EMAIL_IDENTIFIER', $failed_webhook->getRemoteIdentifier());
        $this->assertEquals([WebhookRecipient::makeForBounced('to@mail.com', 'Diagnostic code')], $failed_webhook->getRecipients());
        $this->assertEquals(['key_1' => 'value_1'], $failed_webhook->getMetadata());
        $this->assertEquals($payload, $failed_webhook->getPayload());
    }

    public function test_parsing_complained_webhook()
    {
        $payload = [
            'eventType' => 'Complaint',
            'complaint' => [
                'complainedRecipients' => [
                    [
                        'emailAddress' => 'to@mail.com',
                    ],
                ]
            ],
            'mail' => [
                'messageId' => 'EMAIL_IDENTIFIER',
                'tags' => [
                    'key_1' => [
                        'value_1' // the value coming from ses is an array
                    ]
                ],
            ]
        ];

        $complained_webhook = SesWebhookFactory::make($payload);

        $this->assertInstanceOf(SesComplainedWebhook::class, $complained_webhook);
        $this->assertInstanceOf(ComplainedWebhook::class, $complained_webhook);
        $this->assertEquals('EMAIL_IDENTIFIER', $complained_webhook->getRemoteIdentifier());
        $this->assertEquals([WebhookRecipient::makeForComplained('to@mail.com')], $complained_webhook->getRecipients());
        $this->assertEquals(['key_1' => 'value_1'], $complained_webhook->getMetadata());
        $this->assertEquals($payload, $complained_webhook->getPayload());
    }

    public function test_it_returns_error_if_no_payload_was_supplied()
    {
        $payload = null;

        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode($payload));

        $response->assertStatus(403);
        $response->assertContent('No payload supplied.');
    }

    public function test_it_returns_error_if_signature_is_invalid()
    {
        $this->instance(MessageValidator::class, Mockery::mock(MessageValidator::class, function ($mock) {
            $mock->shouldReceive('isValid')->once()->andReturn(false);
        }));

        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode([
            'Type' => 'Notification',
            'MessageId' => '89ca5d35-1008-5b4a-89b5-08e157a4aae1',
            'TopicArn' => '1',
            'Message' => json_encode([]),
            'Timestamp' => '2019-08-19T06:45:00.710Z',
            'SignatureVersion' => '1',
            'Signature' => '1',
            'SigningCertURL' => 'url',
        ]));

        $response->assertStatus(403);
        $response->assertContent('Invalid Signature.');
    }

    public function test_it_returns_error_for_unrecognized_notifications()
    {
        $this->instance(MessageValidator::class, Mockery::mock(MessageValidator::class, function ($mock) {
            $mock->shouldReceive('isValid')->once()->andReturn(true);
        }));

        // a valid SNS type that the controller does not handle
        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode([
            'Type' => 'UnsubscribeConfirmation',
            'MessageId' => '89ca5d35-1008-5b4a-89b5-08e157a4aae1',
            'TopicArn' => '1',
            'Message' => json_encode([]),
            'Timestamp' => '2019-08-19T06:45:00.710Z',
            'SignatureVersion' => '1',
            'Signature' => '1',
            'SigningCertURL' => 'url',
            'SubscribeURL' => 'url',
            'Token' => 'token',
        ]));

        $response->assertStatus(403);
        $response->assertContent('Invalid notification type.');
    }

    #[DataProvider('malformedMessages')]
    public function test_it_returns_error_for_malformed_messages(array $payload)
    {
        $this->instance(MessageValidator::class, Mockery::mock(MessageValidator::class, function ($mock) {
            $mock->shouldNotReceive('isValid');
        }));

        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode($payload));

        $response->assertStatus(403);
        $response->assertContent('Invalid message.');
    }

    public static function malformedMessages(): array
    {
        $payload = [
            'Type' => 'Notification',
            'MessageId' => '89ca5d35-1008-5b4a-89b5-08e157a4aae1',
            'TopicArn' => '1',
            'Message' => json_encode([]),
            'Timestamp' => '2019-08-19T06:45:00.710Z',
            'SignatureVersion' => '1',
            'Signature' => '1',
            'SigningCertURL' => 'url',
        ];

        return [
            'unsupported type' => [array_merge($payload, ['Type' => 'Dummy notification'])],
            'missing signature' => [array_diff_key($payload, ['Signature' => true])],
        ];
    }

    public function test_it_accepts_subscription_confirmation_url()
    {
        $this->instance(MessageValidator::class, Mockery::mock(MessageValidator::class, function ($mock) {
            $mock->shouldReceive('isValid')->once()->andReturn(true);
        }));

        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode([
            'Type' => 'SubscriptionConfirmation',
            'MessageId' => '89ca5d35-1008-5b4a-89b5-08e157a4aae1',
            'TopicArn' => '1',
            'Message' => json_encode([]),
            'Timestamp' => '2019-08-19T06:45:00.710Z',
            'SignatureVersion' => '1',
            'Signature' => '1',
            'SigningCertURL' => 'url',
            'SubscribeURL' => 'url',
            'Token' => 'token',
        ]));

        $response->assertStatus(200);
        $response->assertContent('Confirmation link received.');
    }

    public function test_request_for_delivered_webhook()
    {
        Event::fake();
        $email = (new Email())->to('to@mail.com')->enqueue();

        $model = $email->getModel();
        $model->remote_identifier = 'EMAIL_IDENTIFIER';
        $model->save();

        $this->instance(MessageValidator::class, Mockery::mock(MessageValidator::class, function ($mock) {
            $mock->shouldReceive('isValid')->once()->andReturn(true);
        }));

        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode([
            'Type' => 'Notification',
            'MessageId' => '89ca5d35-1008-5b4a-89b5-08e157a4aae1',
            'TopicArn' => '1',
            'Message' => json_encode([
                'eventType' => 'Delivery',
                'delivery' => [
                    'recipients' => [
                        'to@mail.com',
                    ]
                ],
                'mail' => [
                    'messageId' => 'EMAIL_IDENTIFIER'
                ]
            ]),
            'Timestamp' => '2019-08-19T06:45:00.710Z',
            'SignatureVersion' => '1',
            'Signature' => '1',
            'SigningCertURL' => 'url',
        ]));

        $response->assertStatus(200);
        $response->assertContent('Ok');

        $model = $model->fresh();
        $recipient = $model->getRecipientByEmail('to@mail.com');

        $this->assertEquals(EmailRecipient::STATUS_DELIVERED, $recipient->status);
        Event::assertDispatched(EmailDelivered::class);
    }

    public function test_request_for_bounce_webhook()
    {
        Event::fake();
        $email = (new Email())->to('to@mail.com')->enqueue();

        $model = $email->getModel();
        $model->remote_identifier = 'EMAIL_IDENTIFIER';
        $model->save();

        $this->instance(MessageValidator::class, Mockery::mock(MessageValidator::class, function ($mock) {
            $mock->shouldReceive('isValid')->once()->andReturn(true);
        }));

        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode([
            'Type' => 'Notification',
            'MessageId' => '89ca5d35-1008-5b4a-89b5-08e157a4aae1',
            'TopicArn' => '1',
            'Message' => json_encode([
                'eventType' => 'Bounce',
                'bounce' => [
                    'bounceType' => 'Permanent',
                    'bouncedRecipients' => [
                        [
                            'emailAddress' => 'to@mail.com',
                            'action' => 'failed',
                            'status' => '5.1.1',
                            'diagnosticCode' => 'Diagnostic code',
                        ],
                    ]
                ],
                'mail' => [
                    'messageId' => 'EMAIL_IDENTIFIER'
                ]
            ]),
            'Timestamp' => '2019-08-19T06:45:00.710Z',
            'SignatureVersion' => '1',
            'Signature' => '1',
            'SigningCertURL' => 'url',
        ]));

        $response->assertStatus(200);
        $response->assertContent('Ok');

        $model = $model->fresh();
        $recipient = $model->getRecipientByEmail('to@mail.com');

        $this->assertEquals(EmailRecipient::STATUS_FAILED, $recipient->status);
        $this->assertEquals('Diagnostic code', $recipient->notes);
        Event::assertDispatched(EmailFailed::class);
    }

    public function test_request_for_complained_webhook()
    {
        Event::fake();
        $email = (new Email())->to('to@mail.com')->enqueue();

        $model = $email->getModel();
        $model->remote_identifier = 'EMAIL_IDENTIFIER';
        $model->save();

        $this->instance(MessageValidator::class, Mockery::mock(MessageValidator::class, function ($mock) {
            $mock->shouldReceive('isValid')->once()->andReturn(true);
        }));

        $response = $this->call('POST', '/webhook-ses', [], [], [], [], json_encode([
            'Type' => 'Notification',
            'MessageId' => '89ca5d35-1008-5b4a-89b5-08e157a4aae1',
            'TopicArn' => '1',
            'Message' => json_encode([
                'eventType' => 'Complaint',
                'complaint' => [
                    'complainedRecipients' => [
                        [
                            'emailAddress' => 'to@mail.com',
                        ],
                    ]
                ],
                'mail' => [
                    'messageId' => 'EMAIL_IDENTIFIER'
                ]
            ]),
            'Timestamp' => '2019-08-19T06:45:00.710Z',
            'SignatureVersion' => '1',
            'Signature' => '1',
            'SigningCertURL' => 'url',
        ]));

        $response->assertStatus(200);
        $response->assertContent('Ok');

        Event::assertDispatched(EmailComplained::class);
    }
}
