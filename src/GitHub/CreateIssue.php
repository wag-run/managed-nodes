<?php

namespace WagRun\ManagedNodes\GitHub;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\NodeContext;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

class CreateIssue extends GitHubAction
{
    public static function type(): string
    {
        return 'github.create_issue';
    }

    public function label(): string
    {
        return __('managed-nodes::nodes.github.create_issue');
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.github.create_issue_description');
    }

    public function icon(): string
    {
        return 'exclamation-circle';
    }

    protected function actionInputs(): array
    {
        return [
            new Field('title', __('managed-nodes::nodes.github.title'), Field::TEXT, required: true, templated: true),
            new Field('body', __('managed-nodes::nodes.github.body'), Field::TEXTAREA, templated: true, description: __('managed-nodes::nodes.github.markdown_is_supported')),
            new Field('labels', __('managed-nodes::nodes.github.labels'), Field::TEXT, templated: true, description: __('managed-nodes::nodes.github.separated_by_commas')),
            new Field('assignees', __('managed-nodes::nodes.github.assignees'), Field::TEXT, templated: true, description: __('managed-nodes::nodes.github.usernames_separated_by_commas')),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('number', __('managed-nodes::nodes.github.issue_number'), 'number'),
            new Output('url', __('managed-nodes::nodes.github.url'), 'string'),
            new Output('id', __('managed-nodes::nodes.github.id'), 'number'),
        ];
    }

    protected function send(PendingRequest $github, string $repository, NodeContext $context): Response
    {
        return $github->post("/repos/{$repository}/issues", array_filter([
            'title' => (string) $context->input('title'),
            'body' => (string) $context->input('body', ''),
            'labels' => $this->listOf($context->input('labels')),
            'assignees' => $this->listOf($context->input('assignees')),
        ], fn (mixed $value) => $value !== '' && $value !== []));
    }

    protected function output(Response $response, string $repository, NodeContext $context): array
    {
        return ['number' => $response->json('number'), 'url' => $response->json('html_url'), 'id' => $response->json('id')];
    }
}
