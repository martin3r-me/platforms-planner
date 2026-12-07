<?php

namespace Platform\Planner\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Tools\Concerns\HasStandardGetOperations;
use Platform\Planner\Models\PlannerProject;
use Platform\Planner\Models\PlannerProjectSlot;
use Platform\Planner\Models\PlannerTask;
use Platform\Planner\Enums\TaskLifecycleState;
use Illuminate\Support\Facades\Gate;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Tool zum Auflisten von Projekt-Slots
 * 
 * Ermöglicht es der AI, alle Slots eines Projekts zu sehen.
 */
class ListProjectSlotsTool implements ToolContract, ToolMetadataContract
{
    use HasStandardGetOperations;
    public function getName(): string
    {
        return 'planner.project_slots.GET';
    }

    public function getDescription(): string
    {
        return 'Listet Slots eines Projekts auf, inklusive Backlog-Aufgaben. Parameter: project_id (required, integer) - ID des Projekts. filters (optional, array) - Filter-Array mit field, op, value. search (optional, string) - Suchbegriff. sort (optional, array) - Sortierung mit field, dir. limit/offset (optional) - Pagination. Zeigt: 1) Alle Slots mit Aufgaben, 2) Backlog-Aufgaben (ohne Slot).';
    }

    public function getSchema(): array
    {
        return $this->mergeSchemas(
            $this->getStandardGetSchema(),
            [
                'properties' => [
                    'project_id' => [
                        'type' => 'integer',
                        'description' => 'REST-Parameter (required): ID des Projekts. Beispiel: project_id=123. Nutze "planner.projects.GET" um verfügbare Projekt-IDs zu sehen.'
                    ]
                ],
                'required' => ['project_id']
            ]
        );
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (empty($arguments['project_id'])) {
                return ToolResult::error('VALIDATION_ERROR', 'Projekt-ID ist erforderlich. Nutze "planner.projects.GET" um Projekte zu finden.');
            }

            // Projekt prüfen
            $project = PlannerProject::withStale()->find($arguments['project_id']);
            if (!$project) {
                return ToolResult::error('PROJECT_NOT_FOUND', 'Das angegebene Projekt wurde nicht gefunden. Nutze "planner.projects.GET" um alle verfügbaren Projekte zu sehen.');
            }

            // Policy wie UI (Project::mount authorize('view'))
            try {
                Gate::forUser($context->user)->authorize('view', $project);
            } catch (AuthorizationException $e) {
                return ToolResult::error('ACCESS_DENIED', 'Du hast keinen Zugriff auf dieses Projekt (Policy).');
            }

            // Query aufbauen
            $query = PlannerProjectSlot::where('project_id', $project->id);
            
            // Standard-Operationen anwenden
            $this->applyStandardFilters($query, $arguments, [
                'name', 'order', 'created_at', 'updated_at'
            ]);
            
            $this->applyStandardSearch($query, $arguments, ['name']);
            
            $this->applyStandardSort($query, $arguments, [
                'name', 'order', 'created_at', 'updated_at'
            ], 'order', 'asc');
            
            $this->applyStandardPagination($query, $arguments);
            
            // Slots holen
            $slots = $query->get();

            // Slots formatieren mit Aufgaben-Statistiken
            $slotsList = $slots->map(function($slot) {
                $tasks = $slot->tasks()->get();
                $openTasks = $tasks->where('lifecycle_state', TaskLifecycleState::ACTIVE->value)->count();
                $doneTasks = $tasks->where('lifecycle_state', TaskLifecycleState::COMPLETED->value)->count();
                
                return [
                    'id' => $slot->id,
                    'uuid' => $slot->uuid,
                    'name' => $slot->name,
                    'project_id' => $slot->project_id,
                    'order' => $slot->order,
                    'tasks_count' => $tasks->count(),
                    'tasks_open' => $openTasks,
                    'tasks_done' => $doneTasks,
                    'created_at' => $slot->created_at->toIso8601String(),
                ];
            })->values()->toArray();

            // Backlog-Aufgaben holen (Aufgaben mit Projekt, aber ohne Slot)
            $backlogQuery = PlannerTask::where('project_id', $project->id)
                ->whereNull('project_slot_id');
            
            // Standard-Operationen für Backlog anwenden
            $this->applyStandardFilters($backlogQuery, $arguments, [
                'title', 'description', 'lifecycle_state', 'due_date', 'created_at', 'updated_at'
            ]);
            
            $this->applyStandardSearch($backlogQuery, $arguments, ['title', 'description']);
            
            // Backlog-Aufgaben zählen (ohne Pagination für Statistik)
            $backlogTasksCount = $backlogQuery->count();
            $backlogTasksOpen = (clone $backlogQuery)->where('lifecycle_state', TaskLifecycleState::ACTIVE->value)->count();
            $backlogTasksDone = (clone $backlogQuery)->where('lifecycle_state', TaskLifecycleState::COMPLETED->value)->count();
            
            // Backlog-Aufgaben-Liste (mit Pagination)
            $this->applyStandardSort($backlogQuery, $arguments, [
                'title', 'due_date', 'created_at', 'updated_at'
            ], 'created_at', 'desc');
            
            $this->applyStandardPagination($backlogQuery, $arguments);
            $backlogTasks = $backlogQuery->get();
            
            // Backlog-Aufgaben formatieren
            $backlogList = $backlogTasks->map(function($task) {
                return [
                    'id' => $task->id,
                    'uuid' => $task->uuid,
                    'title' => $task->title,
                    'description' => $task->description,
                    'is_done' => $task->lifecycle_state === TaskLifecycleState::COMPLETED,
                    'lifecycle_state' => $task->lifecycle_state?->value,
                    'due_date' => $task->due_date?->toIso8601String(),
                    'user_in_charge_id' => $task->user_in_charge_id,
                    'user_in_charge_name' => $task->userInCharge?->name ?? 'Unbekannt',
                    'created_at' => $task->created_at->toIso8601String(),
                ];
            })->values()->toArray();

            return ToolResult::success([
                'slots' => $slotsList,
                'slots_count' => count($slotsList),
                'backlog' => [
                    'tasks' => $backlogList,
                    'tasks_count' => $backlogTasksCount,
                    'tasks_open' => $backlogTasksOpen,
                    'tasks_done' => $backlogTasksDone,
                    'note' => 'Backlog-Aufgaben sind Aufgaben mit Projekt-Bezug, aber ohne Slot-Zuordnung. Diese können später einem Slot zugeordnet werden.'
                ],
                'project_id' => $project->id,
                'project_name' => $project->name,
                'summary' => [
                    'total_slots' => count($slotsList),
                    'total_tasks_in_slots' => array_sum(array_column($slotsList, 'tasks_count')),
                    'backlog_tasks' => $backlogTasksCount,
                    'total_project_tasks' => array_sum(array_column($slotsList, 'tasks_count')) + $backlogTasksCount,
                ],
                'message' => sprintf(
                    '%d Slot(s) gefunden mit %d Aufgaben. %d Backlog-Aufgabe(n) (ohne Slot).',
                    count($slotsList),
                    array_sum(array_column($slotsList, 'tasks_count')),
                    $backlogTasksCount
                )
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der Slots: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['planner', 'project', 'slots', 'get'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'slots' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'name' => ['type' => ['string', 'null']],
                        'project_id' => ['type' => 'integer'],
                        'order' => ['type' => 'integer'],
                        'tasks_count' => ['type' => 'integer'],
                        'tasks_open' => ['type' => 'integer'],
                        'tasks_done' => ['type' => 'integer'],
                        'created_at' => ['type' => 'string'],
                    ]]],
                    'slots_count' => ['type' => 'integer'],
                    'backlog' => ['type' => 'object', 'properties' => [
                        'tasks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'id' => ['type' => 'integer'],
                            'uuid' => ['type' => 'string'],
                            'title' => ['type' => 'string'],
                            'description' => ['type' => ['string', 'null']],
                            'is_done' => ['type' => 'boolean'],
                            'lifecycle_state' => ['type' => ['string', 'null']],
                            'due_date' => ['type' => ['string', 'null']],
                            'user_in_charge_id' => ['type' => ['integer', 'null']],
                            'user_in_charge_name' => ['type' => 'string'],
                            'created_at' => ['type' => 'string'],
                        ]]],
                        'tasks_count' => ['type' => 'integer'],
                        'tasks_open' => ['type' => 'integer'],
                        'tasks_done' => ['type' => 'integer'],
                        'note' => ['type' => 'string'],
                    ]],
                    'project_id' => ['type' => 'integer'],
                    'project_name' => ['type' => ['string', 'null']],
                    'summary' => ['type' => 'object', 'properties' => [
                        'total_slots' => ['type' => 'integer'],
                        'total_tasks_in_slots' => ['type' => 'integer'],
                        'backlog_tasks' => ['type' => 'integer'],
                        'total_project_tasks' => ['type' => 'integer'],
                    ]],
                    'message' => ['type' => 'string'],
                ],
            ],
        ];
    }
}
