<?php

namespace Platform\Planner\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Planner\Models\PlannerTaskGroup;

/**
 * Legt eine neue persönliche Spalte (Task-Gruppe) in "Meine Aufgaben" an.
 */
class CreateTaskGroupTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'planner.task_groups.POST';
    }

    public function getDescription(): string
    {
        return 'Legt eine neue persönliche Spalte in "Meine Aufgaben" an. Parameter: name (required, string). Liefert task_group_id.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'Name der Spalte.'],
            ],
            'required' => ['name'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $name = trim((string) ($arguments['name'] ?? ''));
            if ($name === '') {
                return ToolResult::error('VALIDATION_ERROR', 'name ist erforderlich.');
            }
            $teamId = $context->team?->id ?? $context->user->currentTeam?->id;
            if (!$teamId) {
                return ToolResult::error('MISSING_TEAM', 'Kein Team im Kontext.');
            }

            $group = PlannerTaskGroup::create([
                'label' => $name,
                'user_id' => $context->user->id,
                'team_id' => $teamId,
                'order' => (int) PlannerTaskGroup::where('user_id', $context->user->id)->max('order') + 1,
            ]);

            return ToolResult::success([
                'id' => $group->id,
                'uuid' => $group->uuid,
                'name' => $group->label,
                'order' => $group->order,
                'message' => "Spalte '{$group->label}' angelegt.",
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Anlegen der Spalte: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'action',
            'tags' => ['planner', 'task_groups', 'my-tasks', 'create'],
            'read_only' => false,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'write',
            'idempotent' => false,
        ];
    }
}
