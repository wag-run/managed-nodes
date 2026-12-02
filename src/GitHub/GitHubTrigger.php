<?php

namespace WagRun\ManagedNodes\GitHub;

use App\Engine\Definitions\Field;
use App\Engine\EventTrigger;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Models\Workspace;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A trigger on a GitHub repository's events. It polls the REST API every few
 * minutes, which works from behind a firewall, or registers a webhook on the
 * repository, which is instant but needs GitHub to reach this install.
 *
 * A poll remembers the newest items it has seen, so it starts a run only
 * for new ones, and sends the last ETag, so an unchanged answer doesn't
 * count against GitHub's rate limit.
 */
abstract class GitHubTrigger extends Node implements EventTrigger
{
    protected const MEMORY = 300;

    /**
     * The most pages a poll that reads every page asks for.
     */
    protected const MAX_PAGES = 50;

    /**
     * Whether a poll reads every page of the list rather than the first. For
     * a list GitHub doesn't order newest first, where a new item can land on
     * any page.
     */
    protected function readsEveryPage(): bool
    {
        return false;
    }

    /**
     * The webhook events to subscribe to.
     *
     * @return list<string>
     */
    abstract protected function webhookEvents(): array;

    /**
     * The REST API path to poll, and its query.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: string, 1: array<string, mixed>}
     */
    abstract protected function pollRequest(string $repository, array $config): array;

    /**
     * The events in a poll's answer, newest first, each with an id that
     * stays the same between polls.
     *
     * @param  array<string, mixed>  $config
     * @return list<array{id: string, event: array<string, mixed>}>
     */
    abstract protected function fromPoll(mixed $body, string $repository, array $config): array;

    /**
     * The run input for one webhook delivery, or null to ignore it.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    abstract protected function fromWebhook(string $event, array $payload, string $repository, array $config): ?array;

    /**
     * Fields between the repository and how to listen.
     *
     * @return list<Field>
     */
    protected function extraInputs(): array
    {
        return [];
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function icon(): string
    {
        return 'code-bracket-square';
    }

    public function paletteGroup(): array
    {
        return [__('common.triggers'), __('common.other_apps'), __('managed-nodes::nodes.github.github')];
    }

    public function inputs(): array
    {
        return [
            new Field('credential', __('managed-nodes::nodes.github.github_connection'), Field::CREDENTIAL, required: true, credentialTypes: GitHub::CREDENTIAL_TYPES, description: __('managed-nodes::nodes.github.connect_one_under_authentication')),
            new Field('repository', __('managed-nodes::nodes.github.repository'), Field::TEXT, required: true, description: __('managed-nodes::nodes.github.owner_and_name')),
            ...$this->extraInputs(),
            new Field('listen', __('managed-nodes::nodes.github.listen_by'), Field::SELECT, required: true, default: EventTrigger::POLL, options: [
                EventTrigger::POLL => __('managed-nodes::nodes.github.checking_every_few_minutes'),
                EventTrigger::WEBHOOK => __('managed-nodes::nodes.github.a_webhook_on_the_repository'),
            ], description: __('managed-nodes::nodes.github.listen_by_help')),
            new Field('poll_minutes', __('managed-nodes::nodes.github.check_every_minutes'), Field::NUMBER, default: 5, visibleWhen: ['listen' => EventTrigger::POLL]),
        ];
    }

    public function configProblems(array $config): array
    {
        try {
            GitHub::repository($config['repository'] ?? '');
        } catch (RuntimeException $e) {
            return [$e->getMessage()];
        }

        return [];
    }

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::complete($context->triggerInput());
    }

    public function listensBy(array $config): string
    {
        return ($config['listen'] ?? EventTrigger::POLL) === EventTrigger::WEBHOOK ? EventTrigger::WEBHOOK : EventTrigger::POLL;
    }

    public function pollEvery(array $config): int
    {
        return max(1, (int) ($config['poll_minutes'] ?? 5));
    }

