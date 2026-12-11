<?php

namespace WagRun\ManagedNodes\GitHub;

use App\Engine\Definitions\Output;

/**
 * Starts the workflow when an issue is opened in a GitHub repository. Pull
 * requests don't count, though GitHub lists them with the issues.
 */
class NewIssue extends GitHubItemTrigger
{
    public static function type(): string
    {
        return 'github.new_issue';
    }

    public function label(): string
    {
        return __('managed-nodes::nodes.github.new_issue');
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.github.new_issue_description');
    }

    public function icon(): string
    {
        return 'exclamation-circle';
    }

    public function outputs(array $config = []): array
    {
        return [...$this->itemOutputs(), new Output('repository', __('managed-nodes::nodes.github.repository'), 'string')];
    }

    protected function webhookEvents(): array
    {
        return ['issues'];
    }

    protected function pollRequest(string $repository, array $config): array
    {
        return ["/repos/{$repository}/issues", ['state' => 'all', 'sort' => 'created', 'direction' => 'desc', 'per_page' => 50]];
    }

    protected function fromPoll(mixed $body, string $repository, array $config): array
    {
        $issues = array_filter((array) $body, fn (mixed $issue) => is_array($issue) && isset($issue['number']) && ! isset($issue['pull_request']));

        return array_values(array_map(fn (array $issue) => ['id' => (string) $issue['number'], 'event' => $this->issueEvent($repository, $issue)], $issues));
    }

    protected function fromWebhook(string $event, array $payload, string $repository, array $config): ?array
    {
        $issue = $payload['issue'] ?? null;

        if ($event !== 'issues' || ($payload['action'] ?? null) !== 'opened' || ! is_array($issue) || isset($issue['pull_request'])) {
            return null;
        }

        return $this->issueEvent($repository, $issue);
    }
}
