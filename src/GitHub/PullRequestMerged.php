<?php

namespace WagRun\ManagedNodes\GitHub;

use App\Engine\Definitions\Output;
use App\Models\Workspace;

/**
 * Starts the workflow when a pull request is merged. A pull request closed
 * without merging doesn't count.
 *
 * GitHub's list of pull requests doesn't say who merged one, so a poll asks
 * for each new merged pull request to find out.
 */
class PullRequestMerged extends GitHubItemTrigger
{
    public static function type(): string
    {
        return 'github.pull_request_merged';
    }

    public function label(): string
    {
        return __('managed-nodes::nodes.github.pull_request_merged');
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.github.pull_request_merged_description');
    }

    public function icon(): string
    {
        return 'check-circle';
    }

    public function outputs(array $config = []): array
    {
        return [
            ...$this->pullRequestOutputs(),
            new Output('merged_at', __('managed-nodes::nodes.github.merged_at'), 'string'),
            new Output('merged_by', __('managed-nodes::nodes.github.merged_by'), 'string'),
        ];
    }

    protected function webhookEvents(): array
    {
        return ['pull_request'];
    }

    protected function pollRequest(string $repository, array $config): array
    {
        return ["/repos/{$repository}/pulls", ['state' => 'closed', 'sort' => 'updated', 'direction' => 'desc', 'per_page' => 50]];
    }

    protected function fromPoll(mixed $body, string $repository, array $config): array
    {
        $merged = array_filter((array) $body, fn (mixed $pullRequest) => is_array($pullRequest) && isset($pullRequest['number']) && filled($pullRequest['merged_at'] ?? null));

        return array_values(array_map(fn (array $pullRequest) => ['id' => (string) $pullRequest['number'], 'event' => $this->mergedEvent($repository, $pullRequest)], $merged));
    }

    protected function fromWebhook(string $event, array $payload, string $repository, array $config): ?array
    {
        $pullRequest = $payload['pull_request'] ?? null;

        if ($event !== 'pull_request' || ($payload['action'] ?? null) !== 'closed' || ! is_array($pullRequest) || ! ($pullRequest['merged'] ?? false)) {
            return null;
        }

        return $this->mergedEvent($repository, $pullRequest);
    }

    public function poll(array $config, Workspace $workspace, ?array $state): array
    {
        $result = parent::poll($config, $workspace, $state);
        $repository = GitHub::repository($config['repository'] ?? '');
        $request = GitHub::request($workspace, $config['credential'] ?? null);

        $result['events'] = array_map(function (array $event) use ($request, $repository): array {
            $response = $request->get("/repos/{$repository}/pulls/{$event['number']}");

            return $response->successful() ? [...$event, 'merged_by' => $response->json('merged_by.login')] : $event;
        }, $result['events']);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $pullRequest
     * @return array<string, mixed>
     */
    protected function mergedEvent(string $repository, array $pullRequest): array
    {
        return [
            ...$this->pullRequestEvent($repository, $pullRequest),
            'merged_at' => $pullRequest['merged_at'] ?? null,
            'merged_by' => $pullRequest['merged_by']['login'] ?? null,
        ];
    }
}
