<?php

namespace WagRun\ManagedNodes\Tests;

use App\Engine\NodeRegistry;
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
        Credential::factory()->for($this->workspace)->oauth('google', ['access_token' => 'ya29.token', 'account' => 'ada@example.com'])->create(['id' => $this->settingId('google'), 'description' => 'Google (ada@example.com)']);
    }

    /**
     * Run the core Send email node through the Google account.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $input
     */
    private function send(array $config, array $input = []): ExecutionStep
    {
        $execution = $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger',
                'make' => ['core.create_file', ['name' => 'report.csv', 'content' => "id,total\n1,20"]],
                'mail' => ['core.send_email', ['credential' => $this->settingId('google'), 'to' => 'grace@example.com', 'subject' => 'Report', 'body' => 'Attached.', ...$config], ['max_retries' => 1, 'backoff_seconds' => 0]]],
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

        $decoded = iconv_mime_decode(str_replace("\r\n", '', $match[1] ?? ''), 0, 'UTF-8');
        $this->assertIsString($decoded);

        return $decoded;
    }

    private function sent(): string
    {
        $recorded = Http::recorded(fn (Request $request) => $request->url() === 'https://'.self::SEND);
        $this->assertCount(1, $recorded);

        return $this->mime($recorded[0][0]);
    }

    public function test_the_send_email_node_offers_google_accounts(): void
    {
        $credential = collect(app(NodeRegistry::class)->make('core.send_email')->inputs())->firstWhere('name', 'credential');

        $this->assertContains('google', $credential->credentialTypes);
    }

    public function test_sends_a_plain_text_email_from_the_connected_account(): void
    {
        Http::fake([self::SEND => Http::response(['id' => '18c1f2', 'threadId' => '18c1f0', 'labelIds' => ['SENT']])]);

        $step = $this->send(['to' => '{{ trigger.values.email }}', 'subject' => 'Order {{ trigger.values.id }}', 'body' => "Hi,\nIt shipped."], ['email' => 'grace@example.com', 'id' => 991]);

        $this->assertSame(StepStatus::Complete, $step->status);
        $this->assertSame('18c1f2', $step->output['message_id']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->header('Authorization') === ['Bearer ya29.token']
            && array_keys($request->data()) === ['raw']
            && ! preg_match('/[+\/]/', $request['raw']));

        $mime = $this->sent();
        $this->assertSame('ada@example.com', $this->header($mime, 'From'));
        $this->assertSame('grace@example.com', $this->header($mime, 'To'));
        $this->assertSame('Order 991', $this->header($mime, 'Subject'));
        $this->assertStringContainsString("Content-Type: text/plain; charset=utf-8\r\n", $mime);
        $this->assertStringContainsString("Hi,\r\nIt shipped.", $mime);
        $this->assertStringNotContainsString('Bcc:', $mime);
    }

    public function test_sends_html_with_cc_bcc_reply_to_and_an_attachment(): void
    {
        Http::fake([self::SEND => Http::response(['id' => '18c1f2', 'threadId' => '18c1f2'])]);

        $this->send([
            'to' => 'grace@example.com, alan@example.com',
            'cc' => 'joan@example.com; ops@example.com',
            'bcc' => 'audit@example.com',
            'reply_to' => 'support@example.com',
            'format' => 'html',
            'body' => '<p>See the <b>report</b>.</p>',
            'attachments' => '{{ nodes.make.output.file }}',
        ]);

        $mime = $this->sent();
        $this->assertSame('grace@example.com, alan@example.com', $this->header($mime, 'To'));
        $this->assertSame('joan@example.com, ops@example.com', $this->header($mime, 'Cc'));
        $this->assertSame('audit@example.com', $this->header($mime, 'Bcc'), 'Gmail takes Bcc from the message and leaves it out of what recipients see');
        $this->assertSame('support@example.com', $this->header($mime, 'Reply-To'));
        $this->assertMatchesRegularExpression('/Content-Type: multipart\/mixed; boundary=/', $mime);
        $this->assertStringContainsString('<p>See the <b>report</b>.</p>', $mime);
        $this->assertStringContainsString('filename=report.csv', $mime);
        $this->assertStringContainsString(base64_encode("id,total\n1,20"), $mime);
    }

    public function test_encodes_a_subject_that_is_not_ascii(): void
    {
        Http::fake([self::SEND => Http::response(['id' => '1', 'threadId' => '1'])]);

        $this->send(['subject' => 'Grüße zum Café ☕']);

        $mime = $this->sent();
        $this->assertSame('Grüße zum Café ☕', $this->header($mime, 'Subject'));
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
        $this->assertSame(1, $step->execution->steps()->where('node_id', 'mail')->count(), 'not retried');
        Http::assertSentCount(1);
    }

    public function test_retries_server_errors_and_rate_limits_but_not_other_refusals(): void
    {
        Http::fake([self::SEND => Http::sequence()
            ->push(['error' => ['code' => 503, 'message' => 'The service is currently unavailable.']], 503)
            ->push(['id' => 'a', 'threadId' => 'a'])
            ->push(['error' => ['code' => 429, 'message' => 'Rate limit exceeded']], 429)
            ->push(['error' => ['code' => 429, 'message' => 'Rate limit exceeded']], 429)
            ->push(['error' => ['code' => 400, 'message' => 'Invalid To header']], 400)
            ->push(['error' => ['code' => 403, 'message' => 'Gmail API has not been used in project 123 before or it is disabled.']], 403)]);

        $unavailable = $this->send([])->execution;
        $limited = $this->send([])->execution;
        $invalid = $this->send([]);
        $disabled = $this->send([]);

        $this->assertSame('a', $this->stepFor($unavailable, 'mail', 2)->output['message_id']);
        $this->assertSame('The email could not be sent: Google answered 429: Rate limit exceeded', $this->stepFor($limited, 'mail', 2)->error['message']);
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

        $this->assertSame('The email could not be sent: Couldn\'t reach Google: cURL error 28: Operation timed out', $this->stepFor($execution, 'mail')->error['message']);
        $this->assertSame('c', $this->stepFor($execution, 'mail', 2)->output['message_id']);
    }
}
