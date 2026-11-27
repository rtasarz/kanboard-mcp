<?php
declare(strict_types=1);

// project_id accepts the project identifier (KB#1006).
// Run: php tests/McpServerNameResolutionTest.php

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

final class FakeProjectModel
{
    public array $projects = [
        ['id' => 2, 'name' => 'clacks', 'identifier' => 'CLACKS'],
        ['id' => 1, 'name' => 'codewedo', 'identifier' => 'CODEWEDO'],
        ['id' => 9, 'name' => 'scratch', 'identifier' => ''],
    ];

    public function getAll(): array
    {
        return $this->projects;
    }
}

final class FakeProjectScopedModel
{
    public array $calls = [];

    public function getAll($projectId): array
    {
        $this->calls[] = $projectId;
        return [];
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

    return [
        'isError' => $response['result']['isError'] ?? isset($response['error']),
        'text' => (string) ($response['result']['content'][0]['text'] ?? ''),
    ];
}

$columns = new FakeProjectScopedModel();
$swimlanes = new FakeProjectScopedModel();
$server = new McpServer(new ArrayObject([
    'projectModel' => new FakeProjectModel(),
    'columnModel' => $columns,
    'swimlaneModel' => $swimlanes,
]));

$res = callTool($server, 'get_columns', ['project_id' => 'CLACKS']);
check($res['isError'] === false && $columns->calls === [2], 'identifier resolves to project id');

$res = callTool($server, 'get_swimlanes', ['project_id' => 'CODEWEDO']);
check($res['isError'] === false && $swimlanes->calls === [1], 'identifier resolves for another tool');

$columns->calls = [];
callTool($server, 'get_columns', ['project_id' => 2]);
callTool($server, 'get_columns', ['project_id' => '2']);
check($columns->calls === [2, 2], 'numeric id and numeric string pass through');

$columns->calls = [];
$res = callTool($server, 'get_columns', ['project_id' => 'clacks']);
check($res['isError'] === false && $columns->calls === [2], 'identifier match ignores case');

$res = callTool($server, 'get_columns', ['project_id' => 'NOPE']);
check(
    $res['isError'] === true
        && str_contains($res['text'], 'NOPE')
        && str_contains($res['text'], 'CLACKS')
        && str_contains($res['text'], 'CODEWEDO'),
    'unknown identifier errors with the valid identifiers'
);

$columns->calls = [];
$res = callTool($server, 'get_columns', ['project_id' => '']);
check($res['isError'] === true && $columns->calls === [], 'empty string does not match a project without identifier');

final class FakeNamedModel
{
    public array $removed = [];

    public function __construct(private array $byProject, private string $field)
    {
    }

    public function getAll($projectId): array
    {
        return array_map(
            fn(array $row): array => ['id' => $row[0], $this->field => $row[1]],
            $this->byProject[$projectId] ?? []
        );
    }

    public function remove($id): bool
    {
        $this->removed[] = $id;
        return true;
    }
}

final class FakeTaskFinderModel
{
    public function getProjectId(int $taskId): int
    {
        return $taskId === 100 ? 2 : 0;
    }
}

final class FakeRecorder
{
    public array $calls = [];

    public function update(array $values): bool
    {
        $this->calls[] = $values;
        return true;
    }

    public function moveToProject(...$arguments): bool
    {
        $this->calls[] = $arguments;
        return true;
    }
}

$columns = new FakeNamedModel([
    2 => [[5, 'Backlog'], [6, 'Ready'], [8, 'Done']],
    1 => [[40, 'Todo']],
    3 => [[20, 'Ready'], [21, 'ready']],
], 'title');
$categories = new FakeNamedModel([2 => [[11, 'Idea'], [12, 'Bug']]], 'name');
$modification = new FakeRecorder();
$projectMove = new FakeRecorder();
$server = new McpServer(new ArrayObject([
    'projectModel' => new FakeProjectModel(),
    'columnModel' => $columns,
    'categoryModel' => $categories,
    'taskFinderModel' => new FakeTaskFinderModel(),
    'taskModificationModel' => $modification,
    'taskProjectMoveModel' => $projectMove,
]));

$res = callTool($server, 'update_task', ['task_id' => 100, 'column_id' => 'Ready', 'category_id' => 'Bug']);
check(
    $res['isError'] === false
        && ($modification->calls[0]['column_id'] ?? null) === 6
        && ($modification->calls[0]['category_id'] ?? null) === 12,
    "update_task resolves column title and category name in the task's project"
);

$res = callTool($server, 'move_task_to_project', ['task_id' => 100, 'project_id' => 'CODEWEDO', 'column_id' => 'Todo']);
check($res['isError'] === false && ($projectMove->calls[0][3] ?? null) === 40, 'project_id wins over the task project');

$res = callTool($server, 'delete_column', ['project_id' => 'CLACKS', 'column_id' => 'Done']);
check($res['isError'] === false && $columns->removed === [8], 'delete_column resolves title with project_id');

$res = callTool($server, 'delete_category', ['project_id' => 2, 'category_id' => 'Idea']);
check($res['isError'] === false && $categories->removed === [11], 'delete_category resolves name with project_id');

$res = callTool($server, 'delete_column', ['column_id' => 'Done']);
check($res['isError'] === true && $columns->removed === [8], 'column title without project context is rejected');

$res = callTool($server, 'delete_column', ['task_id' => 100, 'column_id' => 'Done']);
check($res['isError'] === true && $columns->removed === [8], 'delete_column ignores task_id as project context');

$res = callTool($server, 'delete_category', ['task_id' => 100, 'category_id' => 'Idea']);
check($res['isError'] === true && $categories->removed === [11], 'delete_category ignores task_id as project context');

$res = callTool($server, 'delete_column', ['project_id' => 2, 'column_id' => 'Doing']);
check(
    $res['isError'] === true && str_contains($res['text'], 'Backlog') && str_contains($res['text'], 'Ready'),
    'unknown column title errors with the valid titles'
);

$res = callTool($server, 'delete_column', ['project_id' => 2, 'column_id' => 'ready']);
check($res['isError'] === false && $columns->removed === [8, 6], 'column title match ignores case');

$res = callTool($server, 'delete_column', ['project_id' => 3, 'column_id' => 'READY']);
check(
    $res['isError'] === true
        && $columns->removed === [8, 6]
        && str_contains($res['text'], 'Ready (#20)')
        && str_contains($res['text'], 'ready (#21)'),
    'case-only twins are ambiguous and the error lists their ids'
);

$res = callTool($server, 'delete_category', ['project_id' => 2, 'category_id' => 'Feature']);
check(
    $res['isError'] === true && str_contains($res['text'], 'Idea') && str_contains($res['text'], 'Bug'),
    'unknown category name errors with the valid names'
);

$res = callTool($server, 'delete_column', ['column_id' => '6']);
check($res['isError'] === false && $columns->removed === [8, 6, 6], 'numeric column_id string passes through without project');

echo "\n$checks checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
