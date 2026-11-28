<?php
declare(strict_types=1);

// Rejected creates/renames and missing tasks are tool errors (KB#1007).
// Run: php tests/McpServerRejectedChangesTest.php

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

final class FakeColumnModel
{
    public array $created = [];
    public array $updated = [];
    public mixed $createResult = 50;
    public bool $updateResult = true;

    public function __construct(private array $rows)
    {
    }

    public function getAll($projectId): array
    {
        return array_values(array_filter($this->rows, fn(array $row): bool => $row['project_id'] === (int) $projectId));
    }

    public function getById($id): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['id'] === (int) $id) {
                return $row + ['task_limit' => 0, 'description' => '', 'hide_in_dashboard' => 0];
            }
        }
        return null;
    }

    public function create(...$arguments): mixed
    {
        $this->created[] = $arguments;
        return $this->createResult;
    }

    public function update(...$arguments): bool
    {
        $this->updated[] = $arguments;
        return $this->updateResult;
    }
}

final class FakeCategoryModel
{
    public array $created = [];
    public array $updated = [];
    public mixed $createResult = 60;

    public function __construct(private array $rows)
    {
    }

    public function getAll($projectId): array
    {
        return array_values(array_filter($this->rows, fn(array $row): bool => $row['project_id'] === (int) $projectId));
    }

    public function getById($id): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['id'] === (int) $id) {
                return $row;
            }
        }
        return null;
    }

    public function create(array $values): mixed
    {
        $this->created[] = $values;
        return $this->createResult;
    }

    public function update(array $values): bool
    {
        $this->updated[] = $values;
        return true;
    }
}

final class FakeMissingTaskFinder
{
    public function getById($id): ?array
    {
        return null;
    }

    public function getDetails($id): ?array
    {
        return null;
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

$columns = new FakeColumnModel([
    ['id' => 5, 'project_id' => 2, 'title' => 'Backlog'],
    ['id' => 6, 'project_id' => 2, 'title' => 'Ready'],
    ['id' => 40, 'project_id' => 1, 'title' => 'Review'],
]);
$categories = new FakeCategoryModel([
    ['id' => 11, 'project_id' => 2, 'name' => 'Idea'],
    ['id' => 12, 'project_id' => 2, 'name' => 'Bug'],
]);
$server = new McpServer(new ArrayObject([
    'columnModel' => $columns,
    'categoryModel' => $categories,
    'taskFinderModel' => new FakeMissingTaskFinder(),
]));

$res = callTool($server, 'create_column', ['project_id' => 2, 'title' => 'ready']);
check(
    $res['isError'] === true && str_contains($res['text'], 'already exists') && str_contains($res['text'], 'Ready (#6)') && $columns->created === [],
    'create_column rejects a title that exists in any case'
);

$res = callTool($server, 'create_column', ['project_id' => 2, 'title' => 'Review']);
check($res['isError'] === false && count($columns->created) === 1, 'create_column allows a title used only in another project');

$columns->createResult = false;
$res = callTool($server, 'create_column', ['project_id' => 2, 'title' => 'Doing']);
check($res['isError'] === true, 'create_column reports a failed create as an error');

$res = callTool($server, 'update_column', ['column_id' => 6, 'title' => 'BACKLOG']);
check(
    $res['isError'] === true && str_contains($res['text'], 'Backlog (#5)') && $columns->updated === [],
    'update_column rejects renaming to another column title in any case'
);

$res = callTool($server, 'update_column', ['column_id' => 6, 'title' => 'READY']);
check($res['isError'] === false && count($columns->updated) === 1, 'update_column allows changing the case of its own title');

$res = callTool($server, 'update_column', ['column_id' => 6, 'description' => 'next up']);
check($res['isError'] === false && count($columns->updated) === 2, 'update_column without title is not a rename');

$columns->updateResult = false;
$res = callTool($server, 'update_column', ['column_id' => 6, 'description' => 'next up']);
check($res['isError'] === true, 'update_column reports a failed update as an error');

$res = callTool($server, 'create_category', ['project_id' => 2, 'name' => 'BUG']);
check(
    $res['isError'] === true && str_contains($res['text'], 'Bug (#12)') && $categories->created === [],
    'create_category rejects a name that exists in any case'
);

$res = callTool($server, 'create_category', ['project_id' => 2, 'name' => 'Feature']);
check($res['isError'] === false && count($categories->created) === 1, 'create_category allows a new name');

$categories->createResult = false;
$res = callTool($server, 'create_category', ['project_id' => 2, 'name' => 'Chore']);
check($res['isError'] === true, 'create_category reports a failed create as an error');

$res = callTool($server, 'update_category', ['category_id' => 11, 'name' => 'bug']);
check(
    $res['isError'] === true && str_contains($res['text'], 'Bug (#12)') && $categories->updated === [],
    'update_category rejects renaming to another category name in any case'
);

$res = callTool($server, 'update_category', ['category_id' => 11, 'name' => 'IDEA']);
check($res['isError'] === false && count($categories->updated) === 1, 'update_category allows changing the case of its own name');

$res = callTool($server, 'get_task_details', ['task_id' => 999]);
check($res['isError'] === true && str_contains($res['text'], 'not found'), 'get_task_details reports a missing task as an error');

$res = callTool($server, 'get_task_details', ['task_id' => 999, 'verbose' => true]);
check($res['isError'] === true && str_contains($res['text'], 'not found'), 'verbose get_task_details reports a missing task as an error');

echo "\n$checks checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
