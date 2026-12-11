<?php

namespace Platform\Planner\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Planner\Enums\TaskLifecycleState;
use Platform\Planner\Models\PlannerTaskGroup;

/**
 * Listet die persönlichen Spalten (Task-Gruppen) von "Meine Aufgaben" des aktuellen Users.
 */
class ListTaskGroupsTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'planner.task_groups.GET';
    }

    public function getDescription(): string
    {
        return 'Listet die persönlichen Spalten von "Meine Aufgaben" (Task-Gruppen, task_group_id) des aktuellen Users inkl. Anzahl offener Aufgaben. Aufgaben ohne Spalte liegen in der Inbox (task_group_id=null). Verschieben: planner.tasks.PUT mit task_group_id.';
    }

    public function getSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $groups = PlannerTaskGroup::where('user_id', $context->user->id)
                ->withCount(['tasks as open_tasks_count' => fn ($q) => $q->where('lifecycle_state', TaskLifecycleState::ACTIVE->value)])
                ->orderBy('order')
                ->get()
                ->map(fn ($g) => [
                    'id' => $g->id,
                    'uuid' => $g->uuid,
                    'name' => $g->label,
                    'order' => $g->order,
                    'open_tasks_count' => $g->open_tasks_count,
                ])->values()->toArray();

            return ToolResult::success(['task_groups' => $groups, 'count' => count($groups)]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der Spalten: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['planner', 'task_groups', 'my-tasks', 'get'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'safe',
            'idempotent' => true,
        ];
    }
}
