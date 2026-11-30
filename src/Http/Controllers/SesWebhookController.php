<?php

namespace TsfCorp\Email\Http\Controllers;

use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use TsfCorp\Email\DefaultWebhookEmailModelResolver;
use TsfCorp\Email\Webhooks\Ses\SesWebhookFactory;

class SesWebhookController
{
    public function index(Request $request, MessageValidator $validator): Response
    {
        $payload = json_decode((string)$request->getContent(), true);

        if (empty($payload)) {
            return response('No payload supplied.', 403);
        }

        try {
            $message = new Message($payload);
        } catch (InvalidArgumentException) {
            return response('Invalid message.', 403);
        }

        if (!$validator->isValid($message)) {
            return response('Invalid Signature.', 403);
        }

        return match ($payload['Type']) {
            'SubscriptionConfirmation' => $this->parseSubscriptionConfirmation($payload),
            'Notification' => $this->parseNotification($payload),
            default => response('Invalid notification type.', 403),
        };
    }

    private function parseSubscriptionConfirmation($payload): Response
    {
        Log::info("SubscribeURL: " . $payload['SubscribeURL']);

        return response('Confirmation link received.', 200);
    }

    private function parseNotification($payload): Response
    {
         /** @var \TsfCorp\Email\WebhookEmailModelResolverInterface $resolver */
        $resolver = config('email.webhook_email_model_resolver', DefaultWebhookEmailModelResolver::class);

        $webhook = SesWebhookFactory::make(json_decode((string)$payload['Message'], true));

        $email = $resolver::resolve($webhook);

        if (!$email) {
            return response('Email not found.', 404);
        }

        $email->processIncomingWebhook($webhook);

        return response('Ok', 200);
    }
}
