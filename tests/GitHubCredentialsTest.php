<?php

namespace WagRun\ManagedNodes\Tests;

use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GitHubCredentialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_github_app_takes_a_long_private_key_in_a_text_area_and_a_numeric_installation_id(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $privateKey = "-----BEGIN RSA PRIVATE KEY-----\n".str_repeat('A', 5000)."\n-----END RSA PRIVATE KEY-----";

        $this->actingAs($admin)
            ->get(route('workspaces.credentials', $workspace))
            ->assertInertia(fn (Assert $page) => $page->component('workspaces/credentials')
                ->where('types.github_app.fields', fn ($fields) => collect($fields)->firstWhere('name', 'private_key')['multiline'] === true));

        $this->from(route('workspaces.credentials', $workspace));
        $store = fn (string $installationId) => $this->post(route('workspaces.credentials.store', $workspace), ['type' => 'github_app', 'description' => 'Deploy app', 'config' => ['app_id' => '123', 'installation_id' => $installationId, 'private_key' => $privateKey]]);

        $store('my-org')->assertSessionHasErrors(['config.installation_id']);
        $this->assertSame(0, Credential::count());
        $store('456')->assertSessionHasNoErrors();

        $credential = Credential::sole();
        $this->assertSame(['123', '456', $privateKey], [$credential->config['app_id'], $credential->config['installation_id'], $credential->config['private_key']]);

        $this->put(route('workspaces.credentials.update', [$workspace, $credential->id]), ['type' => 'github_app', 'description' => 'Deploy app (org)', 'config' => ['app_id' => '123', 'installation_id' => '456', 'private_key' => '']])
            ->assertSessionHasNoErrors();

        $this->assertSame($privateKey, $credential->refresh()->config['private_key']);
        $this->assertSame('Deploy app (org)', $credential->description);
    }

    public function test_a_github_connection_labels_its_own_client_secret(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->get(route('workspaces.credentials', $workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->where('types.github.fields', fn ($fields) => collect($fields)->firstWhere('name', 'client_secret')['label'] === __('common.client_secret')));
    }

    public function test_the_list_leaves_out_optional_fields_that_are_empty(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        Credential::factory()->for($workspace)->oauth('github')->create(['description' => 'Install app']);
        Credential::factory()->for($workspace)->oauth('github', ['client_id' => 'Iv1.own', 'client_secret' => 'own-secret'])->create(['description' => 'Own app']);

        $this->actingAs($admin)
            ->get(route('workspaces.credentials', $workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->where('credentials.0.description', 'Install app')
                ->where('credentials.0.fields', fn ($fields) => ! collect($fields)->contains('name', 'client_id'))
                ->where('credentials.1.description', 'Own app')
                ->where('credentials.1.fields', fn ($fields) => collect($fields)->firstWhere('name', 'client_id')['value'] === 'Iv1.own'));
    }
}
