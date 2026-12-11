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

/**
 * Tool zum Auflisten von Aufgaben im Planner-Modul
 * 
 * Ermöglicht es der AI, Aufgaben zu finden und anzuzeigen.
 */
class ListTasksTool implements ToolContract, ToolMetadataContract
{
    use HasStandardGetOperations;
    public function getName(): string
    {
        return 'planner.tasks.GET';
    }

    public function getDescription(): string
    {
        return 'Listet Aufgaben (inkl. Definition of Done: dod_items, dod_progress). Filter: project_id, project_slot_id, user_in_charge_id, lifecycle_state (aktiv/erledigt/verworfen), filters/search/sort/limit/offset. '
            . 'Ohne project_id/user_in_charge_id/id-Filter: nur Aufgaben des aktuellen Users. Einzelne Aufgabe: filters=[{field:"id",op:"eq",value:…}]. '
            . 'Lange nicht angesehene Aufgaben sind ausgeblendet → include_stale=true.';
    }

    public function getSchema(): array
    {
        return $this->mergeSchemas(
            $this->getStandardGetSchema(),
            [
                'properties' => [
                    // Legacy-Parameter (für Backwards-Kompatibilität und einfache Nutzung)
                    'project_id' => [
                        'type' => 'integer',
                        'description' => 'Optional: Filter nach Projekt-ID. Beispiel: project_id=123. Nutze "planner.projects.GET" um verfügbare Projekt-IDs zu sehen.'
                    ],
                    'project_slot_id' => [
                        'type' => 'integer',
                        'description' => 'Optional: Filter nach Slot-ID. Beispiel: project_slot_id=456. Nutze "planner.project_slots.GET" um verfügbare Slot-IDs zu sehen.'
                    ],
                    'user_in_charge_id' => [
                        'type' => 'integer',
                        'description' => 'Optional: Filter nach User-ID (zuständiger User). Beispiel: user_in_charge_id=789. Wenn nicht angegeben, werden Aufgaben des aktuellen Users angezeigt.'
                    ],
                    'lifecycle_state' => [
                        'type' => 'string',
                        'enum' => ['aktiv', 'erledigt', 'verworfen'],
                        'description' => 'Optional: Filter nach Lebenszyklus. aktiv = offen, erledigt = abgeschlossen, verworfen = ohne Ergebnis beendet. Ohne Angabe: alle.'
                    ],
                    'is_done' => [
                        'type' => 'boolean',
                        'description' => 'Veraltet — nutze lifecycle_state. true = erledigt, false = aktiv.'
                    ],
                    'is_personal' => [
                        'type' => 'boolean',
                        'description' => 'Optional: Filter nach persönlichen Aufgaben (Legacy - nutze stattdessen filters mit field="project_id" und op="is_null" für persönliche Aufgaben). true = nur persönliche Aufgaben, false = nur Projekt-Aufgaben. Wenn nicht angegeben, werden alle angezeigt.'
                    ],
                    'story_points' => [
                        'type' => 'string',
                        'description' => 'Optional: Filter nach Story Points (Legacy). Nutze stattdessen filters mit field="story_points" und op="eq". Werte: xs|s|m|l|xl|xxl.',
                        'enum' => ['xs', 's', 'm', 'l', 'xl', 'xxl']
                    ],
                    'include_stale' => [
                        'type' => 'boolean',
                        'description' => 'Optional: Wenn true, werden auch stale (lange nicht angesehene) Tasks angezeigt. Default: false.'
                    ]
                ]
            ]
        );
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (!$context->user) {
                return ToolResult::error('AUTH_ERROR', 'Kein User im Kontext gefunden.');
            }

            // Type-Coercion: LLM schickt manchmal Strings statt Integers
            if (isset($arguments['project_id'])) {
                $arguments['project_id'] = (int) $arguments['project_id'];
            }
            if (isset($arguments['project_slot_id'])) {
                $arguments['project_slot_id'] = (int) $arguments['project_slot_id'];
            }
            if (isset($arguments['user_in_charge_id'])) {
                $arguments['user_in_charge_id'] = (int) $arguments['user_in_charge_id'];
            }

            // Wenn explizit nach einem Projekt/Slot gefiltert wird, muss der User das Projekt sehen dürfen (Policy wie UI)
            // withStale() damit auch stale Projekte per ID auffindbar bleiben (Auth-Check, kein Listing)
            if (!empty($arguments['project_id'])) {
                $project = PlannerProject::withStale()->find($arguments['project_id']);
                if (!$project) {
                    return ToolResult::error('PROJECT_NOT_FOUND', 'Das angegebene Projekt wurde nicht gefunden. Nutze "planner.projects.GET" um alle verfügbaren Projekte zu sehen.');
                }
                if (!Gate::forUser($context->user)->allows('view', $project)) {
                    return ToolResult::error('ACCESS_DENIED', 'Du hast keinen Zugriff auf dieses Projekt (Policy).');
                }
            }
            if (!empty($arguments['project_slot_id']) && $arguments['project_slot_id'] !== 0) {
                $slot = PlannerProjectSlot::with('project')->find($arguments['project_slot_id']);
                if (!$slot) {
                    return ToolResult::error('SLOT_NOT_FOUND', 'Der angegebene Slot wurde nicht gefunden. Nutze "planner.project_slots.GET" um alle verfügbaren Slots zu sehen.');
                }
                if ($slot->project && !Gate::forUser($context->user)->allows('view', $slot->project)) {
                    return ToolResult::error('ACCESS_DENIED', 'Du hast keinen Zugriff auf dieses Projekt (Policy).');
                }
            }

            // Query aufbauen
            $query = PlannerTask::query()
                ->with(['project', 'projectSlot', 'user', 'userInCharge', 'taskGroup', 'plannedTimeEntries']);

            // Content-Authz: nur graph-sichtbare Tasks (Ersteller ODER Zuständiger
            // ODER Projekt graph-erreichbar) — wie die UI.
            $query->visibleTo($context->user);

            // Stale Records einblenden wenn gewuenscht
            if (!empty($arguments['include_stale'])) {
                $query->withStale();
            }

            // Standard-Operationen anwenden
            $this->applyStandardFilters($query, $arguments, [
                'id', 'project_id', 'project_slot_id', 'user_in_charge_id',
                'lifecycle_state', 'lifecycle_state_changed_at',
                'title', 'description', 'due_date', 'created_at', 'updated_at', 'last_viewed_at',
                // story points enum stored as string (xs..xxl)
                'story_points',
            ]);
            
            // Legacy: project_id (für Backwards-Kompatibilität)
            if (!empty($arguments['project_id'])) {
                $query->where('project_id', $arguments['project_id']);
            }
            
            // Legacy: project_slot_id (für Backwards-Kompatibilität)
            // WICHTIG: 0 bedeutet "nicht gesetzt", nicht "Slot mit ID 0"
            $projectSlotIdArg = $arguments['project_slot_id'] ?? null;
            if ($projectSlotIdArg === 0 || $projectSlotIdArg === '0') {
                $projectSlotIdArg = null;
            }
            if (!empty($projectSlotIdArg)) {
                $query->where('project_slot_id', $projectSlotIdArg);
            }
            
            // Legacy: user_in_charge_id (Standard: aktueller User)
            // WICHTIG: 0 bedeutet "nicht gesetzt", nicht "User mit ID 0"
            $userInChargeId = null;
            if (isset($arguments['user_in_charge_id']) && $arguments['user_in_charge_id'] !== 0 && $arguments['user_in_charge_id'] !== '0') {
                $userInChargeId = (int)$arguments['user_in_charge_id'];
            }
            
            // Prüfe, ob user_in_charge_id bereits in Standard-Filters ist
            $hasUserFilterInStandard = $this->hasFilterForField($arguments['filters'] ?? [], 'user_in_charge_id');
            
            // Wenn explizit angegeben: IMMER filtern (auch wenn project_id gesetzt ist)
            if ($userInChargeId !== null && !$hasUserFilterInStandard) {
                $query->where('user_in_charge_id', $userInChargeId);
            } elseif ($userInChargeId === null && !$hasUserFilterInStandard) {
                // Wenn NICHT angegeben: Standard-Verhalten
                $hasProjectFilter = !empty($arguments['project_id']) || $this->hasFilterForField($arguments['filters'] ?? [], 'project_id');
                // Explizite ID-Abfrage (z.B. Einzel-Task-Lookup) darf nicht durch die
                // "nur eigene Aufgaben"-Standardeinschränkung stillschweigend leerlaufen —
                // Sichtbarkeit wird bereits durch visibleTo()/Gate weiter unten geprüft.
                $hasIdFilter = $this->hasFilterForField($arguments['filters'] ?? [], 'id');
                if (!$hasProjectFilter && !$hasIdFilter) {
                    // Kein Projekt-/ID-Filter: Zeige nur Aufgaben des aktuellen Users (Standard)
                    $query->where('user_in_charge_id', $context->user->id);
                }
                // Wenn Projekt- oder ID-Filter vorhanden: Zeige alle sichtbaren Treffer (kein User-Filter)
            }
            
            if (! empty($arguments['lifecycle_state'])) {
                $state = TaskLifecycleState::tryFrom((string) $arguments['lifecycle_state']);
                if (! $state) {
                    return ToolResult::error('VALIDATION_ERROR', 'lifecycle_state muss aktiv, erledigt oder verworfen sein.');
                }
                $query->where('lifecycle_state', $state->value);
            }

            // Legacy: is_done (für Backwards-Kompatibilität) — mappt auf lifecycle_state.
            // true  → erledigt (Terminal-Endzustand)
            // false → aktiv (verworfene Tasks sind NICHT enthalten)
            if (isset($arguments['is_done']) && $arguments['is_done'] !== null) {
                $target = ((bool) $arguments['is_done'])
                    ? TaskLifecycleState::COMPLETED->value
                    : TaskLifecycleState::ACTIVE->value;
                $query->where('lifecycle_state', $target);
            }
            
            // Legacy: is_personal (für Backwards-Kompatibilität)
            // WICHTIG: Nur anwenden, wenn explizit gesetzt (nicht wenn null)
            if (isset($arguments['is_personal']) && $arguments['is_personal'] !== null) {
                if ($arguments['is_personal']) {
                    $query->whereNull('project_id');
                } else {
                    $query->whereNotNull('project_id');
                }
            }

            // Legacy: story_points (für Backwards-Kompatibilität)
            if (isset($arguments['story_points']) && $arguments['story_points'] !== null && $arguments['story_points'] !== '') {
                $query->where('story_points', (string)$arguments['story_points']);
            }
            
            // Standard-Suche anwenden
            $this->applyStandardSearch($query, $arguments, ['title', 'description']);
            
            // Standard-Sortierung anwenden (Default: due_date asc, dann created_at desc)
            $this->applyStandardSort($query, $arguments, [
                'title', 'description', 'due_date', 'created_at', 'updated_at',
                'lifecycle_state', 'lifecycle_state_changed_at',
                'user_in_charge_id', 'story_points', 'last_viewed_at'
            ], 'due_date', 'asc');
            
            // Wenn keine explizite Sortierung, füge created_at desc hinzu
            if (empty($arguments['sort'])) {
                $query->orderBy('created_at', 'desc');
            }
            
            // Standard-Pagination anwenden
            $this->applyStandardPagination($query, $arguments);

            // Aufgaben holen
            $tasks = $query->get()
                // Safety-Net: selbst wenn Query zu breit wäre, nie Tasks zurückgeben, die Policy-seitig nicht sichtbar sind
                ->filter(fn($task) => Gate::forUser($context->user)->allows('view', $task))
                ->values();

            // Staleness-Tracking: Bei Einzel-Task-Abfrage View aufzeichnen
            if ($tasks->count() === 1 && $this->isSingleTaskQuery($arguments)) {
                $tasks->first()->recordView();
            }

            // Aufgaben formatieren
            $tasksList = $tasks->map(function($task) {
                return [
                    'id' => $task->id,
                    'uuid' => $task->uuid,
                    'title' => $task->title,
                    'description' => $task->description,
                    'dod' => $task->dod,
                    'dod_items' => $task->dod_items, // Geparste DoD-Items als Array [{text, checked}, ...]
                    'dod_progress' => $task->dod_progress, // {total, checked, percentage, isComplete}
                    'due_date' => $task->due_date?->toIso8601String(),
                    'is_done' => $task->lifecycle_state === TaskLifecycleState::COMPLETED,
                    'lifecycle_state' => $task->lifecycle_state?->value,
                    'done_at' => $task->lifecycle_state === TaskLifecycleState::COMPLETED
                        ? $task->lifecycle_state_changed_at?->toIso8601String() : null,
                    'project_id' => $task->project_id,
                    'project_name' => $task->project?->name,
                    'project_slot_id' => $task->project_slot_id,
                    'project_slot_name' => $task->projectSlot?->name,
                    'user_id' => $task->user_id, // Der User, der die Aufgabe ursprünglich erstellt hat (read-only)
                    'user_name' => $task->user?->name ?? 'Unbekannt',
                    'user_in_charge_id' => $task->user_in_charge_id,
                    'user_in_charge_name' => $task->userInCharge?->name ?? 'Unbekannt',
                    'is_personal' => $task->project_id === null,
                    'task_group_id' => $task->task_group_id,
                    'task_group_name' => $task->taskGroup?->label,
                    'planned_minutes' => $task->totalPlannedMinutes(),
                    'story_points' => $task->story_points?->value,
                    'story_points_label' => $task->story_points?->label(),
                    'story_points_points' => $task->story_points?->points(),
                    'created_at' => $task->created_at->toIso8601String(),
                    'last_viewed_at' => $task->last_viewed_at?->toIso8601String(),
                ];
            })->values()->toArray();

            return ToolResult::success([
                'tasks' => $tasksList,
                'count' => count($tasksList),
                'filters' => [
                    'project_id' => $arguments['project_id'] ?? null,
                    'project_slot_id' => $arguments['project_slot_id'] ?? null,
                    'user_in_charge_id' => $userInChargeId,
                    'is_done' => $arguments['is_done'] ?? null,
                    'is_personal' => $arguments['is_personal'] ?? null,
                ],
                'message' => count($tasksList) > 0 
                    ? count($tasksList) . ' Aufgabe(n) gefunden.'
                    : 'Keine Aufgaben gefunden.'
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der Aufgaben: ' . $e->getMessage());
        }
    }
    
    /**
     * Prueft ob es sich um eine Einzel-Task-Abfrage handelt (task_id in filters).
     */
    private function isSingleTaskQuery(array $arguments): bool
    {
        $filters = $arguments['filters'] ?? [];
        if (!is_array($filters)) {
            return false;
        }
        foreach ($filters as $filter) {
            $field = $filter['field'] ?? null;
            $op = $filter['op'] ?? 'eq';
            if ($field === 'id' && $op === 'eq') {
                return true;
            }
        }
        return false;
    }

    /**
     * Prüft ob ein Filter für ein bestimmtes Feld vorhanden ist
     */
    private function hasFilterForField(array $filters, string $field): bool
    {
        if (empty($filters) || !is_array($filters)) {
            return false;
        }
        
        foreach ($filters as $filter) {
            if (($filter['field'] ?? null) === $field) {
                return true;
            }
        }
        return false;
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['planner', 'tasks', 'get'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'tasks' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'description' => ['type' => ['string', 'null']],
                        'dod' => ['type' => ['string', 'null']],
                        'dod_items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'text' => ['type' => 'string'],
                            'checked' => ['type' => 'boolean'],
                        ]], 'description' => 'Geparste DoD-Items.'],
                        'dod_progress' => ['type' => 'object', 'properties' => [
                            'total' => ['type' => 'integer'],
                            'checked' => ['type' => 'integer'],
                            'percentage' => ['type' => 'number'],
                            'isComplete' => ['type' => 'boolean'],
                        ]],
                        'due_date' => ['type' => ['string', 'null']],
                        'is_done' => ['type' => 'boolean'],
                        'lifecycle_state' => ['type' => ['string', 'null']],
                        'done_at' => ['type' => ['string', 'null']],
                        'project_id' => ['type' => ['integer', 'null']],
                        'project_name' => ['type' => ['string', 'null']],
                        'project_slot_id' => ['type' => ['integer', 'null']],
                        'project_slot_name' => ['type' => ['string', 'null']],
                        'user_id' => ['type' => ['integer', 'null']],
                        'user_name' => ['type' => 'string'],
                        'user_in_charge_id' => ['type' => ['integer', 'null']],
                        'user_in_charge_name' => ['type' => 'string'],
                        'is_personal' => ['type' => 'boolean'],
                        'planned_minutes' => ['type' => 'integer'],
                        'story_points' => ['type' => ['string', 'null']],
                        'story_points_label' => ['type' => ['string', 'null']],
                        'story_points_points' => ['type' => ['number', 'null']],
                        'created_at' => ['type' => 'string'],
                        'last_viewed_at' => ['type' => ['string', 'null']],
                    ]]],
                    'count' => ['type' => 'integer'],
                    'filters' => ['type' => 'object', 'properties' => [
                        'project_id' => ['type' => ['integer', 'null']],
                        'project_slot_id' => ['type' => ['integer', 'null']],
                        'user_in_charge_id' => ['type' => ['integer', 'null']],
                        'is_done' => ['type' => ['boolean', 'null']],
                        'is_personal' => ['type' => ['boolean', 'null']],
                    ]],
                    'message' => ['type' => 'string'],
                ],
            ],
        ];
    }
}
