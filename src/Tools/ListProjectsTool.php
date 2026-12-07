<?php

namespace Platform\Planner\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Tools\Concerns\HasStandardGetOperations;
use Platform\Planner\Models\PlannerProject;
use Platform\Planner\Models\PlannerTask;
use Platform\Planner\Enums\TaskLifecycleState;
use Illuminate\Support\Facades\Gate;

/**
 * Tool zum Auflisten von Projekten im Planner-Modul
 * 
 * Ermöglicht es der AI, Projekte zu finden, bevor Tasks oder Slots erstellt werden.
 */
class ListProjectsTool implements ToolContract, ToolMetadataContract
{
    use HasStandardGetOperations;
    public function getName(): string
    {
        return 'planner.projects.GET';
    }

    public function getDescription(): string
    {
        return 'Listet Projekte auf. Parameter: team_id (optional, integer) - Filter nach Team-ID. WICHTIG: Wenn der User ein spezifisches Team nennt (z.B. "TAISTONE"), rufe zuerst "core.teams.GET" auf, um die Team-ID zu finden. Wenn das Team nicht gefunden wird, verwende NICHT automatisch das aktuelle Team - teile dem User stattdessen mit, dass das Team nicht gefunden wurde. Wenn team_id nicht angegeben ist und der User kein spezifisches Team nennt, wird automatisch das aktuelle Team aus dem Kontext verwendet. filters (optional, array) - Filter-Array mit field, op, value. search (optional, string) - Suchbegriff. sort (optional, array) - Sortierung mit field, dir. limit/offset (optional) - Pagination.';
    }

