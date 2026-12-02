<?php

namespace WagRun\ManagedNodes\Tests;

use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GitHubCredentialsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Approved packages are disabled until an organization enables them.
        Organization::creating(fn (Organization $organization) => $organization->enabled_node_packages = ['wag-run/managed-nodes/github', 'wag-run/managed-nodes/google']);
    }

    public function test_a_github_app_takes_a_long_private_key_in_a_text_area_and_a_numeric_installation_id(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $privateKey = "-----BEGIN RSA PRIVATE KEY-----\n".str_repeat('A', 5000)."\n-----END RSA PRIVATE KEY-----";

        $page = Livewire::actingAs($admin)
            ->test('pages::workspaces.credentials', ['workspace' => $workspace])
            ->set('type', 'github_app')
            ->assertSeeHtml('wire:model="config.private_key"')
            ->set('description', 'Deploy app')
            ->set('config.app_id', '123')
            ->set('config.installation_id', 'my-org')
            ->set('config.private_key', $privateKey)
            ->call('save')
            ->assertHasErrors(['config.installation_id' => 'regex'])
            ->set('config.installation_id', '456')
            ->call('save')
            ->assertHasNoErrors();

        $credential = Credential::sole();
        $this->assertSame(['123', '456', $privateKey], [$credential->config['app_id'], $credential->config['installation_id'], $credential->config['private_key']]);

        $page->call('edit', $credential->id)->set('description', 'Deploy app (org)')->call('save')->assertHasNoErrors();

        $this->assertSame($privateKey, $credential->refresh()->config['private_key']);
    }

    public function test_the_list_leaves_out_optional_fields_that_are_empty(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        Credential::factory()->for($workspace)->oauth('github')->create(['description' => 'Install app']);
        Credential::factory()->for($workspace)->oauth('github', ['client_id' => 'Iv1.own', 'client_secret' => 'own-secret'])->create(['description' => 'Own app']);

        $html = Livewire::actingAs($admin)->test('pages::workspaces.credentials', ['workspace' => $workspace])->html();

        $this->assertSame(1, substr_count($html, '>Client ID</dt>'));
        $this->assertStringContainsString('Iv1.own', $html);
    }
}
