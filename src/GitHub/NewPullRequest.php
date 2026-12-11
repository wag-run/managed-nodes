<?php

namespace WagRun\ManagedNodes\GitHub;

/**
 * Starts the workflow when a pull request is opened in a GitHub repository.
 */
class NewPullRequest extends GitHubItemTrigger
{
    public static function type(): string
    {
        return 'github.new_pull_request';
    }

    public function label(): string
    {
        return __('managed-nodes::nodes.github.new_pull_request');
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.github.new_pull_request_description');
    }

    public function icon(): string
    {
        return 'arrow-path-rounded-square';
    }

    public function outputs(array $config = []): array
    {
        return $this->pullRequestOutputs();
    }

    protected function webhookEvents(): array
    {
        return ['pull_request'];
    }

    protected function pollRequest(string $repository, array $config): array
    {
        return ["/repos/{$repository}/pulls", ['state' => 'all', 'sort' => 'created', 'direction' => 'desc', 'per_page' => 50]];
    }

    protected function fromPoll(mixed $body, string $repository, array $config): array
    {
        $pullRequests = array_filter((array) $body, fn (mixed $pullRequest) => is_array($pullRequest) && isset($pullRequest['number']));

        return array_values(array_map(fn (array $pullRequest) => ['id' => (string) $pullRequest['number'], 'event' => $this->pullRequestEvent($repository, $pullRequest)], $pullRequests));
    }

    protected function fromWebhook(string $event, array $payload, string $repository, array $config): ?array
    {
        $pullRequest = $payload['pull_request'] ?? null;

        if ($event !== 'pull_request' || ($payload['action'] ?? null) !== 'opened' || ! is_array($pullRequest)) {
            return null;
        }

        return $this->pullRequestEvent($repository, $pullRequest);
    }
}
