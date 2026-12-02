<?php

namespace TsfCorp\Email\Tests;

use Illuminate\Support\Facades\Bus;
use Illuminate\View\View;
use TsfCorp\Email\Attachment;
use TsfCorp\Email\Email;
use TsfCorp\Email\Jobs\EmailJob;
use TsfCorp\Email\Models\EmailModel;

class EmailCreationTest extends TestCase
{
    public function test_it_throws_exception_if_from_address_is_missing()
    {
        // first unset default from address
        $this->app['config']->set('email.from.address', null);
        $this->app['config']->set('email.from.name', null);

        $this->expectExceptionMessage('Invalid from address');

        $email = new Email();
        $email->to('to@mail.com');
        $email->enqueue();
    }

    public function test_it_throws_exception_if_to_address_is_missing()
    {
        $this->expectExceptionMessage('Missing to address.');

        $email = new Email();
        $email->enqueue();
    }

    public function test_default_from_address_is_used()
    {
        $email = new Email();
        $email->to('to@mail.com');
        $email->enqueue();

        $model = $email->getModel();

        $from = json_decode($model->from);

        $this->assertEquals(config('email.from.address'), $from->email);
        $this->assertEquals(config('email.from.name'), $from->name);
    }

    public function test_cast_to_string()
    {
        $no_body_email = new Email();

        $plain_text_email = (new Email())
            ->body('body');


        $blade_email = (new Email())
            ->body(view()->file(__DIR__.'/../stubs/body.blade.php', ['name' => 'John Doe']));

        $this->assertEquals('', (string) $no_body_email);
        $this->assertEquals('body', (string) $plain_text_email);
        $this->assertEquals('<h1>John Doe</h1>'.PHP_EOL, (string) $blade_email);
    }

    public function test_email_is_saved_in_database()
    {
        $email = (new Email())
            ->from('sender@mail.com', 'Sender Name')
            ->to('to@mail.com', 'To recipient')
            ->cc('cc@mail.com', 'Cc recipient')
            ->bcc('bcc@mail.com', 'Bcc recipient')
            ->replyTo('reply_to@mail.com', 'Reply to name')
            ->subject('Subject')
            ->body('Body')
            ->addAttachment(new Attachment('attachment_1.txt'))
            ->addAttachment(new Attachment('attachment_2.txt', 'custom_name_2.txt'))
            ->addAttachment(new Attachment('attachment_3.txt', 'custom_name_3.txt', 's3'))
            ->addAttachment(new Attachment('attachment_4.txt', 'custom_name_4.txt', 's3', true, 'image/png'))
            ->addMetadata('key_1', 'value_1')
            ->addMetadata('key_2', 'value_2')
            ->via('mailgun')
            ->enqueue();

        $model = $email->getModel()->fresh();

        $from = json_decode($model->from);
        $reply_to = json_decode($model->reply_to);
        $attachments = json_decode($model->attachments);
        $metadata = json_decode($model->metadata, true);

        $this->assertEquals(config('email.project'), $model->project);

        $this->assertEquals('sender@mail.com', $from->email);
        $this->assertEquals('Sender Name', $from->name);

        $this->assertCount(1, $model->to);
        $this->assertEquals('to@mail.com', $model->to->first()->email);
        $this->assertEquals('To recipient', $model->to->first()->name);

        $this->assertCount(1, $model->cc);
        $this->assertEquals('cc@mail.com', $model->cc->first()->email);
        $this->assertEquals('Cc recipient', $model->cc->first()->name);

        $this->assertCount(1, $model->bcc);
        $this->assertEquals('bcc@mail.com', $model->bcc->first()->email);
        $this->assertEquals('Bcc recipient', $model->bcc->first()->name);

        $this->assertCount(1, $reply_to);
        $this->assertEquals('reply_to@mail.com', $reply_to[0]->email);
        $this->assertEquals('Reply to name', $reply_to[0]->name);

        $this->assertEquals('Subject', $model->subject);
        $this->assertEquals('Body', $model->body);
        $this->assertEquals('mailgun', $model->provider);

        $this->assertCount(4, $attachments);

        $this->assertEquals('local', $attachments[0]->disk);
        $this->assertEquals('attachment_1.txt', $attachments[0]->path);
        $this->assertEquals('attachment_1.txt', $attachments[0]->name);

        $this->assertEquals('local', $attachments[1]->disk);
        $this->assertEquals('attachment_2.txt', $attachments[1]->path);
        $this->assertEquals('custom_name_2.txt', $attachments[1]->name);

        $this->assertEquals('s3', $attachments[2]->disk);
        $this->assertEquals('attachment_3.txt', $attachments[2]->path);
        $this->assertEquals('custom_name_3.txt', $attachments[2]->name);

        $this->assertEquals('s3', $attachments[3]->disk);
        $this->assertEquals('attachment_4.txt', $attachments[3]->path);
        $this->assertEquals('custom_name_4.txt', $attachments[3]->name);
        $this->assertEquals(true, $attachments[3]->inline);
        $this->assertEquals('image/png', $attachments[3]->content_type);

        $this->assertEquals(EmailModel::STATUS_PENDING, $model->status);

        $this->assertCount(2, $metadata);
        $this->assertEquals('value_1', $metadata['key_1']);
        $this->assertEquals('value_2', $metadata['key_2']);
    }

    public function test_enqueue_method_inserts_the_record_and_job_not_dispatched()
    {
        Bus::fake();

        $email = (new Email)->to('to@mail.com')->enqueue();

        $this->assertEquals(EmailModel::STATUS_PENDING, $email->getModel()->status);
        Bus::assertNotDispatched(EmailJob::class);
    }

    public function test_dispatch_method_throws_exception_if_model_not_set()
    {
        $this->expectExceptionMessage('There is no email to be dispatched.');

        (new Email)->to('to@mail.com')->dispatch();
    }

    public function test_message_is_added_in_database_and_job_dispatched()
    {
        Bus::fake();

        $email = (new Email)->to('to@mail.com')->enqueue()->dispatch();

        $this->assertEquals(EmailModel::STATUS_QUEUED, $email->getModel()->status);
        Bus::assertDispatched(EmailJob::class);
    }
}
