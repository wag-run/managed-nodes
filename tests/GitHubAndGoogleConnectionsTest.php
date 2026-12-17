<?php

namespace WagRun\ManagedNodes\Tests;

use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class GitHubAndGoogleConnectionsTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.github' => ['client_id' => 'gh-client', 'client_secret' => 'gh-secret']]);
        $this->workspace = Workspace::factory()->create();
        $this->admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
    }

    /**
     * @return array<string, string>
     */
    private function connect(Credential $credential): array
    {
        $location = $this->actingAs($this->admin)
            ->get(route('workspaces.credentials.connect', [$this->workspace, $credential]))
            ->assertRedirect()
            ->headers->get('Location');

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return ['url' => strtok($location, '?'), ...$query];
    }

    private function issueWorkflow(): Workflow
    {
        return Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'issue' => ['github.create_issue', ['title' => 'Hi']]],
            ['start->issue'],
        )]);
    }

    /**
     * The node's account field as the editor shows it, opening the editor
     * on that node as $user.
     *
     * @return array<string, mixed>
     */
    private function accountField(Workflow $workflow, string $node, ?User $user = null): array
    {
        $this->openEditor($user ?? $this->admin, $workflow, $node)->assertOk();

        return collect($this->editorProps($workflow, 'inspector.fields'))->firstWhere('name', 'credential');
    }

    /**
     * Connect an account from the node's account field, as its connect
     * button does.
     */
    private function connectFromNode(Workflow $workflow, string $node): TestResponse
    {
        return $this->post($this->editorRoute('nodes.connect-account', $workflow, ['node' => $node]), ['field' => 'credential'], ['X-Inertia' => 'true']);
    }

    /**
     * Where an Inertia visit was sent to leave the app for, such as a
     * provider's consent page.
     */
    private function leftFor(TestResponse $response): string
    {
        return (string) $response->assertStatus(409)->headers->get('X-Inertia-Location');
    }

    /**
     * @return array<string, string>
     */
    private function authorizeQuery(string $location): array
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return ['url' => strtok($location, '?'), ...$query];
    }

    public function test_connecting_github_from_a_node_creates_the_setting_and_fills_it_in(): void
    {
        $workflow = $this->issueWorkflow();

        $this->assertSame(['state' => 'connect', 'text' => 'Connect GitHub'], $this->accountField($workflow, 'issue')['account']);

        $location = $this->leftFor($this->connectFromNode($workflow, 'issue'));

        $query = $this->authorizeQuery($location);
        $this->assertSame('https://github.com/login/oauth/authorize', $query['url']);
        $this->assertSame('gh-client', $query['client_id']);
        $this->assertSame('repo admin:repo_hook', $query['scope']);
        $this->assertSame(route('integrations.oauth.callback', 'github'), $query['redirect_uri']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(0, Credential::count(), 'nothing is saved until GitHub approves');

        Http::fake([
            'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_new', 'scope' => 'repo,admin:repo_hook', 'token_type' => 'bearer']),
            'api.github.com/user' => Http::response(['login' => 'octocat']),
        ]);

        $this->actingAs($this->admin)->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => $query['state'], 'code' => 'abc']))
            ->assertRedirect(route('workspaces.workflows.edit', [$this->workspace, $workflow]))
            ->assertSessionHas('oauth_status', 'GitHub (octocat) is connected.')
            ->assertSessionHas('editor_select_node', 'issue');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://github.com/login/oauth/access_token'
            && $request['code'] === 'abc'
            && $request['client_secret'] === 'gh-secret'
            && strlen($request['code_verifier']) === 64
            && $query['code_challenge'] === rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '='));
        $credential = Credential::sole();
        $this->assertSame(['GitHub (octocat)', 'github'], [$credential->description, $credential->type]);
        $this->assertSame('gho_new', $credential->config['access_token']);
        $this->assertSame(['gho_new'], $credential->secretValues());
        $this->assertSame($credential->id, $workflow->refresh()->draft()->node('issue')->config['credential']);
        $this->assertSame(['credential.created', 'credential.connected'], AuditLog::query()->orderBy('id')->pluck('action')->all());

        $this->actingAs($this->admin)->withoutHeader('referer')->get($this->editorUrl($workflow))->assertRedirect($this->editorUrl($workflow, 'issue'));
        $this->get($this->editorUrl($workflow, 'issue'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('selected', 'issue')
                ->where('inspector.form.credential', $credential->id)
                ->where('inspector.fields', fn ($fields) => collect($fields)->firstWhere('name', 'credential')['account']['text'] === 'Connect another GitHub account')
                ->where('connectionResult', ['variant' => 'success', 'text' => 'GitHub (octocat) is connected.']));
    }

    public function test_a_second_account_with_the_same_name_gets_its_own_description(): void
    {
        Credential::factory()->for($this->workspace)->oauth('github')->create(['description' => 'GitHub (octocat)']);
        $workflow = $this->issueWorkflow();
        $this->openEditor($this->admin, $workflow, 'issue');
        $location = $this->leftFor($this->connectFromNode($workflow, 'issue'));
        Http::fake([
            'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_two']),
            'api.github.com/user' => Http::response(['login' => 'octocat']),
        ]);

        $this->actingAs($this->admin)->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => $this->authorizeQuery($location)['state'], 'code' => 'abc']));

        $this->assertSame(['GitHub (octocat)', 'GitHub (octocat) (2)'], Credential::query()->orderBy('id')->pluck('description')->all());
    }

    public function test_only_people_who_manage_authentication_can_connect_from_a_node(): void
    {
        $editor = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();

        $workflow = $this->issueWorkflow();

        $this->assertSame(['state' => 'ask_admin', 'text' => 'Ask a workspace admin to connect a GitHub account.'], $this->accountField($workflow, 'issue', $editor)['account']);
        $this->connectFromNode($workflow, 'issue')->assertForbidden();
    }

    public function test_without_the_install_app_a_github_node_points_to_credentials_and_a_google_node_says_what_to_set(): void
    {
        config(['services.github' => ['client_id' => null, 'client_secret' => null], 'services.google' => ['client_id' => null, 'client_secret' => null]]);
        Credential::factory()->for($this->workspace)->create(['description' => 'Bot token', 'type' => 'github_token', 'config' => ['token' => 'github_pat_abc']]);
        $sheet = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'sheet' => ['google.append_sheet_row', []]],
            ['start->sheet'],
        )]);

        $issue = $this->issueWorkflow();

        $this->assertNull($this->accountField($issue, 'issue')['account'], 'neither a connect button nor a note that it is not set up');
        $this->connectFromNode($issue, 'issue')->assertNotFound();

        Credential::query()->delete();
        $this->assertSame(['state' => 'add_first', 'text' => 'Add one under Credentials first.'], $this->accountField($this->issueWorkflow(), 'issue')['account']);

        $this->assertSame(
            ['state' => 'not_set_up', 'text' => 'Connecting Google isn\'t set up on this install yet. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in the environment first.'],
            $this->accountField($sheet, 'sheet')['account'],
        );
    }

    public function test_the_add_authentication_form_connects_github_instead_of_asking_for_details(): void
    {
        $this->actingAs($this->admin)
            ->get(route('workspaces.credentials', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->where('types.github.connectsWithoutDetails', true)
                ->where('types.github.isConfigured', true)
                ->where('connectUrl', route('workspaces.credentials.connect-new', $this->workspace)));

        $location = $this->leftFor($this->post(route('workspaces.credentials.connect-new', $this->workspace), ['type' => 'github'], ['X-Inertia' => 'true']));
        $this->assertSame('https://github.com/login/oauth/authorize', $this->authorizeQuery($location)['url']);
        $this->from(route('workspaces.credentials', $this->workspace))
            ->post(route('workspaces.credentials.store', $this->workspace), ['type' => 'github', 'description' => 'Release bot', 'config' => []])
            ->assertSessionHasErrors(['type']);
        $this->assertSame(0, Credential::count());

        Http::fake([
            'github.com/login/oauth/access_token' => Http::response(['access_token' => 'gho_page']),
            'api.github.com/user' => Http::response(['login' => 'release-bot']),
        ]);

        $this->actingAs($this->admin)->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => $this->authorizeQuery($location)['state'], 'code' => 'abc']))
            ->assertRedirect(route('workspaces.credentials', $this->workspace))
            ->assertSessionHas('oauth_status', 'GitHub (release-bot) is connected.')
            ->assertSessionMissing('editor_select_node');
        $this->assertSame('GitHub (release-bot)', Credential::sole()->description);
    }

    public function test_without_an_install_app_a_github_setting_brings_its_own_client(): void
    {
        config(['services.github' => ['client_id' => null, 'client_secret' => null]]);

        $this->actingAs($this->admin)
            ->get(route('workspaces.credentials', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->where('types.github.connectsWithoutDetails', false)
                ->where('types.github.callbackUrl', route('integrations.oauth.callback', 'github')));

        $this->from(route('workspaces.credentials', $this->workspace));
        $this->post(route('workspaces.credentials.store', $this->workspace), ['type' => 'github', 'description' => 'Release bot', 'config' => []])->assertSessionHasErrors(['config.client_id', 'config.client_secret']);
        $saved = $this->post(route('workspaces.credentials.store', $this->workspace), ['type' => 'github', 'description' => 'Release bot', 'config' => ['client_id' => 'Iv1.own', 'client_secret' => 'own-secret']], ['X-Inertia' => 'true']);

        $credential = Credential::sole();
        $this->assertSame(route('workspaces.credentials.connect', [$this->workspace, $credential]), $this->leftFor($saved));
        $query = $this->connect($credential);
        $this->assertSame('Iv1.own', $query['client_id']);

        Http::fake([
            'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_own']),
            'api.github.com/user' => Http::response(['login' => 'octocat']),
        ]);
        $this->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => $query['state'], 'code' => 'abc']))
            ->assertSessionHas('oauth_status');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://github.com/login/oauth/access_token'
            && $request['client_id'] === 'Iv1.own' && $request['client_secret'] === 'own-secret');
        $this->assertSame('ghu_own', $credential->refresh()->config['access_token']);
    }

    public function test_a_github_settings_own_client_wins_over_the_install_app(): void
    {
        $credential = Credential::factory()->for($this->workspace)->create(['description' => 'Own app', 'type' => 'github', 'config' => ['client_id' => 'Iv1.own', 'client_secret' => 'own-secret']]);

        $this->assertSame('Iv1.own', $this->connect($credential)['client_id']);
    }

    public function test_a_github_node_offers_tokens_and_apps_and_still_connects_accounts(): void
    {
        Credential::factory()->for($this->workspace)->create(['description' => 'Bot token', 'type' => 'github_token', 'config' => ['token' => 'github_pat_abc']]);
        Credential::factory()->for($this->workspace)->create(['description' => 'Deploy app', 'type' => 'github_app', 'config' => ['app_id' => '1', 'installation_id' => '2', 'private_key' => 'k']]);
        Credential::factory()->for($this->workspace)->httpBasic()->create(['description' => 'Intranet']);

        $field = $this->accountField($this->issueWorkflow(), 'issue');

        $this->assertSame(['Bot token', 'Deploy app'], collect($field['options'])->pluck(1)->all());
        $this->assertSame(['state' => 'connect', 'text' => 'Connect another GitHub account'], $field['account']);
    }

    public function test_a_callback_from_another_attempt_or_a_declined_consent_is_refused(): void
    {
        $credential = Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('github'), 'description' => 'github', 'type' => 'github', 'config' => []]);

        $this->actingAs($this->admin)->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => 'forged', 'code' => 'abc']))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('oauth_error');

        $query = $this->connect($credential);
        $this->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => $query['state'], 'error' => 'access_denied']))
            ->assertRedirect(route('workspaces.credentials', $this->workspace))
            ->assertSessionHas('oauth_error', 'The provider didn\'t allow the connection: access_denied');

        $this->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => $query['state'], 'code' => 'abc']))
            ->assertSessionHas('oauth_error', 'This connection attempt expired or was started by someone else. Try connecting again.');

        Http::fake(['github.com/login/oauth/access_token' => Http::response(['error' => 'bad_verification_code', 'error_description' => 'The code passed is incorrect or expired.'])]);
        $this->get(route('integrations.oauth.callback', ['type' => 'github', 'state' => $this->connect($credential)['state'], 'code' => 'stale']))
            ->assertSessionHas('oauth_error', 'The provider refused the token request: The code passed is incorrect or expired.');
        $this->assertSame([], $credential->refresh()->config);
    }

    public function test_reconnecting_needs_the_app_set_up_in_the_environment(): void
    {
        config(['services.github' => ['client_id' => null, 'client_secret' => null]]);
        $credential = Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('github'), 'description' => 'github', 'type' => 'github', 'config' => []]);

        $this->actingAs($this->admin)->get(route('workspaces.credentials.connect', [$this->workspace, $credential]))
            ->assertRedirect(route('workspaces.credentials', $this->workspace))
            ->assertSessionHas('oauth_error', 'The GitHub app isn\'t set up on this install yet. An administrator needs to set GITHUB_CLIENT_ID, GITHUB_CLIENT_SECRET in the environment.');
    }

    public function test_connecting_or_reconnecting_google_asks_to_use_sheets_and_send_email(): void
    {
        config(['services.google' => ['client_id' => 'g-client', 'client_secret' => 'g-secret']]);
        $credential = Credential::factory()->for($this->workspace)->oauth('google', ['scopes' => 'openid email https://www.googleapis.com/auth/spreadsheets'])->create(['description' => 'Google (ada@example.com)']);

        $query = $this->connect($credential);

        $this->assertSame('https://accounts.google.com/o/oauth2/v2/auth', $query['url']);
        $this->assertSame('openid email https://www.googleapis.com/auth/spreadsheets https://www.googleapis.com/auth/gmail.send', $query['scope']);
        $this->assertSame(['offline', 'consent'], [$query['access_type'], $query['prompt']]);
    }

    public function test_editors_cannot_connect_settings(): void
    {
        $editor = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
        $credential = Credential::factory()->for($this->workspace)->create(['id' => $this->settingId('github'), 'description' => 'github', 'type' => 'github', 'config' => []]);

        $this->actingAs($editor)->get(route('workspaces.credentials.connect', [$this->workspace, $credential]))->assertForbidden();
    }

    public function test_editing_a_connected_setting_keeps_its_connection(): void
    {
        $credential = Credential::factory()->for($this->workspace)->oauth('github')->create(['id' => $this->settingId('github'), 'description' => 'github']);

        $editConfig = null;
        $this->actingAs($this->admin)
            ->get(route('workspaces.credentials', $this->workspace))
            ->assertInertia(function (Assert $page) use (&$editConfig) {
                $editConfig = $page->toArray()['props']['credentials'][0]['editConfig'];
            });

        $this->from(route('workspaces.credentials', $this->workspace))
            ->put(route('workspaces.credentials.update', [$this->workspace, $credential->id]), ['type' => 'github', 'description' => 'Release bot', 'config' => $editConfig])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('workspaces.credentials', $this->workspace));

        $this->assertSame('gho_access', $credential->refresh()->config['access_token']);
        $this->assertSame('Release bot', $credential->description);
    }

    public function test_http_calls_refresh_an_expired_token_and_keep_the_refresh_token(): void
    {
        config(['services.google' => ['client_id' => 'g-client', 'client_secret' => 'g-secret']]);
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
        Credential::factory()->for($this->workspace)->oauth('google', ['access_token' => 'ya29.old', 'refresh_token' => '1//refresh', 'expires_at' => now()->subMinute()->getTimestamp()])->create(['id' => $this->settingId('sheets'), 'description' => 'sheets']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.new', 'expires_in' => 3599]),
            'sheets.googleapis.com/*' => Http::response(['ok' => true]),
        ]);

        $this->runWorkflow($this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['method' => 'GET', 'url' => 'https://sheets.googleapis.com/v4/spreadsheets/abc', 'credential' => $this->settingId('sheets')]]],
            ['start->call'],
        ), $this->workspace));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'oauth2.googleapis.com') && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === '1//refresh');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'sheets.googleapis.com') && $request->header('Authorization') === ['Bearer ya29.new']);
        $config = Credential::firstWhere('description', 'sheets')->config;
        $this->assertSame('1//refresh', $config['refresh_token']);
        $this->assertGreaterThan(now()->getTimestamp() + 3000, $config['expires_at']);
    }
}
