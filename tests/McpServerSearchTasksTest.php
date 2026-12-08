<?php
declare(strict_types=1);

// RPC wiring tests for search_tasks (KB#557).
// Mocks the Kanboard container models and drives McpServer::handleRequest.
// Run: php tests/McpServerSearchTasksTest.php

use Kanboard\Filter\TaskProjectFilter;
use Kanboard\Plugin\ModelContextProtocol\Core\McpServer;

require __DIR__ . '/bootstrap.php';

$checks = 0;
$failures = 0;

function check(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures++;
        echo "FAIL: $label\n";
    } else {
        echo "ok:   $label\n";
    }
}

final class FakeTaskLexer
{
    public array $queries = [];
    public array $filters = [];
    public array $results = [];

    public function build($query): self
    {
        $this->queries[] = $query;

        return $this;
    }

    public function withFilter($filter): self
    {
        $this->filters[] = $filter;

        return $this;
    }

    public function toArray(): array
    {
        return $this->results;
    }
}

final class FakeTaskTagModel
{
    public array $byTask = [];

    public function getTagsByTaskIds($taskIds): array
    {
        $out = [];
        foreach ($taskIds as $id) {
            $id = (int) $id;
            if (!isset($this->byTask[$id])) {
                continue;
            }
            $out[$id] = [];
            foreach ($this->byTask[$id] as $row) {
                $out[$id][] = $row + ['task_id' => $id];
            }
        }

        return $out;
    }
}

final class FakeTaskLinkModel
{
    public array $byTask = [];

    public function getAll($taskId): array
    {
        return $this->byTask[(int) $taskId] ?? [];
    }
}

final class FakeTaskFileModel
{
    public array $byTask = [];

    public function getAll($taskId): array
    {
        return $this->byTask[(int) $taskId] ?? [];
    }
}

function callTool(McpServer $server, string $name, array $arguments = []): array
{
    $response = $server->handleRequest([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $name, 'arguments' => $arguments],
    ]);

    if (!isset($response['result']['content'][0]['text']) || isset($response['error'])) {
        return ['isError' => true, 'text' => null, 'data' => null];
    }

    return [
        'isError' => $response['result']['isError'] ?? false,
        'text' => $response['result']['content'][0]['text'],
        'data' => json_decode($response['result']['content'][0]['text'], true),
    ];
}

function sorted(array $keys): array
{
    sort($keys);

    return $keys;
}

function sortedKeys(array $row): array
{
    return sorted(array_keys($row));
}

$taskRow = fn (int $id, string $title): array => [
    'id' => $id,
    'title' => $title,
    'description' => "About $title",
    'project_id' => 2,
    'is_active' => true,
    'column_name' => 'Ready',
    'swimlane_name' => 'Current',
    'category_name' => 'Task',
    'nb_comments' => 0,
    'nb_files' => 0,
    'recurrence_status' => 0,
    'assignee_email' => 'someone@example.org',
];
$briefKeys = ['category_name', 'column_name', 'id', 'is_active', 'nb_comments', 'nb_files', 'swimlane_name', 'tags', 'title'];

$lexer = new FakeTaskLexer();
$lexer->results = [$taskRow(50, 'Tagged'), $taskRow(51, 'Bare')];
$taskTag = new FakeTaskTagModel();
$taskTag->byTask[50] = [
    ['id' => 1, 'name' => 'core', 'color_id' => 'yellow'],
    ['id' => 6, 'name' => 'dev', 'color_id' => null],
];
$taskFile = new FakeTaskFileModel();
$taskFile->byTask[50] = [
    ['id' => 8, 'name' => 'shot.png', 'path' => 'tasks/8', 'is_image' => 1],
];
$taskLink = new FakeTaskLinkModel();
$taskLink->byTask[50] = [
    [
        'id' => 7,
        'task_id' => 51,
        'label' => 'is a parent of',
        'title' => 'Bare',
        'project_id' => 2,
        'is_active' => 1,
    ],
];

$server = new McpServer(new ArrayObject([
    'taskLexer' => $lexer,
    'taskTagModel' => $taskTag,
    'taskLinkModel' => $taskLink,
    'taskFileModel' => $taskFile,
]));

$listResponse = $server->handleRequest([
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'tools/list',
    'params' => [],
]);
$toolNames = array_column($listResponse['result']['tools'] ?? [], 'name');
check(in_array('search_tasks', $toolNames, true), 'tools/list exposes search_tasks');
check(!in_array('get_tasks', $toolNames, true), 'tools/list does not expose get_tasks');