    public function poll(array $config, Workspace $workspace, ?array $state): array
    {
        if ($this->readsEveryPage()) {
            return $this->pollEveryPage($config, $workspace, $state);
        }

        $repository = GitHub::repository($config['repository'] ?? '');
        [$path, $query] = $this->pollRequest($repository, $config);
        $request = GitHub::request($workspace, $config['credential'] ?? null);

        if ($state !== null && filled($state['etag'] ?? null)) {
            $request->withHeaders(['If-None-Match' => $state['etag']]);
        }

        $response = $request->get($path, $query);

        if ($response->status() === 304 && $state !== null) {
            return ['events' => [], 'state' => $state];
        }

        if (! $response->successful()) {
            throw new RuntimeException(GitHub::failure($response));
        }

        $items = $this->fromPoll($response->json(), $repository, $config);
        $ids = array_column($items, 'id');
        $seen = $state === null ? $ids : (array) ($state['seen'] ?? []);
        $new = array_reverse(array_filter($items, fn (array $item) => ! in_array($item['id'], $seen, true)));

        return [
            'events' => array_column($new, 'event'),
            'state' => [
                'seen' => array_slice(array_values(array_unique([...$ids, ...$seen])), 0, self::MEMORY),
                'etag' => $response->header('ETag') ?: null,
            ],
        ];
    }

    /**
     * A poll that reads every page of the list, following GitHub's
     * rel="next" link on the same path. It sends no ETag, because an
     * unchanged first page says nothing about the others, and it remembers
     * every item it read, so none drops out of memory and looks new again.
     *
     * A trigger that has only ever read the first page notes every item on
     * its first full read and starts no runs, so items past the first page
     * aren't taken for new.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>|null  $state
     * @return array{events: list<array<string, mixed>>, state: array<string, mixed>}
     */
    protected function pollEveryPage(array $config, Workspace $workspace, ?array $state): array
    {
        $repository = GitHub::repository($config['repository'] ?? '');
        [$path, $query] = $this->pollRequest($repository, $config);
        $request = GitHub::request($workspace, $config['credential'] ?? null);
        $items = [];
        $page = 1;

        do {
            $response = $request->get($path, [...$query, 'page' => $page]);

            if (! $response->successful()) {
                throw new RuntimeException(GitHub::failure($response));
            }

            array_push($items, ...$this->fromPoll($response->json(), $repository, $config));
            $page++;
        } while (str_contains($response->header('Link'), 'rel="next"') && $page <= self::MAX_PAGES);

        $ids = array_column($items, 'id');
        $firstFullRead = $state === null || ! ($state['every_page'] ?? false);
        $seen = $firstFullRead ? $ids : (array) ($state['seen'] ?? []);
        $new = array_reverse(array_filter($items, fn (array $item) => ! in_array($item['id'], $seen, true)));

        return [
            'events' => array_column($new, 'event'),
            'state' => [
                'seen' => array_slice(array_values(array_unique([...$ids, ...$seen])), 0, max(self::MEMORY, count($ids))),
                'every_page' => true,
            ],
        ];
    }

    public function subscribe(array $config, Workspace $workspace, string $url, string $secret): array
    {
        $repository = GitHub::repository($config['repository'] ?? '');

        $response = GitHub::request($workspace, $config['credential'] ?? null)->post("/repos/{$repository}/hooks", [
            'name' => 'web',
            'active' => true,
            'events' => $this->webhookEvents(),
            'config' => ['url' => $url, 'content_type' => 'json', 'secret' => $secret, 'insecure_ssl' => '0'],
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(GitHub::failure($response));
        }

        return ['hook_id' => $response->json('id')];
    }

    public function unsubscribe(array $config, Workspace $workspace, array $subscription): void
    {
        $repository = GitHub::repository($config['repository'] ?? '');
        $response = GitHub::request($workspace, $config['credential'] ?? null)->delete("/repos/{$repository}/hooks/{$subscription['hook_id']}");

        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException(GitHub::failure($response));
        }
    }

    public function receive(array $config, Request $request, string $secret): ?array
    {
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, (string) $request->header('X-Hub-Signature-256', ''))) {
            return null;
        }

        $event = (string) $request->header('X-GitHub-Event', '');
        $payload = json_decode($request->getContent(), true);
        $repository = GitHub::repository($config['repository'] ?? '');

        if ($event === 'ping' || ! is_array($payload) || strcasecmp((string) ($payload['repository']['full_name'] ?? ''), $repository) !== 0) {
            return [];
        }

        $run = $this->fromWebhook($event, $payload, $repository, $config);

        return $run === null ? [] : [$run];
    }
}
