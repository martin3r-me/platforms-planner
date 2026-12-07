<?php

namespace Platform\Planner\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Planner\Models\PlannerProject;
use Platform\Planner\Models\PlannerTask;
use Platform\Planner\Enums\TaskLifecycleState;
use Illuminate\Support\Facades\Gate;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Tool zum Abrufen eines einzelnen Projekts mit vollständiger Struktur
 * 
 * Gibt die komplette Struktur eines Projekts zurück:
 * - Alle Slots mit IDs und Aufgaben-Anzahl
 * - Backlog-Aufgaben-Anzahl
 * - Alle IDs
 */
class GetProjectTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'planner.project.GET';
    }

    public function getDescription(): string
    {
        return 'Ruft ein Projekt mit Stammdaten und Struktur (Spalten, Backlog) ab. Pflicht: project_id. Gibt zurück: Projekt-Details, alle Slots mit IDs und Aufgaben-Anzahl, Backlog-Aufgaben-Anzahl. Nutze "planner.projects.GET" um verfügbare Projekt-IDs zu sehen.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'project_id' => [
                    'type' => 'integer',
                    'description' => 'ID des Projekts (ERFORDERLICH). Nutze "planner.projects.GET" um Projekte zu finden. ("id" wird als Alias akzeptiert.)'
                ]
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

            $arguments['id'] = $arguments['project_id'] ?? $arguments['id'] ?? null;
            if (empty($arguments['id'])) {
                return ToolResult::error('VALIDATION_ERROR', 'Projekt-ID ist erforderlich. Nutze "planner.projects.GET" um Projekte zu finden.');
            }

            // Projekt holen
            $project = PlannerProject::with(['user', 'team', 'projectSlots', 'plannedTimeEntries', 'plannedPeriodEntries'])
                ->find($arguments['id']);

            if (!$project) {
                return ToolResult::error('PROJECT_NOT_FOUND', 'Das angegebene Projekt wurde nicht gefunden. Nutze "planner.projects.GET" um alle verfügbaren Projekte zu sehen.');
            }

            // Policy wie in der UI: Project::mount() nutzt authorize('view', $project)
            try {
                Gate::forUser($context->user)->authorize('view', $project);
            } catch (AuthorizationException $e) {
                return ToolResult::error('ACCESS_DENIED', 'Du hast keinen Zugriff auf dieses Projekt (Policy).');
            }

            // Staleness-Tracking: View aufzeichnen
            $project->recordView();

            // Kein Mitgliedschaftskonzept mehr — "members" = Ersteller (owner).
            $projectUsers = [[
                'user_id' => $project->user_id,
                'user_name' => $project->user->name ?? 'Unbekannt',
                'role' => 'owner',
            ]];

            // Slots mit IDs und Aufgaben-Anzahl formatieren
            $slots = $project->projectSlots()->orderBy('order')->get();
            $slotsCount = $slots->count();
            $totalTasksInSlots = $slots->sum(function($slot) {
                return $slot->tasks()->count();
            });
            
            $slotsStructure = $slots->map(function($slot) {
                $tasksCount = $slot->tasks()->count();
                $tasksOpen = $slot->tasks()->where('lifecycle_state', TaskLifecycleState::ACTIVE->value)->count();
                $tasksDone = $slot->tasks()->where('lifecycle_state', TaskLifecycleState::COMPLETED->value)->count();
                
                return [
                    'id' => $slot->id,
                    'uuid' => $slot->uuid,
                    'name' => $slot->name,
                    'order' => $slot->order,
                    'tasks_count' => $tasksCount,
                    'tasks_open' => $tasksOpen,
                    'tasks_done' => $tasksDone,
                ];
            })->values()->toArray();
            
            // Backlog-Aufgaben (Aufgaben mit Projekt, aber ohne Slot)
            $backlogTasksCount = PlannerTask::where('project_id', $project->id)
                ->whereNull('project_slot_id')
                ->count();
            $backlogTasksOpen = PlannerTask::where('project_id', $project->id)
                ->whereNull('project_slot_id')
                ->where('lifecycle_state', TaskLifecycleState::ACTIVE->value)
                ->count();
            
            // Gesamt-Aufgaben im Projekt
            $totalTasks = PlannerTask::where('project_id', $project->id)->count();

            // Entity-Links laden (via DimensionLink Bridge)
            $entityLinks = \Platform\Organization\Services\EntityDimensionBridge::linksForLinkables(
                ['project'],
                [$project->id]
            );
            $entityLinksData = $entityLinks->map(fn($l) => [
                'entity_id' => $l->entity_id,
                'entity_name' => $l->entity?->name,
                'entity_type' => $l->entity?->type?->name,
            ])->toArray();

            return ToolResult::success([
                'id' => $project->id,
                'uuid' => $project->uuid,
                'name' => $project->name,
                'title' => $project->title,
                'description' => $project->description,
                'project_type' => $project->project_type?->value,
                'kind' => $project->kind?->value,
                'lifecycle_state' => $project->lifecycle_state?->value,
                'lifecycle_state_changed_at' => $project->lifecycle_state_changed_at?->toIso8601String(),
                'team_id' => $project->team_id,
                'owner_user_id' => $project->user_id,
                'owner_name' => $project->user->name ?? 'Unbekannt',
                'members' => $projectUsers,
                'billing_method' => $project->billing_method?->value,
                'hourly_rate' => $project->hourly_rate ? (float) $project->hourly_rate : null,
                'budget_amount' => $project->budget_amount ? (float) $project->budget_amount : null,
                'currency' => $project->currency,
                'entity_links' => $entityLinksData,
                'planned_start' => $project->plannedStart()?->toDateString(),
                'planned_end' => $project->plannedEnd()?->toDateString(),
                'planned_minutes' => $project->totalPlannedMinutes(),
                'estimated_hours' => $project->totalPlannedHours(),
                'canvas' => (function () use ($project) {
                    $c = app(\Platform\Planner\Services\ProjectCanvasService::class)->forProject($project);
                    return $c ? ['canvas_id' => $c->id, 'kickoff_completed' => (bool) $c->kickoff_completed_at] : null;
                })(),
                'hint' => 'Zustand, Verlauf und Arbeit im Zusammenhang: planner.project.brief.GET.',
                'created_at' => $project->created_at->toIso8601String(),
                'last_viewed_at' => $project->last_viewed_at?->toIso8601String(),
                // Komplette Struktur-Informationen
                'structure' => [
                    'slots_count' => $slotsCount,
                    'slots' => $slotsStructure, // Alle Slots mit IDs und Aufgaben-Anzahl
                    'tasks_in_slots' => $totalTasksInSlots,
                    'backlog_tasks' => $backlogTasksCount,
                    'backlog_tasks_open' => $backlogTasksOpen,
                    'total_tasks' => $totalTasks,
                ],
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden des Projekts: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['planner', 'project', 'get'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'uuid' => ['type' => 'string'],
                    'name' => ['type' => ['string', 'null']],
                    'title' => ['type' => ['string', 'null']],
                    'description' => ['type' => ['string', 'null']],
                    'project_type' => ['type' => ['string', 'null']],
                    'kind' => ['type' => ['string', 'null']],
                    'lifecycle_state' => ['type' => ['string', 'null']],
                    'lifecycle_state_changed_at' => ['type' => ['string', 'null']],
                    'team_id' => ['type' => ['integer', 'null']],
                    'owner_user_id' => ['type' => ['integer', 'null']],
                    'owner_name' => ['type' => 'string'],
                    'members' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'user_id' => ['type' => ['integer', 'null']],
                        'user_name' => ['type' => 'string'],
                        'role' => ['type' => 'string'],
                    ]]],
                    'billing_method' => ['type' => ['string', 'null']],
                    'hourly_rate' => ['type' => ['number', 'null']],
                    'budget_amount' => ['type' => ['number', 'null']],
                    'currency' => ['type' => ['string', 'null']],
                    'entity_links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'entity_id' => ['type' => ['integer', 'null']],
                        'entity_name' => ['type' => ['string', 'null']],
                        'entity_type' => ['type' => ['string', 'null']],
                    ]]],
                    'planned_start' => ['type' => ['string', 'null']],
                    'planned_end' => ['type' => ['string', 'null']],
                    'planned_minutes' => ['type' => ['integer', 'null']],
                    'estimated_hours' => ['type' => ['number', 'null']],
                    'canvas' => ['type' => ['object', 'null'], 'properties' => [
                        'canvas_id' => ['type' => 'integer'],
                        'kickoff_completed' => ['type' => 'boolean'],
                    ]],
                    'hint' => ['type' => 'string'],
                    'created_at' => ['type' => 'string'],
                    'last_viewed_at' => ['type' => ['string', 'null']],
                    'structure' => ['type' => 'object', 'properties' => [
                        'slots_count' => ['type' => 'integer'],
                        'slots' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'id' => ['type' => 'integer'],
                            'uuid' => ['type' => 'string'],
                            'name' => ['type' => ['string', 'null']],
                            'order' => ['type' => 'integer'],
                            'tasks_count' => ['type' => 'integer'],
                            'tasks_open' => ['type' => 'integer'],
                            'tasks_done' => ['type' => 'integer'],
                        ]]],
                        'tasks_in_slots' => ['type' => 'integer'],
                        'backlog_tasks' => ['type' => 'integer'],
                        'backlog_tasks_open' => ['type' => 'integer'],
                        'total_tasks' => ['type' => 'integer'],
                    ]],
                ],
            ],
        ];
    }
}

