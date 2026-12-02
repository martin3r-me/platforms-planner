<?php

namespace Platform\Planner\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Planner\Models\PlannerProject;
use Illuminate\Support\Facades\Gate;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Tool zum Wiederherstellen soft-gelöschter Projekte im Planner-Modul
 */
class RestoreProjectTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'planner.projects.RESTORE';
    }

    public function getDescription(): string
    {
        return 'Stellt ein soft-gelöschtes Projekt wieder her (inkl. seiner soft-gelöschten Aufgaben und Canvases). Parameter: project_id (required, integer). Kandidaten findest du mit planner.projects.GET deleted="only". Nur Owner/Admin. Hard-gelöschte (Purge) Projekte sind nicht wiederherstellbar.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'project_id' => [
                    'type' => 'integer',
                    'description' => 'ID des soft-gelöschten Projekts (ERFORDERLICH). Finde es mit planner.projects.GET deleted="only".'
                ],
            ],
            'required' => ['project_id']
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (!$context->user) {
                return ToolResult::error('AUTH_ERROR', 'Kein User im Kontext gefunden.');
            }

            $projectId = (int) ($arguments['project_id'] ?? 0);
            if ($projectId <= 0) {
                return ToolResult::error('VALIDATION_ERROR', 'project_id ist erforderlich.');
            }

            $project = PlannerProject::withTrashed()->find($projectId);
            if (!$project) {
                return ToolResult::error('PROJECT_NOT_FOUND', 'Das angegebene Projekt wurde nicht gefunden (evtl. hart gelöscht).');
            }

            try {
                Gate::forUser($context->user)->authorize('restore', $project);
            } catch (AuthorizationException $e) {
                return ToolResult::error('ACCESS_DENIED', 'Du darfst dieses Projekt nicht wiederherstellen (nur Owner/Admin).');
            }

            if (!$project->trashed()) {
                return ToolResult::error('NOT_DELETED', "Projekt '{$project->name}' ist nicht gelöscht.");
            }

            $project->restore();

            if (method_exists($project, 'logActivity')) {
                $project->logActivity("Projekt '{$project->name}' wiederhergestellt durch {$context->user->name}.");
            }

            try {
                app(\Platform\Core\Services\ToolCacheService::class)
                    ?->invalidate('planner.projects.GET', $context->user->id, $project->team_id);
            } catch (\Throwable $e) {
                // Cache-Invalidierung ist nicht kritisch
            }

            return ToolResult::success([
                'project_id' => $project->id,
                'project_name' => $project->name,
                'lifecycle_state' => $project->lifecycle_state?->value,
                'message' => "Projekt '{$project->name}' wurde wiederhergestellt (inkl. Aufgaben und Canvases).",
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Wiederherstellen des Projekts: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'action',
            'tags' => ['planner', 'projects', 'restore'],
            'read_only' => false,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'write',
            'idempotent' => false,
        ];
    }
}
