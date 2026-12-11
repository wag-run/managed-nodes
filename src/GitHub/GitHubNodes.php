<?php

namespace WagRun\ManagedNodes\GitHub;

use App\Engine\NodePackage;

/**
 * The GitHub triggers and actions, and the ways to sign in to GitHub.
 */
class GitHubNodes extends NodePackage
{
    public function name(): string
    {
        return 'wag-run/managed-nodes/github';
    }

    public function composerPackage(): string
    {
        return 'wag-run/managed-nodes';
    }

    public function label(): string
    {
        return 'GitHub';
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.github.package_description');
    }

    public function nodes(): array
    {
        return [
            NewTag::class,
            NewRelease::class,
            WorkflowRunFailed::class,
            NewIssue::class,
            NewPullRequest::class,
            PullRequestMerged::class,
            LabelAdded::class,
            CreateIssue::class,
            AddComment::class,
            CreateRelease::class,
            RunActionsWorkflow::class,
        ];
    }

    public function credentialTypes(): array
    {
        return [new GitHubOAuth, new GitHubToken, new GitHubApp];
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../../lang', 'managed-nodes');

        parent::boot();
    }
}
