<?php

namespace WagRun\ManagedNodes\GitHub;

use App\Engine\Definitions\Output;

/**
 * A GitHub trigger on issues or pull requests. It holds what they share: the
 * outputs a triage workflow needs and how an issue or pull request, from a
 * poll or a webhook, becomes a run's input.
 */
abstract class GitHubItemTrigger extends GitHubTrigger
{
    /**
     * The outputs an issue and a pull request both have.
     *
     * @return list<Output>
     */
    protected function itemOutputs(): array
    {
        return [
            new Output('number', __('managed-nodes::nodes.github.number'), 'number'),
            new Output('title', __('managed-nodes::nodes.github.title'), 'string'),
            new Output('body', __('managed-nodes::nodes.github.body'), 'string'),
            new Output('url', __('managed-nodes::nodes.github.url'), 'string'),
            new Output('author', __('managed-nodes::nodes.github.author'), 'string'),
            new Output('labels', __('managed-nodes::nodes.github.labels'), 'array', __('managed-nodes::nodes.github.label_names_help')),
            new Output('state', __('managed-nodes::nodes.github.state'), 'string'),
            new Output('created_at', __('managed-nodes::nodes.github.created_at'), 'string'),
        ];
    }

    /**
     * The outputs of a pull request that isn't merged yet.
     *
     * @return list<Output>
     */
    protected function pullRequestOutputs(): array
    {
        return [
            ...$this->itemOutputs(),
            new Output('draft', __('managed-nodes::nodes.github.is_draft'), 'boolean'),
            new Output('head_branch', __('managed-nodes::nodes.github.head_branch'), 'string'),
            new Output('base_branch', __('managed-nodes::nodes.github.base_branch'), 'string'),
            new Output('repository', __('managed-nodes::nodes.github.repository'), 'string'),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    protected function labelNames(array $item): array
    {
        $labels = array_map(fn (mixed $label) => is_array($label) ? ($label['name'] ?? null) : $label, (array) ($item['labels'] ?? []));

        return array_values(array_filter($labels, fn (mixed $name) => is_string($name) && $name !== ''));
    }

    /**
     * What an issue and a pull request both give a run.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function itemEvent(array $item): array
    {
        return [
            'number' => $item['number'] ?? null,
            'title' => $item['title'] ?? null,
            'body' => $item['body'] ?? null,
            'url' => $item['html_url'] ?? null,
            'author' => $item['user']['login'] ?? null,
            'labels' => $this->labelNames($item),
            'state' => $item['state'] ?? null,
            'created_at' => $item['created_at'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $issue
     * @return array<string, mixed>
     */
    protected function issueEvent(string $repository, array $issue): array
    {
        return [...$this->itemEvent($issue), 'repository' => $repository];
    }

    /**
     * @param  array<string, mixed>  $pullRequest
     * @return array<string, mixed>
     */
    protected function pullRequestEvent(string $repository, array $pullRequest): array
    {
        return [
            ...$this->itemEvent($pullRequest),
            'draft' => (bool) ($pullRequest['draft'] ?? false),
            'head_branch' => $pullRequest['head']['ref'] ?? null,
            'base_branch' => $pullRequest['base']['ref'] ?? null,
            'repository' => $repository,
        ];
    }
}
