<?php

namespace WagRun\ManagedNodes\Tests;

use App\Enums\StepStatus;
use App\Models\Credential;
use App\Models\ExecutionStep;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class GmailTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    private const SEND = 'gmail.googleapis.com/gmail/v1/users/me/messages/send';

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
        Credential::factory()->for($this->workspace)->oauth('google', ['access_token' => 'ya29.token'])->create(['id' => $this->settingId('google'), 'description' => 'Google (ada@example.com)']);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $input
     */
    private function send(array $config, array $input = []): ExecutionStep
    {
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger',
                'make' => ['core.create_file', ['name' => 'report.csv', 'content' => "id,total\n1,20"]],
                'mail' => ['google.send_email', ['credential' => $this->settingId('google'), 'to' => 'grace@example.com', 'subject' => 'Report', 'body' => 'Attached.', ...$config], ['max_retries' => 1, 'backoff_seconds' => 0]]],
            ['start->make', 'make->mail'],
        ), $this->workspace), ['values' => $input]);

        return $this->stepFor($execution, 'mail');
    }

    /**
     * The MIME message a request sent, decoded from its raw field.
     */
    private function mime(Request $request): string
    {
        return (string) base64_decode(strtr((string) $request['raw'], '-_', '+/'));
    }

    /**
     * A header of a MIME message, unfolded and decoded.
     */
    private function header(string $mime, string $name): string
    {
        preg_match('/^'.$name.': (.*(?:\r\n[ \t].*)*)\r$/m', $mime, $match);

        return iconv_mime_decode(str_replace("\r\n", '', $match[1] ?? ''), 0, 'UTF-8');
    }

    private function sent(): string
    {
        $recorded = Http::recorded(fn (Request $request) => $request->url() === 'https://'.self::SEND);
        $this->assertCount(1, $recorded);

        return $this->mime($recorded[0][0]);
    }

    public function test_sends_a_plain_text_email_as_the_connected_account(): void
    {
        Http::fake([self::SEND => Http::response(['id' => '18c1f2', 'threadId' => '18c1f0', 'labelIds' => ['SENT']])]);

        $step = $this->send(['to' => '{{ trigger.values.email }}', 'subject' => 'Order {{ trigger.values.id }}', 'body' => "Hi,\nIt shipped."], ['email' => 'grace@example.com', 'id' => 991]);

        $this->assertSame(['id' => '18c1f2', 'thread_id' => '18c1f0'], $step->output);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->header('Authorization') === ['Bearer ya29.token']
            && array_keys($request->data()) === ['raw']
            && ! preg_match('/[+\/]/', $request['raw']));

        $mime = $this->sent();
        $this->assertStringStartsWith("MIME-Version: 1.0\r\nTo: grace@example.com\r\nSubject: Order 991\r\n", $mime);
        $this->assertStringContainsString("Content-Type: text/plain; charset=utf-8\r\n", $mime);
        $this->assertStringContainsString("Hi,\r\nIt shipped.", $mime);
        $this->assertStringNotContainsString('Content-Type: multipart', $mime);
    }

    public function test_sends_html_with_cc_bcc_reply_to_and_an_attachment_as_a_multipart_message(): void
    {
        Http::fake([self::SEND => Http::response(['id' => '18c1f2', 'threadId' => '18c1f2'])]);

        $this->send([
            'to' => 'grace@example.com, Alan Turing <alan@example.com>',
            'cc' => 'joan@example.com; ops@example.com',
            'bcc' => 'audit@example.com',
            'reply_to' => 'support@example.com',
            'format' => 'html',
            'body' => '<p>See the <b>report</b>.</p>',
            'attachments' => '{{ nodes.make.output.file }}',
        ]);

        $mime = $this->sent();
        $this->assertStringContainsString("To: grace@example.com, Alan Turing <alan@example.com>\r\n", $mime);
        $this->assertStringContainsString("Cc: joan@example.com, ops@example.com\r\n", $mime);
        $this->assertStringContainsString("Bcc: audit@example.com\r\n", $mime, 'Gmail takes Bcc from the message and leaves it out of what recipients see');
        $this->assertStringContainsString("Reply-To: support@example.com\r\n", $mime);
        $this->assertMatchesRegularExpression('/Content-Type: multipart\/mixed; boundary=(\S+)\r\n/', $mime);
        $this->assertStringContainsString("Content-Type: text/html; charset=utf-8\r\n", $mime);
        $this->assertStringContainsString('<p>See the <b>report</b>.</p>', $mime);
        $this->assertStringContainsString("Content-Type: text/csv; name=report.csv\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; name=report.csv; filename=report.csv\r\n\r\n".base64_encode("id,total\n1,20"), $mime);
    }

    public function test_encodes_a_subject_and_a_name_that_are_not_ascii(): void
    {
        Http::fake([self::SEND => Http::response(['id' => '1', 'threadId' => '1'])]);

        $this->send(['to' => 'Zoë Müller <zoe@example.com>', 'subject' => 'Grüße zum Café ☕']);

        $mime = $this->sent();
        $this->assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $mime, 'every header is ASCII');
        $this->assertMatchesRegularExpression('/^To: =\?utf-8\?Q\?[^?]+\?= <zoe@example\.com>\r$/m', $mime);
        $this->assertMatchesRegularExpression('/^Subject: =\?utf-8\?Q\?/m', $mime);
        $this->assertSame('Grüße zum Café ☕', $this->header($mime, 'Subject'));
        $this->assertSame('Zoë Müller <zoe@example.com>', $this->header($mime, 'To'));
    }

    public function test_a_line_break_in_an_address_or_the_subject_fails_before_sending(): void
    {
        Http::fake();

        $address = $this->send(['to' => '{{ trigger.values.email }}'], ['email' => "grace@example.com\r\nBcc: everyone@example.com"]);
        $subject = $this->send(['subject' => '{{ trigger.values.subject }}'], ['subject' => "Hello\nBcc: everyone@example.com"]);
        $invalid = $this->send(['cc' => 'not an address']);
        $empty = $this->send(['to' => ' , ']);

        $this->assertSame('The To field can\'t have a line break in it.', $address->error['message']);
        $this->assertSame('The Subject field can\'t have a line break in it.', $subject->error['message']);
        $this->assertSame('"not an address" is not a valid email address.', $invalid->error['message']);
        $this->assertSame('Add at least one recipient.', $empty->error['message']);
        $this->assertSame(1, $address->attempt, 'not retried');
        Http::assertNothingSent();
    }

    public function test_a_connection_without_the_gmail_scope_says_to_reconnect_it(): void
    {
        Http::fake([self::SEND => Http::response(['error' => [
            'code' => 403,
            'message' => 'Request had insufficient authentication scopes.',
            'errors' => [['message' => 'Insufficient Permission', 'domain' => 'global', 'reason' => 'insufficientPermissions']],
            'status' => 'PERMISSION_DENIED',
            'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'domain' => 'googleapis.com']],
        ]], 403, ['WWW-Authenticate' => 'Bearer realm="https://accounts.google.com/", error="insufficient_scope", scope="https://www.googleapis.com/auth/gmail.send"'])]);

        $step = $this->send([]);

        $this->assertSame(StepStatus::Failed, $step->status);
        $this->assertSame('The Google account "Google (ada@example.com)" isn\'t allowed to send email. Reconnect it on the workspace\'s Credentials page to allow sending email.', $step->error['message']);
        Http::assertSentCount(1);
    }

    public function test_retries_server_errors_rate_limits_and_timeouts_but_not_other_refusals(): void
    {
        Http::fake([self::SEND => Http::sequence()
            ->push(['error' => ['code' => 503, 'message' => 'The service is currently unavailable.']], 503)
            ->push(['id' => 'a', 'threadId' => 'a'])
            ->push(['error' => ['code' => 429, 'message' => 'Rate limit exceeded']], 429)
            ->push(['error' => ['code' => 429, 'message' => 'Rate limit exceeded']], 429)
            ->push(['error' => ['code' => 408, 'message' => 'Request timed out']], 408)
            ->push(['id' => 'b', 'threadId' => 'b'])
            ->push(['error' => ['code' => 400, 'message' => 'Invalid To header']], 400)
            ->push(['error' => ['code' => 403, 'message' => 'Gmail API has not been used in project 123 before or it is disabled.']], 403)]);

        $unavailable = $this->send([])->execution;
        $limited = $this->send([])->execution;
        $timedOut = $this->send([])->execution;
        $invalid = $this->send([]);
        $disabled = $this->send([]);

        $this->assertSame(['id' => 'a', 'thread_id' => 'a'], $this->stepFor($unavailable, 'mail', 2)->output);
        $this->assertSame('Google answered 429: Rate limit exceeded', $this->stepFor($limited, 'mail', 2)->error['message']);
        $this->assertSame(['id' => 'b', 'thread_id' => 'b'], $this->stepFor($timedOut, 'mail', 2)->output);
        $this->assertSame('Google answered 400: Invalid To header', $invalid->error['message']);
        $this->assertSame(1, $invalid->execution->steps()->where('node_id', 'mail')->count(), 'not retried');
        $this->assertSame('Google answered 403: Gmail API has not been used in project 123 before or it is disabled.', $disabled->error['message']);
        $this->assertSame(1, $disabled->execution->steps()->where('node_id', 'mail')->count(), 'not retried');
    }

    public function test_retries_when_google_cannot_be_reached(): void
    {
        $attempts = 0;
        Http::fake([self::SEND => function () use (&$attempts) {
            return ++$attempts === 1
                ? throw new ConnectionException('cURL error 28: Operation timed out')
                : Http::response(['id' => 'c', 'threadId' => 'c']);
        }]);

        $execution = $this->send([])->execution;

        $this->assertSame('Couldn\'t reach Google: cURL error 28: Operation timed out', $this->stepFor($execution, 'mail')->error['message']);
        $this->assertSame(['id' => 'c', 'thread_id' => 'c'], $this->stepFor($execution, 'mail', 2)->output);
    }
}
