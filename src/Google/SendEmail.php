<?php

namespace WagRun\ManagedNodes\Google;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\RetryPolicy;
use App\Enums\NodeKind;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/**
 * Sends an email from the connected Google account through the Gmail API,
 * with any workflow files attached. It needs the gmail.send scope, so an
 * account connected before the Google connection asked for it has to be
 * reconnected first.
 */
class SendEmail extends Node
{
    public static function type(): string
    {
        return 'google.send_email';
    }

    public function label(): string
    {
        return __('managed-nodes::nodes.gmail.send_email');
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.gmail.send_email_description');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('managed-nodes::nodes.google_sheets.google');
    }

    public function icon(): string
    {
        return 'envelope';
    }

    public function inputs(): array
    {
        return [
            GoogleSheets::accountField(),
            new Field('to', __('managed-nodes::nodes.gmail.to'), Field::TEXT, required: true, templated: true, description: __('managed-nodes::nodes.gmail.separate_addresses_with_commas')),
            new Field('cc', __('managed-nodes::nodes.gmail.cc'), Field::TEXT, templated: true),
            new Field('bcc', __('managed-nodes::nodes.gmail.bcc'), Field::TEXT, templated: true),
            new Field('reply_to', __('managed-nodes::nodes.gmail.reply_to'), Field::TEXT, templated: true),
            new Field('subject', __('managed-nodes::nodes.gmail.subject'), Field::TEXT, required: true, templated: true),
            new Field('format', __('managed-nodes::nodes.gmail.format'), Field::SELECT, default: 'text', options: [
                'text' => __('managed-nodes::nodes.gmail.plain_text'),
                'html' => __('managed-nodes::nodes.gmail.html'),
            ]),
            new Field('body', __('managed-nodes::nodes.gmail.body'), Field::TEXTAREA, required: true, templated: true),
            new Field('attachments', __('managed-nodes::nodes.gmail.attachments'), Field::TEXT, templated: true, description: __('managed-nodes::nodes.gmail.attachments_help')),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('id', __('managed-nodes::nodes.gmail.message_id'), 'string'),
            new Output('thread_id', __('managed-nodes::nodes.gmail.thread_id'), 'string'),
        ];
    }

    public function timeout(): int
    {
        return 120;
    }

    public function execute(NodeContext $context): NodeResult
    {
        try {
            $recipients = [
                'to' => Gmail::addresses($context->input('to'), __('managed-nodes::nodes.gmail.to')),
                'cc' => Gmail::addresses($context->input('cc'), __('managed-nodes::nodes.gmail.cc')),
                'bcc' => Gmail::addresses($context->input('bcc'), __('managed-nodes::nodes.gmail.bcc')),
                'reply_to' => Gmail::addresses($context->input('reply_to'), __('managed-nodes::nodes.gmail.reply_to')),
            ];

            if ($recipients['to'] === []) {
                return NodeResult::fail(__('managed-nodes::nodes.gmail.add_at_least_one_recipient'), retryable: false);
            }

            $subject = Gmail::subject($context->input('subject'), __('managed-nodes::nodes.gmail.subject'));
            $files = $context->files($context->input('attachments'));
            $credential = GoogleSheets::credential($context->workspace(), $context->input('credential'));
            $mime = Gmail::mime($recipients, $subject, (string) $context->input('body'), $context->input('format') === 'html', $files);

            $response = GoogleSheets::client($credential, Gmail::API)->post('messages/send', ['raw' => Gmail::raw($mime)]);
        } catch (ConnectionException $e) {
            return NodeResult::fail(__('managed-nodes::nodes.google_sheets.could_not_reach_google', ['message' => $e->getMessage()]));
        } catch (RuntimeException $e) {
            return NodeResult::fail($e->getMessage(), retryable: false);
        }

        if (Gmail::lacksScope($response)) {
            return NodeResult::fail(__('managed-nodes::nodes.gmail.reconnect_to_send', ['name' => $credential->description]), retryable: false);
        }

        if (! $response->successful()) {
            return NodeResult::fail(GoogleSheets::failure($response), retryable: RetryPolicy::isRetryableStatus($response->status()));
        }

        return NodeResult::complete([
            'id' => $response->json('id'),
            'thread_id' => $response->json('threadId'),
        ]);
    }
}