foreach ($listResponse['result']['tools'] as $tool) {
    if ($tool['name'] === 'search_tasks') {
        check(($tool['inputSchema']['required'] ?? []) === ['project_id', 'query'], 'search_tasks requires project_id and query');
        check(isset($tool['inputSchema']['properties']['include_links']), 'search_tasks declares include_links');
        check(
            ($tool['inputSchema']['properties']['detail']['enum'] ?? null) === ['brief', 'description', 'full'],
            'search_tasks declares detail enum'
        );
        $qdesc = (string) ($tool['inputSchema']['properties']['query']['description'] ?? '');
        check(str_contains($qdesc, 'status:open|closed'), 'search_tasks query description lists status filters');
        check(!str_contains($qdesc, 'query language'), 'search_tasks query description is not vague');
    }
}

$res = callTool($server, 'search_tasks', ['project_id' => 2, 'query' => 'status:open tag:core']);
check($res['isError'] === false && count($res['data'] ?? []) === 2, 'search_tasks returns lexer hits');
check($lexer->queries === ['status:open tag:core'], 'search_tasks forwards query to taskLexer');
check(
    isset($lexer->filters[0]) && $lexer->filters[0] instanceof TaskProjectFilter && $lexer->filters[0]->value === 2,
    'search_tasks scopes with TaskProjectFilter(project_id)'
);
check(($res['data'][0]['tags'] ?? null) === $taskTag->byTask[50], 'search_tasks attaches tags to tagged task');
check(($res['data'][1]['tags'] ?? null) === [], 'search_tasks attaches tags: [] to untagged task');
check(!isset($res['data'][0]['tags'][0]['task_id']), 'search_tasks tag rows omit task_id');
check(sortedKeys($res['data'][0] ?? []) === $briefKeys, 'search_tasks defaults to brief rows');

$res = callTool($server, 'search_tasks', ['project_id' => 2, 'query' => 'status:open', 'detail' => 'description']);
check(sortedKeys($res['data'][0] ?? []) === sorted([...$briefKeys, 'description']), 'detail description adds description to brief');

$res = callTool($server, 'search_tasks', ['project_id' => 2, 'query' => 'status:open', 'detail' => 'full']);
check(($res['data'][0]['recurrence_status'] ?? null) === 0, 'detail full keeps all task fields');
check(($res['data'][0]['attachments'] ?? null) === [['id' => 8, 'name' => 'shot.png']], 'search_tasks attaches attachments {id, name}');
check(($res['data'][1]['attachments'] ?? null) === [], 'search_tasks attaches attachments: [] when none');
check(!isset($res['data'][0]['attachments'][0]['path']), 'search_tasks attachment rows omit path');
check(!array_key_exists('links', $res['data'][0] ?? []), 'search_tasks omits links by default');

$res = callTool($server, 'search_tasks', ['project_id' => 2, 'query' => 'status:open', 'include_links' => true]);
$expectedLink = [
    [
        'id' => 7,
        'opposite_task_id' => 51,
        'label' => 'is a parent of',
        'title' => 'Bare',
        'project_id' => 2,
    ],
];
check(($res['data'][0]['links'] ?? null) === $expectedLink, 'include_links attaches normalized links');
check(($res['data'][1]['links'] ?? null) === [], 'include_links on unlinked task is links: []');
check(!isset($res['data'][0]['links'][0]['task_id']), 'include_links remaps task_id alias to opposite_task_id');
check(sortedKeys($res['data'][0] ?? []) === sorted([...$briefKeys, 'links']),'include_links adds links to brief rows');

$res = callTool($server, 'search_tasks', ['project_id' => 2, 'query' => 'status:open', 'detail' => 'everything']);
check($res['isError'] === true, 'search_tasks rejects unknown detail');

$lexer->queries = [];
$lexer->filters = [];
$lexer->results = [];
$res = callTool($server, 'search_tasks', ['project_id' => 2, 'query' => '']);
check($res['isError'] === false && $res['data'] === [], 'search_tasks allows empty query and returns []');
check($lexer->queries === [''], 'search_tasks forwards empty query');

$res = callTool($server, 'search_tasks', ['project_id' => 2]);
check($res['isError'] === true, 'search_tasks rejects missing query');
$res = callTool($server, 'search_tasks', ['project_id' => 2, 'query' => 1]);
check($res['isError'] === true, 'search_tasks rejects non-string query');
$res = callTool($server, 'search_tasks', ['project_id' => 0, 'query' => 'status:open']);
check($res['isError'] === true, 'search_tasks rejects non-positive project_id');
$res = callTool($server, 'search_tasks', ['query' => 'status:open']);
check($res['isError'] === true, 'search_tasks rejects missing project_id');

echo "\n$checks checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