    public function getSchema(): array
    {
        return $this->mergeSchemas(
            $this->getStandardGetSchema(),
            [
                'properties' => [
                    'team_id' => [
                        'type' => 'integer',
                        'description' => 'Optional: Filter nach Team-ID. WICHTIG: Wenn der User ein spezifisches Team nennt (z.B. "TAISTONE"), rufe zuerst "core.teams.GET" auf, um die Team-ID zu finden. Wenn das Team nicht gefunden wird, verwende NICHT automatisch das aktuelle Team - teile dem User stattdessen mit, dass das Team nicht gefunden wurde. Wenn nicht angegeben und der User nennt kein spezifisches Team, wird automatisch das aktuelle Team aus dem Kontext verwendet.'
                    ],
                    'entity_id' => [
                        'type' => 'integer',
                        'description' => 'Optional: Filter nach Entity-ID. Zeigt nur Projekte, die mit dieser Organisations-Entity verknüpft sind.'
                    ],
                    // Legacy-Parameter (für Backwards-Kompatibilität)
                    'project_type' => [
                        'type' => 'string',
                        'description' => 'Optional: Filter nach Projekttyp (Legacy - nutze stattdessen filters mit field="project_type" und op="eq"). Mögliche Werte: "internal", "customer", "event", "cooking".',
                        'enum' => ['internal', 'customer', 'event', 'cooking']
                    ],
                    'name_search' => [
                        'type' => 'string',
                        'description' => 'Optional: Suche nach Projektnamen (Legacy - nutze stattdessen search Parameter).'
                    ],
                    'lifecycle_state' => [
                        'type' => 'string',
                        'description' => 'Optional: Filter nach Lebenszyklus-Status. Einzelwert oder kommagetrennt, z.B. "abgeschlossen" oder "abgeschlossen,verworfen". Werte: aktiv, ruhend, abgeschlossen, verworfen. Ohne Angabe: alle Status.'
                    ],
                    'deleted' => [
                        'type' => 'string',
                        'enum' => ['exclude', 'include', 'only'],
                        'description' => 'Optional: Soft-gelöschte Projekte. "exclude" (Default) blendet sie aus, "include" zeigt sie zusätzlich, "only" nur gelöschte (Restore-Kandidaten, siehe planner.projects.RESTORE).'
                    ],
                    'include_stale' => [
                        'type' => 'boolean',
                        'description' => 'Optional: Wenn true, werden auch stale (lange nicht angesehene) Projekte angezeigt. Default: false.'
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

            // Team-Filter bestimmen
            // WICHTIG: Behandle 0 als "nicht gesetzt" (OpenAI sendet manchmal 0 statt null)
            $teamIdArg = $arguments['team_id'] ?? null;
            if ($teamIdArg === 0 || $teamIdArg === '0') {
                $teamIdArg = null;
            }
            
            // Wenn team_id nicht angegeben, verwende aktuelles Team aus Kontext
            if ($teamIdArg === null) {
                $teamIdArg = $context->team?->id;
            }
            
            if (!$teamIdArg) {
                return ToolResult::error('MISSING_TEAM', 'Kein Team angegeben und kein Team im Kontext gefunden. Nutze "core.teams.GET" um verfügbare Teams zu sehen, oder gib team_id explizit an.');
            }
            
            // Prüfe, ob User Zugriff auf dieses Team hat
            $userHasAccess = $context->user->teams()->where('teams.id', $teamIdArg)->exists();
            if (!$userHasAccess) {
                return ToolResult::error('ACCESS_DENIED', "Du hast keinen Zugriff auf Team-ID {$teamIdArg}. Nutze 'core.teams.GET' um verfügbare Teams zu sehen.");
            }
            
            // Query aufbauen - nur Projekte dieses Teams
            $query = PlannerProject::query()
                ->where('team_id', $teamIdArg)
                ->with(['user', 'team', 'projectSlots', 'plannedTimeEntries', 'plannedPeriodEntries']);

            // Content-Authz: nur graph-sichtbare Projekte (Ersteller ODER über den
            // Org-Graphen erreichbar) — dieselbe Sicht wie die UI. Ohne das würde die
            // KI den ganzen Team-Bestand sehen, egal was der User darf.
            $query->visibleTo($context->user);

            // Lebenszyklus-Filter (aktiv/ruhend/abgeschlossen/verworfen)
            if (!empty($arguments['lifecycle_state'])) {
                $allowedStates = array_map(fn ($c) => $c->value, \Platform\Planner\Enums\ProjectLifecycleState::cases());
                $states = array_values(array_filter(array_map('trim', explode(',', (string) $arguments['lifecycle_state']))));
                $invalid = array_diff($states, $allowedStates);
                if (!empty($invalid)) {
                    return ToolResult::error('VALIDATION_ERROR', 'Unbekannter lifecycle_state: ' . implode(', ', $invalid) . '. Erlaubt: ' . implode(', ', $allowedStates) . '.');
                }
                $query->whereIn('lifecycle_state', $states);
            }

            // Soft-gelöschte Projekte
            $deleted = $arguments['deleted'] ?? 'exclude';
            if (!in_array($deleted, ['exclude', 'include', 'only'], true)) {
                return ToolResult::error('VALIDATION_ERROR', 'deleted muss "exclude", "include" oder "only" sein.');
            }
            if ($deleted === 'include') {
                $query->withTrashed();
            } elseif ($deleted === 'only') {
                $query->onlyTrashed();
            }

            // Stale Records einblenden wenn gewuenscht
            if (!empty($arguments['include_stale'])) {
                $query->withStale();
            }

            // Entity-ID Filter
            if (!empty($arguments['entity_id'])) {
                $entityId = (int) $arguments['entity_id'];
                $linkedProjectIds = \Platform\Organization\Services\EntityDimensionBridge::linksForEntities([$entityId])
                    ->where('linkable_type', 'project')
                    ->pluck('linkable_id')
                    ->all();
                $query->whereIn('id', $linkedProjectIds);
            }

            // Standard-Operationen anwenden
            $this->applyStandardFilters($query, $arguments, [
                'id', 'project_type', 'kind', 'lifecycle_state', 'name', 'description', 'created_at', 'updated_at', 'last_viewed_at'
            ]);
            
            // Legacy: project_type (für Backwards-Kompatibilität)
            if (!empty($arguments['project_type'])) {
                $query->where('project_type', $arguments['project_type']);
            }
            
            // Standard-Suche anwenden
            $this->applyStandardSearch($query, $arguments, ['name', 'description']);
            
            // Legacy: name_search (für Backwards-Kompatibilität)
            if (!empty($arguments['name_search'])) {
                $query->where('name', 'like', '%' . $arguments['name_search'] . '%');
            }
            
            // Standard-Sortierung anwenden
            $this->applyStandardSort($query, $arguments, [
                'name', 'created_at', 'updated_at', 'project_type', 'kind', 'lifecycle_state', 'last_viewed_at'
            ], 'name', 'asc');
            
            // Standard-Pagination anwenden
            $this->applyStandardPagination($query, $arguments);

            // Projekte holen (Team-scope) und dann per Policy filtern (wie UI authorize('view'))
            $projects = $query->get()->filter(function ($project) use ($context) {
                try {
                    return Gate::forUser($context->user)->allows('view', $project);
                } catch (\Throwable $e) {
                    return false;
                }
            })->values();

            // Projekte formatieren mit Slots- und Backlog-Statistiken
            $projectsList = $projects->map(function($project) use ($context) {
                // Kein Mitgliedschaftskonzept mehr — "members" = Ersteller (owner).
                $projectUsers = [[
                    'user_id' => $project->user_id,
                    'user_name' => $project->user->name ?? 'Unbekannt',
                    'role' => 'owner',
                ]];

                // Slots-Statistiken
                $slots = $project->projectSlots;
                $slotsCount = $slots->count();
                $totalTasksInSlots = $slots->sum(function($slot) {
                    return $slot->tasks()->count();
                });
                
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

                // Entity-Links (via DimensionLink Bridge)
                $entityLinks = \Platform\Organization\Services\EntityDimensionBridge::linksForLinkables(
                    ['project'],
                    [$project->id]
                );
                $entityLinksData = $entityLinks->map(fn($l) => [
                    'entity_id' => $l->entity_id,
                    'entity_name' => $l->entity?->name,
                ])->toArray();

                return [
                    'id' => $project->id,
                    'uuid' => $project->uuid,
                    'name' => $project->name,
                    'title' => $project->title,
                    'description' => $project->description,
                    'project_type' => $project->project_type?->value,
                    'kind' => $project->kind?->value,
                    'lifecycle_state' => $project->lifecycle_state?->value,
                    'lifecycle_state_changed_at' => $project->lifecycle_state_changed_at?->toIso8601String(),
                    'deleted_at' => $project->deleted_at?->toIso8601String(),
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
                    'done' => $project->lifecycle_state === \Platform\Planner\Enums\ProjectLifecycleState::COMPLETED,
                    'created_at' => $project->created_at->toIso8601String(),
                    'last_viewed_at' => $project->last_viewed_at?->toIso8601String(),
                    // Struktur-Informationen
                    'structure' => [
                        'slots_count' => $slotsCount,
                        'tasks_in_slots' => $totalTasksInSlots,
                        'backlog_tasks' => $backlogTasksCount,
                        'backlog_tasks_open' => $backlogTasksOpen,
                        'total_tasks' => $totalTasks,
                        'note' => 'Backlog-Aufgaben sind Aufgaben mit Projekt-Bezug, aber ohne Slot-Zuordnung. Nutze "planner.project.GET" mit project_id, um die komplette Struktur eines Projekts zu sehen.'
                    ],
                ];
            })->values()->toArray();

            return ToolResult::success([
                'projects' => $projectsList,
                'count' => count($projectsList),
                'team_id' => $teamIdArg,
                'message' => count($projectsList) > 0 
                    ? count($projectsList) . ' Projekt(e) gefunden (Team-ID: ' . $teamIdArg . ').'
                    : 'Keine Projekte gefunden für Team-ID: ' . $teamIdArg . '.'
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der Projekte: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['planner', 'project', 'list'],
            'read_only' => true, // Explizit: Nur Lese-Operation
            'requires_auth' => true,
            'requires_team' => false, // Team kann optional sein
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'projects' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'name' => ['type' => ['string', 'null']],
                        'title' => ['type' => ['string', 'null']],
                        'description' => ['type' => ['string', 'null']],
                        'project_type' => ['type' => ['string', 'null']],
                        'kind' => ['type' => ['string', 'null']],
                        'lifecycle_state' => ['type' => ['string', 'null']],
                        'lifecycle_state_changed_at' => ['type' => ['string', 'null']],
                        'deleted_at' => ['type' => ['string', 'null']],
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
                        ]]],
                        'planned_start' => ['type' => ['string', 'null']],
                        'planned_end' => ['type' => ['string', 'null']],
                        'planned_minutes' => ['type' => ['integer', 'null']],
                        'estimated_hours' => ['type' => ['number', 'null']],
                        'done' => ['type' => 'boolean'],
                        'created_at' => ['type' => 'string'],
                        'last_viewed_at' => ['type' => ['string', 'null']],
                        'structure' => ['type' => 'object', 'properties' => [
                            'slots_count' => ['type' => 'integer'],
                            'tasks_in_slots' => ['type' => 'integer'],
                            'backlog_tasks' => ['type' => 'integer'],
                            'backlog_tasks_open' => ['type' => 'integer'],
                            'total_tasks' => ['type' => 'integer'],
                            'note' => ['type' => 'string'],
                        ]],
                    ]]],
                    'count' => ['type' => 'integer'],
                    'team_id' => ['type' => ['integer', 'null']],
                    'message' => ['type' => 'string'],
                ],
            ],
        ];
    }
}

