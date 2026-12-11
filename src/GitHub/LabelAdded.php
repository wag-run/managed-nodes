<?php

namespace WagRun\ManagedNodes\GitHub;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;

/**
 * Starts the workflow when a label is added to an issue or a pull request,
 * optionally only for one label.
 *
 * A poll reads the repository's issue events, which GitHub lists newest
 * first, and keeps the ones that added a label.
 */
class LabelAdded extends GitHubItemTrigger
{
    public static function type(): string
    {
        return 'github.label_added';
    }

    public function label(): string
    {
        return __('managed-nodes::nodes.github.label_added');
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.github.label_added_description');
    }

    public function icon(): string
    {
        return 'tag';
    }

    protected function extraInputs(): array
    {
        return [new Field('label', __('managed-nodes::nodes.github.label'), Field::TEXT, description: __('managed-nodes::nodes.github.label_filter_help'))];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('label', __('managed-nodes::nodes.github.label'), 'string'),
            new Output('item_type', __('managed-nodes::nodes.github.item_type'), 'string', __('managed-nodes::nodes.github.item_type_help')),
            new Output('number', __('managed-nodes::nodes.github.number'), 'number'),
            new Output('title', __('managed-nodes::nodes.github.title'), 'string'),
            new Output('url', __('managed-nodes::nodes.github.url'), 'string'),
            new Output('labels', __('managed-nodes::nodes.github.labels'), 'array', __('managed-nodes::nodes.github.label_names_help')),
            new Output('labeled_by', __('managed-nodes::nodes.github.labeled_by'), 'string'),
            new Output('repository', __('managed-nodes::nodes.github.repository'), 'string'),
        ];
    }

    protected function webhookEvents(): array
    {
        return ['issues', 'pull_request'];
    }

    protected function pollRequest(string $repository, array $config): array
    {
        return ["/repos/{$repository}/issues/events", ['per_page' => 100]];
    }

    protected function fromPoll(mixed $body, string $repository, array $config): array
    {
        $events = array_filter((array) $body, fn (mixed $event) => is_array($event)
            && isset($event['id'])
            && ($event['event'] ?? null) === 'labeled'
            && is_array($event['issue'] ?? null)
            && $this->wanted((string) ($event['label']['name'] ?? ''), $config));

        return array_values(array_map(fn (array $event) => [
            'id' => (string) $event['id'],
            'event' => $this->event($repository, $event['label']['name'], $event['issue'], isset($event['issue']['pull_request']), $event['actor']['login'] ?? null),
        ], $events));
    }

    protected function fromWebhook(string $event, array $payload, string $repository, array $config): ?array
    {
        $item = $payload[$event === 'pull_request' ? 'pull_request' : 'issue'] ?? null;
        $label = (string) ($payload['label']['name'] ?? '');

        if (! in_array($event, ['issues', 'pull_request'], true) || ($payload['action'] ?? null) !== 'labeled' || ! is_array($item) || ! $this->wanted($label, $config)) {
            return null;
        }

        if ($event === 'issues' && isset($item['pull_request'])) {
            return null;
        }

        return $this->event($repository, $label, $item, $event === 'pull_request', $payload['sender']['login'] ?? null);
    }

    /**
     * Whether the label is the one this trigger is set to, ignoring case, or
     * any label when none is set.
     *
     * @param  array<string, mixed>  $config
     */
    protected function wanted(string $label, array $config): bool
    {
        $wanted = trim((string) ($config['label'] ?? ''));

        return $label !== '' && ($wanted === '' || strcasecmp($label, $wanted) === 0);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function event(string $repository, string $label, array $item, bool $isPullRequest, ?string $labeledBy): array
    {
        return [
            'label' => $label,
            'item_type' => $isPullRequest ? 'pull_request' : 'issue',
            'number' => $item['number'] ?? null,
            'title' => $item['title'] ?? null,
            'url' => $item['html_url'] ?? null,
            'labels' => $this->labelNames($item),
            'labeled_by' => $labeledBy,
            'repository' => $repository,
        ];
    }
}
